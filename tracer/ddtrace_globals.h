#ifndef DDTRACE_GLOBALS_H
#define DDTRACE_GLOBALS_H
#include <signal.h>
#ifndef _WIN32
#include <dogstatsd_client/client.h>
#include <time.h>
#endif

#include <ext/datadog.h>
#include "otel_sampling.h"

typedef struct ddtrace_span_ids_t ddtrace_span_ids_t;
typedef struct ddtrace_span_data ddtrace_span_data;
typedef struct ddtrace_inferred_span_data ddtrace_inferred_span_data;
typedef struct ddtrace_root_span_data ddtrace_root_span_data;
typedef struct ddtrace_span_stack ddtrace_span_stack;
typedef struct ddtrace_span_link ddtrace_span_link;
typedef struct ddtrace_span_event ddtrace_span_event;
typedef struct ddtrace_exception_span_event ddtrace_exception_span_event;
typedef struct datadog_git_metadata datadog_git_metadata;

typedef struct dd_refcounted_linked dd_refcounted_linked;

/* Opaque handle from shm_generational_cache; the full type lives in
 * components-rs/shm_generational_cache.h. Forward-declared here so this
 * header does not transitively drag that in. */
struct ddog_sgc_Participant;

typedef struct {
    zend_arena *arena;
    dd_refcounted_linked *ephemerals;
    // Approximate serialized size of the snapshot captured so far, see ddtrace_charge_capture_size().
    size_t captured_size;
} dd_capture_arena;

typedef struct {
    int type;
    zend_string *message;
} ddtrace_error_data;

typedef struct {
    bool computed;
    // The alphabetically first DD_TRACE_STATS_ADDITIONAL_TAGS keys, borrowed from the configuration.
    zend_string *keys[ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS];
    uint32_t count;
    uint32_t cardinality_limit;
} ddtrace_stats_additional_tags;

// clang-format off
typedef struct {
    zend_bool api_is_loaded;
    zend_bool otel_is_loaded;
    zend_bool legacy_tracer_is_loaded;
    zend_bool openfeature_is_loaded;

    uint32_t traces_group_id;
    zend_array *additional_global_tags;
    zend_array root_span_tags_preset;
    zend_array propagated_root_span_tags;
    zend_string *tracestate;
    ddtrace_otel_sampling_state otel_sampling;
    zend_array tracestate_unknown_dd_keys;
    ddtrace_error_data active_error;
    HashTable baggage;
#ifndef _WIN32
    dogstatsd_client dogstatsd_client;
#endif
    zend_bool in_shutdown;

    zend_long default_priority_sampling;
    zend_long propagated_priority_sampling;
    ddtrace_span_stack *active_stack; // never NULL except tracer is disabled
    ddtrace_span_stack *top_closed_stack;
    HashTable traced_spans; // tie a span to a specific active execute_data
    uint32_t open_spans_count;
    uint32_t baggage_extract_count;
    uint32_t baggage_inject_count;
    uint32_t baggage_malformed_count;
    uint32_t baggage_max_item_count;
    uint32_t baggage_max_byte_count;
    uint32_t baggage_extract_max_item_count;
    uint32_t baggage_extract_max_byte_count;
    uint32_t closed_spans_count;
    uint32_t dropped_spans_count;
    int64_t compile_time_microseconds;
    datadog_trace_id distributed_trace_id;
    uint64_t distributed_parent_trace_id;
    uint8_t distributed_trace_flags;
    uint64_t otel_engine_span_id;
    uint64_t otel_engine_local_root_span_id;
    zend_string *dd_origin;
    zend_reference *curl_multi_injecting_spans;

    dd_capture_arena debugger_capture_arena;
    ddog_Vec_DebuggerPayload exception_debugger_buffer;
    volatile sig_atomic_t debugger_capture_timed_out;
    volatile sig_atomic_t debugger_capture_abort_reason; // one of DD_CAPTURE_ABORT_*
#ifndef _WIN32
    volatile uint64_t capture_deadline_ns;
#ifdef __linux__
    timer_t capture_timer;
    int capture_timer_active;
#endif
#else
    HANDLE capture_timer_handle;
    // Stable pointers to the two fields above, handed to CreateTimerQueueTimer so its callback
    // (running on an unrelated timer-pool thread, where TSRM globals aren't resolvable) can reach them.
    volatile sig_atomic_t *capture_timeout_flags[2];
#endif
    HashTable active_live_debugger_hooks;
    HashTable active_live_debugger_line_probes; // first line hook id -> owned reference to the probe
    HashTable *agent_rate_by_service;

    ddog_AgentRemoteConfigReader *agent_config_reader;
    HashTable telemetry_spans_created_per_integration;

#if PHP_VERSION_ID >= 80000
    HashTable curl_headers;
    // Multi-handle API: curl_multi_*()
    HashTable curl_multi_handles;
#endif

    HashTable uhook_active_hooks;
    HashTable uhook_closure_hooks;

    zend_object *git_object;

    bool inferred_span_created;
    zval pending_upstream_span_link; // span link queued by PROPAGATION_BEHAVIOR_EXTRACT=restart; consumed on root span open

    // Computed on first use; reset on rinit and on configuration changes, as the keys borrow from the configuration.
    ddtrace_stats_additional_tags stats_additional_tags;

    HashTable resource_weak_storage;
    dtor_func_t resource_dtor_func;

    HashTable rcache;

    /* Per-thread handle on the process-wide normalized-route cache;
     * registered on first use, released on gshutdown. The PID is recorded at
     * registration and compared on every subsequent call so a participant
     * inherited by pcntl_fork (unusable per the crate's contract) is
     * replaced in the child. See normalized_route_cache.h. */
    struct ddog_sgc_Participant *nrcache_participant;
    pid_t nrcache_participant_pid;

    void *ffe_exposure_buffer;
    size_t ffe_exposure_buffer_len;
    size_t ffe_exposure_buffer_cap;
    size_t ffe_exposures_dropped;
    void *ffe_metric_buffer;
    size_t ffe_metric_buffer_len;
    size_t ffe_metric_buffer_cap;
    struct {
        uint64_t unavailable;
        uint64_t queue_overflow;
        uint64_t serialization_error;
        uint64_t payload_limit;
    } ffe_submission_drops;

    /* Per-worker OTel-SDK engine static ResourceInfo JSON cache (invalidated on PID/key change). */
    pid_t otel_resource_cache_pid;
    char *otel_resource_cache_key;
    char *otel_resource_cache_val;
    size_t otel_resource_cache_val_len;

    /* Stage 4: DDTrace\SpanData -> OTel SDK span lifecycle bridge (DD_TRACE_ENGINE=otel). */
    zend_fcall_info_cache otel_span_bridge_start_fcc;
    zend_fcall_info_cache otel_span_bridge_close_fcc;
    zval otel_span_bridge_start_cb;
    zval otel_span_bridge_close_cb;
    bool otel_span_bridge_active;
    bool in_otel_span_bridge;

} ddtrace_globals;

#define DDTRACE_G(v) (DATADOG_G(ddtrace).v)

#endif  // DDTRACE_H
