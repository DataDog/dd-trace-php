use crate::profiling::bindings::{
    zai_str_from_zstr, zend_execute_data, zend_function, zend_op, zend_op_array,
};
use crate::profiling::profiler::Backtrace;
use crate::profiling::vec_ext::VecExt;
use std::borrow::Cow;

#[cfg(php_frameless)]
use crate::profiling::bindings::{
    ddog_php_prof_is_function_registered, zend_flf_functions, zend_flf_handlers,
    ZEND_FRAMELESS_ICALL_0, ZEND_FRAMELESS_ICALL_1, ZEND_FRAMELESS_ICALL_2, ZEND_FRAMELESS_ICALL_3,
};

const COW_PHP_OPEN_TAG: Cow<str> = Cow::Borrowed("<?php");
const COW_TRUNCATED: Cow<str> = Cow::Borrowed("[truncated]");

/// The profiler is not meant to handle such large strings. If a file or
/// function name exceeds this size, it will be represented by a short string,
/// see [`COW_LARGE_STRING`].
///
/// This max is calculated such that when varint encoded for protobuf that it
/// fits into 1 or 2 bytes, never 3 or more.
const MAX_STR_LEN: usize = 0b00111111_11111111; // (1 << 14) - 1, or 16,383
const COW_LARGE_STRING: Cow<str> = Cow::Borrowed("[suspiciously large string]");

#[derive(Clone, Default, Debug)]
pub struct ZendFrame {
    // Most tools don't like frames that don't have function names, so use a
    // fake name if you need to like "<?php".
    pub function: Cow<'static, str>,
    pub file: Option<Cow<'static, str>>,
    pub line: u32, // use 0 for no line info
}

#[derive(thiserror::Error, Debug)]
pub enum CollectStackSampleError {
    #[error("failed to borrow request locals: already destroyed")]
    AccessError(#[from] std::thread::AccessError),
    #[error("failed to borrow request locals: non-mutable borrow while mutably borrowed")]
    BorrowError(#[from] std::cell::BorrowError),
    #[error("failed to borrow request locals: mutable borrow while mutably borrowed")]
    BorrowMutError(#[from] std::cell::BorrowMutError),
    #[error(transparent)]
    TryReserveError(#[from] std::collections::TryReserveError),
}

/// Extract the "function name" component for the frame. This is a string which
/// looks like this for methods:
///     {module}|{class_name}::{method_name}
/// And this for functions:
///     {module}|{function_name}
/// Where the "{module}|" is present only if it's an internal function.
/// Namespaces are part of the class_name or function_name respectively.
/// Closures and anonymous classes get reformatted by the backend (or maybe
/// frontend, either way it's not our concern, at least not right now).
pub fn extract_function_name(func: &zend_function) -> Option<Cow<'static, str>> {
    let method_name: &[u8] = func.name().unwrap_or(b"");

    /* The top of the stack seems to reasonably often not have a function, but
     * still has a scope. I don't know if this intentional, or if it's more of
     * a situation where scope is only valid if the func is present. So, I'm
     * erring on the side of caution and returning early.
     */
    if method_name.is_empty() {
        return None;
    }

    let mut buffer = Vec::<u8>::new();

    // User functions do not have a "module". Maybe one day use composer info?
    let module_name = func.module_name().unwrap_or(b"");
    let class_name = func.scope_name().unwrap_or(b"");

    // Pre-reserving here avoids growing the vec in practice, observed with
    // whole-host profiler.
    let (has_module, has_class) = (!module_name.is_empty(), !class_name.is_empty());
    let module_len = has_module as usize * "|".len() + module_name.len();
    let class_name_len = has_class as usize * "::".len() + class_name.len();
    let len = module_len + class_name_len + method_name.len();

    // Rather than fail, we use a short string to represent a long string.
    if len > MAX_STR_LEN {
        return Some(COW_LARGE_STRING);
    }

    // When refactoring, make sure large str len is checked before allocating.
    buffer.reserve_exact(len);

    if has_module {
        buffer.extend_from_slice(module_name);
        buffer.push(b'|');
    }

    if has_class {
        buffer.extend_from_slice(class_name);
        buffer.extend_from_slice(b"::");
    }

    buffer.extend_from_slice(method_name);

    // All or nearly all functions should be valid UTF8, so we're going to
    // pessimize the error case to avoid having to make copies on the happy
    // case.
    let string = if core::str::from_utf8(&buffer).is_ok() {
        // SAFETY: we just validate it's valid UTF-8.
        unsafe { String::from_utf8_unchecked(buffer) }
    } else {
        // When replacing the string to make it valid utf-8, it may get a bit
        // longer, but this usually doesn't happen. This limit is a soft-limit
        // at the moment anyway, so this is okay.
        String::from_utf8_lossy(&buffer).into_owned()
    };
    Some(Cow::Owned(string))
}

/// Validates that `zend_flf_handlers` and `zend_flf_functions` are non-NULL,
/// have matching lengths, contain no NULL entries before their NULL terminator,
/// and returns the number of entries.
#[cfg(php_frameless)]
unsafe fn validate_flf_pointers(
    handlers: *const *mut core::ffi::c_void,
    functions: *const *mut zend_function,
) -> usize {
    assert!(!handlers.is_null(), "zend_flf_handlers must not be NULL");
    assert!(!functions.is_null(), "zend_flf_functions must not be NULL");

    let mut i = 0;
    while !(*handlers.add(i)).is_null() {
        assert!(
            !(*functions.add(i)).is_null(),
            "zend_flf_functions[{i}] must not be NULL"
        );
        i += 1;
    }
    assert!(
        (*functions.add(i)).is_null(),
        "zend_flf_functions must be NULL-terminated at the same index as zend_flf_handlers ({i})"
    );
    i
}

/// Validates every registered frameless function entry once on first RINIT so
/// the stack-walking hot path can skip per-frame NULL/name checks.
///
/// # Safety
/// Must be called after module startup and `zend_post_startup_cb` have finished
/// registering frameless functions.
#[cfg(php_frameless)]
pub unsafe fn validate_flf_table() {
    let count = validate_flf_pointers(zend_flf_handlers, zend_flf_functions);
    for i in 0..count {
        let func_ptr = *zend_flf_functions.add(i);
        // `disable_functions` deletes functions from CG(function_table) and
        // frees them without clearing their slot in `zend_flf_functions`.
        // Skip freed entries; the compiler can never emit a frameless call for
        // a disabled function.
        if !ddog_php_prof_is_function_registered(func_ptr) {
            continue;
        }
        let func = &*func_ptr;
        assert!(
            extract_function_name(func).is_some(),
            "zend_flf_functions[{i}] must have a non-empty function name"
        );
    }
}

/// Gets an opline reference after doing bounds checking to prevent segfaults
/// on dangling pointers that have been observed when dereferencing
/// `execute_data.opline` under some conditions.
#[inline]
fn safely_get_opline(execute_data: &zend_execute_data) -> Option<&zend_op> {
    let func = unsafe { execute_data.func.as_ref()? };
    let op_array = func.op_array()?;
    if opline_in_bounds(op_array, execute_data.opline) {
        // SAFETY: we did our best we could to validate that this pointer is
        // non-NULL and not dangling and actually pointing to the right kind of
        // data. Otherwise, this is the crash site you are looking for.
        unsafe { Some(&*execute_data.opline) }
    } else {
        None
    }
}

#[inline]
fn opline_in_bounds(op_array: &zend_op_array, opline: *const zend_op) -> bool {
    let opcodes_start = op_array.opcodes;
    // Just being safe, not sure if this can happen in practice.
    if opcodes_start.is_null() || opline.is_null() {
        return false;
    }

    let begin = opcodes_start as usize;
    // `op_array.last` is a count of `zend_op` sized elements to be found in `op_array.opcodes`
    let end = begin + (op_array.last as usize) * core::mem::size_of::<zend_op>();
    (begin..end).contains(&(opline as usize))
}

unsafe fn extract_file_and_line(
    execute_data: &zend_execute_data,
) -> (Option<Cow<'static, str>>, u32) {
    // This should be Some, just being cautious.
    match execute_data.func.as_ref() {
        Some(func) if !func.is_internal() => {
            // Safety: zai_str_from_zstr will return a valid ZaiStr.
            let bytes = zai_str_from_zstr(func.op_array.filename.as_mut()).as_bytes();
            let file = if bytes.len() <= MAX_STR_LEN {
                Cow::Owned(String::from_utf8_lossy(bytes).into_owned())
            } else {
                COW_LARGE_STRING
            };
            let lineno = match safely_get_opline(execute_data) {
                Some(opline) => opline.lineno,
                None => 0,
            };
            (Some(file), lineno)
        }
        _ => (None, 0),
    }
}

#[cfg(php_run_time_cache)]
mod detail {
    use super::*;
    use crate::profiling::module_globals;
    use crate::profiling::string_set::StringSet;
    #[cfg(feature = "debug_stats")]
    use crate::profiling::RefCellExt;
    use libdd_profiling::profiles::collections::ThinStr;
    use log::{debug, trace};
    #[cfg(feature = "debug_stats")]
    use std::cell::RefCell;
    use std::ffi::c_void;

    struct StringCache<'a> {
        /// Refers to a function's run time cache reserved by this extension.
        cache_slots: &'a mut [usize; 2],

        /// Borrows the strings referenced by PHP's runtime cache slots.
        string_set: &'a mut StringSet,
    }

    impl StringCache<'_> {
        /// Makes a copy of the string in the cache slot. If there isn't a
        /// string in the slot currently, then create one by calling the
        /// provided function, store it in the string cache and cache slot,
        /// and return it.
        fn get_or_insert<F>(&mut self, slot: usize, f: F) -> Option<String>
        where
            F: FnOnce() -> Option<String>,
        {
            debug_assert!(slot < self.cache_slots.len());
            let cached = unsafe { self.cache_slots.get_unchecked_mut(slot) };

            let ptr = *cached as *mut c_void;
            match std::ptr::NonNull::new(ptr) {
                Some(non_null) => {
                    // SAFETY: the raw pointer was produced by ThinStr::into_raw
                    // and the string set (which owns the backing memory) is
                    // still alive because it is only reset between requests.
                    let thin_str: ThinStr = unsafe { ThinStr::from_raw(non_null) };
                    let str = unsafe { self.string_set.get_thin_str(thin_str) };
                    Some(str.to_string())
                }
                None => {
                    let string = f()?;
                    let thin_str = self.string_set.insert(&string);
                    let raw = thin_str.into_raw();
                    *cached = raw.as_ptr() as usize;
                    Some(string)
                }
            }
        }
    }

    /// Used to help track the function run_time_cache hit rate. It glosses
    /// over the fact that there are two cache slots used, and they don't have
    /// to be in sync. However, they usually are, so we simplify.
    #[cfg(feature = "debug_stats")]
    #[derive(Debug, Default)]
    struct FunctionRunTimeCacheStats {
        hit: usize,
        missed: usize,
        not_applicable: usize,
    }

    #[cfg(feature = "debug_stats")]
    impl FunctionRunTimeCacheStats {
        const fn new() -> Self {
            Self {
                hit: 0,
                missed: 0,
                not_applicable: 0,
            }
        }
    }

    #[cfg(feature = "debug_stats")]
    impl FunctionRunTimeCacheStats {
        fn hit_rate(&self) -> f64 {
            let denominator = (self.hit + self.missed + self.not_applicable) as f64;
            self.hit as f64 / denominator
        }
    }

    #[cfg(feature = "debug_stats")]
    thread_local! {
        static FUNCTION_CACHE_STATS: RefCell<FunctionRunTimeCacheStats> =
            const { RefCell::new(FunctionRunTimeCacheStats::new()) }
    }

    /// # Safety
    /// Must be called in Zend Extension activate.
    #[inline]
    pub unsafe fn activate() {}

    #[inline]
    pub fn rshutdown() {
        #[cfg(feature = "debug_stats")]
        {
            // If we cannot borrow the stats, then something has gone wrong, but
            // it's not that important.
            _ = FUNCTION_CACHE_STATS.try_with_borrow(|stats| {
                let hit_rate = stats.hit_rate();
                debug!("Process cumulative {stats:?} hit_rate: {hit_rate}");
            });
        }

        // SAFETY: RSHUTDOWN runs after GINIT and before GSHUTDOWN on the
        // current PHP thread.
        let cached_strings = unsafe {
            let globals = module_globals::get_profiler_globals();
            (&*(*globals).cached_strings.get()).assume_init_ref()
        };
        let result = cached_strings.try_borrow_mut().map(|mut string_set| {
            // A slow ramp up to 2 MiB is probably _not_ going to look like a
            // memory leak. A higher threshold may make a user suspect a leak.
            const THRESHOLD: usize = 2 * 1024 * 1024;

            let used_bytes = string_set.arena_used_bytes();
            if used_bytes > THRESHOLD {
                debug!("string cache arena is using {used_bytes} bytes which exceeds the {THRESHOLD} byte threshold, resetting");
                // Note that this cannot be done _during_ a request. The
                // ThinStrs inside the run time cache need to remain valid
                // during the request.
                *string_set = StringSet::new();
            } else {
                trace!("string cache arena is using {used_bytes} bytes which is less than the {THRESHOLD} byte threshold");
            }
        });

        if let Err(err) = result {
            // Debug level because rshutdown could be quite spammy.
            debug!("failed to borrow string cache in rshutdown: {err}");
        }
    }

    /// Collects the stack trace, cached strings versions.
    ///
    /// # Errors
    /// Returns [`CollectStackSampleError::TryReserveError`] if the vec holding the frames is
    /// unable to allocate memory.
    #[inline]
    fn collect_stack_sample_cached(
        top_execute_data: *mut zend_execute_data,
        string_set: &mut StringSet,
    ) -> Result<Backtrace, CollectStackSampleError> {
        use crate::profiling::bindings::zend_generator_check_placeholder_frame;

        let max_depth = 512;
        let mut samples = Vec::new();
        let mut execute_data_ptr = top_execute_data;

        samples.try_reserve(max_depth >> 3)?;

        while let Some(execute_data) = unsafe { execute_data_ptr.as_ref() } {
            // Nested generators leave a placeholder frame (func == NULL,
            // This == generator object) on the stack. Resolve it to the real
            // frame the same way zend_fetch_debug_backtrace and the observer
            // API do.
            if execute_data.func.is_null() {
                execute_data_ptr =
                    unsafe { zend_generator_check_placeholder_frame(execute_data_ptr) };
            }
            let Some(execute_data) = (unsafe { execute_data_ptr.as_ref() }) else {
                break;
            };
            // allowed because it's only used on the frameless path
            #[allow(unused_variables)]
            if let Some(func) = unsafe { execute_data.func.as_ref() } {
                // It's possible that this is a fake frame put there by the
                // engine, see accel_preload on PHP 8.4 and the local variable
                // `fake_execute_data`. The frame is zeroed in this case, so
                // we can check for null.
                #[cfg(php_frameless)]
                if !func.is_internal() {
                    if let Some(opline) = safely_get_opline(execute_data) {
                        match opline.opcode as u32 {
                            ZEND_FRAMELESS_ICALL_0
                            | ZEND_FRAMELESS_ICALL_1
                            | ZEND_FRAMELESS_ICALL_2
                            | ZEND_FRAMELESS_ICALL_3 => {
                                // SAFETY: `validate_flf_table()` verified on first
                                // RINIT (before `Profiler::init()`) that
                                // `zend_flf_functions` and all registered entries
                                // are non-NULL and have non-empty names, so we skip
                                // redundant checks on the hot path.
                                let function = unsafe {
                                    extract_function_name(
                                        &**zend_flf_functions
                                            .offset(opline.extended_value as isize),
                                    )
                                    .unwrap_unchecked()
                                };
                                samples.try_push(ZendFrame {
                                    function,
                                    file: None,
                                    line: 0,
                                })?;
                            }
                            _ => {}
                        }
                    }
                }

                let maybe_frame = unsafe { collect_call_frame(execute_data, string_set) };
                if let Some(frame) = maybe_frame {
                    samples.try_push(frame)?;

                    // -1 to reserve room for the [truncated] message. In case
                    // the backend and/or frontend have the same limit, without
                    // subtracting one, then the [truncated] message itself
                    // would be truncated!
                    if samples.len() == max_depth - 1 {
                        samples.try_push(ZendFrame {
                            function: COW_TRUNCATED,
                            file: None,
                            line: 0,
                        })?;
                        break;
                    }
                }
            }

            execute_data_ptr = execute_data.prev_execute_data;
        }
        Ok(Backtrace::new(samples))
    }

    #[inline(never)]
    pub fn collect_stack_sample(
        execute_data: *mut zend_execute_data,
    ) -> Result<Backtrace, CollectStackSampleError> {
        #[cfg(feature = "tracing")]
        let _span = tracing::trace_span!("collect_stack_sample").entered();
        // SAFETY: stack samples are collected after GINIT and before
        // GSHUTDOWN on the current PHP thread.
        let cached_strings = unsafe {
            let globals = module_globals::get_profiler_globals();
            (&*(*globals).cached_strings.get()).assume_init_ref()
        };
        let mut set = cached_strings.try_borrow_mut()?;
        collect_stack_sample_cached(execute_data, &mut set)
    }

    unsafe fn collect_call_frame(
        execute_data: &zend_execute_data,
        string_set: &mut StringSet,
    ) -> Option<ZendFrame> {
        use crate::profiling::bindings::ddog_php_prof_function_run_time_cache;

        let func = execute_data.func.as_ref()?;
        let (function, file, line) = match ddog_php_prof_function_run_time_cache(func) {
            Some(slots) => {
                let mut string_cache = StringCache {
                    cache_slots: slots,
                    string_set,
                };
                let function = handle_function_cache_slot(func, &mut string_cache);
                let (file, line) = handle_file_cache_slot(execute_data, &mut string_cache);

                #[cfg(feature = "debug_stats")]
                {
                    let cache_slots = string_cache.cache_slots;
                    // If we cannot borrow the stats, then something has gone
                    // wrong, but it's not that important.
                    _ = FUNCTION_CACHE_STATS.try_with_borrow_mut(|stats| {
                        if cache_slots[0] == 0 {
                            stats.missed += 1;
                        } else {
                            stats.hit += 1;
                        }
                    });
                }

                (function, file.map(Cow::Owned), line)
            }

            None => {
                #[cfg(feature = "debug_stats")]
                {
                    // If we cannot borrow the stats, then something has gone
                    // wrong, but it's not that important.
                    _ = FUNCTION_CACHE_STATS.try_with_borrow_mut(|stats| stats.not_applicable += 1);
                }
                let function = extract_function_name(func);
                let (file, line) = extract_file_and_line(execute_data);
                (function, file, line)
            }
        };

        if function.is_some() || file.is_some() {
            Some(ZendFrame {
                function: function.unwrap_or(COW_PHP_OPEN_TAG),
                file,
                line,
            })
        } else {
            None
        }
    }

    fn handle_function_cache_slot(
        func: &zend_function,
        string_cache: &mut StringCache,
    ) -> Option<Cow<'static, str>> {
        let fname =
            string_cache.get_or_insert(0, || extract_function_name(func).map(Cow::into_owned))?;
        Some(Cow::Owned(fname))
    }

    unsafe fn handle_file_cache_slot(
        execute_data: &zend_execute_data,
        string_cache: &mut StringCache,
    ) -> (Option<String>, u32) {
        let option = string_cache.get_or_insert(1, || -> Option<String> {
            unsafe {
                // Safety: if we have cache slots, we definitely have a func.
                let func = &*execute_data.func;
                if func.is_internal() {
                    return None;
                };

                // SAFETY: calling C function with correct args.
                let file = zai_str_from_zstr(func.op_array.filename.as_mut()).into_string();
                Some(file)
            }
        });
        match option {
            Some(filename) => {
                let lineno = match safely_get_opline(execute_data) {
                    Some(opline) => opline.lineno,
                    None => 0,
                };
                (Some(filename), lineno)
            }
            None => (None, 0),
        }
    }
}

#[cfg(not(php_run_time_cache))]
mod detail {
    use super::*;

    /// # Safety
    /// This is actually safe, but it is marked unsafe for symmetry when the
    /// run_time_cache is enabled.
    #[inline]
    pub unsafe fn activate() {}

    #[inline]
    pub fn rshutdown() {}

    #[inline(never)]
    pub fn collect_stack_sample(
        top_execute_data: *mut zend_execute_data,
    ) -> Result<Backtrace, CollectStackSampleError> {
        use crate::profiling::bindings::zend_generator_check_placeholder_frame;

        #[cfg(feature = "tracing")]
        let _span = tracing::trace_span!("collect_stack_sample").entered();

        let max_depth = 512;
        let mut samples = Vec::with_capacity(max_depth >> 3);
        let mut execute_data_ptr = top_execute_data;

        while let Some(execute_data) = unsafe { execute_data_ptr.as_ref() } {
            if execute_data.func.is_null() {
                execute_data_ptr =
                    unsafe { zend_generator_check_placeholder_frame(execute_data_ptr) };
            }
            let Some(execute_data) = (unsafe { execute_data_ptr.as_ref() }) else {
                break;
            };
            let maybe_frame = unsafe { collect_call_frame(execute_data) };
            if let Some(frame) = maybe_frame {
                samples.try_push(frame)?;

                /* -1 to reserve room for the [truncated] message. In case the
                 * backend and/or frontend have the same limit, without the -1
                 * then ironically the [truncated] message would be truncated.
                 */
                if samples.len() == max_depth - 1 {
                    samples.try_push(ZendFrame {
                        function: COW_TRUNCATED,
                        file: None,
                        line: 0,
                    })?;
                    break;
                }
            }

            execute_data_ptr = execute_data.prev_execute_data;
        }
        Ok(Backtrace::new(samples))
    }

    unsafe fn collect_call_frame(execute_data: &zend_execute_data) -> Option<ZendFrame> {
        if let Some(func) = execute_data.func.as_ref() {
            let function = extract_function_name(func);
            let (file, line) = extract_file_and_line(execute_data);

            // Only create a new frame if there's file or function info.
            if file.is_some() || function.is_some() {
                // If there's no function name, use a fake name.
                let function = function.unwrap_or(COW_PHP_OPEN_TAG);
                return Some(ZendFrame {
                    function,
                    file,
                    line,
                });
            }
        }
        None
    }
}

pub use detail::*;

#[cfg(all(test, php_frameless))]
mod tests {
    use super::*;
    use core::ffi::c_void;
    use core::ptr;

    #[test]
    fn validate_flf_pointers_accepts_matching_non_null_tables() {
        let mut h1 = 0u8;
        let mut h2 = 0u8;
        let mut f1: zend_function = unsafe { core::mem::zeroed() };
        let mut f2: zend_function = unsafe { core::mem::zeroed() };
        let handlers: [*mut c_void; 3] = [
            ptr::addr_of_mut!(h1).cast(),
            ptr::addr_of_mut!(h2).cast(),
            ptr::null_mut(),
        ];
        let functions: [*mut zend_function; 3] = [&mut f1, &mut f2, ptr::null_mut()];

        assert_eq!(
            unsafe { validate_flf_pointers(handlers.as_ptr(), functions.as_ptr()) },
            2
        );
    }

    #[test]
    #[should_panic(expected = "zend_flf_handlers must not be NULL")]
    fn validate_flf_pointers_rejects_null_handlers() {
        let functions: [*mut zend_function; 1] = [ptr::null_mut()];
        unsafe { validate_flf_pointers(ptr::null(), functions.as_ptr()) };
    }

    #[test]
    #[should_panic(expected = "zend_flf_functions must not be NULL")]
    fn validate_flf_pointers_rejects_null_functions() {
        let handlers: [*mut c_void; 1] = [ptr::null_mut()];
        unsafe { validate_flf_pointers(handlers.as_ptr(), ptr::null()) };
    }

    #[test]
    #[should_panic(expected = "zend_flf_functions[1] must not be NULL")]
    fn validate_flf_pointers_rejects_null_entry() {
        let mut h1 = 0u8;
        let mut h2 = 0u8;
        let mut f1: zend_function = unsafe { core::mem::zeroed() };
        let handlers: [*mut c_void; 3] = [
            ptr::addr_of_mut!(h1).cast(),
            ptr::addr_of_mut!(h2).cast(),
            ptr::null_mut(),
        ];
        let functions: [*mut zend_function; 3] = [&mut f1, ptr::null_mut(), ptr::null_mut()];

        unsafe { validate_flf_pointers(handlers.as_ptr(), functions.as_ptr()) };
    }

    #[test]
    #[should_panic(expected = "NULL-terminated at the same index")]
    fn validate_flf_pointers_rejects_length_mismatch() {
        let mut h1 = 0u8;
        let mut f1: zend_function = unsafe { core::mem::zeroed() };
        let mut f2: zend_function = unsafe { core::mem::zeroed() };
        let handlers: [*mut c_void; 2] = [ptr::addr_of_mut!(h1).cast(), ptr::null_mut()];
        let functions: [*mut zend_function; 3] = [&mut f1, &mut f2, ptr::null_mut()];

        unsafe { validate_flf_pointers(handlers.as_ptr(), functions.as_ptr()) };
    }
}
