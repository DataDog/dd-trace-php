#include <php.h>
#include <main/SAPI.h>
#include "datadog.h"
#include "configuration.h"
#include "datadog_export.h"
#include "endpoints.h"
#include "logging.h"
#include <components-rs/common.h>
#include <components-rs/datadog.h>
#include <components-rs/sidecar.h>
#include <zend_string.h>
#include "sidecar.h"
#include "telemetry.h"
#include "process_tags.h"
#include "remote_config.h"
#include "signals.h"
#include "string_utils.h"
#include "target_metadata.h"
#include "ffi_utils.h"
#include <tracer/tracer_api.h>
#ifdef TRACER
#include <tracer/ffe.h>
#endif
#ifdef APPSEC
#include <appsec/src/extension/ddappsec_api.h>
#endif
#ifndef _WIN32
#include <tracer/coms.h>
#endif
#ifdef __linux__
#include <poll.h>
#include <sys/syscall.h>
#include <time.h>
#include "zend_hrtime.h"
#endif

ZEND_EXTERN_MODULE_GLOBALS(datadog);

ddog_Endpoint *datadog_endpoint;
ddog_Endpoint *dogstatsd_endpoint; // always set when datadog_endpoint is set
struct ddog_InstanceId *datadog_sidecar_instance_id;

#ifndef _WIN32
// The per-thread transport whose connection the signal handlers use. Only compared, never
// dereferenced; a transport keeps its address when it reconnects.
static _Atomic(uintptr_t) dd_sidecar_signal_owner;
// The connection the crashtracker connector reuses from the crash signal handler (macOS only).
DATADOG_PUBLIC _Atomic(int) datadog_sidecar_crash_fd = -1;
#endif

// Connection mode tracking
dd_sidecar_active_mode_t datadog_sidecar_active_mode = DD_SIDECAR_CONNECTION_NONE;
int32_t datadog_sidecar_master_pid = 0;

#ifdef __linux__
// One quiet death notification per PHP process, shared by all of its thread connections.
// Publish the fd and its generation in one 64-bit CAS, including when fd numbers are reused.
typedef struct {
    int32_t fd;
    uint32_t generation;
} dd_sidecar_liveness_t;
_Static_assert(sizeof(dd_sidecar_liveness_t) == sizeof(uint64_t), "Sidecar watch must fit in 64 bits");
static _Atomic(dd_sidecar_liveness_t) dd_sidecar_liveness = (dd_sidecar_liveness_t){.fd = -1};
ZEND_TLS uint32_t dd_sidecar_transport_generation;
static _Atomic(uint64_t) dd_sidecar_retry_after_ns;
ZEND_TLS timer_t dd_sidecar_retry_timer;
ZEND_TLS bool dd_sidecar_retry_timer_created;

static void dd_sidecar_cancel_retry(void) {
    if (dd_sidecar_retry_timer_created) {
        timer_delete(dd_sidecar_retry_timer);
        dd_sidecar_retry_timer_created = false;
    }
}

static void dd_sidecar_schedule_retry(uint64_t deadline) {
    if (!dd_sidecar_retry_timer_created) {
        // As with the debugger timeout, deliver directly to this thread without creating one.
#ifndef sigev_notify_thread_id
#define sigev_notify_thread_id _sigev_un._tid
#endif
        struct sigevent event = {0};
        event.sigev_notify = SIGEV_THREAD_ID;
        event.sigev_signo = SIGVTALRM;
        event.sigev_notify_thread_id = (pid_t)syscall(SYS_gettid);
        if (timer_create(CLOCK_MONOTONIC, &event, &dd_sidecar_retry_timer) != 0) {
            LOG(WARN, "Failed creating sidecar retry timer");
            return;
        }
        dd_sidecar_retry_timer_created = true;
    }
    struct itimerspec timer = {
        .it_value = {.tv_sec = deadline / ZEND_NANO_IN_SEC, .tv_nsec = deadline % ZEND_NANO_IN_SEC},
    };
    if (timer_settime(dd_sidecar_retry_timer, TIMER_ABSTIME, &timer, NULL) != 0) {
        LOG(WARN, "Failed arming sidecar retry timer");
    }
}

static int dd_sidecar_poll_liveness(int fd) {
    struct pollfd watched = {.fd = fd, .events = 0};
    return poll(&watched, 1, 0);
}

static bool dd_sidecar_can_connect(void) {
    dd_sidecar_liveness_t watch = atomic_load(&dd_sidecar_liveness);
    if (watch.generation != dd_sidecar_transport_generation
        && watch.fd >= 0 && dd_sidecar_poll_liveness(watch.fd) <= 0) {
        // Other threads can join an already recovered generation immediately.
        return true;
    }
    uint64_t now = zend_hrtime();
    uint64_t retry_after = atomic_load(&dd_sidecar_retry_after_ns);
    if (now >= retry_after && atomic_compare_exchange_strong(
            &dd_sidecar_retry_after_ns, &retry_after, now + 10 * ZEND_NANO_IN_SEC)) {
        return true;
    }
    dd_sidecar_schedule_retry(retry_after);
    return false;
}

// A failed join of a recovered generation leaves the shared deadline untouched, possibly in the past.
// Push it forward so the absolute timer cannot fire immediately and loop on the failing connect.
static void dd_sidecar_defer_retry(void) {
    uint64_t now = zend_hrtime();
    uint64_t retry_after = atomic_load(&dd_sidecar_retry_after_ns);
    while (retry_after <= now) {
        uint64_t deadline = now + 10 * ZEND_NANO_IN_SEC;
        if (atomic_compare_exchange_weak(&dd_sidecar_retry_after_ns, &retry_after, deadline)) {
            retry_after = deadline;
        }
    }
    dd_sidecar_schedule_retry(retry_after);
}

static bool dd_sidecar_process_died(void) {
    if (!dd_sidecar_transport_generation) {
        return false;
    }
    dd_sidecar_liveness_t watch = atomic_load(&dd_sidecar_liveness);
    if (watch.generation != dd_sidecar_transport_generation) {
        return true;
    }
    bool died = dd_sidecar_poll_liveness(watch.fd) > 0;
    // A concurrent replacement may have closed and reused the fd while poll ran.
    dd_sidecar_liveness_t current = atomic_load(&dd_sidecar_liveness);
    return died || current.generation != watch.generation;
}

static void dd_sidecar_watch_transport(ddog_SidecarTransport *transport) {
    dd_sidecar_liveness_t watch = atomic_load(&dd_sidecar_liveness);
    // All connections use the same sidecar. Replace the watch only on confirmed hangup.
    if (watch.fd >= 0 && dd_sidecar_poll_liveness(watch.fd) <= 0) {
        dd_sidecar_transport_generation = watch.generation;
        return;
    }

    int fd = -1;
    if (!datadog_ffi_try("Failed watching sidecar process", ddog_sidecar_watch_process(&transport, &fd))) {
        dd_sidecar_transport_generation = 0;
        return;
    }
    uint32_t generation = watch.generation + 1;
    dd_sidecar_liveness_t replacement = {.fd = fd, .generation = generation ? generation : 1};
    int previous_fd = watch.fd;
    if (atomic_compare_exchange_strong(&dd_sidecar_liveness, &watch, replacement)) {
        // Create and publish the replacement before releasing the old fd.
        if (previous_fd >= 0) {
            close(previous_fd);
            // Wake connections which deferred while this thread was starting the replacement.
            datadog_set_all_thread_vm_interrupt();
        }
        watch = replacement;
    } else {
        // Another connection installed a watch first. CAS supplied its state in watch.
        close(fd);
    }
    dd_sidecar_transport_generation = watch.generation;
}
#endif

static inline void dd_set_endpoint_test_token(ddog_Endpoint *endpoint) {
    if (zai_config_is_initialized()) {
        if (ZSTR_LEN(get_DD_TRACE_AGENT_TEST_SESSION_TOKEN())) {
            ddog_endpoint_set_test_token_if_changed(endpoint, dd_zend_string_to_CharSlice(get_DD_TRACE_AGENT_TEST_SESSION_TOKEN()));
        }
    } else if (ZSTR_LEN(get_global_DD_TRACE_AGENT_TEST_SESSION_TOKEN())) {
        ddog_endpoint_set_test_token_if_changed(endpoint, dd_zend_string_to_CharSlice(get_global_DD_TRACE_AGENT_TEST_SESSION_TOKEN()));
    }
}

static ddog_Endpoint *dd_agentless_endpoint(void) {
    ddog_CharSlice api_key = dd_zend_string_to_CharSlice(get_global_DD_API_KEY());
    ddog_Endpoint *endpoint = NULL;
    ddog_Error *err = ddog_endpoint_from_api_key_and_site(api_key, dd_zend_string_to_CharSlice(get_global_DD_SITE()), &endpoint);
    if (err) {
        ddog_CharSlice msg = ddog_Error_message(err);
        LOG(ERROR, "Invalid DD_SITE %s, falling back to datadoghq.com: %.*s", ZSTR_VAL(get_global_DD_SITE()), (int) msg.len, msg.ptr);
        ddog_Error_free(err); // frees the box too; ddog_Error_drop only clears the message
        endpoint = ddog_endpoint_from_api_key(api_key);
    }
    return endpoint;
}

static bool dd_sidecar_telemetry_debug;

// Set the globals that stay unchanged in case of fork
static void dd_set_non_resettable_sidecar_globals(void) {
    datadog_endpoint = datadog_sidecar_agent_endpoint();

    // libdatadog no longer reads it itself (libdatadog#2989); parse it like its env_bool.
    const char *shared_lib_debug = getenv("_DD_SHARED_LIB_DEBUG");
    dd_sidecar_telemetry_debug = shared_lib_debug && (strcmp(shared_lib_debug, "1") == 0 || strcasecmp(shared_lib_debug, "true") == 0);

    if (get_global_DD_TRACE_AGENTLESS() && ZSTR_LEN(get_global_DD_API_KEY())) {
        dogstatsd_endpoint = dd_agentless_endpoint();
    } else {
        char *dogstatsd_url = datadog_dogstatsd_url();
        dogstatsd_endpoint = ddog_endpoint_from_url((ddog_CharSlice) {.ptr = dogstatsd_url, .len = strlen(dogstatsd_url)});
        free(dogstatsd_url);
    }
}

// Build the process-level instance ID (one per PHP process, reset after fork).
static void dd_set_resettable_sidecar_globals(void) {
    uint8_t formatted_run_time_id[36];
    datadog_format_runtime_id(&formatted_run_time_id);
    ddog_CharSlice runtime_id = (ddog_CharSlice) {.ptr = (char *) formatted_run_time_id, .len = sizeof(formatted_run_time_id)};
    ddog_CharSlice session_id = (ddog_CharSlice) {.ptr = (char *) datadog_formatted_session_id, .len = sizeof(datadog_formatted_session_id)};
    datadog_sidecar_instance_id = ddog_sidecar_instanceId_build(session_id, runtime_id);
}

static void dd_free_endpoints(void) {
    ddog_endpoint_drop(datadog_endpoint);
    ddog_endpoint_drop(dogstatsd_endpoint);
    datadog_endpoint = NULL;
    dogstatsd_endpoint = NULL;
}

struct telemetry_rc_info datadog_get_telemetry_rc_info(void) {
    struct telemetry_rc_info info = {
        .service_name = DATADOG_G(last_service_name),
        .env_name = DATADOG_G(last_env_name),
    };
    if (DATADOG_G(remote_config_state)) {
        info.rc_path = ddog_remote_config_get_path(DATADOG_G(remote_config_state));
    }

    return info;
}

// Publishes the connection of `owner` for the signal handlers. Unless refreshing (after `owner` reconnected to `connection`), only claims an unowned slot.
static void dd_sidecar_arm_signal_transport(ddog_SidecarTransport *owner, ddog_SidecarTransport *connection, bool refresh) {
#ifndef _WIN32
    if (!owner || !connection) {
        return;
    }
    if (refresh) {
        if (atomic_load(&dd_sidecar_signal_owner) != (uintptr_t)owner) {
            return;
        }
    } else {
        uintptr_t unowned = 0;
        if (!atomic_compare_exchange_strong(&dd_sidecar_signal_owner, &unowned, (uintptr_t)owner)) {
            return;
        }
    }
#ifdef __linux__
    if (get_global_DD_TRACE_FORCE_FLUSH_ON_SIGTERM() || get_global_DD_TRACE_FORCE_FLUSH_ON_SIGINT()) {
        ddog_SignalFlush *flush = NULL;
        if (!datadog_ffi_try("Failed preparing sidecar signal flush",
                             ddog_sidecar_prepare_signal_flush(
                                 connection, (ddog_SidecarFlushOptions){.traces_and_stats = true, .flag_evaluations = true}, &flush))) {
            // Clears the stale flush while still the owner, then lets a later RINIT retry.
            datadog_signals_set_sidecar_flush(NULL, true);
            atomic_store(&dd_sidecar_signal_owner, 0);
            return;
        }
        datadog_signals_set_sidecar_flush(flush, true);
    }
#endif
#ifdef __APPLE__
    atomic_store(&datadog_sidecar_crash_fd, ddog_sidecar_transport_raw_fd(&connection));
#endif
#else
    (void)owner;
    (void)connection;
    (void)refresh;
#endif
}

// Releases the signal handlers' copy of the connection, so that dropping `owner` actually closes it, and lets another thread take over.
// Only the owner gives up its ownership, and only the owner publishes: so it clears before releasing, or a thread taking over could
// publish its connection in between and have it cleared.
static void dd_sidecar_disarm_signal_transport(ddog_SidecarTransport *owner) {
#ifndef _WIN32
    if (owner && atomic_load(&dd_sidecar_signal_owner) == (uintptr_t)owner) {
#ifdef __linux__
        datadog_signals_set_sidecar_flush(NULL, true);
#endif
#ifdef __APPLE__
        atomic_store(&datadog_sidecar_crash_fd, -1);
#endif
        atomic_store(&dd_sidecar_signal_owner, 0);
    }
#else
    (void)owner;
#endif
}

static void dd_sidecar_logpath(char *logpath) {
    int error_fd = atomic_load(&datadog_error_log_fd);
    if (error_fd == -1 || datadog_get_fd_path(error_fd, logpath) < 0) {
        *logpath = 0;
    }
}

// Side effects of a new connection, for the first one of a transport as well as reconnects.
static void dd_sidecar_on_connect(ddog_SidecarTransport **transport) {
    ddog_AgentRemoteConfigReader *agent_config_reader = NULL;
#ifdef TRACER
    agent_config_reader = DATADOG_G(ddtrace.agent_config_reader);
#endif
    ddog_sidecar_reconnect_readers(DATADOG_G(telemetry_cache), DATADOG_G(remote_config_state),
                                   DATADOG_G(agent_info_reader), agent_config_reader);

    if (!datadog_ffi_try("Failed starting AppSec in sidecar",
            ddog_sidecar_ensure_appsec_started(transport))) {
        LOG(WARN, "AppSec sidecar backend is unavailable");
    }
}

#ifdef TRACER
static void dd_sidecar_configure_ffe_transport(ddog_SidecarTransport **transport, ddog_CharSlice test_token) {
    // Both FFE writers share this target. Replace it when the test token changes
    // so batches already handed to the sidecar keep their previous session.
    // PHP-buffered exposures and deferred userland observations use the session
    // active at handoff, not necessarily the one active during evaluation.
    const ddog_EvpProducerIdentity ffe_producer = {
        .origin = DDOG_CHARSLICE_C("dd-trace-php"),
        .version = DDOG_CHARSLICE_C(PHP_DDTRACE_VERSION),
    };
    bool agentless = ddtrace_ffe_agentless_enabled();
    ddog_Endpoint *direct_endpoint = agentless ? ddog_ffe_evp_endpoint_new(
        dd_zend_string_to_CharSlice(get_global_DD_SITE()),
        dd_zend_string_to_CharSlice(get_global_DD_API_KEY())) : NULL;
    if (direct_endpoint) {
        ddog_endpoint_set_test_token_if_changed(direct_endpoint, test_token);
    }
    // Trace-agentless mode uses an intake descriptor for datadog_endpoint.
    // FFE agentless discovery still needs the configured local Agent URL.
    ddog_Endpoint *local_endpoint = datadog_endpoint;
    if (agentless) {
        char *agent_url = datadog_agent_url();
        local_endpoint = datadog_parse_agent_url((ddog_CharSlice) {.ptr = agent_url, .len = strlen(agent_url)});
        free(agent_url);
        if (!local_endpoint) {
            // The FFI requires a non-null local endpoint. A relative URI has
            // no receiver: discovery fails locally, allowing direct fallback.
            local_endpoint = ddog_endpoint_from_url(DDOG_CHARSLICE_C("/"));
        }
        if (local_endpoint) {
            ddog_endpoint_set_test_token_if_changed(local_endpoint, test_token);
            ddog_endpoint_set_timeout(local_endpoint, get_global_DD_TRACE_AGENT_TIMEOUT());
        }
    }
    if (local_endpoint) {
        datadog_ffi_try("Failed configuring PHP FFE EVP transport",
            ddog_sidecar_session_set_evp_transport(transport,
                agentless ? DDOG_EVP_TRANSPORT_MODE_PREFER_LOCAL_THEN_DIRECT : DDOG_EVP_TRANSPORT_MODE_AGENT_ONLY,
                local_endpoint, direct_endpoint, DDOG_CHARSLICE_C("event-platform-intake"), &ffe_producer));
    }
    if (agentless && local_endpoint) {
        ddog_endpoint_drop(local_endpoint);
    }
    if (direct_endpoint) {
        ddog_endpoint_drop(direct_endpoint);
    }
}
#endif

// Sends the identity and configuration. Needed once per transport: the transport replays them after reconnects.
static void dd_sidecar_configure(ddog_SidecarTransport **transport) {
#ifdef _WIN32
    char logpath[MAX_PATH];
#else
    char logpath[MAXPATHLEN];
#endif
    dd_sidecar_logpath(logpath);

    ddog_CharSlice root_session_id = datadog_is_empty_session_id(datadog_formatted_root_session_id) ? DDOG_CHARSLICE_C("") : (ddog_CharSlice) {.ptr = (char *) datadog_formatted_root_session_id, .len = sizeof(datadog_formatted_root_session_id)};
    ddog_CharSlice parent_session_id = datadog_is_empty_session_id(datadog_formatted_parent_session_id) ? DDOG_CHARSLICE_C("") : (ddog_CharSlice) {.ptr = (char *) datadog_formatted_parent_session_id, .len = sizeof(datadog_formatted_parent_session_id)};
    const ddog_Vec_Tag *process_tags = datadog_process_tags_get_vec();
    // Process-stable: the tracer's auto-resolved default name.
    ddog_CharSlice default_service_name = DDOG_CHARSLICE_C("");
    const char *normalized_service_name = NULL;
    if (datadog_process_tags_enabled()) {
        zend_string *default_svc = datadog_default_service_name();
        normalized_service_name = ddog_normalize_process_tag_value(dd_zend_string_to_CharSlice(default_svc));
        zend_string_release(default_svc);
        // Not as a conditional expression in the call: MSVC computed its strlen() before checking for NULL.
        if (normalized_service_name) {
            default_service_name = (ddog_CharSlice){ .ptr = normalized_service_name, .len = strlen(normalized_service_name) };
        }
    }
    ddog_Endpoint *otlp_metrics_endpoint = datadog_otel_metrics_endpoint();
#ifdef _WIN32
    const struct ddog_RemoteConfigNotification *remote_config_notification = datadog_remote_config_notification_get();
#else
    const struct ddog_RemoteConfigNotification *remote_config_notification = NULL;
#endif
    ddog_sidecar_set_connection_config(transport, datadog_sidecar_instance_id, datadog_endpoint, dogstatsd_endpoint, otlp_metrics_endpoint,
                                    DDOG_CHARSLICE_C("php"),
                                    php_version_rt,
                                    DDOG_CHARSLICE_C(PHP_DDTRACE_VERSION),
                                    get_global_DD_TRACE_AGENT_FLUSH_INTERVAL(),
                                    get_global_DD_TRACE_RETRY_INTERVAL(),
                                    (int)(get_global_DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS() * 1000),
                                    // for historical reasons in seconds
                                    get_global_DD_TELEMETRY_HEARTBEAT_INTERVAL() * 1000,
                                    // extended heartbeat interval, also in seconds
                                    (uint64_t)get_global_DD_TELEMETRY_EXTENDED_HEARTBEAT_INTERVAL() * 1000,
                                    get_global_DD_TRACE_BUFFER_SIZE(),
                                    get_global_DD_TRACE_AGENT_STACK_BACKLOG() * get_global_DD_TRACE_AGENT_MAX_PAYLOAD_SIZE(),
                                    get_global_DD_TRACE_DEBUG() ? DDOG_CHARSLICE_C("debug") : dd_zend_string_to_CharSlice(get_global_DD_TRACE_LOG_LEVEL()),
                                    (ddog_CharSlice){ .ptr = logpath, .len = strlen(logpath) },
                                    remote_config_notification,
                                    DATADOG_REMOTE_CONFIG_PRODUCTS.ptr,
                                    DATADOG_REMOTE_CONFIG_PRODUCTS.len,
                                    DATADOG_REMOTE_CONFIG_CAPABILITIES.ptr,
                                    DATADOG_REMOTE_CONFIG_CAPABILITIES.len,
                                    get_global_DD_TRACE_AGENTLESS() ? false : get_global_DD_REMOTE_CONFIG_ENABLED(),
                                    process_tags,
                                    default_service_name,
                                    dd_zend_string_to_CharSlice(get_global_DD_HOSTNAME()),
                                    dd_zend_string_to_CharSlice(get_global_DD_SERVICE()),
                                    root_session_id,
                                    parent_session_id,
                                    get_global_DD_TRACE_AGENT_PROTOCOL_VERSION() == DD_TRACE_AGENT_PROTOCOL_VERSION_V04,
                                    dd_sidecar_telemetry_debug
                                );
    if (normalized_service_name) {
        ddog_free_normalized_tag_value(normalized_service_name);
    }
    if (otlp_metrics_endpoint) {
        ddog_endpoint_drop(otlp_metrics_endpoint);
    }

#ifdef TRACER
    // Configure during ordinary connection setup, including fork recovery.
    // The transport replays its configuration after reconnects.
    // Remote Config keeps the fixed Agent EVP v2 route.
    dd_sidecar_configure_ffe_transport(transport, dd_zend_string_to_CharSlice(zai_config_is_initialized()
        ? get_DD_TRACE_AGENT_TEST_SESSION_TOKEN() : get_global_DD_TRACE_AGENT_TEST_SESSION_TOKEN()));
#endif

    if (get_global_DD_INSTRUMENTATION_TELEMETRY_ENABLED()) {
        datadog_telemetry_register_services(transport);
    }
}

// The process tags are collected before the first connection, so this is only needed when they are reloaded for testing. Only the connection of the calling thread gets them.
void datadog_sidecar_update_process_tags(void) {
    if (!DATADOG_G(sidecar)) {
        return;
    }

    datadog_ffi_try("Failed updating sidecar process tags",
        ddog_sidecar_set_process_tags(&DATADOG_G(sidecar), datadog_process_tags_get_vec()));
    datadog_sidecar_refresh_user_service_defined();
}

void datadog_sidecar_refresh_user_service_defined(void) {
    if (!DATADOG_G(sidecar)) {
        return;
    }
    zend_string *dd_service = get_DD_SERVICE();
    bool is_defined = dd_service && ZSTR_LEN(dd_service) > 0;
    datadog_ffi_try("Failed updating sidecar user-service-defined flag",
        ddog_sidecar_set_user_service_defined(&DATADOG_G(sidecar), is_defined));
}

static void datadog_sidecar_setup_thread_mode(void);
static ddog_SidecarTransport *datadog_sidecar_connect_callback(void);

// Connects a new transport. It is not configured yet: that is only needed for a transport which
// does not replace the connection of an existing one.
static ddog_SidecarTransport *dd_sidecar_connect_transport(bool as_worker) {
    if (!datadog_endpoint) {
        return NULL;
    }
    ZEND_ASSERT(dogstatsd_endpoint != NULL);

    dd_set_endpoint_test_token(dogstatsd_endpoint);

#ifdef _WIN32
    char logpath[MAX_PATH];
    if (!as_worker) {
        DDOG_PHP_FUNCTION = (const uint8_t *)zend_hash_func;
    }
#else
    char logpath[MAXPATHLEN];
#endif
    dd_sidecar_logpath(logpath);

    ddog_SidecarTransport *sidecar_transport;
    if (as_worker) {
        if (datadog_in_preload_request()) {
            // The first peer of the in-process listener pins the identity it serves for the life of the process, and
            // workers inherit that: a root master would lock out every worker. So preloading does not connect.
            if (ddog_sidecar_is_master_listener_active()) {
                datadog_sidecar_active_mode = DD_SIDECAR_CONNECTION_THREAD;
            }
            return NULL;
        }
        // The parent might have exited when this is reached. No need for an error-level message here, that's expected. Handle it gracefully.
        ddog_MaybeError connect_worker_err = ddog_sidecar_connect_worker((int32_t)datadog_sidecar_master_pid, &sidecar_transport);
        if (connect_worker_err.tag == DDOG_OPTION_ERROR_SOME_ERROR) {
#ifdef _WIN32
            int32_t current_pid = (int32_t)GetCurrentProcessId();
#else
            int32_t current_pid = (int32_t)getpid();
#endif
            // If we're an orphaned child, promote this process to master so traces can still be submitted.
            if (current_pid != datadog_sidecar_master_pid) {
                ddog_MaybeError_drop(connect_worker_err);
                LOG(INFO, "Parent's sidecar listener gone (child PID=%d, master=%d), promoting to master",
                    current_pid, datadog_sidecar_master_pid);
                datadog_sidecar_master_pid = current_pid;
                if (!datadog_ffi_try("Failed starting sidecar master listener as orphaned child",
                        ddog_sidecar_connect_master_php()) ||
                    !datadog_ffi_try("Failed connecting to new sidecar master as orphaned child",
                        ddog_sidecar_connect_worker((int32_t)datadog_sidecar_master_pid, &sidecar_transport))) {
                    dd_free_endpoints();
                    return NULL;
                }
            } else {
                ddog_CharSlice connect_worker_err_msg = ddog_Error_message(&connect_worker_err.some);
                LOG(ERROR, "Failed connecting to the sidecar as worker: %.*s", (int) connect_worker_err_msg.len, connect_worker_err_msg.ptr);
                ddog_MaybeError_drop(connect_worker_err);
                LOG(ERROR, "Failed connecting to own sidecar master listener (PID=%d)", current_pid);
                dd_free_endpoints();
                return NULL;
            }
        }
        datadog_sidecar_active_mode = DD_SIDECAR_CONNECTION_THREAD;
    } else {
#ifdef __linux__
        if (!dd_sidecar_can_connect()) {
            return NULL;
        }
#endif
        if (!datadog_ffi_try("Failed connecting to the sidecar (subprocess mode)",
                ddog_sidecar_connect_php(&sidecar_transport, logpath,
                    dd_zend_string_to_CharSlice(get_global_DD_TRACE_LOG_LEVEL()),
                    get_global_DD_INSTRUMENTATION_TELEMETRY_ENABLED(),
                    datadog_endpoint, (uint64_t)get_global_DD_TRACE_SIDECAR_BACKPRESSURE_BYTES(), (uint64_t)get_global_DD_TRACE_SIDECAR_BACKPRESSURE_QUEUE()))) {
#ifdef __linux__
            dd_sidecar_defer_retry();
#endif
            return NULL;
        }
        datadog_sidecar_active_mode = DD_SIDECAR_CONNECTION_SUBPROCESS;
#ifdef __linux__
        dd_sidecar_cancel_retry();
        dd_sidecar_watch_transport(sidecar_transport);
#endif
    }

    datadog_sidecar_set_reconnect_fn(&sidecar_transport, datadog_sidecar_connect_callback);
    dd_sidecar_on_connect(&sidecar_transport);

    return sidecar_transport;
}

static ddog_SidecarTransport *dd_sidecar_connect(bool as_worker) {
    ddog_SidecarTransport *transport = dd_sidecar_connect_transport(as_worker);
    if (transport) {
        dd_sidecar_configure(&transport);
    }
    return transport;
}

static void datadog_sidecar_setup_thread_mode() {
#ifndef _WIN32
    int32_t current_pid = (int32_t)getpid();
#else
    int32_t current_pid = (int32_t)GetCurrentProcessId();
#endif
    bool is_child_process = (datadog_sidecar_master_pid != 0 && current_pid != datadog_sidecar_master_pid);

    bool listener_available = ddog_sidecar_is_master_listener_active();

    if (is_child_process || listener_available) {
        DATADOG_G(sidecar) = dd_sidecar_connect(true);
        if (DATADOG_G(sidecar)) {
            if (is_child_process) {
                LOG(INFO, "Worker connected to sidecar master listener (worker PID=%d, master PID=%d)",
                    (int32_t)current_pid, datadog_sidecar_master_pid);
            }
            return;
        }

        if (datadog_in_preload_request()) {
            return; // not connecting on purpose
        }

        if (!is_child_process) {
            LOG(WARN, "Failed to connect to own master listener (PID=%d)", (int32_t)current_pid);
            return;
        }

        LOG(WARN, "Cannot connect to master sidecar listener from worker (child PID=%d, master PID=%d)",
            (int32_t)current_pid, datadog_sidecar_master_pid);
        return;
    }

    if (!datadog_ffi_try("Failed starting sidecar master listener",
            ddog_sidecar_connect_master_php())) {
        LOG(WARN, "Failed to start sidecar master listener");
        if (datadog_endpoint) {
            dd_free_endpoints();
        }
        return;
    }

    LOG(INFO, "Started sidecar master listener thread (PID=%d)", datadog_sidecar_master_pid);

    DATADOG_G(sidecar) = dd_sidecar_connect(true);
    if (!DATADOG_G(sidecar) && !datadog_in_preload_request()) {
        LOG(WARN, "Failed to connect master process to sidecar");
    }
}

// Connects in the established connection mode, or establishes one.
static ddog_SidecarTransport *dd_sidecar_connect_with_mode(bool configure) {
    ddog_SidecarTransport *(*connect)(bool) = configure ? dd_sidecar_connect : dd_sidecar_connect_transport;
    if (datadog_sidecar_active_mode == DD_SIDECAR_CONNECTION_SUBPROCESS) {
        return connect(false);
    } else if (datadog_sidecar_active_mode == DD_SIDECAR_CONNECTION_THREAD) {
        return connect(true);
    }

    zend_long mode = get_global_DD_TRACE_SIDECAR_CONNECTION_MODE();
    ddog_SidecarTransport *transport = NULL;

    switch (mode) {
    case DD_TRACE_SIDECAR_CONNECTION_MODE_SUBPROCESS:
        // Force subprocess only
        transport = connect(false);
        if (!transport) {
            LOG(ERROR, "Subprocess connection failed (mode=subprocess, no fallback)");
        }
        break;

    case DD_TRACE_SIDECAR_CONNECTION_MODE_THREAD:
        // Force thread only
        transport = connect(true);
        if (!transport) {
            LOG(ERROR, "Thread connection failed (mode=thread, no fallback)");
        }
        break;

    case DD_TRACE_SIDECAR_CONNECTION_MODE_AUTO:
    default:
        // Try subprocess first, fallback to thread if needed
        transport = connect(false);

        if (!transport) {
            if (datadog_endpoint) {
                LOG(WARN, "Subprocess connection failed, falling back to thread mode");
                transport = connect(true);

                if (transport) {
                    LOG(INFO, "Connected to sidecar via thread (fallback)");
                } else {
                    LOG(ERROR, "Both subprocess and thread connections failed, sidecar unavailable");
                }
            }
        }
        break;
    }

    return transport;
}

// Reconnect factory: a new connection for DATADOG_G(sidecar), which replays its state onto it.
static ddog_SidecarTransport *datadog_sidecar_connect_callback(void) {
    ddog_SidecarTransport *transport = dd_sidecar_connect_with_mode(false);
    dd_sidecar_arm_signal_transport(DATADOG_G(sidecar), transport, true);
    return transport;
}

static bool datadog_sidecar_configure_appsec(bool *appsec_activation, bool *appsec_config) {
    *appsec_activation = false;
    *appsec_config = false;

    // The sidecar is set up before AppSec's first RINIT.
#ifdef APPSEC
    return dd_appsec_maybe_enable_helper(appsec_activation, appsec_config);
#else
    return false;
#endif
}

bool datadog_sidecar_should_enable(ddog_RemoteConfigFlags *flags) {
    bool appsec_activation, appsec_config;
    bool enable_sidecar = datadog_sidecar_configure_appsec(&appsec_activation, &appsec_config);
    flags->appsec_activation = appsec_activation;
    flags->appsec_config = appsec_config;

    enable_sidecar = enable_sidecar || get_global_DD_INSTRUMENTATION_TELEMETRY_ENABLED();
#ifdef TRACER
    enable_sidecar = ddtrace_update_remote_config_flags(flags) || enable_sidecar;
#endif

    return enable_sidecar;
}

void datadog_sidecar_setup(ddog_RemoteConfigFlags flags) {
    dd_set_non_resettable_sidecar_globals();
    dd_set_resettable_sidecar_globals();

    ddog_init_remote_config(flags);

    zend_long mode = get_global_DD_TRACE_SIDECAR_CONNECTION_MODE();

    if (mode == DD_TRACE_SIDECAR_CONNECTION_MODE_THREAD) {
        datadog_sidecar_setup_thread_mode();
    } else {
        DATADOG_G(sidecar) = dd_sidecar_connect(false);

        if (!DATADOG_G(sidecar)) {
            if (mode == DD_TRACE_SIDECAR_CONNECTION_MODE_AUTO && datadog_endpoint) {
                LOG(WARN, "Subprocess connection failed, falling back to thread mode");
                datadog_sidecar_setup_thread_mode();
            } else if (datadog_endpoint) {
                dd_free_endpoints();
            }
        }
    }

    dd_sidecar_arm_signal_transport(DATADOG_G(sidecar), DATADOG_G(sidecar), false);
}

#ifndef _WIN32
extern void *__dso_handle;
int __cxa_atexit(void (*func)(void *), void *arg, void *dso_symbol);

// The FPM master can exit without MSHUTDOWN, so also remove its listener socket at process exit.
// Register with __cxa_atexit to tie the callback to ddtrace.so's lifetime. Cleanup is idempotent
// because it may also run during MSHUTDOWN.
static void dd_reap_master_listener_at_exit(void *unused) {
    (void)unused;
    // Workers inherit this callback; cleanup checks that this process owns the listener.
    ddog_sidecar_reap_master_listener_files();
}
#endif

void datadog_sidecar_minit(void) {
#ifdef _WIN32
    datadog_sidecar_master_pid = (int32_t)GetCurrentProcessId();
#else
    datadog_sidecar_master_pid = (int32_t)getpid();
#endif

    zend_long mode = get_global_DD_TRACE_SIDECAR_CONNECTION_MODE();

    if (mode == DD_TRACE_SIDECAR_CONNECTION_MODE_THREAD) {
        datadog_ffi_try("Starting sidecar master listener in MINIT",
                       ddog_sidecar_connect_master_php());
#ifndef _WIN32
        // Windows uses a named pipe and leaves no socket file to remove.
        __cxa_atexit(dd_reap_master_listener_at_exit, NULL, __dso_handle);
#endif
    }
}

#if !defined(_WIN32) && defined(ZTS)
static void dd_sidecar_close_thread_transport_fds(void *tsrm_ls) {
    void *TSRMLS_CACHE = tsrm_ls; // shadows global
    if (DATADOG_G(sidecar)) {
        ddog_sidecar_transport_close_inherited_fds(&DATADOG_G(sidecar));
        DATADOG_G(sidecar) = NULL;
    }
}

// The other threads did not survive the fork, but their connections did. Close their fds, or the
// sidecar would keep the state of the parent's threads for as long as this process lives. Their
// transports are leaked: a thread may have been in the middle of changing its transport, so
// their GSHUTDOWN must not drop them.
static void dd_sidecar_close_inherited_thread_transports(void) {
    // A thread which held the lock during the fork will never release it: rather leak than hang.
    datadog_threads_lock_state state;
    if (!datadog_threads_mutex || !datadog_threads_trylock(&state)) {
        return;
    }
    void *tsrm_ls;
    ZEND_HASH_FOREACH_PTR(&datadog_tls_bases, tsrm_ls) {
        if (tsrm_ls != TSRMLS_CACHE) {
            dd_sidecar_close_thread_transport_fds(tsrm_ls);
        }
    } ZEND_HASH_FOREACH_END();
    datadog_threads_unlock(&state);
}
#endif

// Connects the fork child in the established mode. The connection is not configured: it continues
// the state of the inherited one.
static ddog_SidecarTransport *dd_sidecar_connect_after_fork(void) {
    if (datadog_sidecar_active_mode == DD_SIDECAR_CONNECTION_SUBPROCESS) {
        ddog_SidecarTransport *transport = dd_sidecar_connect_with_mode(false);
        if (!transport && datadog_endpoint) {
            dd_free_endpoints();
        }
        return transport;
    }
    if (datadog_sidecar_active_mode != DD_SIDECAR_CONNECTION_THREAD) {
        return NULL;
    }

    ddog_SidecarTransport *transport = dd_sidecar_connect_transport(true);
    if (transport) {
        LOG(INFO, "Child process reconnected to parent's sidecar listener after fork (child PID=%d, parent=%d)",
            (int32_t)getpid(), datadog_sidecar_master_pid);
        return transport;
    }

    LOG(INFO, "Parent's sidecar listener not available after fork (child PID=%d, parent=%d), starting new master",
        (int32_t)getpid(), datadog_sidecar_master_pid);

    datadog_sidecar_master_pid = (int32_t)getpid();
    if (!datadog_ffi_try("Failed starting sidecar master listener in child process",
            ddog_sidecar_connect_master_php())) {
        if (datadog_endpoint) {
            dd_free_endpoints();
        }
        return NULL;
    }

    transport = dd_sidecar_connect_transport(true);
    if (!transport) {
        LOG(WARN, "Failed to connect to new sidecar master in child process (PID=%d)",
            (int32_t)getpid());
    }
    return transport;
}

void datadog_sidecar_handle_fork(void) {
#ifndef _WIN32
#ifdef __linux__
    // Do not change O_ASYNC/F_SETOWN on the inherited reader: its open file description
    // still belongs to the parent.
    dd_sidecar_liveness_t watch = atomic_exchange(&dd_sidecar_liveness, ((dd_sidecar_liveness_t){.fd = -1}));
    if (watch.fd >= 0) {
        close(watch.fd);
    }
    dd_sidecar_transport_generation = 0;
    // POSIX timers are not inherited across fork.
    dd_sidecar_retry_timer_created = false;
    atomic_store(&dd_sidecar_retry_after_ns, 0);
    datadog_signals_reset_sidecar_flush_after_fork();
#endif
    atomic_store(&dd_sidecar_signal_owner, 0);
#ifdef __APPLE__
    atomic_store(&datadog_sidecar_crash_fd, -1);
#endif
    datadog_ffi_try("Failed clearing inherited sidecar state",
                    ddog_sidecar_handle_fork_php());

    // The inherited connections belong to the parent: nothing must be sent on them anymore.
#ifdef ZTS
    dd_sidecar_close_inherited_thread_transports();
#endif
    ddog_SidecarTransport *inherited = DATADOG_G(sidecar);
    DATADOG_G(sidecar) = NULL;

    ddog_RemoteConfigFlags flags = {0};
    ddog_SidecarTransport *transport = datadog_sidecar_should_enable(&flags) ? dd_sidecar_connect_after_fork() : NULL;

    if (transport && inherited) {
        // Only the instance ID, regenerated by datadog_internal_handle_fork(), differs from the
        // connection of the parent: its state is replayed on our own connection. The remote config
        // reader was inherited too, so the application is registered with the generation it read.
        uint64_t remote_config_generation = DATADOG_G(remote_config_state)
            ? ddog_remote_config_current_generation(DATADOG_G(remote_config_state))
            : 0;
        ddog_sidecar_transport_replace_connection_as(&inherited, transport, datadog_sidecar_instance_id, remote_config_generation);
        DATADOG_G(sidecar) = inherited;
    } else {
        if (inherited) {
            ddog_sidecar_transport_drop(inherited);
        }
        if (transport) {
            dd_sidecar_configure(&transport);
        }
        DATADOG_G(sidecar) = transport;
    }

    dd_sidecar_arm_signal_transport(DATADOG_G(sidecar), DATADOG_G(sidecar), false);
#endif
}

void datadog_sidecar_ensure_active(void) {
    if (DATADOG_G(sidecar)) {
        // Restore reconnect_fn cleared during the previous RSHUTDOWN so that automatic
        // reconnects work again for this request.
        datadog_sidecar_set_reconnect_fn(&DATADOG_G(sidecar), datadog_sidecar_connect_callback);
#ifdef __linux__
        if (datadog_sidecar_active_mode == DD_SIDECAR_CONNECTION_SUBPROCESS) {
            ddog_sidecar_check_liveness(&DATADOG_G(sidecar), dd_sidecar_process_died());
        } else
#endif
        {
            datadog_sidecar_reconnect(&DATADOG_G(sidecar), datadog_sidecar_connect_callback);
        }
    } else if (datadog_endpoint) {
        // First RINIT on this thread: the process-level setup already ran (endpoint is
        // set), so establish this thread's own connection now.
        DATADOG_G(sidecar) = dd_sidecar_connect_with_mode(true);
    }
    // Takes over if the previous owner thread is gone.
    dd_sidecar_arm_signal_transport(DATADOG_G(sidecar), DATADOG_G(sidecar), false);
}

void datadog_sidecar_check_liveness(void) {
#ifdef __linux__
    if (DATADOG_G(request_initialized)
        && datadog_sidecar_active_mode == DD_SIDECAR_CONNECTION_SUBPROCESS) {
        // Pipe EOF can precede socket EOF during process exit. Other threads still need
        // to recover after the first thread replaces the watch with a healthy generation.
        if (DATADOG_G(sidecar)) {
            ddog_sidecar_check_liveness(&DATADOG_G(sidecar), dd_sidecar_process_died());
        } else if (datadog_endpoint) {
            datadog_sidecar_ensure_active();
        }
    }
#endif
}

void datadog_sidecar_finalize(bool clear_application) {
    if (!DATADOG_G(sidecar) || !DATADOG_G(request_initialized)) {
        return;
    }

    // Prevent reconnect during shutdown: avoid spawning a new sidecar just to deliver
    // goodbye messages. Reconnect is restored at the start of the next RINIT.
    datadog_sidecar_clear_reconnect_fn(&DATADOG_G(sidecar));

    if (get_global_DD_INSTRUMENTATION_TELEMETRY_ENABLED()) {
        datadog_telemetry_finalize();
    }

    if (clear_application) {
        datadog_ffi_try("Failed removing application from sidecar",
                        ddog_sidecar_application_remove(&DATADOG_G(sidecar)));
    }
}

void datadog_sidecar_shutdown(void) {
#ifdef __linux__
    dd_sidecar_cancel_retry();
    dd_sidecar_liveness_t watch = atomic_exchange(&dd_sidecar_liveness, ((dd_sidecar_liveness_t){.fd = -1}));
    if (watch.fd >= 0) {
        close(watch.fd);
    }
    dd_sidecar_transport_generation = 0;
#endif
    // Prevent reconnect from firing during shutdown-phase sidecar calls.
    if (DATADOG_G(sidecar)) {
        datadog_sidecar_clear_reconnect_fn(&DATADOG_G(sidecar));
    }

    // In thread mode, drop the main thread's connection before shutting down the
    // listener to avoid deadlock.  GSHUTDOWN owns transport cleanup for all other
    // threads; the main thread's GSHUTDOWN runs after MSHUTDOWN on some SAPIs,
    // so we handle it here explicitly for the thread-mode case.
#ifdef _WIN32
    int32_t current_pid = (int32_t)GetCurrentProcessId();
#else
    int32_t current_pid = (int32_t)getpid();
#endif
    if (datadog_sidecar_active_mode == DD_SIDECAR_CONNECTION_THREAD &&
        datadog_sidecar_master_pid != 0 &&
        current_pid == datadog_sidecar_master_pid) {

        if (DATADOG_G(sidecar)) {
            dd_sidecar_disarm_signal_transport(DATADOG_G(sidecar));
            ddog_sidecar_transport_drop(DATADOG_G(sidecar));
            DATADOG_G(sidecar) = NULL;
        }

        datadog_ffi_try("Failed shutting down master listener",
                        ddog_sidecar_shutdown_master_listener());
    }

#ifndef _WIN32
    atomic_store(&dd_sidecar_signal_owner, 0);
#endif
#ifdef __APPLE__
    atomic_store(&datadog_sidecar_crash_fd, -1);
#endif

    // Process-level instance ID (dropped once at MSHUTDOWN, not per-thread).
    if (datadog_sidecar_instance_id) {
        ddog_sidecar_instanceId_drop(datadog_sidecar_instance_id);
        datadog_sidecar_instance_id = NULL;
    }

    if (datadog_endpoint) {
        dd_free_endpoints();
    }

    datadog_sidecar_active_mode = DD_SIDECAR_CONNECTION_NONE;
}

// Closes the preload request's connections: they keep the credentials of the (root) master after the workers' setuid.
// Keeps datadog_sidecar_master_pid and the thread-mode listener, which children connect to.
void datadog_sidecar_reset_after_preload(void) {
#ifdef __linux__
    dd_sidecar_cancel_retry();
    atomic_store(&dd_sidecar_retry_after_ns, 0);
    dd_sidecar_liveness_t watch = atomic_exchange(&dd_sidecar_liveness, ((dd_sidecar_liveness_t){.fd = -1}));
    if (watch.fd >= 0) {
        close(watch.fd);
    }
    dd_sidecar_transport_generation = 0;
#endif
    if (DATADOG_G(sidecar)) {
        // Drops the signal flush, which holds a dup of the connection.
        dd_sidecar_disarm_signal_transport(DATADOG_G(sidecar));
        datadog_sidecar_clear_reconnect_fn(&DATADOG_G(sidecar));
        ddog_sidecar_transport_drop(DATADOG_G(sidecar));
        DATADOG_G(sidecar) = NULL;
    }
#ifdef __linux__
    // Single-threaded here: clear the slot even if another transport owned it.
    datadog_signals_set_sidecar_flush(NULL, true);
#endif
#ifndef _WIN32
    atomic_store(&dd_sidecar_signal_owner, 0);
#endif
#ifdef __APPLE__
    atomic_store(&datadog_sidecar_crash_fd, -1);
#endif

    if (datadog_sidecar_instance_id) {
        ddog_sidecar_instanceId_drop(datadog_sidecar_instance_id);
        datadog_sidecar_instance_id = NULL;
    }
    if (datadog_endpoint) {
        dd_free_endpoints();
    }
    datadog_sidecar_active_mode = DD_SIDECAR_CONNECTION_NONE;
}

void datadog_force_new_instance_id(void) {
    if (datadog_sidecar_instance_id) {
        ddog_sidecar_instanceId_drop(datadog_sidecar_instance_id);
        datadog_sidecar_instance_id = NULL;
    }
    datadog_generate_runtime_id();
    dd_set_resettable_sidecar_globals();
}

ddog_Endpoint *datadog_sidecar_agent_endpoint(void) {
    ddog_Endpoint *agent_endpoint;

    if (get_global_DD_TRACE_AGENTLESS() && ZSTR_LEN(get_global_DD_API_KEY())) {
        agent_endpoint = dd_agentless_endpoint();
    } else {
        char *agent_url = datadog_agent_url();
        agent_endpoint = datadog_parse_agent_url((ddog_CharSlice) {.ptr = agent_url, .len = strlen(agent_url)});
        if (!agent_endpoint) {
            LOG(ERROR, "Invalid DD_TRACE_AGENT_URL: %s. A proper agent URL must be unix:///path/to/agent.sock or http://hostname:port/.", agent_url);
        }
        free(agent_url);
    }

    if (agent_endpoint) {
        dd_set_endpoint_test_token(agent_endpoint);
        ddog_endpoint_set_timeout(agent_endpoint, get_global_DD_TRACE_AGENT_TIMEOUT());
    }

    return agent_endpoint;
}

void datadog_sidecar_push_tag(ddog_Vec_Tag *vec, ddog_CharSlice key, ddog_CharSlice value) {
    ddog_Vec_Tag_PushResult tag_result = ddog_Vec_Tag_push(vec, key, value);
    if (tag_result.tag == DDOG_VEC_TAG_PUSH_RESULT_ERR) {
        zend_string *msg = dd_CharSlice_to_zend_string(ddog_Error_message(&tag_result.err));
        LOG(WARN, "Failed to push DogStatsD tag: %s", ZSTR_VAL(msg));
        ddog_Error_drop(&tag_result.err);
        zend_string_release(msg);
    }
}

void datadog_sidecar_push_tags(ddog_Vec_Tag *vec, zval *tags) {
    // Global tags (https://github.com/DataDog/php-datadogstatsd/blob/0efdd1c38f6d3dd407efbb899ad1fd2e5cd18085/src/DogStatsd.php#L113-L125)
    zend_string *service_string, *env_string, *version_string;
#ifdef TRACER
    ddtrace_span_data *span = ddtrace_active_span();
#else
    ddtrace_span_data *span = NULL;
#endif
    datadog_populate_target_data(span, &service_string, &env_string, &version_string);

    if (ZSTR_LEN(get_DD_ENTITY_ID()) > 0) {
        datadog_sidecar_push_tag(vec, DDOG_CHARSLICE_C("dd.internal.entity_id"), dd_zend_string_to_CharSlice(get_DD_ENTITY_ID()));
    }

    if (ZSTR_LEN(env_string) > 0) {
        datadog_sidecar_push_tag(vec, DDOG_CHARSLICE_C("env"), dd_zend_string_to_CharSlice(env_string));
    }
    zend_string_release(env_string);

    if (ZSTR_LEN(service_string) > 0) {
        datadog_sidecar_push_tag(vec, DDOG_CHARSLICE_C("service"), dd_zend_string_to_CharSlice(service_string));
    }
    zend_string_release(service_string);

    if (ZSTR_LEN(version_string) > 0) {
        datadog_sidecar_push_tag(vec, DDOG_CHARSLICE_C("version"), dd_zend_string_to_CharSlice(version_string));
    }
    zend_string_release(version_string);

    if (ZSTR_LEN(get_DD_TRACE_AGENT_TEST_SESSION_TOKEN())) {
        datadog_sidecar_push_tag(vec, DDOG_CHARSLICE_C("x-datadog-test-session-token"), dd_zend_string_to_CharSlice(get_DD_TRACE_AGENT_TEST_SESSION_TOKEN()));
    }

    // Specific tags
    if (!tags || Z_TYPE_P(tags) != IS_ARRAY) {
        return;
    }

    zend_string *key;
    zval *tag_val;
    ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARR_P(tags), key, tag_val) {
        if (!key) {
            continue;
        }
        zval value_str;
        datadog_convert_to_string(&value_str, tag_val);
        datadog_sidecar_push_tag(vec, dd_zend_string_to_CharSlice(key), dd_zend_string_to_CharSlice(Z_STR(value_str)));
        zend_string_release(Z_STR(value_str));
    }
    ZEND_HASH_FOREACH_END();
}

void datadog_sidecar_dogstatsd_count(zend_string *metric, zend_long value, zval *tags) {
    if (!DATADOG_G(sidecar)) {
        return;
    }

    ddog_Vec_Tag vec = ddog_Vec_Tag_new();
    datadog_sidecar_push_tags(&vec, tags);
    datadog_ffi_try("Failed sending dogstatsd count metric",
                    ddog_sidecar_dogstatsd_count(&DATADOG_G(sidecar), dd_zend_string_to_CharSlice(metric), value, &vec));
    ddog_Vec_Tag_drop(vec);
}

void datadog_sidecar_dogstatsd_distribution(zend_string *metric, double value, zval *tags) {
    if (!DATADOG_G(sidecar)) {
        return;
    }

    ddog_Vec_Tag vec = ddog_Vec_Tag_new();
    datadog_sidecar_push_tags(&vec, tags);
    datadog_ffi_try("Failed sending dogstatsd distribution metric",
                    ddog_sidecar_dogstatsd_distribution(&DATADOG_G(sidecar), dd_zend_string_to_CharSlice(metric), value, &vec));
    ddog_Vec_Tag_drop(vec);
}

void datadog_sidecar_dogstatsd_gauge(zend_string *metric, double value, zval *tags) {
    if (!DATADOG_G(sidecar)) {
        return;
    }

    ddog_Vec_Tag vec = ddog_Vec_Tag_new();
    datadog_sidecar_push_tags(&vec, tags);
    datadog_ffi_try("Failed sending dogstatsd gauge metric",
                    ddog_sidecar_dogstatsd_gauge(&DATADOG_G(sidecar), dd_zend_string_to_CharSlice(metric), value, &vec));
    ddog_Vec_Tag_drop(vec);
}

void datadog_sidecar_dogstatsd_histogram(zend_string *metric, double value, zval *tags) {
    if (!DATADOG_G(sidecar)) {
        return;
    }

    ddog_Vec_Tag vec = ddog_Vec_Tag_new();
    datadog_sidecar_push_tags(&vec, tags);
    datadog_ffi_try("Failed sending dogstatsd histogram metric",
                    ddog_sidecar_dogstatsd_histogram(&DATADOG_G(sidecar), dd_zend_string_to_CharSlice(metric), value, &vec));
    ddog_Vec_Tag_drop(vec);
}

void datadog_sidecar_dogstatsd_set(zend_string *metric, zend_long value, zval *tags) {
    if (!DATADOG_G(sidecar)) {
        return;
    }

    ddog_Vec_Tag vec = ddog_Vec_Tag_new();
    datadog_sidecar_push_tags(&vec, tags);
    datadog_ffi_try("Failed sending dogstatsd set metric",
                    ddog_sidecar_dogstatsd_set(&DATADOG_G(sidecar), dd_zend_string_to_CharSlice(metric), value, &vec));
    ddog_Vec_Tag_drop(vec);
}

void ddtrace_sidecar_submit_span_data_direct_defaults(ddog_SidecarTransport **transport, ddtrace_span_data *root) {
    ddtrace_sidecar_submit_span_data_direct(transport, root, get_DD_SERVICE(), get_DD_ENV(), get_DD_VERSION());
}

void ddtrace_sidecar_submit_span_data_direct(ddog_SidecarTransport **transport, ddtrace_span_data *root, zend_string *cfg_service, zend_string *cfg_env, zend_string *cfg_version) {
    if (!*transport) {
        return;
    }
    zend_string *service_string, *env_string, *version_string;
    datadog_populate_target_data_with_defaults(root, &service_string, &env_string, &version_string, cfg_service, cfg_env, cfg_version);

    ddog_CharSlice service_slice = dd_zend_string_to_CharSlice(service_string);
    ddog_CharSlice env_slice = dd_zend_string_to_CharSlice(env_string);
    ddog_CharSlice version_slice = dd_zend_string_to_CharSlice(version_string);

    const ddog_Vec_Tag *process_tags = datadog_process_tags_get_vec();

    bool changed = true;
    if (DATADOG_G(request_initialized) && DATADOG_G(remote_config_state)) {
        changed = ddog_remote_configs_service_env_change(DATADOG_G(remote_config_state), service_slice, env_slice, version_slice, &DATADOG_G(active_global_tags), process_tags);
    }

    if (changed || !root) {
        if (DATADOG_G(last_service_name)) {
            zend_string_release(DATADOG_G(last_service_name));
        }
        DATADOG_G(last_service_name) = zend_string_copy(service_string);
        if (DATADOG_G(last_env_name)) {
            zend_string_release(DATADOG_G(last_env_name));
        }
        DATADOG_G(last_env_name) = zend_string_copy(env_string);

        uint64_t remote_config_generation = DATADOG_G(remote_config_state)
            ? ddog_remote_config_current_generation(DATADOG_G(remote_config_state))
            : 0;
        // Unchanged applications are not resent by the transport.
        datadog_ffi_try("Failed sending config data",
                        ddog_sidecar_set_application(transport, service_slice, env_slice, version_slice, &DATADOG_G(active_global_tags), ddtrace_dynamic_instrumentation_state(), remote_config_generation));

        if (DATADOG_G(remote_config_state)) {
            datadog_ffi_try("Failed registering the agentless feature flags source",
                ddog_remote_config_register_cdn(DATADOG_G(remote_config_state), transport));
        }

        if (DATADOG_G(telemetry_buffer)) {
            datadog_ffi_try("Failed flushing filtered telemetry buffer",
                ddog_sidecar_telemetry_filter_flush(transport, datadog_telemetry_buffer(), datadog_telemetry_cache(), service_slice, env_slice));
        }
    }

    zend_string_release(service_string);
    zend_string_release(env_string);
    zend_string_release(version_string);

    if (DATADOG_G(request_initialized) && DATADOG_G(remote_config_state)) {
        // Must happen after ddog_sidecar_set_application (connection state fully initialized)
        ddog_process_remote_configs(DATADOG_G(remote_config_state));
    }
}

void datadog_sidecar_activate(void) {
    DATADOG_G(active_global_tags) = ddog_Vec_Tag_new();
    zend_string *tag;
    zval *value;
    ZEND_HASH_FOREACH_STR_KEY_VAL(get_DD_TAGS(), tag, value) {
        UNUSED(ddog_Vec_Tag_push(&DATADOG_G(active_global_tags), dd_zend_string_to_CharSlice(tag), dd_zend_string_to_CharSlice(Z_STR_P(value))));
    } ZEND_HASH_FOREACH_END();
}

void datadog_sidecar_rinit(void) {
    if (get_DD_TRACE_GIT_METADATA_ENABLED()) {
        zend_string *commit = NULL, *repo = NULL;
        if (datadog_get_git_metadata(&commit, &repo)) {
            if (commit) {
                UNUSED(ddog_Vec_Tag_push(&DATADOG_G(active_global_tags), DDOG_CHARSLICE_C("git.commit.sha"),
                                         dd_zend_string_to_CharSlice(commit)));
            }
            if (repo) {
                UNUSED(ddog_Vec_Tag_push(&DATADOG_G(active_global_tags), DDOG_CHARSLICE_C("git.repository_url"),
                                         dd_zend_string_to_CharSlice(repo)));
            }
        }
    }

    ddtrace_sidecar_submit_span_data_direct_defaults(&DATADOG_G(sidecar), NULL);

    if (get_global_DD_EXPERIMENTAL_PROPAGATE_PROCESS_TAGS_ENABLED()) {
        datadog_sidecar_refresh_user_service_defined();
    }
}

void datadog_sidecar_rshutdown(void) {
    ddog_Vec_Tag_drop(DATADOG_G(active_global_tags));
}

void datadog_sidecar_gshutdown(zend_datadog_globals *datadog_globals) {
#ifdef __linux__
    dd_sidecar_cancel_retry();
    dd_sidecar_transport_generation = 0;
#endif
    if (datadog_globals->sidecar) {
        datadog_sidecar_clear_reconnect_fn(&datadog_globals->sidecar);
        dd_sidecar_disarm_signal_transport(datadog_globals->sidecar);
        ddog_sidecar_transport_drop(datadog_globals->sidecar);
        datadog_globals->sidecar = NULL;
    }
}

bool datadog_alter_test_session_token(zval *old_value, zval *new_value, zend_string *new_str) {
    UNUSED(new_str);
    bool token_changed =
        Z_TYPE_P(old_value) != IS_STRING || !zend_string_equals(Z_STR_P(old_value), Z_STR_P(new_value));
    if (datadog_endpoint) {
        ddog_endpoint_set_test_token_if_changed(datadog_endpoint, dd_zend_string_to_CharSlice(Z_STR_P(new_value)));
    }
    if (DATADOG_G(sidecar)) {
        datadog_ffi_try("Failed updating test session token",
                        ddog_sidecar_set_test_session_token(&DATADOG_G(sidecar), dd_zend_string_to_CharSlice(Z_STR_P(new_value))));
#ifdef TRACER
        if (token_changed) {
            // The INI callback runs before the new value is visible through the getter.
            dd_sidecar_configure_ffe_transport(&DATADOG_G(sidecar), dd_zend_string_to_CharSlice(Z_STR_P(new_value)));
        }
#endif
    }
#if !defined(_WIN32) && defined(TRACER)
    ddtrace_coms_set_test_session_token(Z_STRVAL_P(new_value), Z_STRLEN_P(new_value));
#endif
#ifdef TRACER
    /* The test token is part of the named sampling-config shared-memory path. The reader keeps
     * its own endpoint copy, so changing the sender endpoint does not retarget an existing reader. */
    if (token_changed) {
        ddtrace_recreate_agent_config_reader();
    }
#endif
    return true;
}

ddog_crasht_Metadata datadog_setup_crashtracking_metadata(ddog_Vec_Tag *tags) {
    datadog_sidecar_push_tags(tags, NULL);

    datadog_sidecar_push_tag(tags, DDOG_CHARSLICE_C("is_crash"), DDOG_CHARSLICE_C("true"));
    datadog_sidecar_push_tag(tags, DDOG_CHARSLICE_C("severity"), DDOG_CHARSLICE_C("crash"));
    datadog_sidecar_push_tag(tags, DDOG_CHARSLICE_C("library_version"), DDOG_CHARSLICE_C(PHP_DDTRACE_VERSION));
    datadog_sidecar_push_tag(tags, DDOG_CHARSLICE_C("language"), DDOG_CHARSLICE_C("php"));
    datadog_sidecar_push_tag(tags, DDOG_CHARSLICE_C("runtime"), DDOG_CHARSLICE_C("php"));
    datadog_sidecar_push_tag(tags, DDOG_CHARSLICE_C("runtime-id"), (ddog_CharSlice) {.ptr = (char *) datadog_formatted_session_id, .len = sizeof(datadog_formatted_session_id)});

    const char *runtime_version = zend_get_module_version("Reflection");
    datadog_sidecar_push_tag(tags, DDOG_CHARSLICE_C("runtime_version"), (ddog_CharSlice) {.ptr = (char *) runtime_version, .len = strlen(runtime_version)});

    zend_string *process_tags = datadog_process_tags_get_serialized();
    if (ZSTR_LEN(process_tags)) {
        datadog_sidecar_push_tag(tags, DDOG_CHARSLICE_C("process_tags"), (ddog_CharSlice) {.ptr = ZSTR_VAL(process_tags), .len = ZSTR_LEN(process_tags)});
    }

    return (ddog_crasht_Metadata){
        .library_name = DDOG_CHARSLICE_C_BARE("dd-trace-php"),
        .library_version = DDOG_CHARSLICE_C_BARE(PHP_DDTRACE_VERSION),
        .family = DDOG_CHARSLICE_C("php"),
        .tags = tags
    };
}
