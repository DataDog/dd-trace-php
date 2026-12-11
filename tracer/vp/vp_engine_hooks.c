#include "vp.h"
/* Virtual patches: engine hooks (see DESIGN.md, "C API exposed to PHP").
 *
 *   DDTrace\VirtualPatches\engine_hook(string $point, ?string $arg, \Closure $cb): bool
 *   DDTrace\VirtualPatches\engine_unhook_all(): void
 *   DDTrace\VirtualPatches\engine_hook_caps(): array                          ['set_args' => [point, ...]]
 *   DDTrace\VirtualPatches\engine_fire(string $point, array $args, &$out = null): bool      (TEST-ONLY)
 *   DDTrace\VirtualPatches\engine_early_boot(): bool    true while the early boot (below) runs
 *
 * Points:
 *   compile_file             wraps zend_compile_file; cb([path]).
 *   stream_open              $arg = scheme; wraps that wrapper's wops->stream_opener; cb([path, mode, options]).
 *   session_upload_progress  wraps php_rfc1867_callback; cb([key, data]).
 * cb returns true => reject (compile: NULL op_array; stream open: NULL stream; upload progress: see below). An
 * exception thrown by cb stays pending and the intercepted operation fails (upload progress before RINIT: cleared).
 * cb returns an array => replacement arguments, keyed by 0-based position in the cb's args array (stream_open and
 * compile_file only; see engine_hook_caps()). Entries of the wrong type (stream_open: path and mode strings without
 * NUL bytes, options int; compile_file: path string without NUL bytes) or position are ignored. The following callbacks
 * of the point see the replaced values, and the operation then proceeds with them:
 *   stream_open   the original opener of the wrapper chosen for the original URL is called with the new path / mode /
 *                 options (copies kept alive during the call); the wrapper is not looked up again, so a new scheme
 *                 does not select another wrapper (e.g. "HTTPS://x" -> "https://x" stays with the http wrapper).
 *   compile_file  best effort: the filename of a handle not opened yet (ZEND_HANDLE_FILENAME without opened_path,
 *                 e.g. include/require) is replaced, so the next compile_file (opcache, phar, the engine) opens and
 *                 compiles the new path (it is resolved like the original, include_path included). A handle already
 *                 opened (include_once/require_once resolve and open the file first, the main script) cannot be
 *                 redirected: the replacement is ignored (reject is the only option there).
 * Any other return value lets the operation proceed unchanged.
 *
 * The C-level wrappers are process-wide and installed lazily (first engine_hook() for the point), so that they sit on
 * top of whatever was installed before (e.g. opcache's zend_compile_file, session's rfc1867 callback). They stay
 * installed (pass-through when this request has no callback for the point) and are removed at MSHUTDOWN. The registry
 * of closures is per request (thread-local under ZTS). A per-point reentrancy flag keeps callbacks from triggering
 * themselves.
 *
 * session_upload_progress is the exception: a request body is parsed in php_hash_environment(), before any RINIT, so
 * before the PHP engine (and its closures) exist. When virtual patches are enabled, vp.c arms the point at MINIT
 * (ddtrace_vp_engine_hooks_arm_upload_progress(); the module depends on session so that this sits on top of session's
 * callback): the wrapper is installed process-wide, once, and at the first rfc1867 event of a request that arrives
 * before RINIT it runs the early boot function (vp.c: bootstrap.php with engine_early_boot() true, which registers the
 * closures of the patches with a session_upload_progress probe; see Engine::bootEarly()). These closures then see the
 * events at the time they happen and stay registered for the rest of the request (the RINIT boot reuses them). The
 * early boot runs at most once per request; nothing else (no other point, no install_hook) is touched before RINIT.
 *
 * Upload progress reject: the event is not passed to the previous callback (session) when that is safe for its state
 * machine, else the drop is widened so that the session's progress record never gets the event's data:
 *   START       passed on (session allocates its per-upload state there); the rest of the upload is dropped (the
 *               session never learns the progress key: no record).
 *   FORMDATA    not passed on (a rejected progress-key field: the session never learns the key, no record).
 *   FILE_START  not passed on, nor the FILE_DATA / FILE_END of that file (the session would write the byte count
 *   FILE_DATA   of a file it has no entry for: NULL dereference for the first file); FILE_DATA / FILE_END: the file
 *   FILE_END    entry stays as last written.
 *   END         always passed on (the session closes the session and frees its state there): with
 *               session.upload_progress.cleanup=0 the final record is written; it cannot be dropped. */
#include <php.h>
#include <php_ini.h>
#include <main/php_streams.h>
#include <main/rfc1867.h>
#include <zend_closures.h>
#include <zend_exceptions.h>
#include <string.h>
#include <ctype.h>
#include <stdbool.h>
#if defined(ZTS) && !defined(_WIN32)
#include <pthread.h>
static pthread_mutex_t dd_vp_eh_mutex = PTHREAD_MUTEX_INITIALIZER;
#define DD_VP_LOCK() pthread_mutex_lock(&dd_vp_eh_mutex)
#define DD_VP_UNLOCK() pthread_mutex_unlock(&dd_vp_eh_mutex)
#else
#define DD_VP_LOCK() ((void) 0)
#define DD_VP_UNLOCK() ((void) 0)
#endif

#ifdef ZTS
#define DD_VP_TLS static TSRM_TLS
#else
#define DD_VP_TLS static
#endif

#if PHP_VERSION_ID >= 80300
#define DD_VP_RFC_RET zend_result
#else
#define DD_VP_RFC_RET int
#endif

enum { DD_VP_COMPILE_FILE, DD_VP_STREAM_OPEN, DD_VP_UPLOAD_PROGRESS, DD_VP_POINTS };

#define DD_VP_MAX_SLOTS 16
#define DD_VP_SCHEME_MAX 16

/* ---- per request state ------------------------------------------------------------------------------------- */

typedef struct {
    int point;
    char *scheme; /* stream_open only (emalloc'd) */
    zval cb;
} dd_vp_hook;

DD_VP_TLS dd_vp_hook *dd_vp_hooks;
DD_VP_TLS size_t dd_vp_hooks_n, dd_vp_hooks_cap;
DD_VP_TLS bool dd_vp_busy[DD_VP_POINTS];
DD_VP_TLS size_t dd_vp_count[DD_VP_POINTS];
DD_VP_TLS char *dd_vp_progress_key; /* session.upload_progress.prefix + name, learnt from the form data event */
DD_VP_TLS bool dd_vp_request_started; /* RINIT ran (RSHUTDOWN not yet) */
DD_VP_TLS bool dd_vp_early_tried;     /* the early boot ran in this request */
DD_VP_TLS bool dd_vp_in_early_boot;
enum { DD_VP_UP_PASS, DD_VP_UP_DROP_FILE, DD_VP_UP_DROP_UPLOAD };
DD_VP_TLS int dd_vp_up_drop; /* widened upload progress reject (see the header comment) */
#if PHP_VERSION_ID < 80100
DD_VP_TLS zval dd_vp_borrowed_names; /* compile_file replacement filenames referenced by handles (until RSHUTDOWN) */
#endif

/* ---- process wide state (installed wrappers) --------------------------------------------------------------- */

typedef php_stream *(*dd_vp_opener_t)(php_stream_wrapper *wrapper, const char *filename, const char *mode, int options,
    zend_string **opened_path, php_stream_context *context STREAMS_DC);

typedef struct {
    char scheme[DD_VP_SCHEME_MAX];
    php_stream_wrapper *orig;            /* wrapper as found in the hash */
    php_stream_wrapper copy;             /* private copy, installed in the hash (not for in-place slots) */
    const php_stream_wrapper_ops *orig_wops;
    php_stream_wrapper_ops ops;          /* private copy of the ops */
    dd_vp_opener_t orig_opener;
    bool in_place;                       /* wrapper struct is referenced directly by the engine (file): patch wops */
} dd_vp_slot;

static dd_vp_slot dd_vp_slots[DD_VP_MAX_SLOTS];
static unsigned dd_vp_nslots; /* slots are published (release) after being filled; readers do not take the lock */
#ifdef ZTS
#define DD_VP_NSLOTS_GET() __atomic_load_n(&dd_vp_nslots, __ATOMIC_ACQUIRE)
#define DD_VP_NSLOTS_SET(n) __atomic_store_n(&dd_vp_nslots, (n), __ATOMIC_RELEASE)
#else
#define DD_VP_NSLOTS_GET() dd_vp_nslots
#define DD_VP_NSLOTS_SET(n) (dd_vp_nslots = (n))
#endif

static zend_op_array *(*dd_vp_prev_compile_file)(zend_file_handle *, int);
static bool dd_vp_compile_installed;

static DD_VP_RFC_RET (*dd_vp_prev_rfc1867)(unsigned int, void *, void **);
static bool dd_vp_rfc_installed;
static void (*dd_vp_early_boot_fn)(void); /* set at MINIT (armed upload progress point) */
static zend_internal_function dd_vp_frame_fn; /* func of the frame the callbacks run under before RINIT */

/* ---- forward declarations ---------------------------------------------------------------------------------- */

static ZEND_FUNCTION(dd_vp_engine_hook);
static ZEND_FUNCTION(dd_vp_engine_unhook_all);
static ZEND_FUNCTION(dd_vp_engine_fire);
static ZEND_FUNCTION(dd_vp_engine_hook_caps);
static ZEND_FUNCTION(dd_vp_engine_early_boot);
static void dd_vp_free_hooks(void);
static void dd_vp_free_request_names(void);
static int dd_vp_point_from_name(const char *name, size_t len);
static bool dd_vp_install(int point, const char *scheme);
static bool dd_vp_install_stream(const char *scheme);
static void dd_vp_install_compile(void);
static void dd_vp_install_rfc(void);
static int dd_vp_run(int point, const char *scheme, zval *args, bool *changed);
static bool dd_vp_merge_args(int point, zval *args, zval *ret);
static dd_vp_slot *dd_vp_find_slot_by_wrapper(php_stream_wrapper *wrapper);
static dd_vp_slot *dd_vp_find_slot_by_scheme(const char *scheme);
static php_stream *dd_vp_stream_opener(php_stream_wrapper *wrapper, const char *filename, const char *mode, int options,
    zend_string **opened_path, php_stream_context *context STREAMS_DC);
static zend_op_array *dd_vp_compile_file(zend_file_handle *file_handle, int type);
static void dd_vp_compile_set_filename(zend_file_handle *file_handle, zval *path);
static DD_VP_RFC_RET dd_vp_rfc1867_cb(unsigned int event, void *event_data, void **extra);
static void dd_vp_track_progress_key(unsigned int event, void *event_data);
static void dd_vp_early_boot(void);
static bool dd_vp_upload_skipped(unsigned int event);
static bool dd_vp_upload_reject(unsigned int event);
static int dd_vp_run_upload_progress(zval *args);
static void dd_vp_summarize_event(zval *out, unsigned int event, void *event_data);

/* ---- public part: function table and lifecycle -------------------------------------------------------------- */

ZEND_BEGIN_ARG_INFO_EX(dd_vp_arginfo_engine_hook, 0, 0, 3)
    ZEND_ARG_INFO(0, point)
    ZEND_ARG_INFO(0, arg)
    ZEND_ARG_INFO(0, cb)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(dd_vp_arginfo_engine_unhook_all, 0, 0, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(dd_vp_arginfo_engine_fire, 0, 0, 2)
    ZEND_ARG_INFO(0, point)
    ZEND_ARG_INFO(0, args)
    ZEND_ARG_INFO(1, out)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(dd_vp_arginfo_engine_hook_caps, 0, 0, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(dd_vp_arginfo_engine_early_boot, 0, 0, 0)
ZEND_END_ARG_INFO()

const zend_function_entry ddtrace_vp_engine_hooks_functions[] = {
    ZEND_NS_FENTRY("DDTrace\\VirtualPatches", engine_hook, ZEND_FN(dd_vp_engine_hook), dd_vp_arginfo_engine_hook, 0)
    ZEND_NS_FENTRY("DDTrace\\VirtualPatches", engine_unhook_all, ZEND_FN(dd_vp_engine_unhook_all),
        dd_vp_arginfo_engine_unhook_all, 0)
    ZEND_NS_FENTRY("DDTrace\\VirtualPatches", engine_fire, ZEND_FN(dd_vp_engine_fire), dd_vp_arginfo_engine_fire, 0)
    ZEND_NS_FENTRY("DDTrace\\VirtualPatches", engine_hook_caps, ZEND_FN(dd_vp_engine_hook_caps),
        dd_vp_arginfo_engine_hook_caps, 0)
    ZEND_NS_FENTRY("DDTrace\\VirtualPatches", engine_early_boot, ZEND_FN(dd_vp_engine_early_boot),
        dd_vp_arginfo_engine_early_boot, 0)
    ZEND_FE_END
};

void ddtrace_vp_engine_hooks_minit(void) {}

/* MINIT, virtual patches enabled: install the upload progress wrapper now (process-wide, once) and boot the PHP engine
 * with early_boot() at the first rfc1867 event of a request parsed before RINIT (see the header comment). */
void ddtrace_vp_engine_hooks_arm_upload_progress(void (*early_boot)(void)) {
    dd_vp_frame_fn.type = ZEND_INTERNAL_FUNCTION;
    dd_vp_frame_fn.function_name = zend_string_init_interned(ZEND_STRL("{session_upload_progress}"), 1);
    dd_vp_early_boot_fn = early_boot;
    dd_vp_install_rfc();
}

void ddtrace_vp_engine_hooks_rinit(void) {
    memset(dd_vp_busy, 0, sizeof dd_vp_busy);
    dd_vp_request_started = true;
}

void ddtrace_vp_engine_hooks_rshutdown(void) {
    dd_vp_free_hooks();
    dd_vp_free_request_names();
    dd_vp_request_started = false;
    dd_vp_early_tried = false;
    dd_vp_up_drop = DD_VP_UP_PASS;
}

void ddtrace_vp_engine_hooks_mshutdown(void) {
    DD_VP_LOCK();
    if (dd_vp_compile_installed) {
        if (zend_compile_file == dd_vp_compile_file) {
            zend_compile_file = dd_vp_prev_compile_file;
        }
        dd_vp_compile_installed = false;
    }
    if (dd_vp_rfc_installed) {
        if (php_rfc1867_callback == dd_vp_rfc1867_cb) {
            php_rfc1867_callback = dd_vp_prev_rfc1867;
        }
        dd_vp_rfc_installed = false;
    }
    dd_vp_early_boot_fn = NULL;
    HashTable *global = php_stream_get_url_stream_wrappers_hash_global();
    for (unsigned i = DD_VP_NSLOTS_GET(); i-- > 0;) { /* reverse install order */
        dd_vp_slot *s = &dd_vp_slots[i];
        if (s->in_place) {
            if (s->orig->wops == &s->ops) {
                s->orig->wops = (void *) s->orig_wops; /* wops is non-const before 7.3 */
            }
        } else {
            zval *z = zend_hash_str_find(global, s->scheme, strlen(s->scheme));
            if (z && Z_PTR_P(z) == &s->copy) {
                Z_PTR_P(z) = s->orig;
            }
        }
    }
    DD_VP_NSLOTS_SET(0);
    DD_VP_UNLOCK();
}

/* ---- PHP functions ----------------------------------------------------------------------------------------- */

static ZEND_FUNCTION(dd_vp_engine_hook) {
    char *point, *arg = NULL;
    size_t point_len, arg_len = 0;
    zval *cb;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "ss!O", &point, &point_len, &arg, &arg_len, &cb, zend_ce_closure) ==
        FAILURE) {
        return;
    }
    int p = dd_vp_point_from_name(point, point_len);
    if (p < 0 || (p == DD_VP_STREAM_OPEN && (!arg || !arg_len || arg_len >= DD_VP_SCHEME_MAX))) {
        RETURN_FALSE;
    }
    char scheme[DD_VP_SCHEME_MAX] = "";
    if (p == DD_VP_STREAM_OPEN) {
        for (size_t i = 0; i <= arg_len; i++) {
            scheme[i] = (char) tolower((unsigned char) arg[i]);
        }
    }
    if (!dd_vp_install(p, scheme)) {
        RETURN_FALSE;
    }
    if (dd_vp_hooks_n == dd_vp_hooks_cap) {
        dd_vp_hooks_cap = dd_vp_hooks_cap ? dd_vp_hooks_cap * 2 : 8;
        dd_vp_hooks = erealloc(dd_vp_hooks, dd_vp_hooks_cap * sizeof *dd_vp_hooks);
    }
    dd_vp_hook *h = &dd_vp_hooks[dd_vp_hooks_n++];
    h->point = p;
    h->scheme = p == DD_VP_STREAM_OPEN ? estrdup(scheme) : NULL;
    ZVAL_COPY(&h->cb, cb);
    dd_vp_count[p]++;
    RETURN_TRUE;
}

static ZEND_FUNCTION(dd_vp_engine_unhook_all) {
    if (zend_parse_parameters_none() == FAILURE) {
        return;
    }
    dd_vp_free_hooks();
}

/* Capabilities of this build of engine_hook, for feature detection by the PHP engine. */
static ZEND_FUNCTION(dd_vp_engine_hook_caps) {
    if (zend_parse_parameters_none() == FAILURE) {
        return;
    }
    zval set_args;
    array_init(return_value);
    array_init(&set_args);
    add_next_index_string(&set_args, "stream_open");
    add_next_index_string(&set_args, "compile_file");
    add_assoc_zval(return_value, "set_args", &set_args);
    zval early;
    array_init(&early);
    if (dd_vp_early_boot_fn) {
        add_next_index_string(&early, "session_upload_progress");
    }
    add_assoc_zval(return_value, "early_points", &early);
}

/* Whether the running code is the early boot (an rfc1867 event before RINIT, see the header comment). */
static ZEND_FUNCTION(dd_vp_engine_early_boot) {
    if (zend_parse_parameters_none() == FAILURE) {
        return;
    }
    RETURN_BOOL(dd_vp_in_early_boot);
}

/* TEST-ONLY: run the registered callbacks for $point with $args (the single array argument of the callbacks) exactly
 * as the real hook would. Returns whether a callback rejected. For stream_open the scheme is taken from $args[0].
 * $out receives the arguments the operation would proceed with (after replacements returned by the callbacks). */
static ZEND_FUNCTION(dd_vp_engine_fire) {
    char *point;
    size_t point_len;
    zval *args, *out = NULL;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "sa|z", &point, &point_len, &args, &out) == FAILURE) {
        return;
    }
    int p = dd_vp_point_from_name(point, point_len);
    if (p < 0) {
        RETURN_FALSE;
    }
    char scheme[DD_VP_SCHEME_MAX] = "file";
    if (p == DD_VP_STREAM_OPEN) {
        zval *path = zend_hash_index_find(Z_ARRVAL_P(args), 0);
        if (path && Z_TYPE_P(path) == IS_STRING) {
            const char *colon = memchr(Z_STRVAL_P(path), ':', Z_STRLEN_P(path));
            size_t n = colon ? (size_t) (colon - Z_STRVAL_P(path)) : 0;
            if (n && n < sizeof scheme) {
                for (size_t i = 0; i < n; i++) {
                    scheme[i] = (char) tolower((unsigned char) Z_STRVAL_P(path)[i]);
                }
                scheme[n] = '\0';
            }
        }
    }
    zval copy;
    ZVAL_COPY(&copy, args);
    bool changed = false;
    int r = dd_vp_run(p, scheme, &copy, &changed);
    if (out) {
#if PHP_VERSION_ID >= 70400
        ZEND_TRY_ASSIGN_REF_COPY(out, &copy);
#else
        ZVAL_DEREF(out);
        zval_ptr_dtor(out);
        ZVAL_COPY(out, &copy);
#endif
    }
    zval_ptr_dtor(&copy);
    RETURN_BOOL(r > 0);
}

/* ---- registry ---------------------------------------------------------------------------------------------- */

static void dd_vp_free_hooks(void) {
    for (size_t i = 0; i < dd_vp_hooks_n; i++) {
        if (dd_vp_hooks[i].scheme) {
            efree(dd_vp_hooks[i].scheme);
        }
        zval_ptr_dtor(&dd_vp_hooks[i].cb);
    }
    if (dd_vp_hooks) {
        efree(dd_vp_hooks);
    }
    dd_vp_hooks = NULL;
    dd_vp_hooks_n = dd_vp_hooks_cap = 0;
    memset(dd_vp_count, 0, sizeof dd_vp_count);
    if (dd_vp_progress_key) {
        efree(dd_vp_progress_key);
        dd_vp_progress_key = NULL;
    }
}

static void dd_vp_free_request_names(void) {
#if PHP_VERSION_ID < 80100
    zval_ptr_dtor(&dd_vp_borrowed_names);
    ZVAL_UNDEF(&dd_vp_borrowed_names);
#endif
}

static int dd_vp_point_from_name(const char *name, size_t len) {
    if (len == sizeof("compile_file") - 1 && !memcmp(name, "compile_file", len)) return DD_VP_COMPILE_FILE;
    if (len == sizeof("stream_open") - 1 && !memcmp(name, "stream_open", len)) return DD_VP_STREAM_OPEN;
    if (len == sizeof("session_upload_progress") - 1 && !memcmp(name, "session_upload_progress", len))
        return DD_VP_UPLOAD_PROGRESS;
    return -1;
}

/* Runs the callbacks of $point (matching $scheme for stream_open) with the single argument $args.
 * Returns 1 if a callback returned true, -1 if an exception is pending, 0 otherwise. Replacement arguments returned by
 * the callbacks are merged into $args (separated first); *changed tells whether any was. */
static int dd_vp_run(int point, const char *scheme, zval *args, bool *changed) {
    if (dd_vp_busy[point] || EG(exception)) {
        return 0;
    }
    int result = 0;
    dd_vp_busy[point] = true;
    zend_try {
        /* index loop: callbacks may register further hooks (realloc) */
        for (size_t i = 0; i < dd_vp_hooks_n && result == 0; i++) {
            if (dd_vp_hooks[i].point != point) continue;
            if (point == DD_VP_STREAM_OPEN && strcmp(dd_vp_hooks[i].scheme, scheme) != 0) continue;
            zval cb, ret, params[1];
            ZVAL_COPY(&cb, &dd_vp_hooks[i].cb);
            ZVAL_COPY(&params[0], args);
            ZVAL_UNDEF(&ret);
            call_user_function(NULL, NULL, &cb, &ret, 1, params);
            zval_ptr_dtor(&params[0]);
            zval_ptr_dtor(&cb);
            if (EG(exception)) {
                result = -1;
            } else if (Z_TYPE(ret) == IS_TRUE) {
                result = 1;
            } else if (Z_TYPE(ret) == IS_ARRAY && dd_vp_merge_args(point, args, &ret)) {
                *changed = true;
            }
            zval_ptr_dtor(&ret);
        }
    } zend_catch {
        dd_vp_busy[point] = false;
        zend_bailout();
    } zend_end_try();
    dd_vp_busy[point] = false;
    return result;
}

/* Merges the replacement arguments $ret into $args; entries of the wrong position or type are ignored. */
static bool dd_vp_merge_args(int point, zval *args, zval *ret) {
    /* expected type per position, IS_UNDEF = not replaceable */
    static const zend_uchar types[DD_VP_POINTS][3] = {
        [DD_VP_COMPILE_FILE] = {IS_STRING, IS_UNDEF, IS_UNDEF},
        [DD_VP_STREAM_OPEN] = {IS_STRING, IS_STRING, IS_LONG},
        [DD_VP_UPLOAD_PROGRESS] = {IS_UNDEF, IS_UNDEF, IS_UNDEF},
    };
    bool changed = false;
    zend_ulong idx;
    zend_string *key;
    zval *v;
    ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(ret), idx, key, v) {
        ZVAL_DEREF(v);
        if (key || idx >= 3 || types[point][idx] == IS_UNDEF || Z_TYPE_P(v) != types[point][idx]) {
            continue;
        }
        if (Z_TYPE_P(v) == IS_STRING && memchr(Z_STRVAL_P(v), '\0', Z_STRLEN_P(v))) {
            continue; /* handed on as a C string */
        }
        SEPARATE_ARRAY(args);
        Z_TRY_ADDREF_P(v);
        zend_hash_index_update(Z_ARRVAL_P(args), idx, v);
        changed = true;
    } ZEND_HASH_FOREACH_END();
    return changed;
}

static inline bool dd_vp_active(int point) {
    return dd_vp_count[point] > 0 && !dd_vp_busy[point];
}

/* ---- installation ------------------------------------------------------------------------------------------ */

static bool dd_vp_install(int point, const char *scheme) {
    switch (point) {
        case DD_VP_COMPILE_FILE:
            dd_vp_install_compile();
            return true;
        case DD_VP_UPLOAD_PROGRESS:
            dd_vp_install_rfc();
            return true;
        case DD_VP_STREAM_OPEN:
            return dd_vp_install_stream(scheme);
    }
    return false;
}

static void dd_vp_install_compile(void) {
    DD_VP_LOCK();
    if (!dd_vp_compile_installed) {
        dd_vp_prev_compile_file = zend_compile_file;
        zend_compile_file = dd_vp_compile_file;
        dd_vp_compile_installed = true;
    }
    DD_VP_UNLOCK();
}

static void dd_vp_install_rfc(void) {
    DD_VP_LOCK();
    if (!dd_vp_rfc_installed) {
        dd_vp_prev_rfc1867 = php_rfc1867_callback;
        php_rfc1867_callback = dd_vp_rfc1867_cb;
        dd_vp_rfc_installed = true;
    }
    DD_VP_UNLOCK();
}

static bool dd_vp_install_stream(const char *scheme) {
    bool ok = false;
    DD_VP_LOCK();
    if (dd_vp_find_slot_by_scheme(scheme)) {
        ok = true;
    } else if (dd_vp_nslots < DD_VP_MAX_SLOTS) {
        HashTable *global = php_stream_get_url_stream_wrappers_hash_global();
        zval *z = zend_hash_str_find(global, scheme, strlen(scheme));
        /* a wrapper without stream_opener (e.g. glob://, directories only) must not get one: there is nothing to
         * chain to, and the engine reports "wrapper does not support stream open" by itself */
        if (z && ((php_stream_wrapper *) Z_PTR_P(z))->wops->stream_opener) {
            dd_vp_slot *s = &dd_vp_slots[dd_vp_nslots];
            memset(s, 0, sizeof *s);
            strcpy(s->scheme, scheme);
            s->orig = (php_stream_wrapper *) Z_PTR_P(z);
            s->orig_wops = s->orig->wops;
            memcpy(&s->ops, s->orig_wops, sizeof s->ops);
            s->orig_opener = (dd_vp_opener_t) s->orig_wops->stream_opener;
            s->ops.stream_opener = dd_vp_stream_opener;
            /* The plain files wrapper struct (not const, "file") is referenced directly by the engine, so patch its
             * ops in place; all other wrappers may live in .rodata (and are looked up through the hashes), so
             * install a private copy of the wrapper in the hash instead. */
            s->in_place = strcmp(scheme, "file") == 0;
            if (s->in_place) {
                s->orig->wops = &s->ops;
            } else {
                memcpy(&s->copy, s->orig, sizeof s->copy);
                s->copy.wops = &s->ops;
                Z_PTR_P(z) = &s->copy;
                /* A per-request copy of the hash (made once userland registers/unregisters wrappers) may still
                 * point at the original. */
                HashTable *req = php_stream_get_url_stream_wrappers_hash();
                if (req != global) {
                    zval *rz = zend_hash_str_find(req, scheme, strlen(scheme));
                    if (rz && Z_PTR_P(rz) == s->orig) {
                        Z_PTR_P(rz) = &s->copy;
                    }
                }
            }
            DD_VP_NSLOTS_SET(dd_vp_nslots + 1);
            ok = true;
        }
    }
    DD_VP_UNLOCK();
    return ok;
}

static dd_vp_slot *dd_vp_find_slot_by_wrapper(php_stream_wrapper *wrapper) {
    unsigned n = DD_VP_NSLOTS_GET();
    for (unsigned i = 0; i < n; i++) {
        if (wrapper == dd_vp_slots[i].orig || wrapper == &dd_vp_slots[i].copy) {
            return &dd_vp_slots[i];
        }
    }
    /* Another extension copied the wrapper (and our ops) after us and chains to our opener with its own struct:
     * match by the ops label. */
    const char *label = wrapper && wrapper->wops ? wrapper->wops->label : NULL;
    for (unsigned i = 0; label && i < n; i++) {
        if (dd_vp_slots[i].orig_wops->label && strcmp(dd_vp_slots[i].orig_wops->label, label) == 0) {
            return &dd_vp_slots[i];
        }
    }
    return NULL;
}

static dd_vp_slot *dd_vp_find_slot_by_scheme(const char *scheme) {
    unsigned n = DD_VP_NSLOTS_GET();
    for (unsigned i = 0; i < n; i++) {
        if (strcmp(dd_vp_slots[i].scheme, scheme) == 0) {
            return &dd_vp_slots[i];
        }
    }
    return NULL;
}

/* ---- stream_open ------------------------------------------------------------------------------------------- */

static php_stream *dd_vp_stream_opener(php_stream_wrapper *wrapper, const char *filename, const char *mode, int options,
    zend_string **opened_path, php_stream_context *context STREAMS_DC) {
    dd_vp_slot *s = dd_vp_find_slot_by_wrapper(wrapper);
    if (!s) {
        return NULL; /* only installed ops (or copies of them) point here */
    }
    if (dd_vp_active(DD_VP_STREAM_OPEN)) {
        zval args;
        array_init(&args);
        add_next_index_string(&args, filename ? filename : "");
        add_next_index_string(&args, mode ? mode : "");
        add_next_index_long(&args, options);
        bool changed = false;
        int r = dd_vp_run(DD_VP_STREAM_OPEN, s->scheme, &args, &changed);
        if (r != 0) {
            /* rejected, or exception pending: open fails; no error is emitted from here (the caller may still
             * report its generic "failed to open stream: operation failed"). */
            zval_ptr_dtor(&args);
            return NULL;
        }
        if (changed) {
            /* $args holds the (type-checked) replacements and keeps them alive during the call */
            zval *z;
            if ((z = zend_hash_index_find(Z_ARRVAL(args), 0)) && Z_TYPE_P(z) == IS_STRING) filename = Z_STRVAL_P(z);
            if ((z = zend_hash_index_find(Z_ARRVAL(args), 1)) && Z_TYPE_P(z) == IS_STRING) mode = Z_STRVAL_P(z);
            if ((z = zend_hash_index_find(Z_ARRVAL(args), 2)) && Z_TYPE_P(z) == IS_LONG) options = (int) Z_LVAL_P(z);
            php_stream *stream = s->orig_opener(wrapper, filename, mode, options, opened_path, context STREAMS_REL_CC);
            zval_ptr_dtor(&args);
            return stream;
        }
        zval_ptr_dtor(&args);
    }
    return s->orig_opener(wrapper, filename, mode, options, opened_path, context STREAMS_REL_CC);
}

/* ---- compile_file ------------------------------------------------------------------------------------------ */

static zend_op_array *dd_vp_compile_file(zend_file_handle *file_handle, int type) {
    if (dd_vp_active(DD_VP_COMPILE_FILE)) {
        const char *path = "";
#if PHP_VERSION_ID >= 80100
        if (file_handle->opened_path) {
            path = ZSTR_VAL(file_handle->opened_path);
        } else if (file_handle->filename) {
            path = ZSTR_VAL(file_handle->filename);
        }
#else
        if (file_handle->opened_path) {
            path = ZSTR_VAL(file_handle->opened_path);
        } else if (file_handle->filename) {
            path = file_handle->filename;
        }
#endif
        zval args;
        array_init(&args);
        add_next_index_string(&args, path);
        bool changed = false;
        int r = dd_vp_run(DD_VP_COMPILE_FILE, NULL, &args, &changed);
        if (r == 0 && changed) {
            dd_vp_compile_set_filename(file_handle, zend_hash_index_find(Z_ARRVAL(args), 0));
        }
        zval_ptr_dtor(&args);
        if (r != 0) {
            return NULL;
        }
    }
    return dd_vp_prev_compile_file(file_handle, type);
}

/* Replaces the filename of a handle not opened yet; ignored for an opened one (see the header comment). */
static void dd_vp_compile_set_filename(zend_file_handle *file_handle, zval *path) {
    if (!path || Z_TYPE_P(path) != IS_STRING || file_handle->type != ZEND_HANDLE_FILENAME || file_handle->opened_path) {
        return;
    }
#if PHP_VERSION_ID >= 80100
    /* the handle owns its filename (released by zend_destroy_file_handle) */
    zend_string *old = file_handle->filename;
    file_handle->filename = zend_string_copy(Z_STR_P(path));
    if (old) {
        zend_string_release(old);
    }
#else
    if (file_handle->free_filename) {
        /* owned by the handle (efree'd by its dtor) */
        efree((char *) file_handle->filename);
        file_handle->filename = estrndup(Z_STRVAL_P(path), Z_STRLEN_P(path));
    } else {
        /* borrowed (e.g. compile_filename() passes ZSTR_VAL of its argument), and a copy of the handle may sit in
         * CG(open_files) until the end of the request: keep the replacement alive until RSHUTDOWN */
        if (Z_TYPE(dd_vp_borrowed_names) != IS_ARRAY) {
            array_init(&dd_vp_borrowed_names);
        }
        zval keep;
        ZVAL_COPY(&keep, path);
        add_next_index_zval(&dd_vp_borrowed_names, &keep);
        file_handle->filename = Z_STRVAL_P(path);
    }
#endif
}

/* ---- session_upload_progress ------------------------------------------------------------------------------- */

static DD_VP_RFC_RET dd_vp_rfc1867_cb(unsigned int event, void *event_data, void **extra) {
    if (!dd_vp_request_started && !dd_vp_early_tried && dd_vp_early_boot_fn) {
        dd_vp_early_tried = true;
        dd_vp_early_boot();
    }
    if (event == MULTIPART_EVENT_START) {
        dd_vp_up_drop = DD_VP_UP_PASS;
    }
    bool pass = !dd_vp_upload_skipped(event);
    if (dd_vp_active(DD_VP_UPLOAD_PROGRESS)) {
        dd_vp_track_progress_key(event, event_data);
        zval args, data;
        array_init(&args);
        add_next_index_string(&args, dd_vp_progress_key ? dd_vp_progress_key : "");
        dd_vp_summarize_event(&data, event, event_data);
        add_next_index_zval(&args, &data);
        int r = dd_vp_run_upload_progress(&args);
        zval_ptr_dtor(&args);
        if (r != 0 && !dd_vp_upload_reject(event)) {
            pass = false;
        }
    }
    if (event == MULTIPART_EVENT_END) {
        dd_vp_up_drop = DD_VP_UP_PASS;
    }
    if (!pass) {
        return SUCCESS; /* not passed to the previous callback (session) */
    }
    return dd_vp_prev_rfc1867 ? dd_vp_prev_rfc1867(event, event_data, extra) : SUCCESS;
}

/* dd_vp_run() for upload progress. Before RINIT there is no PHP frame: an exception leaving the callback would be
 * promoted to a fatal error ("Uncaught ..."), so run under a frame of an internal function (backtraces need a func),
 * which keeps it pending, and clear it (nothing could receive it). */
static int dd_vp_run_upload_progress(zval *args) {
    bool changed = false; /* replacements are not supported here (dd_vp_merge_args) */
    if (EG(current_execute_data) || !dd_vp_frame_fn.function_name) {
        return dd_vp_run(DD_VP_UPLOAD_PROGRESS, NULL, args, &changed);
    }
    zend_execute_data dummy_frame = {0};
    dummy_frame.func = (zend_function *) &dd_vp_frame_fn;
    volatile int r = 0;
    EG(current_execute_data) = &dummy_frame;
    zend_try {
        r = dd_vp_run(DD_VP_UPLOAD_PROGRESS, NULL, args, &changed);
    } zend_catch {
        EG(current_execute_data) = NULL;
        zend_bailout();
    } zend_end_try();
    EG(current_execute_data) = NULL;
    if (EG(exception)) {
        zend_clear_exception();
    }
    return r;
}

/* Runs the early boot function (the first rfc1867 event of a request, before RINIT). */
static void dd_vp_early_boot(void) {
    dd_vp_in_early_boot = true;
    dd_vp_early_boot_fn();
    dd_vp_in_early_boot = false;
    if (EG(exception)) {
        zend_clear_exception();
    }
}

/* Whether a previous reject of this upload drops $event too (see the header comment). */
static bool dd_vp_upload_skipped(unsigned int event) {
    switch (event) {
        case MULTIPART_EVENT_START:
        case MULTIPART_EVENT_END:
            return false;
        case MULTIPART_EVENT_FILE_START:
            if (dd_vp_up_drop == DD_VP_UP_DROP_FILE) {
                dd_vp_up_drop = DD_VP_UP_PASS; /* defensive: the previous file had no FILE_END */
            }
            return dd_vp_up_drop == DD_VP_UP_DROP_UPLOAD;
        case MULTIPART_EVENT_FILE_END:
            if (dd_vp_up_drop == DD_VP_UP_DROP_FILE) {
                dd_vp_up_drop = DD_VP_UP_PASS; /* the dropped file ends here */
                return true;
            }
            return dd_vp_up_drop == DD_VP_UP_DROP_UPLOAD;
        case MULTIPART_EVENT_FILE_DATA:
            return dd_vp_up_drop != DD_VP_UP_PASS;
        default: /* FORMDATA */
            return dd_vp_up_drop == DD_VP_UP_DROP_UPLOAD;
    }
}

/* A callback rejected $event: returns whether the event must still be passed on (START, END), recording how far the
 * drop extends (see the header comment). */
static bool dd_vp_upload_reject(unsigned int event) {
    switch (event) {
        case MULTIPART_EVENT_START:
            dd_vp_up_drop = DD_VP_UP_DROP_UPLOAD;
            return true;
        case MULTIPART_EVENT_END:
            return true;
        case MULTIPART_EVENT_FILE_START:
        case MULTIPART_EVENT_FILE_DATA:
            if (dd_vp_up_drop == DD_VP_UP_PASS) {
                dd_vp_up_drop = DD_VP_UP_DROP_FILE;
            }
            return false;
        default: /* FORMDATA, FILE_END */
            return false;
    }
}

/* The progress key is session.upload_progress.prefix + value of the POST field session.upload_progress.name. */
static void dd_vp_track_progress_key(unsigned int event, void *event_data) {
    if (event == MULTIPART_EVENT_START && dd_vp_progress_key) {
        efree(dd_vp_progress_key);
        dd_vp_progress_key = NULL;
    } else if (event == MULTIPART_EVENT_FORMDATA) {
        multipart_event_formdata *fd = event_data;
        const char *name = zend_ini_string("session.upload_progress.name", sizeof("session.upload_progress.name") - 1, 0);
        const char *prefix =
            zend_ini_string("session.upload_progress.prefix", sizeof("session.upload_progress.prefix") - 1, 0);
        if (name && *name && fd->name && fd->value && *fd->value && strcmp(fd->name, name) == 0) {
            if (dd_vp_progress_key) {
                efree(dd_vp_progress_key);
            }
            spprintf(&dd_vp_progress_key, 0, "%s%s", prefix ? prefix : "", *fd->value);
        }
    }
}

static void dd_vp_summarize_event(zval *out, unsigned int event, void *event_data) {
    array_init(out);
    add_assoc_long(out, "event", (zend_long) event);
    switch (event) {
        case MULTIPART_EVENT_START:
            add_assoc_long(out, "content_length", (zend_long) ((multipart_event_start *) event_data)->content_length);
            break;
        case MULTIPART_EVENT_FORMDATA: {
            multipart_event_formdata *e = event_data;
            add_assoc_long(out, "bytes", (zend_long) e->post_bytes_processed);
            if (e->name) add_assoc_string(out, "name", e->name);
            break;
        }
        case MULTIPART_EVENT_FILE_START: {
            multipart_event_file_start *e = event_data;
            add_assoc_long(out, "bytes", (zend_long) e->post_bytes_processed);
            if (e->name) add_assoc_string(out, "name", e->name);
            if (e->filename && *e->filename) add_assoc_string(out, "filename", *e->filename);
            break;
        }
        case MULTIPART_EVENT_FILE_DATA:
            add_assoc_long(out, "bytes", (zend_long) ((multipart_event_file_data *) event_data)->post_bytes_processed);
            break;
        case MULTIPART_EVENT_FILE_END: {
            multipart_event_file_end *e = event_data;
            add_assoc_long(out, "bytes", (zend_long) e->post_bytes_processed);
            if (e->temp_filename) add_assoc_string(out, "filename", e->temp_filename);
            break;
        }
        case MULTIPART_EVENT_END:
            add_assoc_long(out, "bytes", (zend_long) ((multipart_event_end *) event_data)->post_bytes_processed);
            break;
    }
}
