use crate::remote_config::RemoteConfigState;
use crate::telemetry::ShmCacheMap;
use datadog_sidecar::config::{self, AppSecConfig, LogMethod};
use datadog_sidecar::service::agent_info::AgentInfoReader;
use datadog_sidecar::service::blocking::{acquire_exception_hash_rate_limiter, SidecarTransport};
use datadog_sidecar::service::exception_hash_rate_limiter::ExceptionHashRateLimiter;
use datadog_sidecar::tracer::{shm_limiter_path, ProbeLimiterData, ProbeLimiterMemory};
use datadog_sidecar_ffi::AgentRemoteConfigReader;
use lazy_static::lazy_static;
use libdd_ipc::rate_limiter::{LocalLimiter, ShmLimiter};
use libdd_telemetry_ffi::try_c;
use libdd_types::Endpoint;
use libdd_types_ffi::slice::AsBytes;
use libdd_types_ffi::{self as ffi, CharSlice, MaybeError};
#[cfg(windows)]
use spawn_worker::{get_trampoline_target_data, LibDependency};
use std::ffi::{c_char, CStr, OsStr};
use std::ops::DerefMut;
#[cfg(unix)]
use std::os::unix::ffi::OsStrExt;
#[cfg(target_os = "macos")]
use std::sync::atomic::{AtomicI32, Ordering};
use std::sync::Mutex;
use std::time::Duration;

#[cfg(php_shared_build)]
fn run_sidecar(cfg: config::Config) -> anyhow::Result<SidecarTransport> {
    #[cfg(target_os = "linux")]
    let mut cfg = cfg;
    #[cfg(target_os = "linux")]
    if std::env::var_os("DD_SIDECAR_DISABLE_DIRECT_EXEC")
        .map(|s| s.is_empty())
        .unwrap_or(true)
        && std::env::var_os("DD_SPAWN_WORKER_USE_EXEC")
            .map(|s| s.is_empty())
            .unwrap_or(true)
    {
        cfg.spawn_without_trampoline = true;
    }
    // The tracer runtime registers PHP's AppSec backend in its sidecar
    // entrypoint. Generic sidecar builds use libdatadog's plain entrypoint.
    #[cfg(feature = "tracer-runtime")]
    {
        ddtrace_sidecar::start_or_connect_to_sidecar(cfg)
    }
    #[cfg(not(feature = "tracer-runtime"))]
    {
        datadog_sidecar::start_or_connect_to_sidecar(cfg)
    }
}

#[cfg(all(not(any(windows, php_shared_build)), feature = "tracer-runtime"))]
fn run_sidecar(cfg: config::Config) -> anyhow::Result<SidecarTransport> {
    ddtrace_sidecar::start_or_connect_to_sidecar(cfg)
}

#[cfg(all(not(any(windows, php_shared_build)), not(feature = "tracer-runtime")))]
fn run_sidecar(cfg: config::Config) -> anyhow::Result<SidecarTransport> {
    datadog_sidecar::start_or_connect_to_sidecar(cfg)
}

#[no_mangle]
#[cfg(windows)]
pub static mut DDOG_PHP_FUNCTION: *const u8 = std::ptr::null();

#[cfg(windows)]
fn run_sidecar(mut cfg: config::Config) -> anyhow::Result<SidecarTransport> {
    let php_dll = get_trampoline_target_data(unsafe { DDOG_PHP_FUNCTION })?;
    cfg.library_dependencies
        .push(LibDependency::Path(php_dll.into()));
    // On Windows there is no appsec backend to register, so use libdatadog's plain
    // `ddog_daemon_entry_point` directly.
    datadog_sidecar::start_or_connect_to_sidecar(cfg)
}

lazy_static! {
    static ref APPSEC_CONFIG: Mutex<Option<AppSecConfig>> = Mutex::new(None);
}

#[cfg(target_os = "macos")]
static CRASHTRACKER_SIDECAR_FD: AtomicI32 = AtomicI32::new(-1);

#[cfg(target_os = "macos")]
fn connect_crashtracker_to_sidecar(_: &str) -> std::os::fd::RawFd {
    let fd = unsafe { libc::dup(CRASHTRACKER_SIDECAR_FD.load(Ordering::Relaxed)) };
    if fd < 0 {
        return -1;
    }

    let request = datadog_sidecar::crashtracker::crashtracker_receiver_request_bytes();
    let sent = unsafe { libc::send(fd, request.as_ptr().cast(), request.len(), 0) };
    if sent != request.len() as isize {
        unsafe { libc::close(fd) };
        return -1;
    }
    fd
}

#[cfg(unix)]
#[no_mangle]
pub unsafe extern "C" fn datadog_crasht_init_with_sidecar(
    ffi_config: libdd_crashtracker_ffi::Config<'_>,
    metadata: libdd_crashtracker_ffi::Metadata<'_>,
    transport: *mut SidecarTransport,
    sidecar_master_pid: i32,
) -> ffi::VoidResult {
    let result = || -> anyhow::Result<()> {
        let mut crashtracker_config: libdd_crashtracker::CrashtrackerConfiguration =
            ffi_config.try_into()?;

        // The connector is called from the crash signal handler, so initialize its request bytes
        // while allocations are still safe.
        datadog_sidecar::crashtracker::crashtracker_receiver_request_bytes();

        #[cfg(target_os = "linux")]
        {
            let socket_path = datadog_sidecar::crashtracker::crashtracker_ipc_socket_path(
                sidecar_master_pid.max(0) as u32,
                config::FromEnv::ipc_mode(),
            );
            crashtracker_config.set_unix_socket_path(socket_path.to_string_lossy().into_owned());
            crashtracker_config.set_unix_socket_connector(
                datadog_sidecar::crashtracker::connect_to_sidecar_receiver,
            );
            let _ = transport;
        }

        #[cfg(target_os = "macos")]
        {
            let transport = transport
                .as_mut()
                .ok_or_else(|| anyhow::anyhow!("sidecar transport is not initialized"))?;
            CRASHTRACKER_SIDECAR_FD.store(transport.as_raw_fd(), Ordering::Relaxed);
            crashtracker_config.set_unix_socket_path("sidecar".to_string());
            crashtracker_config.set_unix_socket_connector(connect_crashtracker_to_sidecar);
            let _ = sidecar_master_pid;
        }

        libdd_crashtracker::init(
            crashtracker_config,
            libdd_crashtracker::CrashtrackerReceiverConfig::default(),
            metadata.try_into()?,
        )
    };

    result().into()
}

// must be called prior to ddog_sidecar_connect
#[no_mangle]
pub extern "C" fn ddog_sidecar_enable_appsec(log_file_path: CharSlice, log_level: CharSlice) -> () {
    let mut appsec_config_guard = APPSEC_CONFIG.lock().unwrap();
    let log_file_path_os: std::ffi::OsString;

    #[cfg(unix)]
    {
        log_file_path_os = OsStr::from_bytes(log_file_path.as_bytes()).to_owned();
    }

    #[cfg(windows)]
    {
        log_file_path_os = OsStr::new(&*log_file_path.to_utf8_lossy()).to_owned();
    }

    appsec_config_guard.deref_mut().replace(AppSecConfig {
        log_file_path: log_file_path_os,
        log_level: log_level.to_utf8_lossy().to_string(),
    });
}

/// Starts a thread-mode master listener with the PHP-linked AppSec backend
/// registered in the listener's process.
#[no_mangle]
pub extern "C" fn ddog_sidecar_connect_master_php() -> MaybeError {
    #[cfg(all(unix, feature = "tracer-runtime"))]
    ddtrace_sidecar::register_appsec_backend();

    datadog_sidecar_ffi::ddog_sidecar_connect_master()
}

/// # Safety
/// Call in the child after fork, before starting threads. Inherited sidecar tasks
/// and references to their state must not be used afterward.
#[no_mangle]
pub unsafe extern "C" fn ddog_sidecar_handle_fork_php() -> MaybeError {
    #[cfg(unix)]
    try_c!(unsafe { ddtrace_sidecar::after_fork() });

    MaybeError::None
}

/// Ensures the connected sidecar's AppSec backend is started using the
/// configuration captured from the PHP extension.
#[no_mangle]
pub extern "C" fn ddog_sidecar_ensure_appsec_started(
    transport: &mut Box<SidecarTransport>,
) -> MaybeError {
    let Some(appsec_config) = APPSEC_CONFIG.lock().unwrap().clone() else {
        return MaybeError::None;
    };

    #[cfg(unix)]
    {
        let started = try_c!(datadog_sidecar::service::blocking::ensure_appsec_started(
            transport,
            appsec_config.log_file_path.as_os_str().as_bytes().to_vec(),
            appsec_config.log_level,
        ));
        if !started {
            return MaybeError::Some(libdd_types_ffi::Error::from(
                "AppSec backend failed to initialize",
            ));
        }
    }

    #[cfg(windows)]
    {
        _ = (transport, appsec_config);
    }

    MaybeError::None
}

fn sidecar_connect(cfg: config::Config) -> anyhow::Result<Box<SidecarTransport>> {
    let mut stream = Box::new(run_sidecar(cfg)?);
    // Generally the Send buffer ought to be big enough for instantaneous transmission
    _ = stream.set_write_timeout(Some(Duration::from_millis(100)));
    _ = stream.set_read_timeout(Some(Duration::from_secs(10)));
    // PHP installs its reconnect factory after this returns.
    Ok(stream)
}

#[no_mangle]
pub extern "C" fn ddog_sidecar_connect_php(
    connection: &mut *mut SidecarTransport,
    error_path: *const c_char,
    log_level: CharSlice,
    enable_telemetry: bool,
    crashtracker_endpoint: Option<&Endpoint>,
    backpressure_bytes: u64,
    backpressure_queue: u64,
) -> MaybeError {
    let mut cfg = config::FromEnv::config();
    cfg.self_telemetry = enable_telemetry;
    let appsec_cfg_guard = APPSEC_CONFIG.lock().unwrap();
    cfg.appsec_config = appsec_cfg_guard.clone();
    cfg.crashtracker_endpoint = crashtracker_endpoint.map(Clone::clone);
    unsafe {
        if *error_path != 0 {
            let error_path = CStr::from_ptr(error_path).to_bytes();
            #[cfg(windows)]
            if let Ok(str) = std::str::from_utf8(error_path) {
                cfg.log_method = LogMethod::File(str.into());
            }
            #[cfg(not(windows))]
            {
                // Paths containing a colon generally are some magic - just log to stderr directly
                // E.g. "/var/www/html/host:[3]" on a serverless platform
                // In general, stdio is the only way for having magic paths here.
                if error_path.contains(&b':') {
                    cfg.log_method = LogMethod::Stderr;
                } else {
                    cfg.log_method = LogMethod::File(OsStr::from_bytes(error_path).into());
                }
            }
        }
        #[cfg(windows)]
        let log_level = log_level.to_utf8_lossy().as_ref().into();
        #[cfg(not(windows))]
        let log_level = OsStr::from_bytes(log_level.as_bytes()).into();
        cfg.child_env
            .insert(OsStr::new("DD_TRACE_LOG_LEVEL").into(), log_level);
    }

    cfg.pipe_buffer_size = backpressure_bytes as usize;

    let mut stream = try_c!(sidecar_connect(cfg));
    let _ = stream.set_backpressure(backpressure_bytes as usize, backpressure_queue);
    *connection = Box::into_raw(stream);

    MaybeError::None
}

#[no_mangle]
pub extern "C" fn datadog_sidecar_reconnect(
    transport: &mut Box<SidecarTransport>,
    factory: unsafe extern "C" fn() -> Option<Box<SidecarTransport>>,
) -> bool {
    transport.reconnect(|| unsafe { factory() })
}

#[no_mangle]
pub extern "C" fn datadog_sidecar_set_reconnect_fn(
    transport: &mut Box<SidecarTransport>,
    factory: unsafe extern "C" fn() -> Option<Box<SidecarTransport>>,
) {
    transport.reconnect_fn = Some(Box::new(move || unsafe { factory() }));
}

#[no_mangle]
pub extern "C" fn datadog_sidecar_clear_reconnect_fn(transport: &mut Box<SidecarTransport>) {
    transport.reconnect_fn = None;
}

struct LimiterReaders {
    probes: ProbeLimiterMemory,
    exceptions: ExceptionHashRateLimiter,
}

static LIMITERS: LimiterReaders = LimiterReaders {
    probes: ProbeLimiterMemory::new_reader_with_path(shm_limiter_path),
    exceptions: ExceptionHashRateLimiter::new_reader(),
};

/// Retire mappings from a previous namespace so subsequent reads reopen them. To be called on
/// every (re)connected transport: the connection may be to a new sidecar. Reconnects are rare,
/// so the process-wide caches are simply reopened by every thread.
#[no_mangle]
pub extern "C" fn ddog_sidecar_reconnect_readers(
    telemetry: Option<&ShmCacheMap>,
    remote_config: Option<&mut RemoteConfigState>,
    agent_info: Option<&AgentInfoReader>,
    agent_config: Option<&AgentRemoteConfigReader>,
) {
    LIMITERS.probes.reconnect();
    LIMITERS.exceptions.reconnect();
    crate::stats::ddog_span_concentrators_clear();
    crate::data_streams::ddog_dsm_tables_clear();
    crate::data_streams::reconnect_kafka_cluster_ids();
    if let Some(telemetry) = telemetry {
        telemetry.reconnect();
    }
    if let Some(remote_config) = remote_config {
        remote_config.manager.reconnect();
    }
    if let Some(agent_info) = agent_info {
        agent_info.reconnect();
    }
    if let Some(AgentRemoteConfigReader::Named(reader)) = agent_config {
        reader.reconnect();
    }
}

/// The fd of the transport's current connection; it changes on reconnect.
#[cfg(unix)]
#[no_mangle]
// C passes a pointer to its opaque transport handle, matching &Box rather than &T.
#[allow(clippy::borrowed_box)]
pub extern "C" fn ddog_sidecar_transport_raw_fd(transport: &Box<SidecarTransport>) -> i32 {
    transport.as_raw_fd()
}

/// Mark a notified process death and recover only while the reconnect callback is enabled.
#[cfg(target_os = "linux")]
#[no_mangle]
pub extern "C" fn ddog_sidecar_check_liveness(
    transport: &mut Box<SidecarTransport>,
    process_died: bool,
) {
    if process_died {
        transport.inner.channel.0.mark_closed();
    }
    transport.ensure_alive();
}

/// Arm a quiet death notification before transferring its writer to the sidecar.
/// The caller owns the returned reader; neither the transport nor its replay state retains
/// a writer. Closing the reader also releases the sidecar's process watch.
#[cfg(target_os = "linux")]
#[no_mangle]
pub extern "C" fn ddog_sidecar_watch_process(
    transport: &mut Box<SidecarTransport>,
    reader_fd: &mut i32,
) -> MaybeError {
    use datadog_sidecar::service::sidecar_interface::SidecarInterfaceRequest;
    use libdd_ipc::platform::PlatformHandle;
    use std::os::fd::{AsRawFd, IntoRawFd};

    // Linux UAPI F_SETSIG (asm-generic/fcntl.h), not exposed by the libc crate.
    const F_SETSIG: libc::c_int = 10;
    let (reader, writer) = try_c!(std::io::pipe());
    let fd = reader.as_raw_fd();
    // SAFETY: the pipe descriptors remain owned here until after registration and transfer.
    for (fd, command, value) in [
        (fd, libc::F_SETOWN, unsafe { libc::getpid() }),
        (fd, F_SETSIG, libc::SIGVTALRM),
        (fd, libc::F_SETFL, libc::O_NONBLOCK | libc::O_ASYNC),
        (writer.as_raw_fd(), libc::F_SETFL, libc::O_NONBLOCK),
    ] {
        if unsafe { libc::fcntl(fd, command, value) } < 0 {
            return MaybeError::Some(std::io::Error::last_os_error().to_string().into());
        }
    }
    let request = SidecarInterfaceRequest::RegisterLiveness {
        writer: PlatformHandle::from(writer),
    };
    try_c!(transport.inner.channel.send_request_blocking(&request));
    // Drop every local writer reference now, including the serialized request's handle.
    drop(request);
    *reader_fd = reader.into_raw_fd();
    MaybeError::None
}

const SHM_LIMITER_GRANULARITY: Duration = Duration::from_secs(1);
/// The window in which a probe sends at most one evaluation-error snapshot.
const EVALUATION_ERROR_SNAPSHOT_INTERVAL: Duration = Duration::from_secs(5 * 60);

/// The rate limiters of a live debugging config's probe.
///
/// They live in the config's slot of the sidecar's shared arena, so that every process limits
/// the probe together. When that slot cannot be opened, or the sidecar assigned none, the
/// process limits the probe on its own.
pub struct MaybeShmLimiter(Limiter);

enum Limiter {
    /// The sidecar assigned no slot: snapshots are not limited, and evaluation errors are
    /// limited within the process.
    Unassigned(ProbeLimiterData),
    /// The assigned slot cannot be opened: both budgets are limited within the process.
    Local(LocalLimiter, ProbeLimiterData),
    Shm(ShmLimiter<ProbeLimiterData>),
}

impl MaybeShmLimiter {
    /// Opens the limiters of the slot at `index` of the shared arena; 0 is no slot.
    pub fn open(index: u32) -> Self {
        MaybeShmLimiter(if index == 0 {
            Limiter::Unassigned(ProbeLimiterData::default())
        } else {
            LIMITERS
                .probes
                .get(index)
                .map(Limiter::Shm)
                .unwrap_or_else(|| {
                    Limiter::Local(LocalLimiter::default(), ProbeLimiterData::default())
                })
        })
    }

    /// Admits one of `limit` snapshots of the probe per second.
    pub fn inc(&self, limit: u32) -> bool {
        match &self.0 {
            Limiter::Unassigned(_) => true,
            Limiter::Local(limiter, _) => limiter.inc(limit, SHM_LIMITER_GRANULARITY),
            Limiter::Shm(limiter) => limiter.inc(limit, SHM_LIMITER_GRANULARITY),
        }
    }

    /// Admits at most one evaluation-error snapshot of the probe per
    /// `EVALUATION_ERROR_SNAPSHOT_INTERVAL`.
    pub fn inc_evaluation_error(&self) -> bool {
        match &self.0 {
            Limiter::Unassigned(data) | Limiter::Local(_, data) => data
                .evaluation_errors
                .inc(1, EVALUATION_ERROR_SNAPSHOT_INTERVAL),
            Limiter::Shm(limiter) => limiter
                .with_data(|data| {
                    data.evaluation_errors
                        .inc(1, EVALUATION_ERROR_SNAPSHOT_INTERVAL)
                })
                .unwrap_or(false),
        }
    }
}

#[no_mangle]
pub extern "C" fn ddog_shm_limiter_inc(limiter: &MaybeShmLimiter, limit: u32) -> bool {
    limiter.inc(limit)
}

/// Admits at most one evaluation-error snapshot of the probe per 5 minutes, across the processes
/// sharing its slot.
#[no_mangle]
pub extern "C" fn ddog_shm_limiter_inc_evaluation_error(limiter: &MaybeShmLimiter) -> bool {
    limiter.inc_evaluation_error()
}

#[no_mangle]
pub extern "C" fn ddog_exception_hash_limiter_inc(
    connection: &mut SidecarTransport,
    hash: u64,
    granularity_seconds: u32,
) -> bool {
    let granularity = Duration::from_secs(granularity_seconds as u64);
    if let Some(limiter) = LIMITERS.exceptions.find(hash, granularity) {
        return limiter.inc();
    }
    let _ = acquire_exception_hash_rate_limiter(connection, hash, granularity);
    true
}

#[cfg(all(test, unix))]
mod tests {
    use super::*;
    use crate::telemetry::{ddog_sidecar_telemetry_cache_new, ddog_sidecar_telemetry_config_sent};
    use datadog_sidecar::service::telemetry::{path_for_telemetry, TelemetryCachedClientShmData};
    use libdd_ipc::one_way_shared_memory::OneWayShmWriter;
    use libdd_ipc::platform::NamedShmHandle;

    const CHILD_PROCESS: &str = "DD_TEST_PHP_SIDECAR_CHILD_PROCESS";

    /// Runs `test` in a child process with a shared-memory namespace of its own, so that the
    /// segments it creates and the readers it opens do not affect the other tests.
    fn run_in_private_shm_namespace(test: fn()) {
        if std::env::var_os(CHILD_PROCESS).is_some() {
            datadog_sidecar::use_thread_sidecar_shm_namespace(Some(std::process::id()));
            test();
            return;
        }
        let thread = std::thread::current();
        // libtest names the test thread after the fully qualified test function.
        let name = thread.name().unwrap();
        let output = std::process::Command::new(std::env::current_exe().unwrap())
            .args(["--exact", name])
            .env(CHILD_PROCESS, "1")
            .output()
            .unwrap();
        assert!(output.status.success(), "{output:?}");
    }

    #[test]
    fn caches_follow_a_new_thread_master() {
        run_in_private_shm_namespace(check_caches_follow_a_new_thread_master);
    }

    fn check_caches_follow_a_new_thread_master() {
        let mut old = ProbeLimiterMemory::create(shm_limiter_path()).unwrap();
        let old_slot = old.alloc().unwrap();
        let reader = MaybeShmLimiter::open(old_slot.index());
        for _ in 0..10 {
            assert!(reader.inc(10));
        }
        assert!(!reader.inc(1));

        let service = CharSlice::from("thread-promotion");
        let env = CharSlice::from("test");
        let mut cache = ddog_sidecar_telemetry_cache_new();
        let old_telemetry =
            OneWayShmWriter::<NamedShmHandle>::new(path_for_telemetry("thread-promotion", "test"))
                .unwrap();
        let sent = TelemetryCachedClientShmData {
            config_sent: true,
            ..Default::default()
        };
        assert!(old_telemetry.write(&bincode::serialize(&sent).unwrap()));
        assert!(unsafe { ddog_sidecar_telemetry_config_sent(&mut cache, service, env) });

        ddog_sidecar_reconnect_readers(Some(&cache), None, None, None);
        assert!(!old.is_retired());
        assert!(old_telemetry.write(&bincode::serialize(&sent).unwrap()));

        // Stay outside the signed PID range to avoid another process's SHM.
        let other_master = std::process::id() | (1 << 31);
        datadog_sidecar::use_thread_sidecar_shm_namespace(Some(other_master));
        ddog_sidecar_reconnect_readers(Some(&cache), None, None, None);
        let mut new = ProbeLimiterMemory::create(shm_limiter_path()).unwrap();
        let new_slot = new.alloc().unwrap();
        assert_eq!(old_slot.index(), new_slot.index());
        let reader = MaybeShmLimiter::open(new_slot.index());
        assert!(reader.inc(1), "the new arena has not been used yet");
        assert!(new_slot.rate(SHM_LIMITER_GRANULARITY) > 0.);
        assert!(!old.is_retired());
        // Keep the last acknowledgement until the new sidecar publishes its state.
        assert!(unsafe { ddog_sidecar_telemetry_config_sent(&mut cache, service, env) });

        let new_telemetry =
            OneWayShmWriter::<NamedShmHandle>::new(path_for_telemetry("thread-promotion", "test"))
                .unwrap();
        assert!(new_telemetry
            .write(&bincode::serialize(&TelemetryCachedClientShmData::default()).unwrap()));
        assert!(!unsafe { ddog_sidecar_telemetry_config_sent(&mut cache, service, env) });
        assert!(new_telemetry.write(&bincode::serialize(&sent).unwrap()));
        assert!(unsafe { ddog_sidecar_telemetry_config_sent(&mut cache, service, env) });
        assert!(old_telemetry.write(&bincode::serialize(&sent).unwrap()));

        ddog_sidecar_reconnect_readers(Some(&cache), None, None, None);
        assert!(!new.is_retired());
        assert!(new_telemetry.write(&bincode::serialize(&sent).unwrap()));
    }

    #[test]
    fn evaluation_errors_are_limited_per_slot_and_per_process_without_a_usable_slot() {
        run_in_private_shm_namespace(check_evaluation_error_limits);
    }

    fn check_evaluation_error_limits() {
        let unassigned = MaybeShmLimiter::open(0);
        assert!(unassigned.inc(1));
        assert!(
            unassigned.inc(1),
            "the snapshots of a probe without a slot are not limited"
        );
        assert!(unassigned.inc_evaluation_error());
        assert!(
            !unassigned.inc_evaluation_error(),
            "the evaluation errors of a probe without a slot are limited within the process"
        );

        // No arena exists in this namespace yet, so the slot cannot be opened.
        let local = MaybeShmLimiter::open(1);
        assert!(local.inc_evaluation_error());
        assert!(!local.inc_evaluation_error());
        assert!(local.inc(1), "the snapshot budget is separate");

        let mut arena = ProbeLimiterMemory::create(shm_limiter_path()).unwrap();
        let slot = arena.alloc_with(ProbeLimiterData::reset).unwrap();
        let first = MaybeShmLimiter::open(slot.index());
        let second = MaybeShmLimiter::open(slot.index());
        assert!(first.inc_evaluation_error());
        assert!(
            !second.inc_evaluation_error(),
            "the readers of a slot share its budget"
        );
        assert!(second.inc(1), "the snapshot budget is separate");
    }
}
