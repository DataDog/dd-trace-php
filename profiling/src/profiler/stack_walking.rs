use crate::profiling::bindings::{
    zai_str_from_zstr, zend_execute_data, zend_op, zend_op_array, ZendFunction,
};
use crate::profiling::profiler::Backtrace;
use crate::profiling::vec_ext::VecExt;
use std::borrow::Cow;

#[cfg(php_frameless)]
use crate::profiling::bindings::{
    zend_flf_functions, zend_function, ZEND_FRAMELESS_ICALL_0, ZEND_FRAMELESS_ICALL_1,
    ZEND_FRAMELESS_ICALL_2, ZEND_FRAMELESS_ICALL_3,
};

const COW_PHP_OPEN_TAG: Cow<str> = Cow::Borrowed("<?php");
const COW_TRUNCATED: Cow<str> = Cow::Borrowed("[truncated]");
const MAX_STACK_DEPTH: usize = 512;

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
pub fn extract_function_name(func: ZendFunction<'_>) -> Option<Cow<'static, str>> {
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

/// Gets an opline reference after doing bounds checking to prevent segfaults
/// on dangling pointers that have been observed when dereferencing
/// `execute_data.opline` under some conditions.
#[inline]
fn safely_get_opline(op_array: &zend_op_array, opline: *const zend_op) -> Option<&zend_op> {
    if opline_in_bounds(op_array, opline) {
        // SAFETY: we did our best we could to validate that this pointer is
        // non-NULL and not dangling and actually pointing to the right kind of
        // data. Otherwise, this is the crash site you are looking for.
        unsafe { Some(&*opline) }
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

unsafe fn extract_file(op_array: &zend_op_array) -> Cow<'static, str> {
    // Safety: zai_str_from_zstr will return a valid ZaiStr.
    let bytes = zai_str_from_zstr(op_array.filename.as_mut()).as_bytes();
    if bytes.len() <= MAX_STR_LEN {
        Cow::Owned(String::from_utf8_lossy(bytes).into_owned())
    } else {
        COW_LARGE_STRING
    }
}

/// Pushes `frame` onto `samples` while capping the total length at `max_depth`.
///
/// Returns `Ok(true)` if the frame was pushed and walking may continue. If
/// `samples` is already at `max_depth`, replaces the last frame with
/// `[truncated]` and returns `Ok(false)` so the total length never exceeds
/// `max_depth`.
#[inline]
fn try_push_frame(
    samples: &mut Vec<ZendFrame>,
    max_depth: usize,
    frame: ZendFrame,
) -> Result<bool, CollectStackSampleError> {
    if samples.len() == max_depth {
        // Replace the last kept frame with [truncated] so the total frame
        // count stays at max_depth. If a downstream consumer has the same
        // limit, [truncated] itself won't be cut off.
        if let Some(last) = samples.last_mut() {
            *last = ZendFrame {
                function: COW_TRUNCATED,
                file: None,
                line: 0,
            };
        }
        return Ok(false);
    }
    samples.try_push(frame)?;
    Ok(true)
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
    use std::cell::Cell;
    #[cfg(feature = "debug_stats")]
    use std::cell::RefCell;
    use std::ffi::c_void;

    struct StringCache<'a> {
        /// Refers to a function's run time cache reserved by this extension.
        cache_slots: &'a [Cell<usize>; 2],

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
            let cached = unsafe { self.cache_slots.get_unchecked(slot) };

            let ptr = cached.get() as *mut c_void;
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
                    cached.set(raw.as_ptr() as usize);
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

        let mut samples = Vec::new();
        let mut execute_data_ptr = top_execute_data;
        #[cfg(php_frameless)]
        let mut last_func: *mut zend_function = core::ptr::null_mut();

        samples.try_reserve(MAX_STACK_DEPTH >> 3)?;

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
            if let Some(func) = unsafe { execute_data.func() } {
                // It's possible that this is a fake frame put there by the
                // engine, see accel_preload on PHP 8.4 and the local variable
                // `fake_execute_data`. The frame is zeroed in this case, so
                // we can check for null.
                let opline = func
                    .op_array()
                    .and_then(|op_array| safely_get_opline(op_array, execute_data.opline));

                #[cfg(php_frameless)]
                if let Some(opline) = opline {
                    match opline.opcode as u32 {
                        ZEND_FRAMELESS_ICALL_0
                        | ZEND_FRAMELESS_ICALL_1
                        | ZEND_FRAMELESS_ICALL_2
                        | ZEND_FRAMELESS_ICALL_3 => {
                            // SAFETY: This cannot crash here, because it would have crashed in
                            // `trampoline::install()` already. Every entry in `zend_flf_functions`
                            // is an internal function.
                            let flf_ptr = unsafe {
                                *zend_flf_functions.offset(opline.extended_value as isize)
                            };
                            // When a Zend observer (e.g. ddtrace) is registered, PHP pushes a
                            // real execute_data frame for the frameless call while caller->opline
                            // still points to ZEND_FRAMELESS_ICALL_*. Skip the synthetic frame if
                            // the callee already emitted it.
                            if last_func != flf_ptr {
                                let function = unsafe {
                                    extract_function_name(ZendFunction::Internal(
                                        &(*flf_ptr).internal_function,
                                    ))
                                    .unwrap_unchecked()
                                };
                                let frame = ZendFrame {
                                    function,
                                    file: None,
                                    line: 0,
                                };
                                if !try_push_frame(&mut samples, MAX_STACK_DEPTH, frame)? {
                                    break;
                                }
                            }
                        }
                        _ => {}
                    }
                }

                let lineno = opline.map_or(0, |opline| opline.lineno);

                let maybe_frame = unsafe { collect_call_frame(func, lineno, string_set) };
                if let Some(frame) = maybe_frame {
                    if !try_push_frame(&mut samples, MAX_STACK_DEPTH, frame)? {
                        break;
                    }
                }
            }

            #[cfg(php_frameless)]
            {
                last_func = execute_data.func;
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
        func: ZendFunction<'_>,
        lineno: u32,
        string_set: &mut StringSet,
    ) -> Option<ZendFrame> {
        let (function, file) = match func.run_time_cache() {
            Some(slots) => {
                let mut string_cache = StringCache {
                    cache_slots: slots,
                    string_set,
                };
                let function = handle_function_cache_slot(func, &mut string_cache);
                let file = func
                    .op_array()
                    .and_then(|op_array| handle_file_cache_slot(op_array, &mut string_cache));

                #[cfg(feature = "debug_stats")]
                {
                    let cache_slots = string_cache.cache_slots;
                    // If we cannot borrow the stats, then something has gone
                    // wrong, but it's not that important.
                    _ = FUNCTION_CACHE_STATS.try_with_borrow_mut(|stats| {
                        if cache_slots[0].get() == 0 {
                            stats.missed += 1;
                        } else {
                            stats.hit += 1;
                        }
                    });
                }

                (function, file.map(Cow::Owned))
            }

            None => {
                #[cfg(feature = "debug_stats")]
                {
                    // If we cannot borrow the stats, then something has gone
                    // wrong, but it's not that important.
                    _ = FUNCTION_CACHE_STATS.try_with_borrow_mut(|stats| stats.not_applicable += 1);
                }
                let function = extract_function_name(func);
                let file = func.op_array().map(|op_array| extract_file(op_array));
                (function, file)
            }
        };

        if function.is_some() || file.is_some() {
            Some(ZendFrame {
                function: function.unwrap_or(COW_PHP_OPEN_TAG),
                file,
                line: lineno,
            })
        } else {
            None
        }
    }

    fn handle_function_cache_slot(
        func: ZendFunction<'_>,
        string_cache: &mut StringCache,
    ) -> Option<Cow<'static, str>> {
        let fname =
            string_cache.get_or_insert(0, || extract_function_name(func).map(Cow::into_owned))?;
        Some(Cow::Owned(fname))
    }

    unsafe fn handle_file_cache_slot(
        op_array: &zend_op_array,
        string_cache: &mut StringCache,
    ) -> Option<String> {
        string_cache.get_or_insert(1, || {
            // SAFETY: calling C function with correct args.
            Some(zai_str_from_zstr(op_array.filename.as_mut()).into_string())
        })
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

        let mut samples = Vec::with_capacity(MAX_STACK_DEPTH >> 3);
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
                if !try_push_frame(&mut samples, MAX_STACK_DEPTH, frame)? {
                    break;
                }
            }

            execute_data_ptr = execute_data.prev_execute_data;
        }
        Ok(Backtrace::new(samples))
    }

    unsafe fn collect_call_frame(execute_data: &zend_execute_data) -> Option<ZendFrame> {
        if let Some(func) = execute_data.func() {
            let function = extract_function_name(func);
            let op_array = func.op_array();
            let file = op_array.map(|op_array| extract_file(op_array));
            let line = op_array
                .and_then(|op_array| safely_get_opline(op_array, execute_data.opline))
                .map_or(0, |opline| opline.lineno);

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

#[cfg(test)]
mod tests {
    use super::*;

    fn frame(name: &'static str) -> ZendFrame {
        ZendFrame {
            function: Cow::Borrowed(name),
            file: None,
            line: 0,
        }
    }

    #[test]
    fn try_push_frame_keeps_exact_max_depth_without_truncation() {
        let mut samples = Vec::new();
        for _ in 0..MAX_STACK_DEPTH {
            assert!(try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("f")).unwrap());
        }
        assert_eq!(samples.len(), MAX_STACK_DEPTH);
        assert!(samples.iter().all(|f| f.function != COW_TRUNCATED));
    }

    #[test]
    fn try_push_frame_truncates_on_overflow_without_exceeding_max_depth() {
        let mut samples = Vec::new();
        samples.try_reserve(MAX_STACK_DEPTH >> 3).unwrap();
        for _ in 0..MAX_STACK_DEPTH {
            assert!(try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("f")).unwrap());
        }
        assert!(!try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("overflow")).unwrap());
        assert_eq!(samples.len(), MAX_STACK_DEPTH);
        assert_eq!(samples.capacity(), MAX_STACK_DEPTH);
        assert_eq!(samples.last().unwrap().function, COW_TRUNCATED);
        assert!(samples[..MAX_STACK_DEPTH - 1]
            .iter()
            .all(|f| f.function == "f"));
    }

    #[test]
    fn try_push_frame_two_pushes_at_boundary_keep_512_and_truncate_on_513() {
        let mut samples = Vec::new();
        samples.try_reserve(MAX_STACK_DEPTH >> 3).unwrap();
        for _ in 0..MAX_STACK_DEPTH - 2 {
            assert!(try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("f")).unwrap());
        }

        // Single iteration emitting a frameless frame + its caller hits 512 exactly.
        assert!(try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("frameless")).unwrap());
        assert!(try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("caller")).unwrap());
        assert_eq!(samples.len(), MAX_STACK_DEPTH);
        assert_eq!(samples[MAX_STACK_DEPTH - 2].function, "frameless");
        assert_eq!(samples[MAX_STACK_DEPTH - 1].function, "caller");

        // A 513th frame replaces `caller` with [truncated] without reallocating.
        assert!(!try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("root")).unwrap());
        assert_eq!(samples.len(), MAX_STACK_DEPTH);
        assert_eq!(samples.capacity(), MAX_STACK_DEPTH);
        assert_eq!(samples[MAX_STACK_DEPTH - 2].function, "frameless");
        assert_eq!(samples[MAX_STACK_DEPTH - 1].function, COW_TRUNCATED);
    }

    #[test]
    fn try_push_frame_two_pushes_starting_at_max_depth_minus_one() {
        let mut samples = Vec::new();
        samples.try_reserve(MAX_STACK_DEPTH >> 3).unwrap();
        for _ in 0..MAX_STACK_DEPTH - 1 {
            assert!(try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("f")).unwrap());
        }

        // Frameless frame takes slot 511; caller in the same iteration overflows.
        assert!(try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("frameless")).unwrap());
        assert!(!try_push_frame(&mut samples, MAX_STACK_DEPTH, frame("caller")).unwrap());
        assert_eq!(samples.len(), MAX_STACK_DEPTH);
        assert_eq!(samples.capacity(), MAX_STACK_DEPTH);
        assert_eq!(samples[MAX_STACK_DEPTH - 2].function, "f");
        assert_eq!(samples[MAX_STACK_DEPTH - 1].function, COW_TRUNCATED);
    }
}
