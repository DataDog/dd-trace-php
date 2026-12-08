use crate::profiling::{allocation, RequestLocals};
use core::cell::{Cell, OnceCell, RefCell, UnsafeCell};
use core::ffi::c_void;
use core::mem::MaybeUninit;
use core::ptr;
use core::sync::atomic::AtomicU32;
#[cfg(not(php_zts))]
use core::sync::atomic::{AtomicPtr, Ordering};

#[cfg(target_os = "linux")]
use crate::profiling::process_context::ProcessContextCache;
#[cfg(php_run_time_cache)]
use crate::profiling::string_set::StringSet;

#[cfg(php_zend_mm_set_custom_handlers_ex)]
use crate::profiling::allocation::allocation_ge84::ZendMMState;
#[cfg(not(php_zend_mm_set_custom_handlers_ex))]
use crate::profiling::allocation::allocation_le83::ZendMMState;

/// Profiler state stored in PHP module globals: process-wide in NTS,
/// per PHP thread in ZTS.
///
/// Intentionally not native thread-local in NTS. Although NTS normally
/// executes PHP on one thread, ext/grpc also executes PHP callbacks on
/// native threads, which we consider a bug in ext/grpc.
#[repr(C)]
pub struct ProfilerGlobals {
    /// Wrapped in `Cell` to prevent torn reads/writes when allocation hooks
    /// are called re-entrantly during `rinit()`/`rshutdown()`.
    /// Placed first (with `heap` last) so `zend_mm_state.heap` and
    /// `allocation_profiling_stats.next_sample` share one cache line.
    pub zend_mm_state: Cell<ZendMMState>,

    /// Per-thread allocation sampling state. Kept in PHP globals so allocator
    /// hooks can reuse an already-resolved TSRM cache instead of accessing Rust TLS,
    /// and placed immediately after `zend_mm_state` so `next_sample` sits right
    /// after `zend_mm_state.heap`.
    pub allocation_profiling_stats: UnsafeCell<MaybeUninit<allocation::AllocationProfilingStats>>,

    /// Number of profiler time interrupts pending for this PHP thread.
    ///
    /// The profiler timer thread updates this through a pointer registered by
    /// the PHP thread, so the value must remain atomic despite living in
    /// thread-local PHP module globals.
    pub interrupt_count: AtomicU32,

    /// The owning thread's name, cached for this globals allocation's lifetime.
    pub(crate) thread_name: OnceCell<String>,

    /// The owning thread's ID, captured on its first RINIT for off-thread cleanup.
    pub(crate) thread_id: OnceCell<i64>,

    pub(crate) request_locals: RefCell<RequestLocals>,

    #[cfg(target_os = "linux")]
    pub(crate) process_context: RefCell<ProcessContextCache>,

    /// Whether this globals allocation has reported its thread-start event.
    #[cfg(php_zts)]
    pub(crate) thread_started: Cell<bool>,

    /// Owns the strings referenced by PHP's runtime cache slots.
    #[cfg(php_run_time_cache)]
    pub cached_strings: UnsafeCell<MaybeUninit<RefCell<StringSet>>>,
}

#[cfg(target_pointer_width = "64")]
const _: () = {
    // Cell, UnsafeCell, and MaybeUninit are all #[repr(transparent)].
    let heap_offset = core::mem::offset_of!(ProfilerGlobals, zend_mm_state)
        + core::mem::offset_of!(ZendMMState, heap);
    let next_sample_offset = core::mem::offset_of!(ProfilerGlobals, allocation_profiling_stats)
        + core::mem::offset_of!(allocation::AllocationProfilingStats, next_sample);

    // Ensure `heap` and `next_sample` occupy one 16-byte-aligned 16-byte block
    // so any 16-byte-aligned `pemalloc` allocation keeps them in one cache line.
    assert!(heap_offset % 16 == 0);
    assert!(next_sample_offset == heap_offset + 8);
};

#[cfg(php_zts)]
mod zts {
    use core::ffi::c_void;

    extern "C" {
        fn tsrm_get_ls_cache() -> *mut c_void;
    }

    #[inline]
    pub unsafe fn get_ls_cache() -> *mut c_void {
        tsrm_get_ls_cache()
    }

    #[inline]
    pub unsafe fn tsrmg_bulk(ls_cache: *mut c_void, id: i32) -> *mut c_void {
        let storage = *(ls_cache as *mut *mut *mut c_void); // void** storage

        // TSRM_UNSHUFFLE_RSRC_ID(id) is just `id - 1`.
        let idx = (id - 1) as usize;
        let slot = storage.add(idx);
        *slot
    }
}

#[cfg(php_zts)]
#[inline]
pub unsafe fn get_tsrm_ls_cache() -> *mut c_void {
    zts::get_ls_cache()
}

#[cfg(php_zts)]
#[inline]
pub unsafe fn get_tsrm_resource_from_cache(ls_cache: *mut c_void, id: i32) -> *mut c_void {
    zts::tsrmg_bulk(ls_cache, id)
}

#[cfg(not(php_zts))]
static PROFILER_GLOBALS: AtomicPtr<ProfilerGlobals> = AtomicPtr::new(ptr::null_mut());

#[cfg(php_zts)]
thread_local! {
    // Const-initialized Copy TLS lowers to a direct native TLS slot with no
    // lazy-init check and no thread-exit destructor.
    static PROFILER_GLOBALS: Cell<*mut ProfilerGlobals> = const { Cell::new(ptr::null_mut()) };
}

#[cfg(php_zts)]
#[inline]
pub(crate) unsafe fn get_profiler_globals_from_cache(
    _ls_cache: *mut c_void,
) -> *mut ProfilerGlobals {
    get_profiler_globals()
}

/// Returns a pointer to the profiler globals for the current thread.
///
/// # Safety
/// - `GINIT` must have initialized the current thread's globals on the owning
///   thread (ZTS) or process (NTS).
/// - The current thread's globals must not have been destroyed. GSHUTDOWN
///   must use its supplied pointer: the allocation being destroyed can belong
///   to another thread, and the current thread's globals may already be freed.
// Intentionally not `#[inline]`: in a crate with `rlib`, inlining across
// modules forces `PROFILER_GLOBALS` to external linkage and adds a GOT load
// on Linux PIC. With `codegen-units = 1`, LLVM still inlines it in release.
pub(crate) unsafe fn get_profiler_globals() -> *mut ProfilerGlobals {
    #[cfg(php_zts)]
    {
        PROFILER_GLOBALS.get()
    }
    #[cfg(not(php_zts))]
    {
        PROFILER_GLOBALS.load(Ordering::Relaxed)
    }
}

/// Initializes the module globals. Called by PHP during thread initialization (GINIT).
///
/// # Safety
/// - Must be called by PHP's module initialization system.
#[export_name = "ddog_php_prof_ginit"]
pub unsafe extern "C" fn ginit(globals_ptr: *mut c_void) {
    let globals = globals_ptr.cast::<ProfilerGlobals>();

    ptr::addr_of_mut!((*globals).thread_name).write(OnceCell::new());
    ptr::addr_of_mut!((*globals).thread_id).write(OnceCell::new());
    ptr::addr_of_mut!((*globals).request_locals).write(RefCell::new(RequestLocals::default()));

    #[cfg(php_zts)]
    crate::profiling::timeline::timeline_ginit(globals);

    ptr::addr_of_mut!((*globals).zend_mm_state).write(Cell::new(ZendMMState::new()));
    ptr::addr_of_mut!((*globals).interrupt_count).write(AtomicU32::new(0));
    #[cfg(target_os = "linux")]
    ptr::addr_of_mut!((*globals).process_context).write(RefCell::new(ProcessContextCache::new()));
    ptr::addr_of_mut!((*globals).allocation_profiling_stats)
        .write(UnsafeCell::new(MaybeUninit::uninit()));

    #[cfg(php_run_time_cache)]
    ptr::addr_of_mut!((*globals).cached_strings).write(UnsafeCell::new(MaybeUninit::new(
        RefCell::new(StringSet::new()),
    )));

    // SAFETY: PHP supplied the storage to initialize in GINIT.
    allocation::ginit(globals);

    // Publish after all fields are initialized.
    #[cfg(php_zts)]
    PROFILER_GLOBALS.set(globals);
    #[cfg(not(php_zts))]
    PROFILER_GLOBALS.store(globals, Ordering::Release);
}

/// Destroys the supplied module globals during thread or module shutdown.
///
/// # Safety
/// - Must be called by PHP's module shutdown system, after users of this
///   allocation have stopped accessing it. The owning thread need not be
///   the calling thread, and may have already exited.
#[export_name = "ddog_php_prof_gshutdown"]
pub unsafe extern "C" fn gshutdown(globals_ptr: *mut c_void) {
    let globals = globals_ptr.cast::<ProfilerGlobals>();

    if let Some(profiler) = crate::profiling::profiler::Profiler::get() {
        // SAFETY: PHP supplied live globals with exclusive lifecycle access.
        // Remove any registration left by an aborted request before freeing them.
        let globals = unsafe { &*globals };
        profiler.remove_interrupt_for_globals(globals);
    }

    #[cfg(php_zts)]
    crate::profiling::timeline::timeline_gshutdown(&*globals);

    #[cfg(target_os = "linux")]
    ptr::drop_in_place(ptr::addr_of_mut!((*globals).process_context));

    // SAFETY: PHP supplied the initialized allocation to destroy in GSHUTDOWN.
    allocation::gshutdown(globals);

    #[cfg(php_run_time_cache)]
    (*(*globals).cached_strings.get()).assume_init_drop();

    ptr::drop_in_place(ptr::addr_of_mut!((*globals).request_locals));
    ptr::drop_in_place(ptr::addr_of_mut!((*globals).thread_name));

    #[cfg(php_zts)]
    if PROFILER_GLOBALS.get() == globals {
        PROFILER_GLOBALS.set(ptr::null_mut());
    }
    #[cfg(not(php_zts))]
    PROFILER_GLOBALS.store(ptr::null_mut(), Ordering::Release);
}

#[no_mangle]
pub extern "C" fn ddog_php_prof_globals_size() -> usize {
    core::mem::size_of::<ProfilerGlobals>()
}
