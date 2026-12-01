mod profiling_stats;
pub mod size_class;

pub use profiling_stats::*;

use crate::profiling::bindings::{self as zend};
use crate::profiling::config::SystemSettings;
use crate::profiling::module_globals;
use crate::profiling::profiler::Profiler;
use crate::profiling::{sample_exponential_interval, RequestLocals};
use core::cell::Cell;
use core::ptr;
#[cfg(php_debug)]
use libc::{c_char, c_uint};
use libc::size_t;

#[cfg(not(php_debug))]
pub(super) type ZendMmAllocFn =
    unsafe extern "C" fn(heap: *mut zend::zend_mm_heap, size: size_t) -> *mut c_void;
#[cfg(php_debug)]
pub(super) type ZendMmAllocFn = unsafe extern "C" fn(
    heap: *mut zend::zend_mm_heap,
    size: size_t,
    file: *const c_char,
    line: c_uint,
    orig_file: *const c_char,
    orig_line: c_uint,
) -> *mut c_void;

#[cfg(not(php_debug))]
pub(super) type ZendMmFreeFn = unsafe extern "C" fn(heap: *mut zend::zend_mm_heap, p: *mut c_void);
#[cfg(php_debug)]
pub(super) type ZendMmFreeFn = unsafe extern "C" fn(
    heap: *mut zend::zend_mm_heap,
    p: *mut c_void,
    file: *const c_char,
    line: c_uint,
    orig_file: *const c_char,
    orig_line: c_uint,
);

#[cfg(not(php_debug))]
pub(super) type ZendMmReallocFn = unsafe extern "C" fn(
    heap: *mut zend::zend_mm_heap,
    p: *mut c_void,
    size: size_t,
) -> *mut c_void;
#[cfg(php_debug)]
pub(super) type ZendMmReallocFn = unsafe extern "C" fn(
    heap: *mut zend::zend_mm_heap,
    p: *mut c_void,
    size: size_t,
    file: *const c_char,
    line: c_uint,
    orig_file: *const c_char,
    orig_line: c_uint,
) -> *mut c_void;
use log::{debug, trace};
use rand::{rngs::StdRng, SeedableRng};
use std::ffi::c_void;
use std::num::{NonZero, NonZeroU32, NonZeroU64};
use std::sync::atomic::{AtomicU32, AtomicU64, AtomicUsize, Ordering};

// Initialized during MINIT, before allocation samples can be collected.
static OS_PAGE_SIZE: AtomicUsize = AtomicUsize::new(0);

/// Query the same OS page size used by Zend MM. Called unconditionally in MINIT.
pub(crate) fn initialize_page_size() -> bool {
    // Clear any value from an earlier MINIT cycle before querying again.
    OS_PAGE_SIZE.store(0, Ordering::Relaxed);
    // SAFETY: sysconf has no pointer arguments and is safe during MINIT.
    let page_size = unsafe { libc::sysconf(libc::_SC_PAGESIZE) };
    let Ok(page_size) = usize::try_from(page_size) else {
        return false;
    };
    if !page_size.is_power_of_two() {
        return false;
    }
    OS_PAGE_SIZE.store(page_size, Ordering::Relaxed);
    true
}

pub(crate) fn allocation_size_class(raw_size: usize) -> Option<usize> {
    // MINIT validates the OS page size before allocation hooks can run.
    size_class::allocation_size(raw_size, OS_PAGE_SIZE.load(Ordering::Relaxed))
}

#[cfg(php_zend_mm_set_custom_handlers_ex)]
use crate::profiling::allocation::allocation_ge84::ZendMMState;
#[cfg(not(php_zend_mm_set_custom_handlers_ex))]
use crate::profiling::allocation::allocation_le83::ZendMMState;

/// Gets a pointer to the Cell<ZendMMState> from PHP globals.
///
/// # Safety
///
/// Must uphold safety conditions of [`module_globals::get_profiler_globals`].
#[inline]
pub(crate) unsafe fn get_zend_mm_state() -> *mut Cell<ZendMMState> {
    let globals = module_globals::get_profiler_globals();
    ptr::addr_of_mut!((*globals).zend_mm_state)
}

#[cfg(php_zts)]
#[inline(always)]
pub(crate) unsafe fn current_execute_data_from_cache(
    ls_cache: *mut c_void,
) -> *mut zend::zend_execute_data {
    // PHP 7.4 introduced fast globals offsets. Older versions use the TSRM resource ID.
    #[cfg(php_zts_fast_globals)]
    let globals = {
        // PHP 8.6+ places EG before the TSRM cache: the size_t holds a negative offset.
        let offset = ptr::addr_of!(zend::executor_globals_offset).read() as isize;
        ls_cache
            .byte_offset(offset)
            .cast::<zend::zend_executor_globals>()
    };
    #[cfg(not(php_zts_fast_globals))]
    let globals = {
        let id = ptr::addr_of!(zend::executor_globals_id).read();
        module_globals::get_tsrm_resource_from_cache(ls_cache, id)
            .cast::<zend::zend_executor_globals>()
    };
    ptr::addr_of!((*globals).current_execute_data).read()
}

/// Macros for accessing ZendMMState from PHP globals.
/// These are shared between PHP 8.3- and 8.4+ implementations.
/// They are exported at the crate root and can be used in submodules.
#[macro_export]
macro_rules! tls_zend_mm_state_copy {
    () => {
        unsafe { (*$crate::profiling::allocation::get_zend_mm_state()).get() }
    };
}

#[macro_export]
macro_rules! tls_zend_mm_state_get {
    ($x:ident) => {
        unsafe {
            (*$crate::profiling::allocation::get_zend_mm_state())
                .get()
                .$x
        }
    };
}

#[macro_export]
macro_rules! tls_zend_mm_state_set {
    ($x:expr) => {{
        let value = $x;
        unsafe {
            (*$crate::profiling::allocation::get_zend_mm_state()).set(value);
        }
    }};
}

#[cfg(php_zend_mm_set_custom_handlers_ex)]
pub mod allocation_ge84;
#[cfg(not(php_zend_mm_set_custom_handlers_ex))]
pub mod allocation_le83;

/// Default sampling interval in bytes (4 MiB).
pub const DEFAULT_ALLOCATION_SAMPLING_INTERVAL: NonZeroU32 = NonZero::new(1024 * 4096).unwrap();

/// Mean distance between allocation samples in bytes. This must be > 0.
pub static ALLOCATION_PROFILING_INTERVAL: AtomicU64 =
    AtomicU64::new(DEFAULT_ALLOCATION_SAMPLING_INTERVAL.get() as u64);

/// This will store the count of allocations (including reallocations) during
/// a profiling period. This will overflow when doing more than u64::MAX
/// allocations, which seems big enough to ignore.
#[cfg(feature = "debug_stats")]
pub static ALLOCATION_PROFILING_COUNT: AtomicU64 = AtomicU64::new(0);

/// This will store the accumulated size of all allocations in bytes during the
/// profiling period. This will overflow when allocating more than 18 exabyte
/// of memory (u64::MAX) which might not happen, so we can ignore this.
#[cfg(feature = "debug_stats")]
pub static ALLOCATION_PROFILING_SIZE: AtomicU64 = AtomicU64::new(0);

pub struct AllocationProfilingStats {
    mean: f64,
    // GSHUTDOWN may destroy these globals on another thread. Own the RNG
    // instead of holding a ThreadRng handle into the creator's native TLS.
    rng: StdRng,
}

impl AllocationProfilingStats {
    fn new(sampling_distance: NonZeroU64) -> AllocationProfilingStats {
        AllocationProfilingStats {
            mean: sampling_distance.get() as f64,
            rng: StdRng::from_os_rng(),
        }
    }

    #[cold]
    #[inline(never)]
    pub(super) fn next_sampling_interval(&mut self) -> i64 {
        sample_exponential_interval(&mut self.rng, self.mean) as i64
    }
}

/// Collect an allocation sample and optionally track it for live heap profiling.
///
/// Reads `EG(current_execute_data)` on the cold sampling path rather than on
/// every allocation. Exponential sampling is memoryless, so letting the small
/// number of allocations outside userland execution decrement `next_sample`
/// does not bias collected samples; we simply skip emitting if `execute_data`
/// is null.
///
/// # Safety
/// Must be called on a PHP thread with initialized executor globals.
///
/// # Arguments
/// * `ptr` - The pointer returned by the allocator (used for live heap tracking)
/// * `len` - The size of the allocation in bytes
#[cold]
pub unsafe fn collect_allocation(
    interrupt_count: &AtomicU32,
    ptr: *mut c_void,
    len: size_t,
) {
    #[cfg(php_zts)]
    let execute_data = {
        let ls_cache = module_globals::get_tsrm_ls_cache();
        current_execute_data_from_cache(ls_cache)
    };
    #[cfg(not(php_zts))]
    let execute_data = ptr::addr_of!(zend::executor_globals.current_execute_data).read();
    if execute_data.is_null() {
        return;
    }

    if let Some(profiler) = Profiler::get() {
        // Check if there's a pending time interrupt that we can handle now
        // instead of waiting for an interrupt handler. This is slightly more
        // accurate and efficient, win-win.
        let pending_interrupts = interrupt_count.swap(0, Ordering::Relaxed);

        // SAFETY: execute_data was provided by the engine, and the profiler
        // only reads the execution frames reachable through it.
        unsafe {
            profiler.collect_allocations(
                execute_data,
                ptr,
                1_i64,
                len as i64,
                (pending_interrupts > 0).then_some(pending_interrupts),
            )
        };
    }
}

/// Called when an allocation is no longer live, such as `free` or successful
/// `realloc`. If this pointer was tracked for live heap, remove it from the
/// live set.
#[inline]
pub fn untrack_allocation(ptr: *mut c_void) {
    if let Some(profiler) = Profiler::get() {
        if let Some(sample) = profiler.untrack_allocation(ptr as usize) {
            trace!(
                "Untracked allocation at {:#x} ({} bytes)",
                ptr as usize,
                sample.allocation_size
            );
        }
    }
}

#[cfg(not(php_zend_mm_set_custom_handlers_ex))]
pub fn alloc_prof_startup() {
    allocation_le83::alloc_prof_startup();
}

pub fn first_rinit(settings: &SystemSettings) {
    if !settings.profiling_allocation_enabled {
        return;
    }

    let sampling_distance = settings.profiling_allocation_sampling_distance;
    ALLOCATION_PROFILING_INTERVAL.store(sampling_distance.get() as u64, Ordering::Relaxed);

    trace!("Memory allocation profiling initialized with a sampling distance of {sampling_distance} bytes.");
}

/// # Safety
///
/// Must be called exactly once per extension minit.
pub unsafe fn minit(settings: &SystemSettings) {
    if !settings.profiling_allocation_enabled {
        return;
    }

    let sampling_distance = settings.profiling_allocation_sampling_distance;
    ALLOCATION_PROFILING_INTERVAL.store(sampling_distance.get() as u64, Ordering::Relaxed);

    // SAFETY: called in minit.
    unsafe { profiling_stats::minit(sampling_distance.into()) };

    trace!("Memory allocation profiling initialized with a sampling distance of {sampling_distance} bytes.");
}

pub fn rinit() {
    // SAFETY: RINIT runs after GINIT on the owning PHP thread with live globals.
    let request_locals = unsafe { RequestLocals::from_module_globals() };
    let (allocation_enabled, heap_live_enabled) = request_locals.try_with_borrow(|locals| {
            (
                locals.system_settings().profiling_allocation_enabled,
                locals.profiling_experimental_heap_live_enabled,
            )
        })
        .unwrap_or_else(|err| {
            // Debug rather than error because this is every request, could
            // be very spammy.
            debug!("Allocation profiling rinit failed because it failed to borrow the request locals. Please report this to Datadog: {err}");
            (false, false)
        });

    if !allocation_enabled {
        return;
    }

    #[cfg(not(php_zend_mm_set_custom_handlers_ex))]
    allocation_le83::alloc_prof_rinit(heap_live_enabled);
    #[cfg(php_zend_mm_set_custom_handlers_ex)]
    allocation_ge84::alloc_prof_rinit(heap_live_enabled);
}

/// Restore allocation handlers if this thread still has ours installed.
/// Repeated calls after successful restoration do nothing.
///
/// # Safety
/// Must run on the owning PHP thread with initialized profiler globals and a
/// live current Zend heap, before either is destroyed.
pub unsafe fn deactivate() {
    // Use the recorded installation state, even if request startup failed or
    // profiling settings changed after installing the handlers.
    #[cfg(not(php_zend_mm_set_custom_handlers_ex))]
    // SAFETY: The caller guarantees live globals and a live heap on this thread.
    unsafe {
        allocation_le83::deactivate()
    };
    #[cfg(php_zend_mm_set_custom_handlers_ex)]
    // SAFETY: The caller guarantees live globals and a live heap on this thread.
    unsafe {
        allocation_ge84::deactivate()
    };
}

#[cfg(php_zend_mm_set_custom_handlers_ex)]
#[track_caller]
fn initialization_panic() -> ! {
    panic!("Allocation profiler was not initialized properly. Please fill an issue stating the PHP version and the backtrace from this panic.");
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::profiling::module_globals::ProfilerGlobals;
    use core::mem::MaybeUninit;

    struct TestProfilerGlobals(MaybeUninit<ProfilerGlobals>);

    impl TestProfilerGlobals {
        fn new(mean: u64, seed: u64) -> Self {
            let mut storage = MaybeUninit::<ProfilerGlobals>::uninit();
            let globals = storage.as_mut_ptr();
            let mut stats = AllocationProfilingStats::new(NonZeroU64::new(mean).unwrap());
            stats.rng = StdRng::seed_from_u64(seed);
            let next_sample = stats.next_sampling_interval();
            // SAFETY: initializes the two sampling fields accessed by ProfilerGlobals sampling methods.
            unsafe {
                ptr::addr_of_mut!((*globals).allocation_next_sample).write(Cell::new(next_sample));
                ptr::addr_of_mut!((*globals).allocation_profiling_stats)
                    .write(core::cell::UnsafeCell::new(MaybeUninit::new(stats)));
            }
            Self(storage)
        }

        fn as_mut_ptr(&mut self) -> *mut ProfilerGlobals {
            self.0.as_mut_ptr()
        }
    }

    impl Drop for TestProfilerGlobals {
        fn drop(&mut self) {
            // SAFETY: `allocation_profiling_stats` was initialized in `new` and not yet dropped.
            unsafe { profiling_stats::gshutdown(self.0.as_mut_ptr()) };
        }
    }

    #[test]
    fn allocation_sizes_use_initialized_os_page_size() {
        assert!(initialize_page_size());
        let page_size = OS_PAGE_SIZE.load(Ordering::Relaxed);
        // SAFETY: sysconf only queries process-wide OS configuration.
        assert_eq!(page_size, unsafe { libc::sysconf(libc::_SC_PAGESIZE) }
            as usize);
        assert_eq!(allocation_size_class(17), Some(24));
        assert_eq!(allocation_size_class(4097), Some(8192));
        let huge = size_class::CHUNK_SIZE + 1;
        assert_eq!(
            allocation_size_class(huge),
            Some(huge.div_ceil(page_size) * page_size)
        );
    }

    #[test]
    fn sampling_boundaries_and_overshoot_refill_above_zero() {
        let mut test_globals = TestProfilerGlobals::new(100, 42);
        let globals = test_globals.as_mut_ptr();

        unsafe { (*globals).allocation_next_sample.set(10) };

        assert!(!unsafe { ProfilerGlobals::should_collect(globals, 4) });
        assert_eq!(unsafe { (*globals).allocation_next_sample.get() }, 6);

        // Exact 0 boundary must trigger and refill to a positive countdown.
        assert!(unsafe { ProfilerGlobals::should_collect(globals, 6) });
        assert!(unsafe { (*globals).allocation_next_sample.get() } > 0);

        // A huge allocation driving `next_sample` deeply negative must still
        // refill to `> 0`, not add onto the negative remainder.
        unsafe { (*globals).allocation_next_sample.set(8) };
        assert!(unsafe { ProfilerGlobals::advance_next_sample(globals, 10 * 1024 * 1024) });
        assert!(unsafe { (*globals).allocation_next_sample.get() } < 0);
        unsafe { ProfilerGlobals::refill_sampling_interval(globals) };
        assert!(unsafe { (*globals).allocation_next_sample.get() } > 0);
    }

    #[test]
    fn allocation_sampling_matches_upscaling_probability() {
        let default_mean = DEFAULT_ALLOCATION_SAMPLING_INTERVAL.get() as f64;
        let trials = 100_000;
        for (mean, size) in [
            (default_mean, (0.1 * default_mean) as usize),
            (default_mean, (1.1 * default_mean) as usize),
            (default_mean, (3.0 * default_mean) as usize),
            (1.0, 1),
            (1.0, 4),
            (4.0, 4),
        ] {
            let mut test_globals = TestProfilerGlobals::new(mean as u64, 42);
            let globals = test_globals.as_mut_ptr();
            let sampled = (0..trials)
                .filter(|_| unsafe { ProfilerGlobals::should_collect(globals, size) })
                .count();
            let probability = 1.0 - (-(size as f64) / mean).exp();
            let expected = trials as f64 * probability;
            let sigma = (expected * (1.0 - probability)).sqrt();
            assert!(
                (sampled as f64 - expected).abs() < 8.0 * sigma,
                "mean={mean}, size={size}: sampled {sampled}, expected {expected}"
            );
        }
    }
}
