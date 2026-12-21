#include "live_debugger.h"
#include "ddtrace.h"
#include "exception_serialize.h"
#include <exceptions/exceptions.h>
#include "zai_string/string.h"
#include "span.h"
#include "span_tags_view.h"
#include "hook/uhook.h"
#include "hook/uhook_line.h"
#include <hook/line_hooks.h>
#include <interceptor/line_hook.h>
#include <ext/sidecar.h>
#include "hook/hook.h"
#include "serializer.h"
#include "configuration.h"
#include <ext/string_utils.h>
#include "zend_interfaces.h"
#include <ext/zend_hrtime.h>
#include "components-rs/common.h"
#include <ext/ffi_utils.h>
#include "zend_generators.h"
#include <ext/process_tags.h>
#ifndef _WIN32
#include <sys/time.h>
#include <time.h>
#endif

ZEND_EXTERN_MODULE_GLOBALS(datadog);

#ifndef _WIN32
#ifdef __linux__
#include <sys/syscall.h>
#elif defined(ZTS)
uint64_t dd_find_lowest_deadline_timer(void) {
    uint64_t usec = 0;
    uint64_t next_deadline = ~0ull;
    // Not called from the signal handler: the timer may fire while holding the lock
    datadog_threads_lock_state state;
    datadog_threads_lock(&state);
    void *TSRMLS_CACHE;
    ZEND_HASH_FOREACH_PTR(&datadog_tls_bases, TSRMLS_CACHE) {
        uint64_t deadline = DDTRACE_G(capture_deadline_ns);
        if (deadline) {
            next_deadline = MIN(deadline, next_deadline);
        }
    } ZEND_HASH_FOREACH_END();
    datadog_threads_unlock(&state);
    if (next_deadline != ~0ull) {
        struct timespec now;
        clock_gettime(CLOCK_THREAD_CPUTIME_ID, &now);
        uint64_t now_ns = (uint64_t)now.tv_sec * 1000000000ULL + (uint64_t)now.tv_nsec;
        usec = (next_deadline - now_ns) / 1000ull;
    }
    return usec;
}
#endif

// SIGEV_THREAD_ID delivers SIGVTALRM to exactly this thread, not a random one (critical for ZTS).
void dd_start_debugger_timeout(void) {
    zend_long ms = get_global_DD_DYNAMIC_INSTRUMENTATION_CAPTURE_TIMEOUT_MS();
    if (ms <= 0) {
        return;
    }
    if (DDTRACE_G(capture_deadline_ns)) {
        LOG(WARN, "Starting debugger timeout when it was already active. Last timeout was not stopped properly?");
    }
    struct timespec now;
    clock_gettime(CLOCK_THREAD_CPUTIME_ID, &now);
    uint64_t now_ns = (uint64_t)now.tv_sec * 1000000000ULL + (uint64_t)now.tv_nsec;
    // Set deadline BEFORE arming the timer so a racing SIGVTALRM sees a valid deadline.
    DDTRACE_G(capture_deadline_ns) = now_ns + (uint64_t)ms * 1000000ULL;
    DDTRACE_G(debugger_capture_timed_out) = 0;
#ifdef __linux__
    // musl exposes it, but glibc doesn't always. Define the glibc variant here.
#ifndef sigev_notify_thread_id
#define sigev_notify_thread_id _sigev_un._tid
#endif
    struct sigevent sev = {0};
    sev.sigev_notify = SIGEV_THREAD_ID;
    sev.sigev_signo = SIGVTALRM;
    sev.sigev_notify_thread_id = (pid_t)syscall(SYS_gettid); // gettid() is glibc 2.30 only
    if (timer_create(CLOCK_THREAD_CPUTIME_ID, &sev, &DDTRACE_G(capture_timer)) == 0) {
        struct itimerspec it = {
            .it_value = { .tv_sec = ms / 1000, .tv_nsec = (ms % 1000) * 1000000LL },
        };
        timer_settime(DDTRACE_G(capture_timer), 0, &it, NULL);
        DDTRACE_G(capture_timer_active) = 1;
    }
#else
    uint64_t usec = (uint64_t)ms * 1000ULL;
#ifdef ZTS
    usec = dd_find_lowest_deadline_timer();
#endif
    struct itimerval it = {
        .it_value    = { .tv_sec = usec / 1000000, .tv_usec = usec % 1000000 },
        .it_interval = { 0, 0 },
    };
    setitimer(ITIMER_VIRTUAL, &it, NULL);
#endif
}

void dd_stop_debugger_timeout(void) {
    // Clear deadline BEFORE deleting the timer so a racing signal sees "not active".
    DDTRACE_G(capture_deadline_ns) = 0;
#ifdef __linux__
    if (DDTRACE_G(capture_timer_active)) {
        timer_delete(DDTRACE_G(capture_timer));
        DDTRACE_G(capture_timer_active) = 0;
    }
#else
    // Reset timer to zero - on ZTS check other threads for timeouts first
    uint64_t usec = 0;
#ifdef ZTS
    usec = dd_find_lowest_deadline_timer();
#endif
    struct itimerval it = {
        .it_value    = { .tv_sec = usec / 1000000, .tv_usec = usec % 1000000 },
        .it_interval = { 0, 0 },
    };
    setitimer(ITIMER_VIRTUAL, &it, NULL);
#endif
    DDTRACE_G(debugger_capture_timed_out) = 0;
}

void ddtrace_live_debugger_handle_sigvtalarm(void) {
    uint64_t now_ns = 0;
#if !defined(__linux__) && defined(ZTS)
    // On macOS ZTS, setitimer is per-process; the signal may land on any thread - iterate all threads to check for expirations
    uint64_t next_deadline = ~0ull;
    tsrm_mutex_lock(datadog_threads_mutex);
    void *TSRMLS_CACHE;
    ZEND_HASH_FOREACH_PTR(&datadog_tls_bases, TSRMLS_CACHE) {
#endif
    // On Linux the signal gets delivered to the thread that set the timer, so we don't need to iterate all threads
    uint64_t deadline = DDTRACE_G(capture_deadline_ns);
    if (deadline) {
        if (!now_ns) {
            struct timespec now;
            clock_gettime(CLOCK_THREAD_CPUTIME_ID, &now);
            now_ns = (uint64_t)now.tv_sec * 1000000000ULL + (uint64_t)now.tv_nsec;
        }
        if (now_ns >= deadline) {
            if (!DDTRACE_G(debugger_capture_timed_out)) {
                DDTRACE_G(debugger_capture_abort_reason) = DD_CAPTURE_ABORT_TIMEOUT;
            }
            DDTRACE_G(debugger_capture_timed_out) = 1;
        }
#if !defined(__linux__) && defined(ZTS)
        else {
            next_deadline = MIN(deadline, next_deadline);
        }
#endif
    }
#if !defined(__linux__) && defined(ZTS)
    } ZEND_HASH_FOREACH_END();
    if (next_deadline != ~0ull) { // re-arm the timer, for ZTS concurrency
        uint64_t usec = (next_deadline - now_ns) / 1000ull;
        struct itimerval it = {
            .it_value    = { .tv_sec = usec / 1000000, .tv_usec = usec % 1000000 },
            .it_interval = { 0, 0 },
        };
        setitimer(ITIMER_VIRTUAL, &it, NULL);
    }
    tsrm_mutex_unlock(datadog_threads_mutex);
#endif
}
#else
#include <windows.h>

static void CALLBACK dd_timeout_callback(PVOID param, BOOLEAN fired) {
    UNUSED(fired);
    volatile sig_atomic_t **flags = (volatile sig_atomic_t **)param;
    if (!*flags[0]) {
        *flags[1] = DD_CAPTURE_ABORT_TIMEOUT;
    }
    *flags[0] = 1;
}

void dd_start_debugger_timeout(void) {
    zend_long ms = get_global_DD_DYNAMIC_INSTRUMENTATION_CAPTURE_TIMEOUT_MS();
    if (ms <= 0) {
        return;
    }
    if (DDTRACE_G(capture_timer_handle)) {
        LOG(WARN, "Starting debugger timeout when it was already active. Last timeout was not stopped properly?");
    }
    DDTRACE_G(debugger_capture_timed_out) = 0;
    DDTRACE_G(debugger_capture_abort_reason) = DD_CAPTURE_ABORT_NONE;
    DDTRACE_G(capture_timeout_flags)[0] = &DDTRACE_G(debugger_capture_timed_out);
    DDTRACE_G(capture_timeout_flags)[1] = &DDTRACE_G(debugger_capture_abort_reason);
    HANDLE timer = NULL;
    if (CreateTimerQueueTimer(&timer, NULL, dd_timeout_callback,
                              (PVOID)DDTRACE_G(capture_timeout_flags),
                              (DWORD)ms, 0, WT_EXECUTEONLYONCE)) {
        DDTRACE_G(capture_timer_handle) = timer;
    }
}

void dd_stop_debugger_timeout(void) {
    if (DDTRACE_G(capture_timer_handle)) {
        DeleteTimerQueueTimer(NULL, DDTRACE_G(capture_timer_handle), INVALID_HANDLE_VALUE);
        DDTRACE_G(capture_timer_handle) = NULL;
    }
    DDTRACE_G(debugger_capture_timed_out) = 0;
}
#endif

struct eval_ctx {
    zend_execute_data *frame;
    zend_arena *arena;
    zval *retval; // NULL at a line, which has no @return, @duration or @exception
    const ddog_CaptureConfiguration *config;
};

static void clean_ctx(struct eval_ctx *ctx) {
    if (ctx->arena) {
        zend_arena *arena = ctx->arena;
        do {
            zend_arena *prev = arena->prev;
#ifdef ZEND_TRACK_ARENA_ALLOC
            for (zval **ptr = (zval **)arena->ptrs; ptr < (zval **)arena->ptr; ++ptr)
            {
                zval *cur = *ptr;
#else
            for (zval *cur = (zval *)((char *)arena + ZEND_MM_ALIGNED_SIZE(sizeof(zend_arena))); cur < (zval *)arena->ptr; ++cur)
            {
#endif
                zval_ptr_dtor(cur);
            }
            arena = prev;
        } while (arena);
        zend_arena_destroy(ctx->arena);
    }
}

static ddog_ConditionEvaluationResult dd_eval_condition(const ddog_ProbeCondition *condition, zend_execute_data *frame, zval *retval) {
    ddog_CaptureConfiguration config = ddog_capture_defaults();
    struct eval_ctx ctx = {
        .frame = frame,
        .arena = NULL,
        .retval = retval,
        .config = &config,
    };
    ddog_ConditionEvaluationResult result = ddog_evaluate_condition(condition, &ctx);
    clean_ctx(&ctx);
    return result;
}

static ddog_ValueEvaluationResult dd_eval_value(const ddog_ProbeValue *value, zend_execute_data *frame, zval *retval) {
    ddog_CaptureConfiguration config = ddog_capture_defaults();
    struct eval_ctx ctx = {
        .frame = frame,
        .arena = NULL,
        .retval = retval,
        .config = &config,
    };
    ddog_ValueEvaluationResult result = ddog_evaluate_value(value, &ctx);
    clean_ctx(&ctx);
    return result;
}

static zend_string *dd_eval_string(const ddog_DslString *string, const ddog_CaptureConfiguration *config, zend_execute_data *frame, zval *retval, ddog_Vec_SnapshotEvaluationError **error) {
    struct eval_ctx ctx = {
        .frame = frame,
        .arena = NULL,
        .retval = retval,
        .config = config,
    };
    ddog_VoidCollection bytes = ddog_evaluate_unmanaged_string(string, &ctx, error);
    zend_string *str = zend_string_init(bytes.elements, bytes.count, 0);
    (bytes.free)(bytes); // parens for windows to be happy in debug mode
    clean_ctx(&ctx);
    return str;
}

static zval *dd_persist_eval_arena(struct eval_ctx *eval_ctx, zval *zv) {
    if (!eval_ctx->arena) {
        eval_ctx->arena = zend_arena_create(4096);
    }
    zval *zvp = zend_arena_alloc(&eval_ctx->arena, sizeof(zval));
    ZVAL_COPY_VALUE(zvp, zv);
    return zvp;
}

static ddog_CharSlice dd_persist_str_eval_arena(struct eval_ctx *eval_ctx, zend_string *str) {
    zval zv;
    ZVAL_STR(&zv, str);
    if (Z_REFCOUNTED(zv)) {
        if (Z_REFCOUNT(zv) == 1) {
            dd_persist_eval_arena(eval_ctx, &zv);
        } else {
            Z_DELREF(zv);
        }
    }
    return dd_zend_string_to_CharSlice(Z_STR(zv));
}

// Accounts for bytes about to be added to the current snapshot; aborts the capture once it grew too large.
void ddtrace_increase_capture_size(size_t bytes) {
    DDTRACE_G(debugger_capture_arena).captured_size += bytes;
    if (UNEXPECTED(DDTRACE_G(debugger_capture_arena).captured_size > DD_MAX_CAPTURE_SIZE)) {
        // Reuse the timeout flag: every capture loop already bails out on it. Only record the reason
        // if nothing aborted the capture yet, so a size overshoot after an earlier CPU timeout doesn't
        // overwrite the real reason.
        if (!DDTRACE_G(debugger_capture_timed_out)) {
            DDTRACE_G(debugger_capture_abort_reason) = DD_CAPTURE_ABORT_SIZE;
        }
        DDTRACE_G(debugger_capture_timed_out) = 1;
    }
}

typedef struct {
    ddtrace_span_data *span;
} dd_span_probe_dynamic;

typedef struct {
    ddog_Probe probe;
    bool removed;
    zend_string *function;
    zend_string *scope;
    zend_string *file;
    zend_string *probe_id;
    /* Line probes only: one line hook per where.lines entry, each holding a reference, plus the one active_live_debugger_line_probes holds. */
    uint32_t refs;
    uint32_t line_hook_count;
    zend_long *line_hook_ids;
} dd_probe_def;

/* The auxiliary of one line hook: a where.lines entry of its probe. */
typedef struct {
    dd_probe_def *def;
    uint32_t from;
    uint32_t till;
    bool at_begin; /* work happens before the first line */
    bool at_end;   /* work happens after the last line, or when control leaves the range */
} dd_line_probe_entry;

static bool dd_probe_file_mismatch(dd_probe_def *def, zend_execute_data *execute_data) {
    return def->file && (!execute_data->func->op_array.filename || !zai_hook_match_filepath(execute_data->func->op_array.filename, def->file));
}

static void dd_probe_dtor(void *data) {
    dd_probe_def *def = data;
    // Frees the probe's FFI-owned allocations (tags + span-decoration/log).
    ddog_drop_probe(def->probe);
    if (def->file) {
        zend_string_release(def->file);
    }
    if (def->scope) {
        zend_string_release(def->scope);
    }
    if (def->function) {
        zend_string_release(def->function);
    }
    if (def->line_hook_ids) {
        efree(def->line_hook_ids);
    }
    zend_string_release(def->probe_id);
    efree(def);
}

static void dd_probe_def_release(dd_probe_def *def) {
    if (!--def->refs) {
        dd_probe_dtor(def);
    }
}

static void dd_line_probe_entry_free(void *data) {
    dd_line_probe_entry *entry = data;
    dd_probe_def_release(entry->def);
    efree(entry);
}

static void dd_line_probe_table_dtor(zval *zv) {
    dd_probe_def_release(Z_PTR_P(zv));
}

static void dd_probe_send_status(dd_probe_def *def) {
    ddog_send_debugger_diagnostics(DATADOG_G(remote_config_state), &DATADOG_G(sidecar), datadog_sidecar_instance_id, &def->probe, ddtrace_nanoseconds_realtime() / 1000000);
}

// Sets the fields only; callers decide when to publish, as the goto error path in dd_init_live_debugger_probe does.
static void dd_probe_set_error(dd_probe_def *def, ddog_CharSlice msg, ddog_CharSlice exception) {
    def->probe.status = DDOG_PROBE_STATUS_ERROR;
    def->probe.status_msg = msg;
    def->probe.status_exception = exception;
}

static void dd_probe_resolved(void *data, bool found) {
    dd_probe_def *def = data;
    if (found) {
        def->probe.status = DDOG_PROBE_STATUS_INSTALLED;
    } else {
        dd_probe_set_error(def, DDOG_CHARSLICE_C("Method does not exist on the given class"), DDOG_CHARSLICE_C("METHOD_NOT_FOUND"));
    }
    dd_probe_send_status(def);
}

static void dd_probe_def_init(const ddog_Probe *probe, dd_probe_def *def) {
    def->probe = *probe;
    def->probe_id = dd_CharSlice_to_zend_string(probe->id);
    def->file = NULL;
    def->function = NULL;
    def->scope = NULL;
    def->removed = false;
    def->refs = 1;
    def->line_hook_count = 0;
    def->line_hook_ids = NULL;
}

static int64_t dd_init_live_debugger_probe(const ddog_Probe *probe, dd_probe_def *def, zai_hook_begin begin, zai_hook_end end, void (*def_dtor)(void *), size_t dynamic) {
    dd_probe_def_init(probe, def);

    const ddog_ProbeTarget *target = &probe->target;
    if (target->type_name.len) {
        if (!ddog_type_can_be_instrumented(DATADOG_G(remote_config_state), target->type_name)) {
            def->probe.status = DDOG_PROBE_STATUS_BLOCKED;
            goto error;
        }

        def->scope = dd_CharSlice_to_zend_string(target->type_name);
    }
    if (target->method_name.len) {
        def->function = dd_CharSlice_to_zend_string(target->method_name);
    } else if (target->source_file.len) {
        def->file = dd_CharSlice_to_zend_string(target->source_file);
    } else {
        def->probe.status = DDOG_PROBE_STATUS_ERROR;
        def->probe.status_msg = DDOG_CHARSLICE_C("Target is not supported");
        def->probe.status_exception = DDOG_CHARSLICE_C("UNSUPPORTED_TARGET");
        goto error;
    }

    zai_str scope = ZAI_STR_EMPTY, function = ZAI_STR_EMPTY;
    if (def->scope) {
        scope = (zai_str) ZAI_STR_FROM_ZSTR(def->scope);
    }
    if (def->function) {
        function = (zai_str) ZAI_STR_FROM_ZSTR(def->function);
    }
    zend_long id = zai_hook_install(
            scope,
            function,
            begin,
            end,
            ZAI_HOOK_AUX_RESOLVED(def, def_dtor, dd_probe_resolved),
            dynamic);

    if (id < 0) {
        dd_probe_set_error(def, DDOG_CHARSLICE_C("Method does not exist on the given class"), DDOG_CHARSLICE_C("METHOD_NOT_FOUND"));
error:
        dd_probe_send_status(def);
        def_dtor(def);
        return 0;
    }

    if (def->probe.status != DDOG_PROBE_STATUS_INSTALLED) {
        def->probe.status = DDOG_PROBE_STATUS_RECEIVED;
        dd_probe_send_status(def);
    }

    zend_hash_index_add_new_ptr(&DDTRACE_G(active_live_debugger_hooks), id, def);
    return id;
}

static void dd_probe_mark_active(dd_probe_def *def) {
    if (def->probe.status != DDOG_PROBE_STATUS_EMITTING) {
        def->probe.status = DDOG_PROBE_STATUS_EMITTING;
        dd_probe_send_status(def);
    }
}

static bool dd_span_probe_begin(zend_ulong invocation, zend_execute_data *execute_data, void *auxiliary, void *dynamic) {
    dd_probe_def *def = auxiliary;
    dd_span_probe_dynamic *dyn = dynamic;

    if (dd_probe_file_mismatch(def, execute_data)) {
        dyn->span = NULL;
        return true;
    }

    dd_probe_mark_active(def);

    bool new_span;
    dyn->span = ddtrace_alloc_execute_data_span_ex(invocation, execute_data, &new_span);

    zval garbage;
    ZVAL_COPY_VALUE(&garbage, &dyn->span->property_resource);
    ZVAL_COPY_VALUE(&dyn->span->property_resource, &dyn->span->property_name);
    ZVAL_STRING(&dyn->span->property_name, "dd.dynamic.span");
    zval_ptr_dtor(&garbage);

    zval probe_id;
    ZVAL_STR_COPY(&probe_id, def->probe_id);
    zend_hash_str_update(ddtrace_property_array(&dyn->span->property_attributes), ZEND_STRL("debugger.probeid"), &probe_id);

    if (new_span) {
        ddtrace_observe_opened_span(dyn->span);
    }

    return true;
}

static void dd_span_probe_end(zend_ulong invocation, zend_execute_data *execute_data, zval *retval, void *auxiliary, void *dynamic) {
    dd_span_probe_dynamic *dyn = dynamic;

    UNUSED(retval, auxiliary);

    if (dyn->span) {
        ddtrace_uhook_line_close_frame(execute_data);
        dd_trace_stop_span_time(dyn->span);
        ddtrace_clear_execute_data_span(invocation, true);
    }
}

static int64_t dd_set_span_probe(const ddog_Probe *probe) {
    dd_probe_def *def = emalloc(sizeof(*def));
    return dd_init_live_debugger_probe(probe, def, dd_span_probe_begin, dd_span_probe_end, dd_probe_dtor, sizeof(dd_span_probe_dynamic));
}

static void dd_submit_probe_eval_error_snapshot(const ddog_Probe *probe, ddog_Vec_SnapshotEvaluationError *error) {
    zend_string *service_name = ddtrace_active_service_name();
    ddog_DebuggerPayload *snapshot = ddog_evaluation_error_snapshot(probe,
                                                                    (ddog_CharSlice){ .ptr = ZSTR_VAL(service_name), .len = ZSTR_LEN(service_name) },
                                                                    DDOG_CHARSLICE_C("php"),
                                                                    error,
                                                                    ddtrace_nanoseconds_realtime() / 1000000);
    ddtrace_sidecar_send_debugger_datum(snapshot);
    zend_string_release(service_name);
}

// retval is NULL at a line, where @return, @duration and @exception do not exist.
static void dd_span_decoration_apply(dd_probe_def *def, zend_execute_data *execute_data, zval *retval) {
    ddtrace_span_data *span = ddtrace_active_span();
    if (!span || def->removed) {
        return;
    }
    if (dd_probe_file_mismatch(def, execute_data)) {
        return;
    }

    dd_probe_mark_active(def);
    dd_start_debugger_timeout();

    if (def->probe.probe.span_decoration.target == DDOG_SPAN_PROBE_TARGET_ROOT) {
        span = &span->stack->root_span->span;
    }
    zend_array *attributes = ddtrace_property_array(&span->property_attributes);

    bool condition_result = true;
    const ddog_ProbeCondition *const *condition = def->probe.probe.span_decoration.conditions;
    for (uintptr_t i = 0; i < def->probe.probe.span_decoration.span_tags_num; ++i) {
        if (UNEXPECTED(DDTRACE_G(debugger_capture_timed_out))) {
            break;
        }
        const ddog_SpanProbeTag *spanTag = def->probe.probe.span_decoration.span_tags + i;
        if (spanTag->next_condition) {
            ddog_ConditionEvaluationResult result = dd_eval_condition(*(condition++), execute_data, retval);
            if (result.tag == DDOG_CONDITION_EVALUATION_RESULT_ERROR) {
                dd_submit_probe_eval_error_snapshot(&def->probe, result.error);
                condition_result = false;
            } else {
                condition_result = result.tag == DDOG_CONDITION_EVALUATION_RESULT_SUCCESS;
            }
        }
        if (condition_result) {
            zval zv;
            ddog_Vec_SnapshotEvaluationError *error;
            ddog_CaptureConfiguration config_defaults = ddog_capture_defaults();
            ZVAL_STR(&zv, dd_eval_string(spanTag->tag.value, &config_defaults, execute_data, retval, &error));
            // As a $meta write, so aliased keys (resource.name, service.name, ...) set the span property.
            zend_string *name = zend_string_init(spanTag->tag.name.ptr, spanTag->tag.name.len, 0);
            ddtrace_span_write_meta(span, name, &zv, false);
            zend_string_release(name);
            zval_ptr_dtor(&zv);

            zend_string *tag = zend_strpprintf(0, "_dd.di.%.*s.probe_id", (int)spanTag->tag.name.len, spanTag->tag.name.ptr);
            ZVAL_STR_COPY(&zv, def->probe_id);
            zend_hash_update(attributes, tag, &zv);
            zend_string_release(tag);

            if (error) {
                ddog_CharSlice msg = ddog_evaluation_error_first_msg(error);

                tag = zend_strpprintf(0, "_dd.di.%.*s.evaluation_error", (int)spanTag->tag.name.len, spanTag->tag.name.ptr);
                ZVAL_STR(&zv, dd_CharSlice_to_zend_string(msg));
                zend_hash_update(attributes, tag, &zv);
                zend_string_release(tag);

                ddog_evaluation_error_drop(error);
            }
        }
    }
    dd_stop_debugger_timeout();
}

static void dd_span_decoration_end(zend_ulong invocation, zend_execute_data *execute_data, zval *retval, void *auxiliary, void *dynamic) {
    UNUSED(invocation, dynamic);
    dd_span_decoration_apply(auxiliary, execute_data, retval);
}

static bool dd_span_decoration_begin(zend_ulong invocation, zend_execute_data *execute_data, void *auxiliary, void *dynamic) {
    zval retval;
    ZVAL_NULL(&retval);
    dd_span_decoration_end(invocation, execute_data, &retval, auxiliary, dynamic);
    return true;
}

static int64_t dd_set_span_decoration(const ddog_Probe *probe) {
    dd_probe_def *def = emalloc(sizeof(*def));

    zai_hook_begin begin = NULL;
    zai_hook_end end = NULL;
    if (probe->target.in_body_location == DDOG_IN_BODY_LOCATION_START) {
        begin = dd_span_decoration_begin;
    } else {
        end = dd_span_decoration_end;
    }
    return dd_init_live_debugger_probe(probe, def, begin, end, dd_probe_dtor, 0);
}

typedef struct {
    dd_probe_def parent;
    const ddog_MaybeShmLimiter *limiter;
} dd_log_probe_def;

typedef struct {
    bool rejected;
    ddog_DebuggerPayload *payload;
    zend_string *service;
    dd_capture_arena capture_arena;
} dd_log_probe_dyn;

static bool dd_log_probe_eval_condition(dd_log_probe_def *def, zend_execute_data *execute_data, zval *retval) {
    if (dd_probe_file_mismatch(&def->parent, execute_data)) {
        return false;
    }

    ddog_ConditionEvaluationResult condition = dd_eval_condition(def->parent.probe.probe.log.when, execute_data, retval);
    switch (condition.tag) {
        case DDOG_CONDITION_EVALUATION_RESULT_SUCCESS:
            return ddog_shm_limiter_inc(def->limiter, def->parent.probe.probe.log.sampling_snapshots_per_second) && ddog_global_log_probe_limiter_inc(DATADOG_G(remote_config_state));
        case DDOG_CONDITION_EVALUATION_RESULT_ERROR:
            dd_submit_probe_eval_error_snapshot(&def->parent.probe, condition.error);
            break;
        case DDOG_CONDITION_EVALUATION_RESULT_FAILURE:
            break;
    }
    return false;
}

static void dd_log_probe_ensure_payload(dd_log_probe_dyn *dyn, dd_log_probe_def *def, ddog_CharSlice *msg) {
    if (dyn->payload) {
        ddog_update_payload_message(dyn->payload, *msg);
    } else {
        dyn->service = ddtrace_active_service_name();
        dyn->payload = ddog_create_log_probe_snapshot(
            &def->parent.probe,
            msg,
            dd_zend_string_to_CharSlice(dyn->service),
            DDOG_CHARSLICE_C("php"),
            ddtrace_nanoseconds_realtime() / 1000000,
            dd_zend_string_to_CharSlice(datadog_process_tags_get_serialized()));
    }
}

static void dd_log_probe_capture_snapshot(ddog_DebuggerCapture *capture, dd_log_probe_def *def, zend_execute_data *execute_data) {
    if (!dd_uhook_frame_is_live(execute_data)) {
        return;
    }
    const ddog_CaptureConfiguration *capture_config = def->parent.probe.probe.log.capture;
    HashTable *symbol_table = dd_uhook_symbol_table(execute_data);
    if (symbol_table) {
        // File scope shares the global symbol table; leave out $_SERVER and the other superglobals.
        bool global_scope = symbol_table == &EG(symbol_table);
        zend_string *symbol;
        zval *variable;
        ZEND_HASH_FOREACH_STR_KEY_VAL_IND(symbol_table, symbol, variable) {
            if (UNEXPECTED(DDTRACE_G(debugger_capture_timed_out))) {
                break;
            }
            if (symbol && !(global_scope && zend_hash_exists(CG(auto_globals), symbol))) {
                struct ddog_CaptureValue capture_value = {0};
                ddog_CharSlice name_slice = dd_zend_string_to_CharSlice(symbol);
                ddtrace_snapshot_redacted_name(&capture_value, name_slice);
                ddtrace_create_capture_value(variable, &capture_value, capture_config, capture_config->max_reference_depth);
                ddog_FieldType type = EX_VAR_NUM(0) <= variable && variable < EX_VAR_NUM(EX(func)->op_array.num_args) ? DDOG_FIELD_TYPE_ARG : DDOG_FIELD_TYPE_LOCAL;
                ddog_snapshot_add_field(capture, type, name_slice, capture_value);
            }
        } ZEND_HASH_FOREACH_END();
    } else if (!ZEND_USER_CODE(EX(func)->type) && EX(func)->internal_function.arg_info) {
        // zend_rebuild_symbol_table() skips internal frames, so read the passed arguments directly
        uint32_t num_args = MIN(EX_NUM_ARGS(), EX(func)->internal_function.num_args);
        for (uintptr_t i = 0; i < num_args; ++i) {
            if (UNEXPECTED(DDTRACE_G(debugger_capture_timed_out))) {
                break;
            }
            ddog_CharSlice name_slice = ddtrace_arg_name(EX(func), i);
            struct ddog_CaptureValue capture_value = {0};
            ddtrace_snapshot_redacted_name(&capture_value, name_slice);
            ddtrace_create_capture_value(EX_VAR_NUM(i), &capture_value, capture_config, capture_config->max_reference_depth);
            ddog_snapshot_add_field(capture, DDOG_FIELD_TYPE_ARG, name_slice, capture_value);
        }
    }
    if (hasThis()) {
        struct ddog_CaptureValue capture_value = {0};
        ddtrace_create_capture_value(getThis(), &capture_value, capture_config, capture_config->max_reference_depth);
        ddog_snapshot_add_field(capture, DDOG_FIELD_TYPE_ARG, DDOG_CHARSLICE_C("this"), capture_value);
    }
}

static void dd_probe_capture_stack(ddog_DebuggerPayload *payload, zend_execute_data *execute_data) {
    int remaining_depth = 128;
    zend_execute_data *call = execute_data;
#if PHP_VERSION_ID >= 80400
    zend_execute_data *last_call = NULL;
#endif
    while (call && --remaining_depth > 0 && EXPECTED(!DDTRACE_G(debugger_capture_timed_out))) {
        if (UNEXPECTED(!call->func)) {
            /* This is the fake frame inserted for nested generators. Normally,
             * this frame is preceded by the actual generator frame and then
             * replaced by zend_generator_check_placeholder_frame() below.
             * However, the frame is popped before cleaning the stack frame,
             * which is observable by destructors. */
            call = zend_generator_check_placeholder_frame(call);
        }

        zend_execute_data *prev = call->prev_execute_data;
        ddog_CharSlice filename = DDOG_CHARSLICE_C_BARE("[internal function]");
        ddog_CharSlice type_name = DDOG_CHARSLICE_C_BARE("");
        uint32_t lineno = 0;

#if PHP_VERSION_ID >= 80400
        if (dd_uhook_frame_is_live(call) && ZEND_USER_CODE(call->func->type)) {
            /* For frameless calls we add an additional frame for the call itself. */
            const zend_op *opline = call->opline;
            if (!ZEND_OP_IS_FRAMELESS_ICALL(opline->opcode)) {
                goto not_frameless_call;
            }
            int num_args = ZEND_FLF_NUM_ARGS(opline->opcode);
            /* Check if any args were already freed. Skip the frame in that case. */
            if (num_args >= 1) {
                zval *arg = zend_get_zval_ptr(opline, opline->op1_type, &opline->op1, call);
                if (Z_TYPE_P(arg) == IS_UNDEF) goto not_frameless_call;
            }
            if (num_args >= 2) {
                zval *arg = zend_get_zval_ptr(opline, opline->op2_type, &opline->op2, call);
                if (Z_TYPE_P(arg) == IS_UNDEF) goto not_frameless_call;
            }
            if (num_args >= 3) {
                const zend_op *op_data = opline + 1;
                zval *arg = zend_get_zval_ptr(op_data, op_data->op1_type, &op_data->op1, call);
                if (Z_TYPE_P(arg) == IS_UNDEF) goto not_frameless_call;
            }
            zend_function *func = ZEND_FLF_FUNC(opline);
            if (last_call && last_call->func == func) {
                goto not_frameless_call;
            }

            zend_string *name = func->common.function_name;
            ddog_snapshot_push_stack_frame(payload, filename, dd_zend_string_to_CharSlice(name), type_name, 0);
        }
        not_frameless_call: ;
#endif

        if (call->func && ZEND_USER_CODE(call->func->common.type)) {
            filename = dd_zend_string_to_CharSlice(call->func->op_array.filename);
            if (call->opline->opcode == ZEND_HANDLE_EXCEPTION) {
                if (EG(opline_before_exception)) {
                    lineno = EG(opline_before_exception)->lineno;
                } else {
                    lineno = call->func->op_array.line_end;
                }
            } else {
                lineno = call->opline->lineno;
            }
        }

        ddog_CharSlice function_name;
        if (call->func && call->func->common.function_name) {
            function_name = dd_zend_string_to_CharSlice(call->func->common.function_name);

            if (call->func->common.scope) {
                type_name = dd_zend_string_to_CharSlice(call->func->common.scope->name);
            }
        } else {
            if (prev && prev->func && ZEND_USER_CODE(prev->func->common.type) && prev->opline->opcode == ZEND_INCLUDE_OR_EVAL) {
                switch (prev->opline->extended_value) {
                    case ZEND_EVAL:
                        function_name = dd_zend_string_to_CharSlice(ZSTR_KNOWN(ZEND_STR_EVAL));
                        break;
                    case ZEND_INCLUDE:
                        function_name = dd_zend_string_to_CharSlice(ZSTR_KNOWN(ZEND_STR_INCLUDE));
                        break;
                    case ZEND_REQUIRE:
                        function_name = dd_zend_string_to_CharSlice(ZSTR_KNOWN(ZEND_STR_REQUIRE));
                        break;
                    case ZEND_INCLUDE_ONCE:
                        function_name = dd_zend_string_to_CharSlice(ZSTR_KNOWN(ZEND_STR_INCLUDE_ONCE));
                        break;
                    case ZEND_REQUIRE_ONCE:
                        function_name = dd_zend_string_to_CharSlice(ZSTR_KNOWN(ZEND_STR_REQUIRE_ONCE));
                        break;
                    default:
                        goto next_frame;
                }
            } else {
                function_name = DDOG_CHARSLICE_C("");
            }
        }

        ddog_snapshot_push_stack_frame(payload, filename, function_name, type_name, lineno);

        next_frame: ;
#if PHP_VERSION_ID >= 80400
        last_call = call;
#endif
        call = prev;
    }
}

static void dd_log_probe_add_capture_fields(ddog_DebuggerCapture *capture, dd_log_probe_def *def, zend_execute_data *execute_data, zval *retval) {
    struct eval_ctx ctx = {
        .frame = execute_data,
        .arena = NULL,
        .retval = retval,
    };

    uintptr_t num = def->parent.probe.probe.log.capture_expressions_num;
    const ddog_CaptureExpression *exprs = def->parent.probe.probe.log.capture_expressions;
    for (uintptr_t i = 0; i < num; i++) {
        if (UNEXPECTED(DDTRACE_G(debugger_capture_timed_out))) {
            break;
        }
        ctx.config = exprs[i].capture;
        ddog_ValueEvaluationResult result = ddog_evaluate_value(exprs[i].expr, &ctx);

        if (result.tag == DDOG_VALUE_EVALUATION_RESULT_ERROR) {
            ddog_evaluation_error_drop(result.error);
            continue;
        }

        ddog_IntermediateValue iv = ddog_evaluated_value_get(result.success);
        ddog_CaptureValue capture_value = {0};
        switch (iv.tag) {
            case DDOG_INTERMEDIATE_VALUE_REFERENCED:
                ddtrace_create_capture_value((zval *)iv.referenced, &capture_value, exprs[i].capture, exprs[i].capture->max_reference_depth);
                break;
            case DDOG_INTERMEDIATE_VALUE_STRING: {
                capture_value.type = DDOG_CHARSLICE_C("string");
                ddog_CharSlice str = ddtrace_capture_bound_charslice(iv.string, exprs[i].capture->max_length);
                char *buf = zend_arena_alloc(&DDTRACE_G(debugger_capture_arena).arena, str.len);
                memcpy(buf, str.ptr, str.len);
                capture_value.value = (ddog_CharSlice){ .ptr = buf, .len = str.len };
                ddtrace_increase_capture_size(str.len);
                break;
            }
            case DDOG_INTERMEDIATE_VALUE_NUMBER: {
                capture_value.type = DDOG_CHARSLICE_C("double");
                char *buf = zend_arena_alloc(&DDTRACE_G(debugger_capture_arena).arena, 32);
                int len = snprintf(buf, 32, "%g", iv.number);
                capture_value.value = (ddog_CharSlice){ .ptr = buf, .len = len };
                break;
            }
            case DDOG_INTERMEDIATE_VALUE_BOOL:
                capture_value.type = DDOG_CHARSLICE_C("bool");
                capture_value.value = iv.bool_ ? DDOG_CHARSLICE_C("true") : DDOG_CHARSLICE_C("false");
                break;
            case DDOG_INTERMEDIATE_VALUE_NULL:
            default:
                capture_value.type = DDOG_CHARSLICE_C("null");
                capture_value.is_null = true;
                break;
        }
        ddog_evaluated_value_drop(result.success);
        ddog_snapshot_add_capture_fields(capture, exprs[i].name, capture_value);
    }

    clean_ctx(&ctx);
}

// Drops a snapshot begun at entry whose probe was removed before its exit.
static void dd_log_probe_discard(dd_log_probe_dyn *dyn) {
    if (dyn->payload) {
        ddog_drop_debugger_payload(dyn->payload);
        zend_string_release(dyn->service);
        if (dyn->capture_arena.arena) {
            dd_free_capture_ephemerals(dyn->capture_arena.ephemerals);
            zend_arena_destroy(dyn->capture_arena.arena);
        }
    }
}

// Evaluates the message template into the payload, creating the payload if needed. The returned message must outlive the send.
static zend_string *dd_log_probe_message(dd_log_probe_dyn *dyn, dd_log_probe_def *def, zend_execute_data *execute_data, zval *retval) {
    ddog_Vec_SnapshotEvaluationError *errors;
    zend_string *result = dd_eval_string(def->parent.probe.probe.log.segments, def->parent.probe.probe.log.capture, execute_data, retval, &errors);
    if (errors) {
        dd_submit_probe_eval_error_snapshot(&def->parent.probe, errors);
    }
    ddog_CharSlice result_msg = dd_zend_string_to_CharSlice(result);
    dd_log_probe_ensure_payload(dyn, def, &result_msg);
    return result;
}

// Sends the payload, then frees the capture arena and the strings it borrowed.
static void dd_log_probe_send(dd_log_probe_dyn *dyn, zend_string *message) {
    ddtrace_sidecar_send_debugger_datum(dyn->payload);
    if (DDTRACE_G(debugger_capture_arena).arena) {
        dd_free_capture_ephemerals(DDTRACE_G(debugger_capture_arena).ephemerals);
        zend_arena_destroy(DDTRACE_G(debugger_capture_arena).arena);
        DDTRACE_G(debugger_capture_arena) = (dd_capture_arena){0};
    }
    zend_string_release(message);
    zend_string_release(dyn->service);
}

static void dd_log_probe_end(zend_ulong invocation, zend_execute_data *execute_data, zval *retval, void *auxiliary, void *dynamic) {
    dd_log_probe_dyn *dyn = dynamic;
    dd_log_probe_def *def = auxiliary;
    UNUSED(invocation);

    if (dyn->rejected) {
        return;
    }

    if (def->parent.removed) {
        dd_log_probe_discard(dyn);
        return;
    }

    dd_start_debugger_timeout();

    if (def->parent.probe.evaluate_at == DDOG_EVALUATE_AT_EXIT && !dd_log_probe_eval_condition(def, execute_data, retval)) {
        dd_stop_debugger_timeout();
        return;
    }

    zend_string *result = dd_log_probe_message(dyn, def, execute_data, retval);

    bool capture_snapshot = def->parent.probe.probe.log.capture_snapshot;
    bool capture_fields = def->parent.probe.evaluate_at == DDOG_EVALUATE_AT_EXIT && def->parent.probe.probe.log.capture_expressions_num > 0;

    bool already_snapshotted = dyn->capture_arena.arena;
    if (already_snapshotted) {
        DDTRACE_G(debugger_capture_arena) = dyn->capture_arena;
    }
    if (capture_snapshot || capture_fields) {
        if (!DDTRACE_G(debugger_capture_arena).arena) {
            DDTRACE_G(debugger_capture_arena) = (dd_capture_arena){.arena = zend_arena_create(65536), .ephemerals = NULL};
        }
        ddog_DebuggerCapture *capture = ddog_snapshot_exit(dyn->payload);
        if (capture_snapshot) {
            if (!already_snapshotted) {
                dd_probe_capture_stack(dyn->payload, execute_data);
            }
            dd_log_probe_capture_snapshot(capture, def, execute_data);
            const ddog_CaptureConfiguration *capture_config = def->parent.probe.probe.log.capture;
            ddog_CaptureValue capture_value = {0};
            ddtrace_create_capture_value(retval, &capture_value, capture_config, capture_config->max_reference_depth);
            ddog_snapshot_add_field(capture, DDOG_FIELD_TYPE_ARG, DDOG_CHARSLICE_C("@return"), capture_value);

            // If an exception was thrown during the probed function, include it as throwable.
            zend_object *ex = EG(exception);
            if (ex) {
                zend_string *ex_msg = zai_exception_message(ex);
                ddog_snapshot_set_throwable(capture,
                    (ddog_CharSlice){ .ptr = ZSTR_VAL(ex->ce->name), .len = ZSTR_LEN(ex->ce->name) },
                    dd_zend_string_to_CharSlice(ex_msg));

                zval *ex_trace = zai_exception_read_property(ex, ZSTR_KNOWN(ZEND_STR_TRACE));
                if (ex_trace && Z_TYPE_P(ex_trace) == IS_ARRAY) {
                    zval *frame;
                    ZEND_HASH_FOREACH_VAL(Z_ARR_P(ex_trace), frame) {
                        if (Z_TYPE_P(frame) != IS_ARRAY) {
                            continue;
                        }
                        ddog_CharSlice file = DDOG_CHARSLICE_C(""), func = DDOG_CHARSLICE_C("");
                        zend_long line = 0;
                        zval *zv;
                        if ((zv = zend_hash_find(Z_ARR_P(frame), ZSTR_KNOWN(ZEND_STR_FILE))) && Z_TYPE_P(zv) == IS_STRING) {
                            file = dd_zend_string_to_CharSlice(Z_STR_P(zv));
                        }
                        if ((zv = zend_hash_find(Z_ARR_P(frame), ZSTR_KNOWN(ZEND_STR_FUNCTION))) && Z_TYPE_P(zv) == IS_STRING) {
                            func = dd_zend_string_to_CharSlice(Z_STR_P(zv));
                        }
                        if ((zv = zend_hash_find(Z_ARR_P(frame), ZSTR_KNOWN(ZEND_STR_LINE))) && Z_TYPE_P(zv) == IS_LONG) {
                            line = Z_LVAL_P(zv);
                        }
                        ddog_snapshot_throwable_add_frame(capture, file, func, line);
                    } ZEND_HASH_FOREACH_END();
                }
            }
        }
        if (capture_fields) {
            dd_log_probe_add_capture_fields(capture, def, execute_data, retval);
        }
    }
    dd_stop_debugger_timeout();
    dd_log_probe_send(dyn, result);
}

static bool dd_log_probe_begin(zend_ulong invocation, zend_execute_data *execute_data, void *auxiliary, void *dynamic) {
    dd_log_probe_dyn *dyn = dynamic;
    dd_log_probe_def *def = auxiliary;
    UNUSED(invocation);

    dd_probe_mark_active(&def->parent);

    zval retval;
    ZVAL_NULL(&retval);

    dd_start_debugger_timeout();

    dyn->payload = NULL;
    dyn->rejected = def->parent.probe.evaluate_at == DDOG_EVALUATE_AT_ENTRY && !dd_log_probe_eval_condition(def, execute_data, &retval);
    dyn->capture_arena = (dd_capture_arena){0};

    if (!dyn->rejected && def->parent.probe.evaluate_at == DDOG_EVALUATE_AT_ENTRY) {
        dd_log_probe_ensure_payload(dyn, def, NULL);
        bool capture_snapshot = def->parent.probe.probe.log.capture_snapshot;
        bool capture_fields = def->parent.probe.probe.log.capture_expressions_num > 0;
        if (capture_snapshot || capture_fields) {
            DDTRACE_G(debugger_capture_arena) = (dd_capture_arena){.arena = zend_arena_create(65536), .ephemerals = NULL};
            ddog_DebuggerCapture *capture = ddog_snapshot_entry(dyn->payload);
            if (capture_snapshot) {
                dd_probe_capture_stack(dyn->payload, execute_data);
                dd_log_probe_capture_snapshot(capture, def, execute_data);
            }
            if (capture_fields) {
                dd_log_probe_add_capture_fields(capture, def, execute_data, &retval);
            }
            dyn->capture_arena = DDTRACE_G(debugger_capture_arena);
            DDTRACE_G(debugger_capture_arena) = (dd_capture_arena){0};
        }
    }

    dd_stop_debugger_timeout();
    return true;
}

static int64_t dd_set_log_probe(const ddog_Probe *probe, const ddog_MaybeShmLimiter *limiter) {
    dd_log_probe_def *def = emalloc(sizeof(*def));
    def->limiter = limiter;
    return dd_init_live_debugger_probe(probe, &def->parent, dd_log_probe_begin, dd_log_probe_end, dd_probe_dtor, sizeof(dd_log_probe_dyn));
}

// retval is NULL at a line, where @return, @duration and @exception do not exist.
static void dd_metric_probe_emit(dd_probe_def *def, zend_execute_data *execute_data, zval *retval) {
    if (def->removed || dd_probe_file_mismatch(def, execute_data)) {
        return;
    }

    dd_probe_mark_active(def);

    ddog_ValueEvaluationResult result = dd_eval_value(def->probe.probe.metric.value, execute_data, retval);
    if (result.tag == DDOG_VALUE_EVALUATION_RESULT_ERROR) {
        dd_submit_probe_eval_error_snapshot(&def->probe, result.error);
        return;
    }

    ddog_CharSlice *name = &def->probe.probe.metric.name;
    zend_string *metric_name = zend_strpprintf(0, "dynamic.instrumentation.metric.probe.%.*s", (int)name->len, name->ptr);

    ddog_IntermediateValue value = ddog_evaluated_value_get(result.success);
    double metric_value = 0;
    switch (value.tag) {
        case DDOG_INTERMEDIATE_VALUE_NULL:
            break;
        case DDOG_INTERMEDIATE_VALUE_STRING: ;
            zend_string *str = dd_CharSlice_to_zend_string(value.string);
            metric_value = zend_strtod(ZSTR_VAL(str), NULL);
            zend_string_release(str);
            break;
        case DDOG_INTERMEDIATE_VALUE_NUMBER:
            metric_value = value.number;
            break;
        case DDOG_INTERMEDIATE_VALUE_BOOL:
            metric_value = value.bool_;
            break;
        case DDOG_INTERMEDIATE_VALUE_REFERENCED:
            metric_value = zval_get_double(value.referenced);
            break;
    }

    switch (def->probe.probe.metric.kind) {
        case DDOG_METRIC_KIND_COUNT:
            datadog_sidecar_dogstatsd_count(metric_name, (zend_long)metric_value, NULL);
            break;
        case DDOG_METRIC_KIND_GAUGE:
            datadog_sidecar_dogstatsd_gauge(metric_name, metric_value, NULL);
            break;
        case DDOG_METRIC_KIND_HISTOGRAM:
            datadog_sidecar_dogstatsd_histogram(metric_name, metric_value, NULL);
            break;
        case DDOG_METRIC_KIND_DISTRIBUTION:
            datadog_sidecar_dogstatsd_distribution(metric_name, metric_value, NULL);
            break;
    }

    ddog_evaluated_value_drop(result.success);
    zend_string_release(metric_name);
}

static void dd_metric_probe_end(zend_ulong invocation, zend_execute_data *execute_data, zval *retval, void *auxiliary, void *dynamic) {
    UNUSED(invocation, dynamic);
    dd_metric_probe_emit(auxiliary, execute_data, retval);
}

static bool dd_metric_probe_begin(zend_ulong invocation, zend_execute_data *execute_data, void *auxiliary, void *dynamic) {
    zval retval;
    ZVAL_NULL(&retval);
    dd_metric_probe_end(invocation, execute_data, &retval, auxiliary, dynamic);
    return true;
}

static int64_t dd_set_metric_probe(const ddog_Probe *probe) {
    dd_probe_def *def = emalloc(sizeof(*def));

    zai_hook_begin begin = NULL;
    zai_hook_end end = NULL;
    if (probe->target.in_body_location == DDOG_IN_BODY_LOCATION_START) {
        begin = dd_metric_probe_begin;
    } else {
        end = dd_metric_probe_end;
    }
    return dd_init_live_debugger_probe(probe, def, begin, end, dd_probe_dtor, 0);
}

static void dd_line_probe_resolved(void *data) {
    dd_probe_def *def = ((dd_line_probe_entry *)data)->def;
    // The first entry to arm reports the probe
    if (def->probe.status == DDOG_PROBE_STATUS_RECEIVED) {
        def->probe.status = DDOG_PROBE_STATUS_INSTALLED;
        dd_probe_send_status(def);
    }
}

static void dd_line_log_capture(dd_log_probe_dyn *dyn, dd_log_probe_def *def, zend_execute_data *execute_data, uint32_t line, bool with_stack) {
    bool capture_snapshot = def->parent.probe.probe.log.capture_snapshot;
    bool capture_fields = def->parent.probe.probe.log.capture_expressions_num > 0;
    if (!capture_snapshot && !capture_fields) {
        return;
    }
    if (!DDTRACE_G(debugger_capture_arena).arena) {
        DDTRACE_G(debugger_capture_arena) = (dd_capture_arena){.arena = zend_arena_create(65536), .ephemerals = NULL};
    }
    ddog_DebuggerCapture *capture = ddog_snapshot_lines(dyn->payload, line);
    if (capture_snapshot) {
        if (with_stack) {
            dd_probe_capture_stack(dyn->payload, execute_data);
        }
        dd_log_probe_capture_snapshot(capture, def, execute_data);
    }
    if (capture_fields) {
        dd_log_probe_add_capture_fields(capture, def, execute_data, NULL);
    }
}

static bool dd_line_log_probe_begin(zai_line_invocation *invocation, zend_execute_data *execute_data, const zend_op *opline, uint32_t line, void *auxiliary, void *dynamic) {
    UNUSED(invocation, opline, line);
    dd_line_probe_entry *entry = auxiliary;
    dd_log_probe_def *def = (dd_log_probe_def *)entry->def;
    dd_log_probe_dyn *dyn = dynamic;

    if (!entry->at_begin) {
        return true; // evaluated after the line
    }

    dd_probe_mark_active(&def->parent);
    dd_start_debugger_timeout();

    if (!dd_log_probe_eval_condition(def, execute_data, NULL)) {
        dd_stop_debugger_timeout();
        return false;
    }

    if (entry->at_end) {
        // A range: capture its first line now and send the snapshot with its last.
        dd_log_probe_ensure_payload(dyn, def, NULL);
        dd_line_log_capture(dyn, def, execute_data, entry->from, true);
        dyn->capture_arena = DDTRACE_G(debugger_capture_arena);
        DDTRACE_G(debugger_capture_arena) = (dd_capture_arena){0};
        dd_stop_debugger_timeout();
        return true;
    }

    zend_string *message = dd_log_probe_message(dyn, def, execute_data, NULL);
    dd_line_log_capture(dyn, def, execute_data, entry->from, true);
    dd_stop_debugger_timeout();
    dd_log_probe_send(dyn, message);
    return false;
}

static void dd_line_log_probe_end(zend_execute_data *execute_data, uint32_t line, void *auxiliary, void *dynamic) {
    UNUSED(line);
    dd_line_probe_entry *entry = auxiliary;
    dd_log_probe_def *def = (dd_log_probe_def *)entry->def;
    dd_log_probe_dyn *dyn = dynamic;

    if (def->parent.removed) {
        dd_log_probe_discard(dyn);
        return;
    }

    if (!entry->at_begin) {
        dd_probe_mark_active(&def->parent);
    }
    dd_start_debugger_timeout();

    // A range already passed its condition at its first line.
    if (!entry->at_begin && !dd_log_probe_eval_condition(def, execute_data, NULL)) {
        dd_stop_debugger_timeout();
        return;
    }

    if (dyn->capture_arena.arena) {
        DDTRACE_G(debugger_capture_arena) = dyn->capture_arena;
    }
    zend_string *message = dd_log_probe_message(dyn, def, execute_data, NULL);
    dd_line_log_capture(dyn, def, execute_data, entry->till, !entry->at_begin);
    dd_stop_debugger_timeout();
    dd_log_probe_send(dyn, message);
}

static bool dd_line_metric_probe_begin(zai_line_invocation *invocation, zend_execute_data *execute_data, const zend_op *opline, uint32_t line, void *auxiliary, void *dynamic) {
    UNUSED(invocation, opline, line, dynamic);
    dd_line_probe_entry *entry = auxiliary;
    if (entry->at_begin) {
        dd_metric_probe_emit(entry->def, execute_data, NULL);
    }
    return entry->at_end;
}

static void dd_line_metric_probe_end(zend_execute_data *execute_data, uint32_t line, void *auxiliary, void *dynamic) {
    UNUSED(line, dynamic);
    dd_metric_probe_emit(((dd_line_probe_entry *)auxiliary)->def, execute_data, NULL);
}

static bool dd_line_span_decoration_begin(zai_line_invocation *invocation, zend_execute_data *execute_data, const zend_op *opline, uint32_t line, void *auxiliary, void *dynamic) {
    UNUSED(invocation, opline, line, dynamic);
    dd_line_probe_entry *entry = auxiliary;
    if (entry->at_begin) {
        dd_span_decoration_apply(entry->def, execute_data, NULL);
    }
    return entry->at_end;
}

static void dd_line_span_decoration_end(zend_execute_data *execute_data, uint32_t line, void *auxiliary, void *dynamic) {
    UNUSED(line, dynamic);
    dd_span_decoration_apply(((dd_line_probe_entry *)auxiliary)->def, execute_data, NULL);
}

static bool dd_line_span_probe_begin(zai_line_invocation *invocation, zend_execute_data *execute_data, const zend_op *opline, uint32_t line, void *auxiliary, void *dynamic) {
    UNUSED(invocation, opline, line);
    dd_line_probe_entry *entry = auxiliary;
    dd_probe_def *def = entry->def;
    if (def->removed || !get_DD_TRACE_ENABLED()) {
        return false;
    }

    ddtrace_span_data *span = ddtrace_line_span_open(dynamic, execute_data, NULL);
    if (!span) {
        return false;
    }

    dd_probe_mark_active(def);

    zval_ptr_dtor(&span->property_name);
    ZVAL_STRING(&span->property_name, "dd.dynamic.span");
    zval_ptr_dtor(&span->property_resource);
    if (entry->from == entry->till) {
        ZVAL_STR(&span->property_resource, strpprintf(0, "%s:%u", ZSTR_VAL(execute_data->func->op_array.filename), entry->from));
    } else {
        ZVAL_STR(&span->property_resource, strpprintf(0, "%s:%u-%u", ZSTR_VAL(execute_data->func->op_array.filename), entry->from, entry->till));
    }

    zval probe_id;
    ZVAL_STR_COPY(&probe_id, def->probe_id);
    zend_hash_str_update(ddtrace_property_array(&span->property_attributes), ZEND_STRL("debugger.probeid"), &probe_id);

    ddtrace_observe_opened_span(span);
    return true;
}

static void dd_line_span_probe_end(zend_execute_data *execute_data, uint32_t line, void *auxiliary, void *dynamic) {
    UNUSED(execute_data, line, auxiliary);
    ddtrace_line_span *line_span = dynamic;
    dd_trace_stop_span_time_with_exception(line_span->span);
    ddtrace_line_span_finish(line_span, true);
}

static void dd_line_span_probe_suspend(zend_execute_data *execute_data, void *auxiliary, void *dynamic) {
    UNUSED(execute_data, auxiliary);
    ddtrace_line_span_suspend(dynamic);
}

static void dd_line_span_probe_resume(zend_execute_data *execute_data, void *auxiliary, void *dynamic) {
    UNUSED(execute_data, auxiliary);
    ddtrace_line_span_resume(dynamic);
}

typedef struct {
    zai_line_hooks_begin begin;
    zai_line_hooks_end end;
    zai_line_hooks_frame_event suspend; /* span probes only: the span follows its generator */
    zai_line_hooks_frame_event resume;
    size_t dynamic;
} dd_line_probe_callbacks;

static const dd_line_probe_callbacks dd_line_log_callbacks = {
    .begin = dd_line_log_probe_begin, .end = dd_line_log_probe_end, .dynamic = sizeof(dd_log_probe_dyn),
};
static const dd_line_probe_callbacks dd_line_metric_callbacks = {
    .begin = dd_line_metric_probe_begin, .end = dd_line_metric_probe_end,
};
static const dd_line_probe_callbacks dd_line_span_decoration_callbacks = {
    .begin = dd_line_span_decoration_begin, .end = dd_line_span_decoration_end,
};
static const dd_line_probe_callbacks dd_line_span_callbacks = {
    .begin = dd_line_span_probe_begin, .end = dd_line_span_probe_end,
    .suspend = dd_line_span_probe_suspend, .resume = dd_line_span_probe_resume, .dynamic = sizeof(ddtrace_line_span),
};

// The line hook manager's rule: ranges must nest or be disjoint, and sharing a boundary line is a partial overlap.
static bool dd_line_ranges_cross(const ddog_SourceLine *a, const ddog_SourceLine *b) {
    bool starts_inside = a->from >= b->from && a->from <= b->till;
    bool ends_inside = a->till >= b->from && a->till <= b->till;
    bool contains = a->from <= b->from && a->till >= b->till;
    return starts_inside != ends_inside && !contains;
}

static int64_t dd_line_probe_fail(dd_probe_def *def) {
    dd_probe_send_status(def);
    dd_probe_dtor(def);
    return 0;
}

static int64_t dd_init_line_probe(const ddog_Probe *probe, dd_probe_def *def, const dd_line_probe_callbacks *callbacks) {
    dd_probe_def_init(probe, def);

    const ddog_ProbeTarget *target = &probe->target;
    if (target->type_name.len && !ddog_type_can_be_instrumented(DATADOG_G(remote_config_state), target->type_name)) {
        def->probe.status = DDOG_PROBE_STATUS_BLOCKED;
        return dd_line_probe_fail(def);
    }
    if (!zai_line_hook_available()) {
        dd_probe_set_error(def, DDOG_CHARSLICE_C("Line probes are not supported on this PHP build"), DDOG_CHARSLICE_C("UNSUPPORTED_RUNTIME"));
        return dd_line_probe_fail(def);
    }

    zend_string *file = dd_CharSlice_to_zend_string(target->source_file);

    // Check every entry before arming any, against installed probes and among this probe's own entries.
    for (uint32_t i = 0; i < target->lines_count; ++i) {
        const char *conflict = zai_line_hooks_conflict(file, target->lines[i].from, target->lines[i].till);
        for (uint32_t j = 0; !conflict && j < i; ++j) {
            if (dd_line_ranges_cross(&target->lines[i], &target->lines[j])) {
                conflict = "Line ranges of this probe partially overlap";
            }
        }
        if (conflict) {
            zend_string_release(file);
            dd_probe_set_error(def, (ddog_CharSlice){ .ptr = conflict, .len = strlen(conflict) }, DDOG_CHARSLICE_C("OVERLAPPING_LINE_RANGE"));
            return dd_line_probe_fail(def);
        }
    }

    bool span = probe->probe.tag == DDOG_PROBE_TYPE_SPAN;
    def->line_hook_ids = safe_emalloc(target->lines_count, sizeof(*def->line_hook_ids), 0);
    for (uint32_t i = 0; i < target->lines_count; ++i) {
        const ddog_SourceLine *line = &target->lines[i];
        dd_line_probe_entry *entry = emalloc(sizeof(*entry));
        entry->def = def;
        entry->from = line->from;
        entry->till = line->till;
        // Spans and ranges act at both ends; a single line acts once, before or after it as evaluateAt says.
        bool both_ends = span || line->from != line->till;
        entry->at_begin = both_ends || def->probe.evaluate_at == DDOG_EVALUATE_AT_ENTRY;
        entry->at_end = both_ends || def->probe.evaluate_at == DDOG_EVALUATE_AT_EXIT;
        ++def->refs;

        zai_line_hooks_aux aux = ZAI_LINE_HOOKS_AUX_RESOLVED(entry, dd_line_probe_entry_free, dd_line_probe_resolved);
        zend_long id;
        if (callbacks->suspend) {
            id = zai_line_hooks_install_generator(file, line->from, line->till, callbacks->begin, callbacks->suspend, callbacks->resume, callbacks->end,
                                                  true, aux, callbacks->dynamic);
        } else {
            id = zai_line_hooks_install(file, line->from, line->till, callbacks->begin, entry->at_end ? callbacks->end : NULL,
                                        entry->at_end, aux, callbacks->dynamic);
        }
        if (!id) {
            // Outside a request. The manager already released this entry; release the others and the probe.
            for (uint32_t k = 0; k < def->line_hook_count; ++k) {
                zai_line_hooks_remove(def->line_hook_ids[k]);
            }
            zend_string_release(file);
            dd_probe_def_release(def);
            return 0;
        }
        def->line_hook_ids[def->line_hook_count++] = id;
    }
    zend_string_release(file);

    if (def->probe.status != DDOG_PROBE_STATUS_INSTALLED) {
        def->probe.status = DDOG_PROBE_STATUS_RECEIVED;
        dd_probe_send_status(def);
    }

    // The table takes over the reference dd_probe_def_init() set up.
    zend_hash_index_add_new_ptr(&DDTRACE_G(active_live_debugger_line_probes), (zend_ulong)def->line_hook_ids[0], def);
    return def->line_hook_ids[0];
}

static int64_t dd_set_probe(const ddog_Probe probe, const ddog_MaybeShmLimiter *limiter) {
    if (!probe.target.method_name.len && probe.target.source_file.len && probe.target.lines_count) {
        switch (probe.probe.tag) {
            case DDOG_PROBE_TYPE_METRIC:
                return dd_init_line_probe(&probe, emalloc(sizeof(dd_probe_def)), &dd_line_metric_callbacks);
            case DDOG_PROBE_TYPE_LOG: {
                dd_log_probe_def *def = emalloc(sizeof(*def));
                def->limiter = limiter;
                return dd_init_line_probe(&probe, &def->parent, &dd_line_log_callbacks);
            }
            case DDOG_PROBE_TYPE_SPAN:
                return dd_init_line_probe(&probe, emalloc(sizeof(dd_probe_def)), &dd_line_span_callbacks);
            case DDOG_PROBE_TYPE_SPAN_DECORATION:
                return dd_init_line_probe(&probe, emalloc(sizeof(dd_probe_def)), &dd_line_span_decoration_callbacks);
        }
    } else {
        switch (probe.probe.tag) {
            case DDOG_PROBE_TYPE_METRIC:
                return dd_set_metric_probe(&probe);
            case DDOG_PROBE_TYPE_LOG:
                return dd_set_log_probe(&probe, limiter);
            case DDOG_PROBE_TYPE_SPAN:
                return dd_set_span_probe(&probe);
            case DDOG_PROBE_TYPE_SPAN_DECORATION:
                return dd_set_span_decoration(&probe);
        }
    }
    return 0;
}

static void dd_remove_live_debugger_probe(int64_t id) {
    dd_probe_def *def;
    if (id < 0) {
        // The table's reference keeps def alive here, even once RSHUTDOWN has torn the line hooks down.
        if ((def = zend_hash_index_find_ptr(&DDTRACE_G(active_live_debugger_line_probes), (zend_ulong)id))) {
            def->removed = true;
            for (uint32_t i = 0; i < def->line_hook_count; ++i) {
                zai_line_hooks_remove(def->line_hook_ids[i]);
            }
            zend_hash_index_del(&DDTRACE_G(active_live_debugger_line_probes), (zend_ulong)id);
        }
        return;
    }
    if ((def = zend_hash_index_find_ptr(&DDTRACE_G(active_live_debugger_hooks), (zend_ulong)id))) {
        zend_string *scope = def->scope ? zend_string_copy(def->scope) : NULL;
        zend_string *func = def->function ? zend_string_copy(def->function) : NULL;
        def->removed = true;
        // Use explicit if-guards, not an inline ternary in the call args:
        // MSVC 2017 (PHP 7.x Windows) if-converts
        // `def->scope ? ZAI_STR_FROM_ZSTR(def->scope) : ZAI_STR_EMPTY` into an
        // unconditional ZSTR_LEN(def->scope) — a NULL deref for global functions
        // (scope == NULL). See PR #4036.
        zai_str scope_str = ZAI_STR_EMPTY, func_str = ZAI_STR_EMPTY;
        if (def->scope) {
            scope_str = (zai_str) ZAI_STR_FROM_ZSTR(def->scope);
        }
        if (def->function) {
            func_str = (zai_str) ZAI_STR_FROM_ZSTR(def->function);
        }
        zai_hook_remove(scope_str, func_str, id);
        if (scope) {
            zend_string_release(scope);
        }
        if (func) {
            zend_string_release(func);
        }
        // zai_hook_remove freed `def` via the hook's aux dtor; drop the now-stale
        // map entry so a later lookup of the same id can't use-after-free it.
        zend_hash_index_del(&DDTRACE_G(active_live_debugger_hooks), (zend_ulong)id);
    }
}

static void dd_free_void_collection_none(struct ddog_VoidCollection collection) {
    UNUSED(collection);
}

static ddog_VoidCollection dd_empty_collection = {
    .free = dd_free_void_collection_none,
    .count = 0,
    .elements = NULL,
};

static void dd_free_void_collection(struct ddog_VoidCollection collection) {
    efree((void *)collection.elements);
}


static void dd_intermediate_to_zval(struct ddog_IntermediateValue val, zval *zv) {
    switch (val.tag) {
        case DDOG_INTERMEDIATE_VALUE_STRING:
            ZVAL_STRINGL(zv, val.string.ptr, val.string.len);
            break;
        case DDOG_INTERMEDIATE_VALUE_NUMBER:
            ZVAL_DOUBLE(zv, val.number);
            break;
        case DDOG_INTERMEDIATE_VALUE_BOOL:
            ZVAL_BOOL(zv, val.bool_);
            break;
        case DDOG_INTERMEDIATE_VALUE_NULL:
            ZVAL_NULL(zv);
            break;
        case DDOG_INTERMEDIATE_VALUE_REFERENCED:
            ZVAL_COPY(zv, val.referenced);
            break;
    }
}

static zend_long dd_zval_convert_index(zval *zvp, bool *success) {
    zval *dim = (zval *) zvp;

    ZVAL_DEREF(dim);
    switch (Z_TYPE_P(dim)) {
        case IS_LONG:
            *success = true;
            return Z_LVAL_P(dim);
        case IS_STRING: ;
            zend_long off;
            *success = IS_LONG == is_numeric_string_ex(Z_STRVAL_P(dim), Z_STRLEN_P(dim), &off, NULL, true, NULL, NULL);
            return off;
        default:
            *success = false;
            return 0;
    }
}

#ifndef ZEND_UNCOMPARABLE
#define ZEND_UNCOMPARABLE 1
#endif

static int dd_compare_zvals_no_lazy_init(const void *pa, const void *pb);

#if PHP_VERSION_ID >= 80400
static bool dd_ht_has_lazy_props(HashTable *ht) {
    zval *zv;
    ZEND_HASH_FOREACH_VAL(ht, zv) {
        if (Z_TYPE_P(zv) == IS_INDIRECT && (Z_PROP_FLAG_P(Z_INDIRECT_P(zv)) & IS_PROP_LAZY)) {
            return true;
        }
    } ZEND_HASH_FOREACH_END();
    return false;
}
#endif

static inline bool dd_compare_stack_overflowed(void) {
#ifdef ZEND_CHECK_STACK_LIMIT
    return UNEXPECTED(zend_call_stack_overflowed(EG(stack_limit)));
#else
    return false;
#endif
}

static inline bool dd_obj_has_std_compare(zend_object *zobj) {
#if PHP_VERSION_ID >= 80000
    return zobj->handlers->compare == zend_std_compare_objects;
#else
    return zobj->handlers->compare_objects == std_object_handlers.compare_objects && !zobj->handlers->compare;
#endif
}

#if PHP_VERSION_ID < 80400
static bool dd_zval_has_cycle(zval *zv);

static bool dd_ht_has_cycle(HashTable *ht) {
    if (!ht || !zend_hash_num_elements(ht)) {
        return false;
    }
    if (UNEXPECTED(GC_IS_RECURSIVE(ht)) || dd_compare_stack_overflowed()) {
        return true;
    }
    bool protect = !(GC_FLAGS(ht) & IS_ARRAY_IMMUTABLE);
    if (protect) {
        GC_PROTECT_RECURSION(ht);
    }
    bool cyclic = false;
    zval *el;
    ZEND_HASH_FOREACH_VAL(ht, el) {
        if (Z_TYPE_P(el) == IS_INDIRECT) {
            el = Z_INDIRECT_P(el);
        }
        if (dd_zval_has_cycle(el)) {
            cyclic = true;
            break;
        }
    } ZEND_HASH_FOREACH_END();
    if (protect) {
        GC_UNPROTECT_RECURSION(ht);
    }
    return cyclic;
}

static bool dd_zval_has_cycle(zval *zv) {
    ZVAL_DEREF(zv);
    if (Z_TYPE_P(zv) == IS_ARRAY) {
        return dd_ht_has_cycle(Z_ARRVAL_P(zv));
    }
    if (Z_TYPE_P(zv) == IS_OBJECT) {
        zend_object *zobj = Z_OBJ_P(zv);
        if (!zobj->handlers->get_gc) {
            return false;
        }
#if PHP_VERSION_ID >= 70300
        if (UNEXPECTED(GC_IS_RECURSIVE(zobj)) || dd_compare_stack_overflowed()) {
            return true;
        }
        GC_PROTECT_RECURSION(zobj);
#else
        if (UNEXPECTED(Z_OBJ_APPLY_COUNT_P(zv) > 0) || dd_compare_stack_overflowed()) {
            return true;
        }
        Z_OBJ_INC_APPLY_COUNT_P(zv);
#endif
        zval *table = NULL;
        int n = 0;
#if PHP_VERSION_ID >= 80000
        HashTable *ht = zobj->handlers->get_gc(zobj, &table, &n);
#else
        HashTable *ht = zobj->handlers->get_gc(zv, &table, &n);
#endif
        bool cyclic = dd_ht_has_cycle(ht);
        for (int i = 0; !cyclic && i < n; i++) {
            cyclic = dd_zval_has_cycle(&table[i]);
        }
#if PHP_VERSION_ID >= 70300
        GC_UNPROTECT_RECURSION(zobj);
#else
        Z_OBJ_DEC_APPLY_COUNT_P(zv);
#endif
        return cyclic;
    }
    return false;
}
#endif

static int dd_compare_tables_no_lazy_init(HashTable *ht1, HashTable *ht2) {
    if (ht1 == ht2) {
        return 0;
    }
    if (!ht1 || !ht2 || UNEXPECTED(GC_IS_RECURSIVE(ht1)) || dd_compare_stack_overflowed()) {
        return ZEND_UNCOMPARABLE;
    }
    GC_TRY_ADDREF(ht1);
    GC_TRY_ADDREF(ht2);
#if PHP_VERSION_ID < 70300
    bool manual_protect = !ZEND_HASH_APPLY_PROTECTION(ht1) && !(GC_FLAGS(ht1) & IS_ARRAY_IMMUTABLE);
    if (manual_protect) {
        GC_PROTECT_RECURSION(ht1);
    }
#endif
    int ret = zend_hash_compare(ht1, ht2, dd_compare_zvals_no_lazy_init, 0);
#if PHP_VERSION_ID < 70300
    if (manual_protect) {
        GC_UNPROTECT_RECURSION(ht1);
    }
#endif
    if (!(GC_FLAGS(ht1) & IS_ARRAY_IMMUTABLE)) {
        GC_DTOR_NO_REF(ht1);
    }
    if (!(GC_FLAGS(ht2) & IS_ARRAY_IMMUTABLE)) {
        GC_DTOR_NO_REF(ht2);
    }
    return ret;
}

static int dd_compare_zvals_no_lazy_init(const void *pa, const void *pb) {
    zval *op1 = (zval *)pa;
    zval *op2 = (zval *)pb;
    ZVAL_DEREF(op1);
    ZVAL_DEREF(op2);

    bool object1 = Z_TYPE_P(op1) == IS_OBJECT;
    bool object2 = Z_TYPE_P(op2) == IS_OBJECT;
    if (object1 != object2) {
        // Avoid object casting, which may lead to notices
        return object1 - object2;
    }

    if (Z_TYPE_P(op1) == IS_ARRAY && Z_TYPE_P(op2) == IS_ARRAY) {
        return dd_compare_tables_no_lazy_init(Z_ARRVAL_P(op1), Z_ARRVAL_P(op2));
    }

    if (object1) {
        if (dd_compare_stack_overflowed()) {
            return ZEND_UNCOMPARABLE;
        }
        zend_object *zobj1 = Z_OBJ_P(op1);
        zend_object *zobj2 = Z_OBJ_P(op2);
        if (zobj1 == zobj2) {
            return 0;
        }
        if (!dd_obj_has_std_compare(zobj1) || !dd_obj_has_std_compare(zobj2)) {
#if PHP_VERSION_ID < 80400
            // Avoid PHP < 8.4 fatal E_ERROR bailouts inside custom compare handlers (e.g. ArrayObject) on cyclic containers.
            if (dd_zval_has_cycle(op1) || dd_zval_has_cycle(op2)) {
                return ZEND_UNCOMPARABLE;
            }
#endif
            // Internal classes with custom compare handlers cannot be lazy.
            return zend_compare(op1, op2);
        }
        if (zobj1->ce != zobj2->ce) {
            return ZEND_UNCOMPARABLE;
        }
        if (!zobj1->properties && !zobj2->properties
#if PHP_VERSION_ID >= 80400
                && !zend_object_is_lazy(zobj1) && !zend_object_is_lazy(zobj2)
#endif
        ) {
            if (!zobj1->ce->default_properties_count) {
                return 0;
            }
#if PHP_VERSION_ID >= 70300
            if (UNEXPECTED(GC_IS_RECURSIVE(zobj1))) {
                return ZEND_UNCOMPARABLE;
            }
            GC_PROTECT_RECURSION(zobj1);
#else
            if (UNEXPECTED(Z_OBJ_APPLY_COUNT_P(op1) > 0)) {
                return ZEND_UNCOMPARABLE;
            }
            Z_OBJ_INC_APPLY_COUNT_P(op1);
#endif
            GC_ADDREF(zobj1);
            GC_ADDREF(zobj2);
            int ret = 0;
            zend_property_info *info;
#if PHP_VERSION_ID >= 80100
            for (int i = 0; i < zobj1->ce->default_properties_count; i++) {
                info = zobj1->ce->properties_info_table[i];
                if (!info) {
                    continue;
                }
#else
            ZEND_HASH_FOREACH_PTR(&zobj1->ce->properties_info, info) {
                if (info->flags & ZEND_ACC_STATIC) {
                    continue;
                }
#endif
                zval *p1 = OBJ_PROP(zobj1, info->offset);
                zval *p2 = OBJ_PROP(zobj2, info->offset);
                if (Z_TYPE_P(p1) != IS_UNDEF) {
                    if (Z_TYPE_P(p2) != IS_UNDEF) {
                        ret = dd_compare_zvals_no_lazy_init(p1, p2);
                        if (ret != 0) {
                            break;
                        }
                    } else {
                        ret = 1;
                        break;
                    }
                } else if (Z_TYPE_P(p2) != IS_UNDEF) {
                    ret = 1;
                    break;
                }
#if PHP_VERSION_ID >= 80100
            }
#else
            } ZEND_HASH_FOREACH_END();
#endif
#if PHP_VERSION_ID >= 70300
            GC_UNPROTECT_RECURSION(zobj1);
#else
            Z_OBJ_DEC_APPLY_COUNT_P(op1);
#endif
            OBJ_RELEASE(zobj1);
            OBJ_RELEASE(zobj2);
            return ret;
        }
#if PHP_VERSION_ID >= 80400
        // Don't initialize uninitialized lazy objects (and don't report two distinct unloaded objects as equal).
        if ((!zend_lazy_object_initialized(zobj1) && !(zend_object_is_lazy_proxy(zobj2) && zend_lazy_object_initialized(zobj2)))
                || (!zend_lazy_object_initialized(zobj2) && !(zend_object_is_lazy_proxy(zobj1) && zend_lazy_object_initialized(zobj1)))) {
            return ZEND_UNCOMPARABLE;
        }
        GC_ADDREF(zobj1);
        GC_ADDREF(zobj2);
        HashTable *ht1 = NULL, *ht2 = NULL;
        if (zend_object_is_lazy(zobj1)) {
            ht1 = zend_get_properties_no_lazy_init(zobj1);
            if (!ht1 || (dd_ht_has_lazy_props(ht1) && !zend_object_is_lazy(zobj2))) {
                OBJ_RELEASE(zobj1);
                OBJ_RELEASE(zobj2);
                return ZEND_UNCOMPARABLE;
            }
        }
        if (zend_object_is_lazy(zobj2)) {
            ht2 = zend_get_properties_no_lazy_init(zobj2);
            if (!ht2 || (dd_ht_has_lazy_props(ht2) && !zend_object_is_lazy(zobj1))) {
                OBJ_RELEASE(zobj1);
                OBJ_RELEASE(zobj2);
                return ZEND_UNCOMPARABLE;
            }
        }
        if (!ht1) {
            ht1 = zend_get_properties_no_lazy_init(zobj1);
        }
        if (!ht2) {
            ht2 = zend_get_properties_no_lazy_init(zobj2);
        }
        int ret;
        if (ht1 == ht2) {
            ret = 0;
        } else if (!ht1 || !ht2 || dd_ht_has_lazy_props(ht1) || dd_ht_has_lazy_props(ht2)) {
            ret = ZEND_UNCOMPARABLE;
        } else {
            ret = dd_compare_tables_no_lazy_init(ht1, ht2);
        }
        OBJ_RELEASE(zobj1);
        OBJ_RELEASE(zobj2);
        return ret;
#else
        GC_ADDREF(zobj1);
        GC_ADDREF(zobj2);
        int ret = dd_compare_tables_no_lazy_init(Z_OBJPROP_P(op1), Z_OBJPROP_P(op2));
        OBJ_RELEASE(zobj1);
        OBJ_RELEASE(zobj2);
        return ret;
#endif
    }

    return zend_compare(op1, op2);
}

static void dd_sandboxed_zval_dtor(zval *zv, volatile bool *bailed) {
    zval tmp;
    ZVAL_COPY_VALUE(&tmp, zv);
    ZVAL_UNDEF(zv);
    zend_try {
        zval_ptr_dtor(&tmp);
    } zend_catch {
        *bailed = true;
    } zend_end_try();
}

static int dd_eval_cmp(struct ddog_IntermediateValue a, struct ddog_IntermediateValue b) {
    zval zva, zvb;
    dd_intermediate_to_zval(a, &zva);
    dd_intermediate_to_zval(b, &zvb);

    // Comparison handlers may throw, warn, or bail out (e.g. incomplete DateTime objects)
    zai_sandbox sandbox;
    zai_sandbox_open(&sandbox);

    volatile int ret = 1; // uncomparable
    volatile bool bailed = false;
    zend_try {
        ret = dd_compare_zvals_no_lazy_init(&zva, &zvb);
        if (EG(exception)) {
            ret = 1; // uncomparable
        }
    } zend_catch {
        ret = 1; // uncomparable
        bailed = true;
    } zend_end_try();

    dd_sandboxed_zval_dtor(&zva, &bailed);
    dd_sandboxed_zval_dtor(&zvb, &bailed);

    if (bailed) {
        zai_sandbox_bailout(&sandbox);
    }
    zai_sandbox_close(&sandbox);

    return ret;
}

static bool dd_eval_equals(void *ctx, struct ddog_IntermediateValue a, struct ddog_IntermediateValue b) {
    UNUSED(ctx);
#define TAGCASE(a, b) MIN(a, b) + (MAX(a, b) << 4)
    switch (TAGCASE(a.tag, b.tag)) {
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_STRING, DDOG_INTERMEDIATE_VALUE_STRING):
            return a.string.len == b.string.len && memcmp(a.string.ptr, b.string.ptr, a.string.len) == 0;
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_NUMBER, DDOG_INTERMEDIATE_VALUE_NUMBER):
            return a.number == b.number;
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_BOOL, DDOG_INTERMEDIATE_VALUE_BOOL):
            return a.bool_ == b.bool_;
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_BOOL, DDOG_INTERMEDIATE_VALUE_NUMBER):
            return a.tag == DDOG_INTERMEDIATE_VALUE_BOOL ? a.number == b.bool_ : a.bool_ == b.number;
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_NULL, DDOG_INTERMEDIATE_VALUE_NULL):
            return true;
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_NULL, DDOG_INTERMEDIATE_VALUE_BOOL):
            return (b.tag == DDOG_INTERMEDIATE_VALUE_NULL ? a.bool_ : b.bool_) == false;
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_NUMBER, DDOG_INTERMEDIATE_VALUE_NULL):
            return (b.tag == DDOG_INTERMEDIATE_VALUE_NULL ? a.number : b.number) == 0;
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_STRING, DDOG_INTERMEDIATE_VALUE_NULL):
            return (b.tag == DDOG_INTERMEDIATE_VALUE_NULL ? a.string : b.string).len == 0;
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_STRING, DDOG_INTERMEDIATE_VALUE_BOOL):
            return ((b.tag == DDOG_INTERMEDIATE_VALUE_BOOL ? a.string : b.string).len == 0) != (b.tag != DDOG_INTERMEDIATE_VALUE_BOOL ? a.bool_ : b.bool_);
        case TAGCASE(DDOG_INTERMEDIATE_VALUE_STRING, DDOG_INTERMEDIATE_VALUE_REFERENCED): ;
            // avoid copies for ref == str
            const zval *zv = a.tag == DDOG_INTERMEDIATE_VALUE_REFERENCED ? a.referenced : b.referenced;
            if (Z_TYPE_P(zv) == IS_STRING) {
                ddog_CharSlice *str = a.tag == DDOG_INTERMEDIATE_VALUE_REFERENCED ? &b.string : &a.string;
                return zend_string_equals_cstr(Z_STR_P(zv), str->ptr, str->len);
            }
    }

    return dd_eval_cmp(a, b) == 0;
}

static bool dd_eval_greater_than(void *ctx, struct ddog_IntermediateValue a, struct ddog_IntermediateValue b) {
    UNUSED(ctx);
    return dd_eval_cmp(a, b) > 0;
}

static bool dd_eval_greater_or_equals(void *ctx, struct ddog_IntermediateValue a, struct ddog_IntermediateValue b) {
    UNUSED(ctx);
    return dd_eval_cmp(a, b) >= 0;
}

static const void *dd_eval_fetch_identifier(void *ctx, const ddog_CharSlice *name) {
    struct eval_ctx *eval_ctx = ctx;
    zend_execute_data *execute_data = eval_ctx->frame;

    if (dd_uhook_frame_is_live(execute_data)) {
        if (!ZEND_USER_CODE(EX(func)->type)) {
            // zend_rebuild_symbol_table() skips internal frames, so match the argument names directly
            int call_args = EX(func)->internal_function.arg_info ? MIN(EX_NUM_ARGS(), EX(func)->common.num_args) : 0;
            for (int i = 0; i < call_args; ++i) {
                ddog_CharSlice argname = ddtrace_arg_name(EX(func), i);
                if (zend_binary_strcmp(argname.ptr, argname.len, name->ptr, name->len) == 0) {
                    return EX_VAR_NUM(i);
                }
            }
        } else {
            HashTable *symtable = dd_uhook_symbol_table(execute_data);
            zval *zvp = symtable ? zend_hash_str_find_ind(symtable, name->ptr, name->len) : NULL;
            if (zvp) {
                return zvp;
            }
        }
        if (name->len == 4 && memcmp(name->ptr, ZEND_STRL("this")) == 0 && hasThis()) {
            return &EX(This);
        }
    }

    if (name->len == sizeof("duration") && memcmp(name->ptr, ZEND_STRL("@duration")) == 0) {
        ddtrace_span_data *span = eval_ctx->retval ? ddtrace_active_span() : NULL;
        if (span) {
            zval zv; // milliseconds
            ZVAL_DOUBLE(&zv, (zend_hrtime() - span->duration_start) / 1000000.);
            return dd_persist_eval_arena(eval_ctx, &zv);
        } else {
            return NULL;
        }
    }

    if (name->len == sizeof("return") && memcmp(name->ptr, ZEND_STRL("@return")) == 0) {
        return eval_ctx->retval;
    }

    if (name->len == sizeof("exception") && memcmp(name->ptr, ZEND_STRL("@exception")) == 0) {
        // A line hook dispatching a catch still sees the caught exception in EG(exception).
        if (eval_ctx->retval && EG(exception)) {
            zval zv;
            ZVAL_OBJ_COPY(&zv, EG(exception));
            return dd_persist_eval_arena(eval_ctx, &zv);
        }
        return NULL;
    }

    return NULL;
}

static const void *dd_eval_fetch_nested(void *ctx, const void *container_ptr, struct ddog_IntermediateValue index) {
    zval *container = (zval *)container_ptr, *dim = (zval *)index.referenced;
    ZVAL_DEREF(container);
    switch (Z_TYPE_P(container)) {
        case IS_OBJECT: ;
            if (ddog_snapshot_redacted_type(dd_zend_string_to_CharSlice(Z_OBJCE_P(container)->name))) {
                return ddog_EVALUATOR_RESULT_REDACTED;
            }
            zend_property_info *prop;
            zend_string *prop_name;
            if (index.tag == DDOG_INTERMEDIATE_VALUE_STRING) {
                prop = zend_hash_str_find_ptr(&Z_OBJCE_P(container)->properties_info, index.string.ptr, index.string.len);
                if (!prop) {
                    prop_name = zend_string_init(index.string.ptr, index.string.len, 0);
                } else {
                    prop_name = zend_string_copy(prop->name);
                }
            } else if (index.tag == DDOG_INTERMEDIATE_VALUE_REFERENCED) {
                ZVAL_DEREF(dim);
                if (Z_TYPE_P(dim) != IS_STRING) {
                    return ddog_EVALUATOR_RESULT_INVALID;
                }
                prop = zend_hash_find_ptr(&Z_OBJCE_P(container)->properties_info, Z_STR_P(dim));
                prop_name = zend_string_copy(Z_STR_P(dim));
            } else {
                return ddog_EVALUATOR_RESULT_INVALID;
            }
#if PHP_VERSION_ID >= 80400
            if (zend_object_is_lazy(Z_OBJ_P(container))) {
                // Never run an initializer: read only the properties that already exist (for an initialized proxy, those of
                // its real instance, which may have been reset to lazy since).
                HashTable *ht = zend_get_properties_no_lazy_init(Z_OBJ_P(container));
                zval *ret = zend_hash_find(ht, prop ? prop->name : prop_name);
                if (!ret && prop && zend_object_is_lazy_proxy(Z_OBJ_P(container)) && zend_lazy_object_initialized(Z_OBJ_P(container))) {
                    // An initialized proxy subclass may widen an inherited property's visibility, so the backing instance's
                    // table can store it under an ancestor's mangled name (e.g. "\0*\0name" instead of "name").
                    for (zend_class_entry *ce = Z_OBJCE_P(container)->parent; ce && !ret; ce = ce->parent) {
                        zend_property_info *parent_prop = index.tag == DDOG_INTERMEDIATE_VALUE_STRING
                            ? zend_hash_str_find_ptr(&ce->properties_info, index.string.ptr, index.string.len)
                            : zend_hash_find_ptr(&ce->properties_info, Z_STR_P(dim));
                        if (!parent_prop || (parent_prop->flags & ZEND_ACC_PRIVATE)) {
                            break;
                        }
                        ret = zend_hash_find(ht, parent_prop->name);
                    }
                }
                if (ret && Z_TYPE_P(ret) == IS_INDIRECT) {
                    ret = Z_TYPE_P(Z_INDIRECT_P(ret)) != IS_UNDEF ? Z_INDIRECT_P(ret) : NULL;
                }
                zend_string_release(prop_name);
                return ret;
            }
#endif
            zval rv;
            uint32_t *guard, orig_guard;
            if (Z_OBJCE_P(container)->ce_flags & ZEND_ACC_USE_GUARDS) {
                guard = zend_get_property_guard(Z_OBJ_P(container), prop_name);
                orig_guard = *guard;
                *guard |= ZEND_GUARD_PROPERTY_MASK; // bypass __magicMethods
            } else {
                guard = NULL;
            }
#if PHP_VERSION_ID < 80000
            zval *ret = zend_read_property_ex(prop ? prop->ce : Z_OBJCE_P(container), container, prop_name, 1, &rv);
#else
            zval *ret = zend_read_property_ex(prop ? prop->ce : Z_OBJCE_P(container), Z_OBJ_P(container), prop_name, 1, &rv);
#endif
            if (guard) {
                *guard = orig_guard;
            }
            zend_string_release(prop_name);
            if (ret == &EG(uninitialized_zval)) {
                return NULL;
            }
            if (ret == &rv) {
                ret = dd_persist_eval_arena(ctx, ret);
            }
            return ret;
        case IS_ARRAY:
            switch (index.tag) {
                case DDOG_INTERMEDIATE_VALUE_STRING:
                    return zend_symtable_str_find(Z_ARR_P(container), index.string.ptr, index.string.len);
                case DDOG_INTERMEDIATE_VALUE_NUMBER:
                    return zend_hash_index_find(Z_ARR_P(container), (zend_ulong)index.number);
                case DDOG_INTERMEDIATE_VALUE_REFERENCED:
                    ZVAL_DEREF(dim);
                    switch (Z_TYPE_P(dim)) {
                        case IS_STRING:
                            return zend_symtable_find(Z_ARR_P(container), Z_STR_P(dim));
                        case IS_LONG:
                            return zend_hash_index_find(Z_ARR_P(container), (zend_ulong) Z_LVAL_P(dim));
                        case IS_DOUBLE:
                            return zend_hash_index_find(Z_ARR_P(container), (zend_ulong) Z_DVAL_P(dim));
                    }
                    return ddog_EVALUATOR_RESULT_INVALID;
                default:
                    return ddog_EVALUATOR_RESULT_INVALID;
            }
        case IS_STRING: ;
            zend_long off;
            switch (index.tag) {
                case DDOG_INTERMEDIATE_VALUE_STRING: ;
                    char *end = (char *)index.string.ptr + index.string.len;
                    off = strtoll(index.string.ptr, &end, 10);
                    break;
                case DDOG_INTERMEDIATE_VALUE_NUMBER:
                    off = (zend_long)index.number;
                    break;
                case DDOG_INTERMEDIATE_VALUE_REFERENCED: ;
                    bool success;
                    off = dd_zval_convert_index((zval *)index.referenced, &success);
                    if (!success) {
                        return ddog_EVALUATOR_RESULT_INVALID;
                    }
                    break;
                default:
                    return ddog_EVALUATOR_RESULT_INVALID;
            }
            zval zv;
            if (off < 0 || off >= (zend_long)Z_STRLEN_P(container)) {
                ZVAL_EMPTY_STRING(&zv);
            } else {
                char chr = Z_STRVAL_P(container)[off];
#if PHP_VERSION_ID < 70200
                ZVAL_STRINGL(&zv, &chr, 1);
#else
                ZVAL_STR_COPY(&zv, zend_one_char_string[(unsigned char) chr]);
#endif
            }
            return dd_persist_eval_arena(ctx, &zv);
        default:
            return ddog_EVALUATOR_RESULT_INVALID;
    }
}

static void dd_sandboxed_read_dimension(zval *container, zval *dim, zval **ret, zval *rv) {
    zai_sandbox sandbox;
    zai_sandbox_open(&sandbox);

    // We expect read access to have no real side effects, but it still might throw for invalid offsets etc.
    zend_try {
#if PHP_VERSION_ID < 80000
        if (Z_OBJ_HANDLER_P(container, has_dimension)(container, dim, 0)) {
            *ret = Z_OBJ_HANDLER_P(container, read_dimension)(container, dim, BP_VAR_IS, rv);
#else
        if (Z_OBJ_HANDLER_P(container, has_dimension)(Z_OBJ_P(container), dim, 0)) {
            *ret = Z_OBJ_HANDLER_P(container, read_dimension)(Z_OBJ_P(container), dim, BP_VAR_IS, rv);
#endif
        } else {
            *ret = NULL;
        }
    } zend_catch {
        zai_sandbox_bailout(&sandbox);
    } zend_end_try();

    zai_sandbox_close(&sandbox);
}

static const void *dd_eval_fetch_index(void *ctx, const void *container_ptr, struct ddog_IntermediateValue index) {
    zval *container = (zval *)container_ptr;
    ZVAL_DEREF(container);
    if (Z_TYPE_P(container) == IS_OBJECT) {
        if (Z_OBJ_HANDLER_P(container, read_dimension) != zend_std_read_dimension) { // of internal classes like weakmap
            zval dim, rv, *ret = (zval *)ddog_EVALUATOR_RESULT_INVALID;
            dd_intermediate_to_zval(index, &dim);
            dd_sandboxed_read_dimension(container, &dim, &ret, &rv);

            zval_ptr_dtor(&dim);
            if (ret == &rv) {
                return dd_persist_eval_arena(ctx, &rv);
            }
            return ret;
        }
    }
    return dd_eval_fetch_nested(ctx, container_ptr, index);
}

static uintptr_t dd_eval_length(void *ctx, const void *zvp) {
    UNUSED(ctx);
    const zval *zv = zvp;
    retry:
    switch (Z_TYPE_P(zv)) {
        case IS_REFERENCE:
            ZVAL_DEREF(zv);
            goto retry;

        case IS_ARRAY:
            return zend_array_count(Z_ARRVAL_P(zv));

        case IS_OBJECT:
            // Internal handler
            if (Z_OBJ_HANDLER_P(zv, count_elements)) {
                zend_long num;
                zend_object *ex = EG(exception);
#if PHP_VERSION_ID < 80000
                if (SUCCESS == Z_OBJ_HANDLER_P(zv, count_elements)((zval *)zv, &num)) {
#else
                if (SUCCESS == Z_OBJ_HANDLER_P(zv, count_elements)(Z_OBJ_P(zv), &num)) {
#endif
                    EG(exception) = ex;
                    return (uint64_t)num;
                }
                if (EG(exception)) {
                    zend_clear_exception();
                }
                EG(exception) = ex;
            }

            return zend_array_count(ddtrace_get_properties_no_lazy_init(zv));

        case IS_STRING:
            return Z_STRLEN_P(zv);

        case IS_DOUBLE:
        case IS_LONG: ;
            zend_string *str = datadog_convert_to_str(zv);
            uint64_t len = ZSTR_LEN(str);
            zend_string_release(str);
            return len;

        default:
            return 0;
    }
}

/* Allocate storage for N key-value pairs (2*N raw pointers: [k0,v0,k1,v1,...]) */
static ddog_VoidCollection dd_alloc_kv_collection(uint32_t pairs) {
    return (ddog_VoidCollection){
        .free = dd_free_void_collection,
        .count = (intptr_t)pairs,
        .elements = pairs > 0 ? emalloc(pairs * 2 * sizeof(void *)) : NULL,
    };
}

static ddog_VoidCollection dd_eval_try_enumerate(void *ctx, const void *zvp) {
    struct eval_ctx *eval_ctx = ctx;
    const zval *zv = zvp;
    HashTable *values;
    retry:
    switch (Z_TYPE_P(zv)) {
        case IS_REFERENCE:
            ZVAL_DEREF(zv);
            goto retry;

        case IS_ARRAY:
            values = Z_ARR_P(zv);
            break;

        case IS_OBJECT:
            if (ddog_snapshot_redacted_type(dd_zend_string_to_CharSlice(Z_OBJCE_P(zv)->name))) {
                ddog_VoidCollection collection = dd_empty_collection;
                collection.count = (intptr_t)ddog_EVALUATOR_RESULT_REDACTED;
                return collection;
            }
            // For Traversable objects implemented in C (e.g. SplFixedArray, ArrayObject),
            // Exclude generators and user-defined Iterator/IteratorAggregate implementations (arbitrary side effects).
            if (Z_OBJCE_P(zv)->get_iterator && Z_OBJCE_P(zv)->type != ZEND_USER_CLASS && Z_OBJCE_P(zv) != zend_ce_generator) {
                zai_sandbox sandbox;
                zai_sandbox_open(&sandbox);

                // Collect key-value pairs into two parallel zval arrays on the eval arena. Hard-limited to at *least* 1024 for perf reasons.
                zend_long max_items = MAX(1024, eval_ctx->config->max_collection_size);
                zend_long idx = 0;
                ddog_VoidCollection collection = dd_alloc_kv_collection(max_items);

                zend_object_iterator *iter = NULL;
                zend_try {
                    iter = Z_OBJCE_P(zv)->get_iterator(Z_OBJCE_P(zv), (zval *)zv, 0);
                    if (iter && !EG(exception)) {
                        if (iter->funcs->rewind) {
                            iter->funcs->rewind(iter);
                        }
                        while (!EG(exception) && idx < max_items && !DDTRACE_G(debugger_capture_timed_out) && iter->funcs->valid(iter) == SUCCESS) {
                            zval key_zv, *data = iter->funcs->get_current_data(iter);

                            if (iter->funcs->get_current_key) {
                                ZVAL_UNDEF(&key_zv);
                                iter->funcs->get_current_key(iter, &key_zv);
                            } else {
                                ZVAL_LONG(&key_zv, idx);
                            }

                            if (data && !Z_ISUNDEF_P(data)) {
                                ((zval **)collection.elements)[idx * 2] = dd_persist_eval_arena(eval_ctx, &key_zv);
                                Z_TRY_ADDREF_P(data);
                                ((zval **)collection.elements)[idx * 2 + 1] = dd_persist_eval_arena(eval_ctx, data);
                                ++idx;
                            } else {
                                zval_ptr_dtor(&key_zv);
                            }

                            iter->funcs->move_forward(iter);
                        }
                    }
                } zend_catch {
                    zai_sandbox_bailout(&sandbox);
                } zend_end_try();

                if (iter) {
                    zend_iterator_dtor(iter);
                }
                zai_sandbox_close(&sandbox);

                collection.count = idx;
                return collection;
            }
            values = ddtrace_get_properties_no_lazy_init(zv);
            break;

        default: ;
            ddog_VoidCollection collection = dd_empty_collection;
            collection.count = (intptr_t)ddog_EVALUATOR_RESULT_INVALID;
            return collection;
    }

    // IS_ARRAY and IS_OBJECT (property table): return interleaved [key, val, key, val, ...]
    zval *val;
    zend_string *str_key;
    zend_long num_key;
    int count = zend_hash_num_elements(values);
    ddog_VoidCollection collection = dd_alloc_kv_collection(count);
    int idx = 0;
    ZEND_HASH_FOREACH_KEY_VAL_IND(values, num_key, str_key, val) {
        if (UNEXPECTED(DDTRACE_G(debugger_capture_timed_out))) {
            break;
        }
        zval key_zv;
        if (str_key) {
            ZVAL_STR(&key_zv, str_key);
        } else {
            ZVAL_LONG(&key_zv, num_key);
        }
        zval *key = dd_persist_eval_arena(eval_ctx, &key_zv);
        ((zval **)collection.elements)[idx * 2] = key;
        ((zval **)collection.elements)[idx * 2 + 1] = val;
        ++idx;
    } ZEND_HASH_FOREACH_END();
    collection.count = idx;
    return collection;
}

static void dd_stringify_limited_str(zend_string *string, smart_str *str, const ddog_CaptureConfiguration *config) {
    if (ZSTR_LEN(string) <= config->max_length) {
        smart_str_append(str, string);
    } else {
        smart_str_appendl(str, ZSTR_VAL(string), config->max_length);
        smart_str_appends(str, "...");
    }
}

static void dd_stringify_zval(const zval *zv, smart_str *str, const ddog_CaptureConfiguration *config, int remaining_nesting) {
    ZVAL_DEREF(zv);
    switch (Z_TYPE_P(zv)) {
        case IS_FALSE:
            smart_str_appends(str, "false");
            break;

        case IS_TRUE:
            smart_str_appends(str, "true");
            break;

        case IS_LONG:
            smart_str_append_long(str, Z_LVAL_P(zv));
            break;

        case IS_DOUBLE:
            smart_str_append_double(str, Z_DVAL_P(zv), EG(precision), 0);
            break;

        case IS_STRING:
            dd_stringify_limited_str(Z_STR_P(zv), str, config);
            break;

        case IS_ARRAY: {
            if (remaining_nesting == 0) {
                smart_str_appends(str, "[...]");
                break;
            }
            zval *val;
            bool first = true;
            smart_str_appendc(str, '[');
            if (zend_array_is_list(Z_ARR_P(zv))) {
                int remaining_fields = config->max_collection_size;
                ZEND_HASH_FOREACH_VAL(Z_ARR_P(zv), val) {
                    if (UNEXPECTED(DDTRACE_G(debugger_capture_timed_out))) {
                        break;
                    }
                    if (!first) {
                        smart_str_appends(str, ", ");
                    }
                    first = false;
                    if (remaining_fields-- == 0) {
                        smart_str_appends(str, "...]");
                        break;
                    }

                    dd_stringify_zval(val, str, config, remaining_nesting - 1);
                } ZEND_HASH_FOREACH_END();
            } else {
                zend_long idx;
                zend_string *key;
                int remaining_fields = config->max_collection_size;
                ZEND_HASH_FOREACH_KEY_VAL(Z_ARR_P(zv), idx, key, val) {
                    if (UNEXPECTED(DDTRACE_G(debugger_capture_timed_out))) {
                        break;
                    }
                    if (!first) {
                        smart_str_appends(str, ", ");
                    }
                    first = false;
                    if (remaining_fields-- == 0) {
                        smart_str_appends(str, "...]");
                        break;
                    }

                    if (key) {
                        dd_stringify_limited_str(key, str, config);
                        if (ddog_snapshot_redacted_name(dd_zend_string_to_CharSlice(key))) {
                            smart_str_appends(str, " => {redacted}");
                            continue;
                        }
                    } else {
                        smart_str_append_long(str, idx);
                    }
                    smart_str_appends(str, " => ");
                    dd_stringify_zval(val, str, config, remaining_nesting - 1);
                } ZEND_HASH_FOREACH_END();
            }
            smart_str_appendc(str, ']');
            break;
        }

        case IS_OBJECT: {
            zend_class_entry *ce = Z_OBJCE_P(zv);
            smart_str_appendc(str, '(');
            smart_str_append(str, ce->name);
            smart_str_appendc(str, ')');
            smart_str_appendc(str, '{');
            if (ddog_snapshot_redacted_type(dd_zend_string_to_CharSlice(ce->name))) {
                smart_str_appends(str, "redacted}");
                break;
            }
            if (remaining_nesting == 0) {
                smart_str_appends(str, "...}");
                break;
            }
            zval *val;
            zend_string *key;
            int remaining_fields = config->max_field_count;
#if PHP_VERSION_ID < 70400
            int is_temp = 0;
#endif
            // reverse to prefer child class properties first
            HashTable *ht = ce->type == ZEND_INTERNAL_CLASS ?
#if PHP_VERSION_ID < 70400
                    Z_OBJDEBUG_P(zv, is_temp)
#else
                    zend_get_properties_for((zval *)zv, ZEND_PROP_PURPOSE_DEBUG)
#endif
                    : ddtrace_get_properties_no_lazy_init(zv);
            if (!ht) {  // e.g. SensitiveParameterValue exposes no properties
                smart_str_appendc(str, '}');
                break;
            }
            bool first = true;
            ZEND_HASH_REVERSE_FOREACH_STR_KEY_VAL(ht, key, val) {
                if (UNEXPECTED(DDTRACE_G(debugger_capture_timed_out))) {
                    break;
                }
                if (!key) {
                    continue;
                }

                if (!first) {
                    smart_str_appends(str, ", ");
                }
                first = false;
                if (remaining_fields-- == 0) {
                    smart_str_appends(str, "...}");
                    break;
                }

                ddog_CharSlice name;
                if (ZSTR_LEN(key) < 3 || ZSTR_VAL(key)[0]) {
                    smart_str_append(str, key);
                    name = dd_zend_string_to_CharSlice(key);
                } else if (ZSTR_VAL(key)[1] == '*') { // skip \0*\0
                    name = (ddog_CharSlice){ .len = ZSTR_LEN(key) - 3, .ptr = ZSTR_VAL(key) + 3 };
                    smart_str_appendl(str, name.ptr, name.len);
                } else {
                    int classname_len = (int)strlen(ZSTR_VAL(key) + 1);
                    smart_str_appendl(str, ZSTR_VAL(key) + 1, classname_len);
                    smart_str_appends(str, "::");
                    name = (ddog_CharSlice){ .len = ZSTR_LEN(key) - classname_len - 2, .ptr = ZSTR_VAL(key) + classname_len + 2 };
                    smart_str_appendl(str, name.ptr, name.len);
                }
                smart_str_appends(str, ": ");
                if (ddog_snapshot_redacted_name(name)) {
                    smart_str_appends(str, "{redacted}");
                } else {
                    ZVAL_DEINDIRECT(val);
                    dd_stringify_zval(val, str, config, remaining_nesting - 1);
                }
            } ZEND_HASH_FOREACH_END();
            if (ce->type == ZEND_INTERNAL_CLASS) {
#if PHP_VERSION_ID < 70400
                if (is_temp) {
                    zend_array_release(ht);
                }
#else
                zend_release_properties(ht);
#endif
            }
            smart_str_appendc(str, '}');
            break;
        }

        case IS_RESOURCE: {
            smart_str_appends(str, zend_rsrc_list_get_rsrc_type(Z_RES_P(zv)));
            smart_str_appendc(str, '#');
            smart_str_append_long(str, Z_RES_P(zv)->handle);
            break;
        }

        default:
            smart_str_appends(str, "null");
    }
}


static ddog_CharSlice dd_eval_get_string(void *ctx, const void *zvp) {
    struct eval_ctx *eval_ctx = ctx;
    const zval *zv = zvp;

    switch (Z_TYPE_P(zv)) {
        case IS_STRING:
            return dd_zend_string_to_CharSlice(Z_STR_P(zv));
        case IS_TRUE:
            return DDOG_CHARSLICE_C("true");
        case IS_FALSE:
            return DDOG_CHARSLICE_C("false");
        case IS_NULL:
            return DDOG_CHARSLICE_C("null");
    }

    smart_str str = {0};
    dd_stringify_zval(zv, &str, eval_ctx->config, eval_ctx->config->max_reference_depth);
    if (!str.s) {
        return DDOG_CHARSLICE_C("");
    }
    smart_str_0(&str);
    return dd_persist_str_eval_arena(ctx, str.s);
}

static ddog_CharSlice dd_eval_stringify(void *ctx, const void *zvp) {
    UNUSED(ctx);
    const zval *zv = zvp;
    zend_string *str = datadog_convert_to_str(zv);
    return dd_persist_str_eval_arena(ctx, str);
}

static intptr_t dd_eval_convert_index(void *ctx, const void *zvp) {
    UNUSED(ctx);
    bool success;
    intptr_t index = dd_zval_convert_index((zval *)zvp, &success);
    if (success) {
        return index;
    }
    return (intptr_t)ddog_EVALUATOR_RESULT_INVALID;
}

static bool dd_eval_instanceof(void *ctx, const void *zvp, const ddog_CharSlice *class) {
    UNUSED(ctx);
    const zval *zv = zvp;
    ZVAL_DEREF(zv);
    if (Z_TYPE_P(zv) == IS_OBJECT) {
        if (zend_binary_strcasecmp(ZEND_STRL("object"), class->ptr, class->len) == 0) {
            return true;
        }
        zend_string *class_str = dd_CharSlice_to_zend_string(*class);
#if PHP_VERSION_ID < 70400
        zend_class_entry *ce = zend_lookup_class_ex(class_str, NULL, 0);
#else
        zend_class_entry *ce = zend_lookup_class_ex(class_str, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
#endif
        zend_string_release(class_str);
        return ce && instanceof_function(Z_OBJCE_P(zv), ce);
    }
    const char *name;
#if PHP_VERSION_ID < 70300
    if (Z_TYPE_P(zv) == _IS_BOOL || Z_TYPE_P(zv) == IS_FALSE || Z_TYPE_P(zv) == IS_TRUE)
    {
        name = "bool";
    }
    else
#endif
    {
        name = zend_zval_type_name(zv);
    }
    if (zend_binary_strcasecmp(name, strlen(name), class->ptr, class->len) == 0) {
        return true;
    }
    // PHP 7.x returns "integer"/"double"; normalize aliases for DSL compatibility
    if (Z_TYPE_P(zv) == IS_LONG) {
        return zend_binary_strcasecmp(ZEND_STRL("int"), class->ptr, class->len) == 0
            || zend_binary_strcasecmp(ZEND_STRL("integer"), class->ptr, class->len) == 0;
    }
    if (Z_TYPE_P(zv) == IS_DOUBLE) {
        return zend_binary_strcasecmp(ZEND_STRL("float"), class->ptr, class->len) == 0
            || zend_binary_strcasecmp(ZEND_STRL("double"), class->ptr, class->len) == 0;
    }
    return false;
}

const ddog_Evaluator dd_evaluator = {
    .equals = dd_eval_equals,
    .greater_than = dd_eval_greater_than,
    .greater_or_equals = dd_eval_greater_or_equals,
    .fetch_identifier = dd_eval_fetch_identifier,
    .fetch_index = dd_eval_fetch_index,
    .fetch_nested = dd_eval_fetch_nested,
    .length = dd_eval_length,
    .try_enumerate = dd_eval_try_enumerate,
    .stringify = dd_eval_stringify,
    .get_string = dd_eval_get_string,
    .convert_index = dd_eval_convert_index,
    .instanceof = dd_eval_instanceof,
};

ddog_LiveDebuggerSetup ddtrace_live_debugger_setup = {
    .callbacks = {
        .set_probe = dd_set_probe,
        .remove_probe = dd_remove_live_debugger_probe,
    },
    .evaluator = &dd_evaluator,
};

void dd_free_capture_ephemerals(dd_refcounted_linked *ephemerals) {
    while (ephemerals) {
        HashTable *ht = (HashTable *)ephemerals->value;
#if PHP_VERSION_ID < 70400
        zend_array_release(ht);
#else
        zend_release_properties(ht);
#endif
        ephemerals = ephemerals->next;
    }
}

void ddtrace_live_debugger_minit(void) {
    zend_string *value;
    ZEND_HASH_FOREACH_STR_KEY(get_global_DD_DYNAMIC_INSTRUMENTATION_REDACTED_IDENTIFIERS(), value) {
        ddog_snapshot_add_redacted_name(dd_zend_string_to_CharSlice(value));
    } ZEND_HASH_FOREACH_END();
    ZEND_HASH_FOREACH_STR_KEY(get_global_DD_DYNAMIC_INSTRUMENTATION_REDACTED_TYPES(), value) {
        ddog_snapshot_add_redacted_type(dd_zend_string_to_CharSlice(value));
    } ZEND_HASH_FOREACH_END();
    ZEND_HASH_FOREACH_STR_KEY(get_global_DD_DYNAMIC_INSTRUMENTATION_REDACTION_EXCLUDED_IDENTIFIERS(), value) {
        ddog_snapshot_add_excluded_name(dd_zend_string_to_CharSlice(value));
    } ZEND_HASH_FOREACH_END();
}

void ddtrace_live_debugger_rinit(void) {
    zend_hash_init(&DDTRACE_G(active_live_debugger_hooks), 8, NULL, NULL, 0);
    zend_hash_init(&DDTRACE_G(active_live_debugger_line_probes), 8, NULL, dd_line_probe_table_dtor, 0);
}

void ddtrace_live_debugger_rshutdown(void) {
    zend_hash_destroy(&DDTRACE_G(active_live_debugger_hooks));
    zend_hash_destroy(&DDTRACE_G(active_live_debugger_line_probes));
}

bool ddtrace_alter_dynamic_instrumentation_config(zval *old_value, zval *new_value, zend_string *new_str) {
    UNUSED(old_value, new_str);
    bool enabled = Z_TYPE_P(new_value) == IS_TRUE;
    // When RC writes, bypass the check for ddog_remote_config_alter_dynamic_config
    if (DATADOG_G(remote_config_state) && !DATADOG_G(remote_config_writing) && !ddog_remote_config_alter_dynamic_config(DATADOG_G(remote_config_state), DDOG_CHARSLICE_C("datadog.dynamic_instrumentation.enabled"), zend_string_copy(new_str))) {
        return false;
    }

    // Apply/unapply probe hooks based on the new DI enabled state.
    if (DATADOG_G(remote_config_state)) {
        ddog_set_dynamic_instrumentation_enabled(DATADOG_G(remote_config_state), enabled);
    }

    if (DATADOG_G(request_initialized) && DATADOG_G(sidecar)) {
        ddog_sidecar_set_request_config(&DATADOG_G(sidecar), enabled ? DDOG_DYNAMIC_INSTRUMENTATION_CONFIG_STATE_ENABLED : DDOG_DYNAMIC_INSTRUMENTATION_CONFIG_STATE_DISABLED);
    }
    return true;
}

ddog_DynamicInstrumentationConfigState ddtrace_dynamic_instrumentation_state(void) {
    if (zai_config_is_modified(DATADOG_CONFIG_DD_DYNAMIC_INSTRUMENTATION_ENABLED)) {
        return get_DD_DYNAMIC_INSTRUMENTATION_ENABLED() ? DDOG_DYNAMIC_INSTRUMENTATION_CONFIG_STATE_ENABLED : DDOG_DYNAMIC_INSTRUMENTATION_CONFIG_STATE_DISABLED;
    }
    return DDOG_DYNAMIC_INSTRUMENTATION_CONFIG_STATE_NOT_SET;
}

void ddtrace_sidecar_send_debugger_data(ddog_Vec_DebuggerPayload payloads) {
    LOGEV(DEBUG, UNUSED(log); ddog_log_debugger_data(&payloads););
    ddog_sidecar_send_debugger_data(&DATADOG_G(sidecar), payloads);
}

void ddtrace_sidecar_send_debugger_datum(ddog_DebuggerPayload *payload) {
    LOGEV(DEBUG, UNUSED(log); ddog_log_debugger_datum(payload););
    ddog_sidecar_send_debugger_datum(&DATADOG_G(sidecar), payload);
}
