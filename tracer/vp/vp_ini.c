#include "vp.h"
/* Virtual patches: the setIni action (PATCH_MODEL.md "Handler API", `setIni(name, value, pin = false)`;
 * native: `set_ini()` of the Native API, vp_native.c).
 *
 *   DDTrace\VirtualPatches\ini_set_internal(string $name, string $value, bool $pin = false): bool
 *   DDTrace\VirtualPatches\ini_restore_all(): void
 *
 * ini_set_internal() sets an INI entry for the rest of the current request, whatever its
 * changeability (INI_ALL, PERDIR or SYSTEM): zend_alter_ini_entry_ex(force_change) at stage
 * RUNTIME. The engine records the entry in EG(modified_ini_directives) as for ini_set(), so
 * zend_ini_deactivate() restores the original at the end of the request. The entry's on_modify
 * handler runs as for any runtime change: a handler refusing the value (e.g. session settings once
 * headers are sent or a session is active) makes the call return false and changes nothing.
 * Diagnostics raised by that handler are suppressed (they are the tracer's, not the application's).
 * Returns false as well for an unknown entry. Does not check the mode: callers do (the PHP engine
 * only calls it in enforce; vp_native.c's set_ini() checks the patch's mode).
 *
 * $pin: later runtime changes of the entry by the application are refused for the rest of the
 * request: ini_set()/ini_alter() return false, ini_restore() does nothing, and so do the wrappers
 * that change INI entries at runtime (set_include_path(), assert_options(), session_*() setters,
 * ...). Implemented by replacing the entry's on_modify with a wrapper that fails every
 * ZEND_INI_STAGE_RUNTIME change and forwards every other stage to the original handler (with the
 * entry's own mh_arg1..3). Under ZTS every thread has its own copy of the INI entries
 * (zend_copy_ini_directives), so the swap is local to the request's thread. A later
 * ini_set_internal() of a pinned entry is allowed (and keeps the pin). Not covered: changes that
 * bypass on_modify (error_reporting() writes the entry directly).
 *
 * Request end: ddtrace_vp_ini_deactivate() (from the zend_extension deactivate hook, after every
 * module's RSHUTDOWN, before zend_ini_deactivate(); not at the tracer's RSHUTDOWN, since modules
 * whose RSHUTDOWN runs after the tracer's, e.g. session writing its data, must still see the
 * values) puts the original on_modify handlers back; the engine then restores the values.
 * ini_restore_all() does the same mid-request and also restores the values (to what they were
 * before the first ini_set_internal() of the request), for simulated request cycles in one PHP
 * request (Engine::endRequest(false): tests, harness). RINIT and MSHUTDOWN put back any on_modify
 * left behind by a request whose deactivate hook did not run. RINIT must keep the records of the
 * current request: setIni can run before RINIT (the early boot at the first rfc1867 event of a body
 * parsed before RINIT, vp_engine_hooks.c). A record is a leftover when its entry is no longer in
 * EG(modified_ini_directives): zend_ini_deactivate() of the earlier request emptied it, while our
 * forced change of this request put the entry there.
 *
 * Records live in a thread-local, persistent (malloc) table, so that a leftover from such a request
 * is still valid memory; the request-allocated values it references are then dropped unreleased. */
#include <php_ini.h>
#include <zend_ini.h>

#ifdef ZTS
#define DD_VP_INI_TLS static TSRM_TLS
#else
#define DD_VP_INI_TLS static
#endif

typedef ZEND_INI_MH((*dd_vp_on_modify_fn));

typedef struct {
    zend_ini_entry *entry;
    dd_vp_on_modify_fn orig_on_modify; /* valid while pinned */
    bool pinned;
    bool prev_modified;     /* the entry was already modified (e.g. by ini_set) before our first set */
    zend_string *prev_value; /* its value then (a reference), when prev_modified */
    zend_string *set_value;  /* the entry's value after our last set (identity only, not a reference) */
} dd_vp_ini_rec;

DD_VP_INI_TLS HashTable *dd_vp_ini_recs; /* entry name -> dd_vp_ini_rec *, persistent */
DD_VP_INI_TLS bool dd_vp_ini_bypass;     /* our own change of a pinned entry */

static bool dd_vp_ini_set_str(zend_string *name, zend_string *value, bool pin);
/* how the records are dropped */
enum { DD_VP_INI_LIVE, DD_VP_INI_DEACTIVATE, DD_VP_INI_STALE };
static void dd_vp_ini_cleanup(int how);
static ZEND_INI_MH(dd_vp_ini_pinned_on_modify);

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_ini_set_internal, 0, 0, 2)
    ZEND_ARG_INFO(0, name)
    ZEND_ARG_INFO(0, value)
    ZEND_ARG_INFO(0, pin)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_ini_restore_all, 0, 0, 0)
ZEND_END_ARG_INFO()

static ZEND_NAMED_FUNCTION(dd_vp_zif_ini_set_internal);
static ZEND_NAMED_FUNCTION(dd_vp_zif_ini_restore_all);

const zend_function_entry ddtrace_vp_ini_functions[] = {
    ZEND_NS_NAMED_FE("DDTrace\\VirtualPatches", ini_set_internal, dd_vp_zif_ini_set_internal, arginfo_dd_vp_ini_set_internal)
    ZEND_NS_NAMED_FE("DDTrace\\VirtualPatches", ini_restore_all, dd_vp_zif_ini_restore_all, arginfo_dd_vp_ini_restore_all)
    ZEND_FE_END
};

/* ---- lifecycle ---------------------------------------------------------------------- */

void ddtrace_vp_ini_minit(void) {}

static int dd_vp_ini_drop_leftover(zval *zv) {
    dd_vp_ini_rec *rec = Z_PTR_P(zv);
    zend_ini_entry *entry = rec->entry;
    /* also our value: a per-directory setting of the same entry before RINIT (e.g. .user.ini)
     * puts the entry back in the table too */
    if (EG(modified_ini_directives) && entry->modified && entry->value == rec->set_value &&
        zend_hash_find_ptr(EG(modified_ini_directives), entry->name) == entry) {
        return ZEND_HASH_APPLY_KEEP; /* set in this request, before RINIT */
    }
    if (rec->pinned) {
        entry->on_modify = rec->orig_on_modify;
    }
    rec->prev_value = NULL; /* freed with the earlier request's heap */
    return ZEND_HASH_APPLY_REMOVE;
}

void ddtrace_vp_ini_rinit(void) {
    /* leftovers of an earlier request whose deactivate hook did not run (values already restored
     * by the engine, its request-allocated strings freed): put back their on_modify handlers */
    if (dd_vp_ini_recs) {
        zend_hash_apply(dd_vp_ini_recs, dd_vp_ini_drop_leftover);
    }
}

void ddtrace_vp_ini_deactivate(void) { dd_vp_ini_cleanup(DD_VP_INI_DEACTIVATE); }

void ddtrace_vp_ini_mshutdown(void) {
    dd_vp_ini_cleanup(DD_VP_INI_STALE);
    if (dd_vp_ini_recs) {
        zend_hash_destroy(dd_vp_ini_recs);
        free(dd_vp_ini_recs);
        dd_vp_ini_recs = NULL;
    }
}

bool ddtrace_vp_ini_set(const char *name, size_t name_len, const char *value, size_t value_len, bool pin) {
    if (!name || !value) {
        return false;
    }
    zend_string *n = zend_string_init(name, name_len, 0);
    zend_string *v = zend_string_init(value, value_len, 0);
    bool ok = dd_vp_ini_set_str(n, v, pin);
    zend_string_release(n);
    zend_string_release(v);
    return ok;
}

/* ---- PHP functions ------------------------------------------------------------------ */

static ZEND_NAMED_FUNCTION(dd_vp_zif_ini_set_internal) {
    zend_string *name, *value;
#if PHP_VERSION_ID < 80000
    zend_bool pin = 0;
#else
    bool pin = false;
#endif
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "SS|b", &name, &value, &pin) == FAILURE) {
        RETURN_FALSE;
    }
    RETURN_BOOL(dd_vp_ini_set_str(name, value, pin));
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_ini_restore_all) {
    if (zend_parse_parameters_none() == FAILURE) {
        return;
    }
    dd_vp_ini_cleanup(DD_VP_INI_LIVE);
}

/* ---- implementation ----------------------------------------------------------------- */

static void dd_vp_ini_rec_free(zval *zv) { free(Z_PTR_P(zv)); }

/* Our changes run the entries' on_modify handlers at stage RUNTIME; their diagnostics (e.g. session's
 * "cannot be changed after headers have already been sent") are the tracer's, not the application's:
 * keep them from the application's error handler, the output and the log. The bypass flag lets our
 * change through a pinned entry's wrapper. */
typedef struct {
    zval handler;
    int reporting;
    bool bypass;
} dd_vp_ini_quiet;

static void dd_vp_ini_quiet_begin(dd_vp_ini_quiet *q) {
    ZVAL_COPY_VALUE(&q->handler, &EG(user_error_handler));
    ZVAL_UNDEF(&EG(user_error_handler));
    q->reporting = EG(error_reporting);
    EG(error_reporting) = 0;
    q->bypass = dd_vp_ini_bypass;
    dd_vp_ini_bypass = true;
}

static void dd_vp_ini_quiet_end(dd_vp_ini_quiet *q) {
    dd_vp_ini_bypass = q->bypass;
    EG(error_reporting) = q->reporting;
    if (Z_TYPE(EG(user_error_handler)) != IS_UNDEF) {
        zval_ptr_dtor(&EG(user_error_handler)); /* set by an on_modify handler: not ours to keep */
    }
    ZVAL_COPY_VALUE(&EG(user_error_handler), &q->handler);
}

static bool dd_vp_ini_set_str(zend_string *name, zend_string *value, bool pin) {
    if (!EG(ini_directives)) {
        return false;
    }
    zend_ini_entry *entry = zend_hash_find_ptr(EG(ini_directives), name);
    if (!entry) {
        return false;
    }
    if (!dd_vp_ini_recs) {
        dd_vp_ini_recs = malloc(sizeof(HashTable));
        if (!dd_vp_ini_recs) {
            return false;
        }
        zend_hash_init(dd_vp_ini_recs, 8, NULL, dd_vp_ini_rec_free, 1);
    }
    dd_vp_ini_rec *rec = zend_hash_find_ptr(dd_vp_ini_recs, entry->name);
    bool fresh = rec == NULL;
    if (fresh) {
        rec = calloc(1, sizeof *rec);
        if (!rec) {
            return false;
        }
        rec->entry = entry;
        rec->prev_modified = entry->modified;
        if (entry->modified && entry->value) {
            rec->prev_value = zend_string_copy(entry->value);
        }
    }

    dd_vp_ini_quiet q;
    dd_vp_ini_quiet_begin(&q);
    bool ok = false;
    zend_try {
        ok = zend_alter_ini_entry_ex(entry->name, value, ZEND_INI_SYSTEM, ZEND_INI_STAGE_RUNTIME, 1) == SUCCESS;
    } zend_catch {
        dd_vp_ini_quiet_end(&q);
        zend_bailout();
    } zend_end_try();
    dd_vp_ini_quiet_end(&q);

    if (!ok) {
        if (fresh) {
            if (rec->prev_value) {
                zend_string_release(rec->prev_value);
            }
            free(rec);
        }
        return false;
    }
    if (fresh) {
        zend_hash_add_new_ptr(dd_vp_ini_recs, entry->name, rec);
    }
    rec->set_value = entry->value;
    if (pin && !rec->pinned) {
        rec->orig_on_modify = entry->on_modify;
        entry->on_modify = dd_vp_ini_pinned_on_modify;
        rec->pinned = true;
    }
    return true;
}

static ZEND_INI_MH(dd_vp_ini_pinned_on_modify) {
    dd_vp_ini_rec *rec = dd_vp_ini_recs ? zend_hash_find_ptr(dd_vp_ini_recs, entry->name) : NULL;
    if (!rec || !rec->pinned) {
        return FAILURE; /* not reached: the wrapper is only installed while the record exists */
    }
    if (stage == ZEND_INI_STAGE_RUNTIME && !dd_vp_ini_bypass) {
        return FAILURE; /* pinned: the application cannot change it for the rest of the request */
    }
    if (!rec->orig_on_modify) {
        return SUCCESS;
    }
    return rec->orig_on_modify(entry, new_value, mh_arg1, mh_arg2, mh_arg3, stage);
}

/* Restore the value of a non-pinned entry to what it was before our first set (mid-request). */
static void dd_vp_ini_restore_value(dd_vp_ini_rec *rec) {
    zend_ini_entry *entry = rec->entry;
    if (rec->prev_modified) {
        if (rec->prev_value) {
            zend_alter_ini_entry_ex(entry->name, rec->prev_value, ZEND_INI_SYSTEM, ZEND_INI_STAGE_RUNTIME, 1);
        }
        return;
    }
    if (!entry->modified) {
        return;
    }
    /* zend_restore_ini_entry() refuses entries that are not INI_USER at stage RUNTIME; on success
     * it resets modifiable to orig_modifiable itself */
    int modifiable = entry->modifiable;
    entry->modifiable |= ZEND_INI_USER;
    if (zend_restore_ini_entry(entry->name, ZEND_INI_STAGE_RUNTIME) == FAILURE || entry->modified) {
        entry->modifiable = modifiable;
    }
}

/* Put back every pinned entry's on_modify and drop the records. LIVE (ini_restore_all(), in a live
 * request): also restore the values. DEACTIVATE: the engine restores the values right after
 * (zend_ini_deactivate). STALE (MSHUTDOWN: a request that never reached deactivate): its
 * request-allocated strings are gone, drop them unreleased. */
static void dd_vp_ini_cleanup(int how) {
    if (!dd_vp_ini_recs || zend_hash_num_elements(dd_vp_ini_recs) == 0) {
        return;
    }
    dd_vp_ini_rec *rec;
    ZEND_HASH_FOREACH_PTR(dd_vp_ini_recs, rec) {
        if (rec->pinned) {
            rec->entry->on_modify = rec->orig_on_modify;
            rec->pinned = false;
        }
    }
    ZEND_HASH_FOREACH_END();
    if (how == DD_VP_INI_LIVE) {
        dd_vp_ini_quiet q;
        dd_vp_ini_quiet_begin(&q);
        zend_try {
            ZEND_HASH_FOREACH_PTR(dd_vp_ini_recs, rec) {
                dd_vp_ini_restore_value(rec);
            }
            ZEND_HASH_FOREACH_END();
        } zend_catch {
            dd_vp_ini_quiet_end(&q);
            zend_bailout();
        } zend_end_try();
        dd_vp_ini_quiet_end(&q);
    }
    ZEND_HASH_FOREACH_PTR(dd_vp_ini_recs, rec) {
        if (rec->prev_value && how != DD_VP_INI_STALE) {
            zend_string_release(rec->prev_value);
        }
        rec->prev_value = NULL;
    }
    ZEND_HASH_FOREACH_END();
    zend_hash_clean(dd_vp_ini_recs);
}
