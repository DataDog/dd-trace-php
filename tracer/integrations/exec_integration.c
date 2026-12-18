#include "exec_integration.h"

#include <stdio.h>
#ifndef _WIN32
#include <sys/wait.h>
#endif

#include <components/log/log.h>
#include <ext/standard/file.h>
#include <ext/standard/proc_open.h>

#include <ext/compatibility.h>
#include "../ddtrace.h"
#include "../span.h"
#include <ext/sidecar.h>
#include "exec_integration_arginfo.h"

#if PHP_VERSION_ID < 80000
typedef struct php_process_handle php_process_handle;
#endif

/* proc_open / proc_close handling
 *
 * To be notified when a process handle is destroyed (before PHP reaps the
 * child), proc_assoc_span() appends a "sentinel" resource of type le_proc_span
 * to the process handle's pipes array. PHP closes all the pipes at the start
 * of proc_open_rsrc_dtor(), which calls dd_proc_wrapper_rsrc_dtor().
 *
 * The sentinel resource must not carry any data in its ptr field, because PHP
 * assumes that every entry in proc->pipes is a stream. Since PHP 8.4.29, 8.5.14
 * and 8.6.1 (php/php-src@5da200e), proc_close() and proc_open_rsrc_dtor() read
 * ((php_stream *)pipe->ptr)->flags of every non-NULL ptr without checking the
 * resource type. If ptr pointed to our data, PHP would read past its end and,
 * depending on what is in memory there, proc_close() would fail with "Cannot
 * close the process, as one of its pipes must not be manually closed" (#4650).
 * A NULL ptr is safe: a pipe that was already closed with fclose() has one too.
 *
 * The span data is therefore stored in tracked_procs, keyed by the handle of
 * the sentinel resource. tracked_procs owns the entries: removing one (when the
 * sentinel is destroyed) or destroying the table (on rshutdown) finishes the
 * span, see dd_proc_span_dtor(). */
typedef struct dd_proc_span {
    zend_object *span;
    php_process_id_t child;
#ifdef _WIN32
    HANDLE childHandle;
#endif
} dd_proc_span;
static int le_proc;
static int le_proc_span;

/* popen stream handler close interception */

static int dd_php_stdiop_close_wrapper(php_stream *stream, int close_handle);
static void dd_waitpid(ddtrace_span_data *, dd_proc_span *);

ZEND_TLS HashTable *tracked_streams;  // php_stream => span
ZEND_TLS HashTable *tracked_procs;    // sentinel resource handle => dd_proc_span *
static zend_string *cmd_exit_code_zstr;
static zend_string *error_message_zstr;
static zend_string *has_signalled_zstr;
static zend_string *pclose_minus_one_zstr;
static int (*orig_php_stream_stdio_ops_close)(php_stream *stream, int close_handle);

static inline bool in_request() { return tracked_streams != NULL; }

static void dd_exec_init_track_streams() {
    ALLOC_HASHTABLE(tracked_streams);
    zend_hash_init(tracked_streams, 8, NULL, ZVAL_PTR_DTOR, 0);
}
static void dd_exec_destroy_tracked_streams() {
    if (!tracked_streams) {
        return;
    }
    zend_hash_destroy(tracked_streams);
    FREE_HASHTABLE(tracked_streams);
    tracked_streams = NULL;
}

// Destructor of tracked_procs entries. Runs when the sentinel resource is
// destroyed (at the beginning of proc_open_rsrc_dtor, before the process is
// possibly reaped) and for the entries left when the table is destroyed on
// rshutdown. Zend removes the entry from the table before calling this.
static void dd_proc_span_dtor(zval *zv) {
    dd_proc_span *proc_span = Z_PTR_P(zv);
    ddtrace_span_data *span_data = OBJ_SPANDATA(proc_span->span);

    if (span_data->duration == 0) {
        dd_waitpid(span_data, proc_span);

        dd_trace_stop_span_time(span_data);
        ddtrace_close_span_restore_stack(span_data);
    }  // else we already finished the span in proc_get_status

    zend_object_release(proc_span->span);
    efree(proc_span);
}

static void dd_exec_init_tracked_procs() {
    ALLOC_HASHTABLE(tracked_procs);
    zend_hash_init(tracked_procs, 8, NULL, dd_proc_span_dtor, 0);
}
static void dd_exec_destroy_tracked_procs() {
    if (!tracked_procs) {
        return;
    }
    // Remove the entries one at a time instead of using zend_hash_destroy()
    // directly: finishing a span runs user code (span callbacks), which may
    // open or close processes, i.e. add or remove entries. The table must stay
    // usable meanwhile, and entries added that way get finished too.
    while (zend_hash_num_elements(tracked_procs) > 0) {
        zend_ulong h = 0;
        zend_string *key;
        zval *val;
        ZEND_HASH_REVERSE_FOREACH_KEY_VAL(tracked_procs, h, key, val) {
            (void)key;
            (void)val;
            break;
        }
        ZEND_HASH_FOREACH_END();
        zend_hash_index_del(tracked_procs, h);  // calls dd_proc_span_dtor
    }
    zend_hash_destroy(tracked_procs);
    FREE_HASHTABLE(tracked_procs);
    tracked_procs = NULL;
}

PHP_FUNCTION(DDTrace_Integrations_Exec_register_stream) {
    php_stream *stream;
    zval *zstream;
    zend_object *span;

    ZEND_PARSE_PARAMETERS_START(2, 2)
    Z_PARAM_RESOURCE(zstream)
    Z_PARAM_OBJ(span)
    ZEND_PARSE_PARAMETERS_END();

    php_stream_from_res(stream, Z_RES_P(zstream));
    if (!stream) {
        RETURN_FALSE;
    }

    zval zspan;
    ZVAL_OBJ(&zspan, span);
    zend_hash_str_add(tracked_streams, (const char *)&stream, sizeof stream, &zspan);
    GC_ADDREF(span);

    RETURN_TRUE;
}

static int dd_php_stdiop_close_wrapper(php_stream *stream, int close_handle) {
    int ret = orig_php_stream_stdio_ops_close(stream, close_handle);

    if (!in_request()) {
        return ret;
    }

    zval *span_data_zv = zend_hash_str_find(tracked_streams, (const char *)&stream, sizeof stream);
    if (!span_data_zv) {
        return ret;
    }

    ddtrace_span_data *span_data = OBJ_SPANDATA(Z_OBJ_P(span_data_zv));

    zend_array *attributes = ddtrace_property_array(&span_data->property_attributes);
    if (ret == -1) {
        zval zv;
        ZVAL_INTERNED_STR(&zv, pclose_minus_one_zstr);
        zend_hash_update(attributes, error_message_zstr, &zv);
    } else {
        zval zexit;
        ZVAL_LONG(&zexit, ret);
        zend_hash_update(attributes, cmd_exit_code_zstr, &zexit);
    }

    dd_trace_stop_span_time(span_data);
    ddtrace_close_span_restore_stack(span_data);

    zend_hash_str_del(tracked_streams, (const char *)&stream, sizeof stream);

    return ret;
}

static void dd_proc_wrapper_rsrc_dtor(zend_resource *rsrc) {
    // this is called from the beginning of proc_open_rsrc_dtor,
    // before the process is possibly reaped

    if (tracked_procs) {
        // finishes the span through dd_proc_span_dtor
        zend_hash_index_del(tracked_procs, (zend_ulong)rsrc->handle);
    }
}

static void dd_waitpid(ddtrace_span_data *span_data, dd_proc_span *proc) {
    if (span_data->duration) {
        // already closed
        return;
    }
    zend_array *attributes = ddtrace_property_array(&span_data->property_attributes);

    int wstatus;
    bool exited = false;

    // if FG(pclose_wait) is true, we're called from proc_close,
    // which will wait for the process to exit. We reproduce that behavior
#ifdef _WIN32
    if (FG(pclose_wait)) {
        WaitForSingleObject(proc->childHandle, INFINITE);
    }
    GetExitCodeProcess(proc->childHandle, &wstatus);
    if (wstatus != STILL_ACTIVE) {
        exited = true;
    }
#else
    int opts = FG(pclose_wait) ? 0 : WNOHANG | WUNTRACED;

    int pid_res = -1;
    int pid = proc->child;
    while ((pid_res = waitpid(pid, &wstatus, opts)) == -1 && errno == EINTR) {
    }

    if (pid_res != pid) {
        return;  // 0 was returned (no changed status) or some error
                 // Probably the process is no more/not a child
    }

    if (WIFEXITED(wstatus)) {
        exited = true;
        wstatus = WEXITSTATUS(wstatus);
    } else if (WIFSIGNALED(wstatus)) {
        // wstatus is not modified!
        // note that normal exit code 9 and signal 9 will both result in
        // the value 9 for wstatus (unlike e.g. the shell, which would
        // add 128 to the signal number). This may be strange, but
        // that's how PHP does it in the return value of proc_open
        zval has_signalled_zv;
        ZVAL_INTERNED_STR(&has_signalled_zv, has_signalled_zstr);
        zend_hash_update(attributes, error_message_zstr, &has_signalled_zv);
        exited = true;
    }  // else !FG(pclose_wait) and it hasn't finished
#endif

    if (exited) {
        zval zexit;
        ZVAL_LONG(&zexit, wstatus);

        // set tag 'cmd.exit_code'
        zend_hash_update(attributes, cmd_exit_code_zstr, &zexit);
    }
}

PHP_FUNCTION(DDTrace_Integrations_Exec_proc_assoc_span) {
    zval *zres;
    zend_object *span;

    ZEND_PARSE_PARAMETERS_START(2, 2)
    Z_PARAM_RESOURCE(zres)
    Z_PARAM_OBJ(span)
    ZEND_PARSE_PARAMETERS_END();

    if (Z_RES_TYPE_P(zres) != le_proc || !tracked_procs) {
        RETURN_FALSE;
    }

    php_process_handle *proc_h = Z_RES_P(zres)->ptr;

    dd_proc_span *proc_span = emalloc(sizeof *proc_span);
    proc_span->span = span;
    GC_ADDREF(span);
    proc_span->child = proc_h->child;
#ifdef _WIN32
    proc_span->childHandle = proc_h->childHandle;
#endif

    // The sentinel's ptr must stay NULL; see the comment on dd_proc_span
    zend_resource *proc_span_res = zend_register_resource(NULL, le_proc_span);
    zend_hash_index_update_ptr(tracked_procs, (zend_ulong)proc_span_res->handle, proc_span);

    proc_h->npipes += 1;
    proc_h->pipes = safe_erealloc(proc_h->pipes, proc_h->npipes, sizeof *proc_h->pipes, 0);
    proc_h->pipes[proc_h->npipes - 1] = proc_span_res;

    RETURN_TRUE;
}

PHP_FUNCTION(DDTrace_Integrations_Exec_proc_get_span) {
    zval *zres;

    ZEND_PARSE_PARAMETERS_START(1, 1)
    Z_PARAM_RESOURCE(zres)
    ZEND_PARSE_PARAMETERS_END();

    if (Z_RES_TYPE_P(zres) != le_proc) {
        RETURN_NULL();
    }

    php_process_handle *proc_h = Z_RES_P(zres)->ptr;
    if (proc_h->npipes == 0) {
        RETURN_NULL();
    }

    zend_resource *span_res = proc_h->pipes[proc_h->npipes - 1];
    if (!span_res || span_res->type != le_proc_span || !tracked_procs) {
        RETURN_NULL();
    }

    dd_proc_span *span_h = zend_hash_index_find_ptr(tracked_procs, (zend_ulong)span_res->handle);
    if (!span_h) {
        RETURN_NULL();
    }
    RETURN_OBJ_COPY(span_h->span);
}

// used in testing only
PHP_FUNCTION(DDTrace_Integrations_Exec_proc_get_pid) {
    zval *zres;

    ZEND_PARSE_PARAMETERS_START(1, 1)
    Z_PARAM_RESOURCE(zres)
    ZEND_PARSE_PARAMETERS_END();

    if (Z_RES_TYPE_P(zres) != le_proc) {
        RETURN_NULL();
    }

    php_process_handle *proc_h = Z_RES_P(zres)->ptr;
    RETURN_LONG((long)proc_h->child);
}
PHP_FUNCTION(DDTrace_Integrations_Exec_proc_inject_session_ids) {
    zval *env_zv;

    ZEND_PARSE_PARAMETERS_START(1, 1)
    Z_PARAM_ARRAY_EX(env_zv, 0, 1)
    ZEND_PARSE_PARAMETERS_END();

    zend_array *env = Z_ARR_P(env_zv);

    zval zv;
    ZVAL_STRINGL(&zv, (char *)datadog_formatted_session_id, sizeof(datadog_formatted_session_id));
    zend_hash_str_update(env, "_DD_PARENT_PHP_SESSION_ID", sizeof("_DD_PARENT_PHP_SESSION_ID") - 1, &zv);

    if (datadog_is_empty_session_id(datadog_formatted_root_session_id)) {
        ZVAL_STRINGL(&zv, (char *)datadog_formatted_session_id, sizeof(datadog_formatted_session_id));
    } else {
        ZVAL_STRINGL(&zv, (char *)datadog_formatted_root_session_id, sizeof(datadog_formatted_root_session_id));
    }
    zend_hash_str_update(env, "_DD_ROOT_PHP_SESSION_ID", sizeof("_DD_ROOT_PHP_SESSION_ID") - 1, &zv);
}

PHP_FUNCTION(DDTrace_Integrations_Exec_test_rshutdown) {
    if (zend_parse_parameters_none() != SUCCESS) {
        return;
    }

    ddtrace_exec_handlers_rshutdown();
    dd_exec_init_track_streams();
    dd_exec_init_tracked_procs();
    RETURN_TRUE;
}

void ddtrace_exec_handlers_startup() {
    // popen
    orig_php_stream_stdio_ops_close = php_stream_stdio_ops.close;
    php_stream_stdio_ops.close = dd_php_stdiop_close_wrapper;

    zend_register_functions(NULL, ext_functions, NULL, datadog_module_entry.type);
    cmd_exit_code_zstr = zend_string_init_interned(ZEND_STRL("cmd.exit_code"), 1);
    error_message_zstr = zend_string_init_interned(ZEND_STRL("error.message"), 1);
    has_signalled_zstr = zend_string_init_interned(ZEND_STRL("The process was terminated by a signal"), 1);
    pclose_minus_one_zstr = zend_string_init_interned(ZEND_STRL("Closing popen() stream returned -1"), 1);

    // proc_open
    le_proc = zend_fetch_list_dtor_id("process");
    // we don't have the module number, but it's only relevant for persistent resources anyway
    le_proc_span = zend_register_list_destructors_ex(dd_proc_wrapper_rsrc_dtor, NULL, "process_wrapper", -1);
}

void ddtrace_exec_handlers_shutdown() {
    if (orig_php_stream_stdio_ops_close) {
        php_stream_stdio_ops.close = orig_php_stream_stdio_ops_close;
        orig_php_stream_stdio_ops_close = NULL;
    }
}

void ddtrace_exec_handlers_rinit() {
    // also called when ddtrace is reenabled mid-request.
    // OTOH ddtrace_exec_handlers_rshutdown is not called when ddtrace is
    // disabled because it needs to be called earlier on upon the real rshutodown

    if (PG(during_request_startup)) {
        if (tracked_streams) {
            LOG(WARN, "tracked_streams is non-NULL during request startup");
        }
    } else {
        dd_exec_destroy_tracked_streams();
    }

    dd_exec_init_track_streams();
    // Keep the associations of processes opened before ddtrace was reenabled
    // mid-request: their sentinel resources are still in the pipes arrays
    if (!tracked_procs) {
        dd_exec_init_tracked_procs();
    }
}

void ddtrace_exec_handlers_rshutdown() {
    if (tracked_streams) {
        // generally, a bailout during rshutdown would prevent the rest of the
        // shutdown from that extension from running.
        // Here, we're force-closing streams (the keys of tracked_streams) and
        // potentially destroying spans (the values of tracked_streams).
        // There is at least one avenue for an error to escape: when executing
        // onClose callbacks on spans, if there has already been a PHP timeout,
        // the zai sandbox will let the error escape.
        zend_try {
            zend_ulong h;
            zend_string *key;
            zval *val;
            ZEND_HASH_REVERSE_FOREACH_KEY_VAL(tracked_streams, h, key, val) {
                (void)h;
                (void)val;
                php_stream *stream;
                memcpy(&stream, ZSTR_VAL(key), sizeof stream);
                // manually close the tracked stream on rshutdown in case they
                // lived till the end of the request so we can finish the span
                zend_list_close(stream->res);
            }
            ZEND_HASH_FOREACH_END();

            dd_exec_destroy_tracked_streams();
        } zend_catch {
            LOG(WARN, "Bailout during tracked_streams destruction");
            tracked_streams = NULL;
        } zend_end_try();
    }

    if (tracked_procs) {
        // finish the spans of processes still open while we are still in the
        // request; their sentinel resources are destroyed later and find no
        // entry
        zend_try {
            dd_exec_destroy_tracked_procs();
        } zend_catch {
            LOG(WARN, "Bailout during tracked_procs destruction");
            tracked_procs = NULL;
        } zend_end_try();
    }
}

void ddtrace_exec_handlers_post_deactivate() {
    // tracked_procs lives on the request heap, which PHP resets right after
    // post_deactivate. ddtrace_exec_handlers_rshutdown() normally destroys it,
    // but PHP skips all RSHUTDOWNs when a later module's RINIT bails out, and
    // ddtrace_exec_handlers_rinit() keeps a non-NULL table. Don't let it dangle
    // into the next request.
    tracked_procs = NULL;
}
