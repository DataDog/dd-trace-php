//! This module has code related to generating wall-time profiles. Due to
//! implementation reasons, it has cpu-time code as well.

use crate::profiling::bindings::{zend_execute_data, zend_interrupt_function, VmInterruptFn};
use crate::profiling::module_globals;
use crate::profiling::profiler::Profiler;
use core::ptr;
use core::sync::atomic::Ordering;

#[cfg(not(php_frameless))]
mod execute_internal {
    use super::*;
    use crate::profiling::zend;
    use std::mem::MaybeUninit;
    use zend::{zend_execute_internal, zval, ZEND_ACC_CALL_VIA_TRAMPOLINE};

    /// The engine's previous [zend::zend_execute_internal] value, or
    /// [zend::execute_internal] if none. This is a highly active path, so
    /// although it could be made safe with Mutex, the cost is too high.
    static mut PREV_EXECUTE_INTERNAL: MaybeUninit<
        unsafe extern "C" fn(execute_data: *mut zend_execute_data, return_value: *mut zval),
    > = MaybeUninit::uninit();

    /// Returns true if the func tied to the execute_data is a trampoline.
    /// # Safety
    /// This is only safe to execute _before_ executing the trampoline, because
    /// the trampoline may  free the `execute_data.func` _without_ setting it
    /// to NULL:
    /// https://heap.space/xref/PHP-8.2/Zend/zend_closures.c?r=af2110e6#60-63
    /// So no code can inspect the func after the call has been made, which is
    /// why you would call this function: find out before you call the function
    /// if indeed you need to skip certain code after it has been executed.
    unsafe fn execute_data_func_is_trampoline(execute_data: *const zend_execute_data) -> bool {
        if execute_data.is_null() {
            return false;
        }

        if (*execute_data).func.is_null() {
            return false;
        }
        ((*(*execute_data).func).common.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE) != 0
    }

    /// Overrides the engine's zend_execute_internal hook to process pending
    /// VM interrupts while the internal function is still on top of the call
    /// stack.
    ///
    /// Before PHP 8.4, the VM does not process the interrupt until the call
    /// returns so that it could theoretically jump to a different opcode,
    /// like a fiber scheduler. However, in practice, this hasn't been
    /// possible since PHP 8.0 when zend_call_function started calling
    /// zend_interrupt_function, while the internal frame is still on the call
    /// stack.
    ///
    /// Consider when the user does something like `sleep(seconds: 10)`. The
    /// normal interrupt handling will not trigger until sleep returns, so
    /// we'll attribute all the time spent sleeping to whatever runs next.
    /// This is why we intercept `zend_execute_internal` and process our own
    /// VM interrupts, but it doesn't delegate to the previous VM interrupt
    /// hook, as the interrupt hooks weren't expected to be called from this
    /// place.
    ///
    /// Levi changed this in 8.4: https://github.com/php/php-src/pull/14627,
    /// which is why this isn't needed on 8.4+.
    extern "C" fn execute_internal(execute_data: *mut zend_execute_data, return_value: *mut zval) {
        // SAFETY: called before executing the trampoline.
        let leaf_frame = if unsafe { execute_data_func_is_trampoline(execute_data) } {
            // SAFETY: if is_trampoline is set, then there must be a valid execute_data.
            unsafe { *execute_data }.prev_execute_data
        } else {
            execute_data
        };

        // SAFETY: PREV_EXECUTE_INTERNAL was written during minit, doesn't change during runtime.
        let prev_execute_internal =
            unsafe { (*ptr::addr_of_mut!(PREV_EXECUTE_INTERNAL)).assume_init_mut() };

        // SAFETY: calling prev_execute without modification will be safe.
        unsafe { prev_execute_internal(execute_data, return_value) };

        // See safety section of `execute_data_func_is_trampoline` docs for why
        // the leaf frame is used instead of the execute_data ptr.
        ddog_php_prof_interrupt_function(leaf_frame);
    }

    /// # Safety
    /// Only call during extension MINIT.
    pub unsafe fn minit() {
        (*ptr::addr_of_mut!(PREV_EXECUTE_INTERNAL))
            .write(zend_execute_internal.unwrap_or(zend::execute_internal));
        zend_execute_internal = Some(execute_internal);
    }
}

/// The engine's previous `zend_interrupt_function` value, if there is one.
/// Note that because of things like Apache reload which call minit more than
/// once per process, this cannot be made into a OnceCell nor lazy_static.
static mut PREV_INTERRUPT_FUNCTION: Option<VmInterruptFn> = None;

/// Gathers a time sample if the configured period has elapsed.
///
/// Exposed to the C API so the tracer can handle pending profiler interrupts
/// before calling a tracing closure from an internal function hook; if this
/// isn't done then the closure is erroneously at the top of the stack.
///
/// # Safety
/// The zend_execute_data pointer should come from the engine to ensure it and
/// its sub-objects are valid.
#[no_mangle]
#[inline(never)]
pub extern "C" fn ddog_php_prof_interrupt_function(execute_data: *mut zend_execute_data) {
    // SAFETY: interrupt callbacks run while the current PHP thread's module globals are valid.
    let atomic_count = unsafe { &(*module_globals::get_profiler_globals()).interrupt_count };

    /* Other extensions/modules or the engine itself may trigger an
     * interrupt, but given how expensive it is to gather a stack trace,
     * it should only be done if we triggered it ourselves. So
     * interrupt_count serves dual purposes:
     *  1. Track how many interrupts there were.
     *  2. Ensure we don't collect on someone else's interrupt.
     *
     * Through the zend_execute_internal hook, this runs on every internal
     * call, even with profiling disabled. Check with a plain load before
     * swapping: on x86 the swap is a locked xchg, a full barrier, which
     * made each internal call several nanoseconds slower. Only our own
     * interrupts make the count non-zero, and one raised right after the
     * load is collected at the next check, at the latest by the VM
     * interrupt itself.
     */
    if atomic_count.load(Ordering::Relaxed) == 0 {
        return;
    }
    let interrupt_count = atomic_count.swap(0, Ordering::Relaxed);
    if interrupt_count == 0 {
        return;
    }
    collect_time_if_enabled(execute_data, interrupt_count);
}

#[inline(never)]
#[export_name = "ddog_php_prof_collect_time_if_enabled"]
extern "C" fn collect_time_if_enabled(execute_data: *mut zend_execute_data, interrupt_count: u32) {
    if let Some(profiler) = Profiler::get() {
        // SAFETY: execute_data was provided by the engine, and the profiler doesn't mutate it.
        profiler.collect_time(execute_data, interrupt_count);
    }
}

/// Trampolines for frameless function (FLF) handlers.
///
/// Since PHP 8.4 the VM calls frameless functions directly, without an
/// execute_data frame or a call to zend_execute_internal, so their samples
/// can't be collected when they return. The profiler instead replaces each
/// handler with a trampoline that calls the original handler and then the
/// interrupt function.
///
/// The trampolines are ordinary functions of this library, so unwinders find
/// their unwind information like any other function's: libgcc's and LLVM's
/// _Unwind_*, nongnu libunwind (the crashtracker), debuggers, perf and eBPF
/// profilers. compile_rust.sh forces unwind tables, which panic=abort
/// otherwise leaves out unless LTO merges in the standard library's.
#[cfg(all(
    any(target_arch = "x86_64", target_arch = "aarch64"),
    any(php_frameless, test)
))]
pub(crate) mod flf_trampolines {
    use std::ffi::c_void;
    use std::ptr;
    use std::sync::atomic::{AtomicPtr, Ordering};

    /// Number of trampolines. PHP 8.6 registers 37 frameless handlers.
    pub const COUNT: usize = 256;

    /// A frameless handler takes the return value and 0 to 3 arguments, all
    /// pointers. They are passed in registers on x86_64 and aarch64, so a
    /// handler with fewer parameters ignores the extra ones.
    type Handler = unsafe extern "C" fn(*mut c_void, *mut c_void, *mut c_void, *mut c_void);

    /// The handler trampoline `i` calls.
    static TARGETS: [AtomicPtr<c_void>; COUNT] = [const { AtomicPtr::new(ptr::null_mut()) }; COUNT];

    /// The function every trampoline calls after its handler returns.
    static INTERRUPT: AtomicPtr<c_void> = AtomicPtr::new(ptr::null_mut());

    /// # Safety
    /// Only called by PHP, as a frameless handler, after [set_target] and
    /// [set_interrupt].
    #[inline(never)]
    unsafe extern "C" fn trampoline<const I: usize>(
        return_value: *mut c_void,
        arg1: *mut c_void,
        arg2: *mut c_void,
        arg3: *mut c_void,
    ) {
        let target: Handler = std::mem::transmute(TARGETS[I].load(Ordering::Relaxed));
        target(return_value, arg1, arg2, arg3);
        let interrupt: unsafe extern "C" fn() =
            std::mem::transmute(INTERRUPT.load(Ordering::Relaxed));
        interrupt();
    }

    /// Expands `trampolines!(0 ; 1 2 4 ...)` to `[trampoline::<0>, ...]`,
    /// doubling the list once per bit: [0], [0, 1], [0, 1, 2, 3], ...
    macro_rules! trampolines {
        ($($i:expr),* ; ) => { [$(trampoline::<{ $i }> as Handler),*] };
        ($($i:expr),* ; $bit:literal $($rest:literal)*) => {
            trampolines!($($i),* , $($i + $bit),* ; $($rest)*)
        };
    }

    static TRAMPOLINES: [Handler; COUNT] = trampolines!(0 ; 1 2 4 8 16 32 64 128);

    /// The address of trampoline `i`.
    pub fn trampoline_addr(i: usize) -> *mut c_void {
        TRAMPOLINES[i] as *mut c_void
    }

    /// Whether `addr` is one of the trampolines.
    pub fn is_trampoline(addr: *const c_void) -> bool {
        TRAMPOLINES
            .iter()
            .any(|&trampoline| trampoline as *const c_void == addr)
    }

    /// Makes trampoline `i` call `target`, a frameless handler.
    pub fn set_target(i: usize, target: *const c_void) {
        TARGETS[i].store(target as *mut c_void, Ordering::Relaxed);
    }

    /// Makes every trampoline call `interrupt` after its handler returns.
    pub fn set_interrupt(interrupt: unsafe extern "C" fn()) {
        INTERRUPT.store(interrupt as *mut c_void, Ordering::Relaxed);
    }

    #[cfg(test)]
    mod tests {
        use super::*;
        use std::cell::RefCell;
        use std::sync::Mutex;

        #[derive(Debug, PartialEq)]
        enum Call {
            Target(&'static str, [usize; 4]),
            Interrupt,
        }

        thread_local! {
            static CALLS: RefCell<Vec<Call>> = const { RefCell::new(Vec::new()) };
        }

        /// Tests run in parallel and the slots are global.
        static SLOTS: Mutex<()> = Mutex::new(());

        extern "C" fn handler_a(
            rv: *mut c_void,
            a1: *mut c_void,
            a2: *mut c_void,
            a3: *mut c_void,
        ) {
            let args = [rv as usize, a1 as usize, a2 as usize, a3 as usize];
            CALLS.with_borrow_mut(|calls| calls.push(Call::Target("a", args)));
        }

        extern "C" fn handler_b(
            rv: *mut c_void,
            a1: *mut c_void,
            a2: *mut c_void,
            a3: *mut c_void,
        ) {
            let args = [rv as usize, a1 as usize, a2 as usize, a3 as usize];
            CALLS.with_borrow_mut(|calls| calls.push(Call::Target("b", args)));
        }

        extern "C" fn interrupt() {
            CALLS.with_borrow_mut(|calls| calls.push(Call::Interrupt));
        }

        #[test]
        fn calls_its_handler_then_the_interrupt_function() {
            let _slots = SLOTS.lock().unwrap_or_else(|e| e.into_inner());
            set_interrupt(interrupt);
            let indices = [0, 1, 17, COUNT - 1];
            for (n, &i) in indices.iter().enumerate() {
                let (name, handler): (_, Handler) = if n % 2 == 0 {
                    ("a", handler_a)
                } else {
                    ("b", handler_b)
                };
                set_target(i, handler as *const c_void);
                // Neighbours call the other handler, to catch a wrong slot.
                for j in [i.wrapping_sub(1), i + 1] {
                    if j < COUNT {
                        let other: Handler = if n % 2 == 0 { handler_b } else { handler_a };
                        set_target(j, other as *const c_void);
                    }
                }
                let trampoline: Handler = unsafe { std::mem::transmute(trampoline_addr(i)) };
                unsafe { trampoline(1 as _, 2 as _, 3 as _, 4 as _) };
                assert_eq!(
                    CALLS.take(),
                    [Call::Target(name, [1, 2, 3, 4]), Call::Interrupt],
                    "trampoline {i}"
                );
            }
        }

        #[test]
        fn trampolines_are_distinct() {
            let mut addrs: Vec<_> = (0..COUNT).map(trampoline_addr).collect();
            assert!(addrs.iter().all(|&addr| is_trampoline(addr)));
            addrs.sort();
            addrs.dedup();
            assert_eq!(addrs.len(), COUNT);
            assert!(!is_trampoline(handler_a as *const c_void));
        }
    }
}

#[cfg(php_frameless)]
mod frameless {
    #[cfg(any(target_arch = "x86_64", target_arch = "aarch64"))]
    mod trampoline {
        use crate::profiling::bindings::{
            ddog_php_prof_has_disabled_functions, zend_flf_functions, zend_flf_handlers,
            zend_frameless_function_info,
        };
        use crate::profiling::module_globals;
        use crate::profiling::wall_time::collect_time_if_enabled;
        use crate::profiling::zend;
        use log::warn;
        use std::ffi::c_void;
        use std::sync::atomic::Ordering;

        use super::super::flf_trampolines;

        // This ensures that the memory stays reachable and is replaced on apache reload for example
        static mut INFOS: Vec<zend_frameless_function_info> = Vec::new();

        pub unsafe fn install() {
            if ddog_php_prof_has_disabled_functions() {
                warn!(
                    "`disable_functions` is set. Disabling a PHP frameless function will crash due to an upstream PHP bug. If you experience a crash, please open an issue at https://github.com/DataDog/dd-trace-php/issues"
                );
            }

            let mut originals: Vec<*mut c_void> = Vec::new();
            let mut i = 0;
            loop {
                let original = *zend_flf_handlers.add(i);
                if original.is_null() {
                    break;
                }
                originals.push(original);
                i += 1;
            }
            if originals.len() > flf_trampolines::COUNT {
                warn!(
                    "PHP has {} frameless function handlers, but the profiler only has trampolines for {}. Time spent in the other frameless functions is attributed to their callers.",
                    originals.len(),
                    flf_trampolines::COUNT
                );
                originals.truncate(flf_trampolines::COUNT);
            }

            flf_trampolines::set_interrupt(ddog_php_prof_icall_trampoline_target);

            // Allocate enough space for all frameless_function_infos including trailing NULLs
            let mut infos = Vec::with_capacity(originals.len() * 2);

            let mut last_infos = std::ptr::null_mut();
            for (i, &original) in originals.iter().enumerate() {
                // Trampoline i calling itself would recurse forever.
                if flf_trampolines::is_trampoline(original) {
                    continue;
                }
                flf_trampolines::set_target(i, original);
                let wrapper = flf_trampolines::trampoline_addr(i);
                *zend_flf_handlers.add(i) = wrapper;
                let func = &mut (**zend_flf_functions.add(i)).internal_function;

                // We need to do copies of frameless_function_infos as they may be readonly memory
                let original_info = func.frameless_function_infos;
                if original_info != last_infos {
                    let info_size = infos.len();
                    let mut ptr = original_info;
                    loop {
                        let info = *ptr;
                        infos.push(info);
                        if info.handler.is_null() {
                            break;
                        }
                        ptr = ptr.add(1);
                    }
                    last_infos = infos.as_ptr().add(info_size) as *mut _;
                    func.frameless_function_infos = last_infos;
                }
                let mut ptr = last_infos;
                loop {
                    let info = &mut *ptr;
                    if info.handler.is_null() {
                        break;
                    }
                    if info.handler == original {
                        info.handler = wrapper;
                    }
                    ptr = ptr.add(1);
                }
            }

            INFOS = infos;
        }

        #[no_mangle]
        #[inline(never)]
        pub extern "C" fn ddog_php_prof_icall_trampoline_target() {
            // SAFETY: frameless handlers run while the current PHP thread's module globals are
            // valid. Retain the pointer so the authoritative swap reuses the same TSRM lookup.
            let atomic_count =
                unsafe { &(*module_globals::get_profiler_globals()).interrupt_count };

            if atomic_count.load(Ordering::Relaxed) == 0 {
                return;
            }
            let interrupt_count = atomic_count.swap(0, Ordering::Relaxed);
            if interrupt_count == 0 {
                return;
            }

            // Fetching execute data is intentionally delayed until a profiler interrupt is pending.
            let execute_data = unsafe { zend::ddog_php_prof_get_current_execute_data() };
            collect_time_if_enabled(execute_data, interrupt_count);
        }
    }

    #[no_mangle]
    pub unsafe extern "C" fn ddog_php_prof_post_startup() {
        #[cfg(any(target_arch = "x86_64", target_arch = "aarch64"))]
        trampoline::install();
    }
}

/// A wrapper for the `ddog_php_prof_interrupt_function` to call the
/// previous interrupt handler, if there was one.
#[no_mangle]
extern "C" fn ddog_php_prof_interrupt_function_wrapper(execute_data: *mut zend_execute_data) {
    ddog_php_prof_interrupt_function(execute_data);

    // SAFETY: PREV_INTERRUPT_FUNCTION was written during minit, doesn't change during runtime.
    if let Some(prev_interrupt) = unsafe { (*ptr::addr_of_mut!(PREV_INTERRUPT_FUNCTION)).as_ref() }
    {
        // SAFETY: calling the interrupt handler with correct args at right place.
        unsafe { prev_interrupt(execute_data) };
    }
}

/// # Safety
/// Only call during PHP's minit phase.
pub unsafe fn minit() {
    ptr::addr_of_mut!(PREV_INTERRUPT_FUNCTION).write(zend_interrupt_function);
    let interrupt_function = ptr::addr_of_mut!(zend_interrupt_function);
    let function = if interrupt_function.read().is_some() {
        ddog_php_prof_interrupt_function_wrapper
    } else {
        ddog_php_prof_interrupt_function
    };
    interrupt_function.write(Some(function));

    #[cfg(not(php_frameless))]
    execute_internal::minit();
}
