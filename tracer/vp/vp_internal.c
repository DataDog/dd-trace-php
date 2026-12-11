#include "vp.h"
#include <stdlib.h>
#include <stddef.h>
#include <zend_closures.h>
#include <zend_exceptions.h>
#include <string.h>
#include <stdbool.h>
#ifdef ZTS
#include <pthread.h>
#endif

/* Virtual patches: wrapping of internal functions/methods.
 *
 *   DDTrace\VirtualPatches\wrap_internal(string $target, \Closure $wrapper): bool
 *   DDTrace\VirtualPatches\unwrap_internal(string $target): bool
 *
 * Design
 *  - wrap_internal() swaps internal_function.handler of the (already loaded) internal function for vp_handler()
 *    and remembers the original handler in a process-global table (persistent memory), keyed by
 *    (function_name pointer, scope pointer). The key is used instead of the zend_function pointer so that copies
 *    of the zend_function made by the engine (Closure::fromCallable('strlen'), strlen(...)) resolve too.
 *    The handler is swapped once and never restored (until MSHUTDOWN); the swap is invisible to observers/interceptors
 *    (ddtrace hooks, zai) since they sit around the handler.
 *  - the closures are per request (request-global registry, thread-local under ZTS), cleared at RSHUTDOWN: after
 *    that vp_handler() just forwards to the original handler.
 *  - calling wrap_internal() again for the same target in the same request REPLACES the closure.
 *  - $callOriginal(array $args) builds a fresh internal call frame and calls the original handler directly (so
 *    observers do not see a second call). The frame's previous frame is the frame that called the wrapped function
 *    (not the wrapper), and its call flags are those of the original call: scope-dependent behaviour of the original
 *    (callable resolution: private/protected methods, self::/parent::/static::; func_get_args(), compact(),
 *    get_called_class(), forbidden dynamic calls), file/line of its warnings and exceptions, and backtraces see the
 *    caller, as without the wrapper. Once the wrapper has returned, a stashed $callOriginal uses the current frame. Array elements that are references are passed as references to by-ref
 *    parameters; other values are wrapped in a temporary reference. String keys (named args) are ignored.
 *  - while the wrapper is running (and not inside callOriginal) nested direct calls of the same target are passed
 *    through to the original, to avoid unbounded recursion.
 *  - limitations: unloaded classes are not handled. A class inheriting a wrapped internal method gets its own copy of
 *    the zend_function: internal classes' copies are swapped too (same key); a user class declared BEFORE the swap
 *    keeps the original handler (not wrapped); if declared after, the copy has vp_handler and resolves by its key
 *    (wrapped). Under ZTS each thread has its own copy of the internal functions (function_copy_ctor): every thread
 *    swaps its copy on its first wrap_internal(); class methods are shared. The handler swap writes to the function
 *    table without stopping other threads (pointer-sized store); only the original-handler table is mutex protected.
 *  - the original handler of a key is process-wide; a zend_function whose handler is vp_handler but whose key this
 *    process never swapped (code compiled by another FPM worker and shared through opcache SHM / the JIT buffer)
 *    falls back to the handler of the function found by name in this process.
 *  - zend_execute_internal is set (8.0+) so that the JIT does not bake the handler pointer into machine code and the
 *    compiler does not emit frameless calls (8.4+), both of which bypass internal_function.handler. Calls evaluated
 *    at compile time by the optimizer (SCCP, constant arguments) always use the original handler.
 *  - the wrapper's return value is checked against the internal function's return type (8.0+, TypeError otherwise)
 *    and shared strings/arrays are separated: the optimizer/JIT trust func_info (types, refcount 1) for the result. */

/* compat shims for PHP < 7.3/7.4 */
#if PHP_VERSION_ID < 70400
typedef __typeof__(((zend_internal_function *) 0)->handler) zif_handler;
#endif
#ifndef ZEND_CALL_HAS_THIS
#define ZEND_CALL_HAS_THIS 0 /* push_call_frame() derives it from the object argument */
#endif
#if PHP_VERSION_ID >= 80000 && !defined(ZEND_TYPE_IS_COMPLEX)
#define ZEND_TYPE_IS_COMPLEX(t) ZEND_TYPE_HAS_CLASS(t) /* 8.0 */
#endif
#ifndef ZEND_FALLTHROUGH
#define ZEND_FALLTHROUGH
#endif
#ifndef XtOffsetOf
#define XtOffsetOf(s, m) offsetof(s, m) /* removed in 8.6 */
#endif
#ifndef ZEND_CALL_DYNAMIC
#define ZEND_CALL_DYNAMIC 0 /* 7.0 */
#endif
#ifndef ZVAL_COPY_DEREF
#define ZVAL_COPY_DEREF(z, v) do { zval *_v = (v); if (Z_ISREF_P(_v)) _v = Z_REFVAL_P(_v); ZVAL_COPY(z, _v); } while (0)
#endif

#ifdef ZTS
#define VP_TLS static TSRM_TLS
static pthread_mutex_t vp_orig_mutex = PTHREAD_MUTEX_INITIALIZER;
#define VP_LOCK() pthread_mutex_lock(&vp_orig_mutex)
#define VP_UNLOCK() pthread_mutex_unlock(&vp_orig_mutex)
#else
#define VP_TLS static
#define VP_LOCK()
#define VP_UNLOCK()
#endif

typedef struct {
    const void *name;
    const void *scope;
} vp_key;

typedef struct {
    zif_handler orig;
} vp_orig_rec;

typedef struct {
    zval closure; /* IS_UNDEF = unwrapped */
    bool active;  /* wrapper running (and not inside callOriginal) */
} vp_entry;

typedef struct {
    zend_function *func;
    zval this_;
    /* the call of the wrapped function, valid while the wrapper runs (see vp_handler) */
    bool has_caller;
    zend_execute_data *caller; /* previous frame of the wrapped call */
    uint32_t call_flags;       /* ZEND_CALL_DYNAMIC of the wrapped call */
#if PHP_VERSION_ID < 70100
    zend_class_entry *eg_scope; /* EG(scope) of the wrapped call (7.0 resolves callables against it) */
#endif
    zend_object std;
} vp_orig_obj;

/* process-global: persistent */
static HashTable vp_orig_table;
static bool vp_orig_table_init;
/* per request */
VP_TLS HashTable vp_registry;
VP_TLS bool vp_registry_init;

static zend_class_entry *vp_orig_ce;
static zend_object_handlers vp_orig_handlers;

static ZEND_NAMED_FUNCTION(vp_handler);
static ZEND_NAMED_FUNCTION(zif_ddtrace_vp_wrap_internal);
static ZEND_NAMED_FUNCTION(zif_ddtrace_vp_unwrap_internal);
static ZEND_NAMED_FUNCTION(vp_orig_invoke);
#if PHP_VERSION_ID >= 80000
static void (*vp_prev_execute_internal)(zend_execute_data *execute_data, zval *return_value);
static void vp_execute_internal(zend_execute_data *execute_data, zval *return_value);
#endif

ZEND_BEGIN_ARG_INFO_EX(vp_arginfo_wrap, 0, 0, 2)
    ZEND_ARG_INFO(0, target)
    ZEND_ARG_INFO(0, wrapper)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_INFO_EX(vp_arginfo_unwrap, 0, 0, 1)
    ZEND_ARG_INFO(0, target)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_INFO_EX(vp_arginfo_invoke, 0, 0, 1)
    ZEND_ARG_INFO(0, args)
ZEND_END_ARG_INFO()

const zend_function_entry ddtrace_vp_internal_functions[] = {
    ZEND_NS_NAMED_FE("DDTrace\\VirtualPatches", wrap_internal, zif_ddtrace_vp_wrap_internal, vp_arginfo_wrap)
    ZEND_NS_NAMED_FE("DDTrace\\VirtualPatches", unwrap_internal, zif_ddtrace_vp_unwrap_internal, vp_arginfo_unwrap)
    ZEND_FE_END
};

static const zend_function_entry vp_orig_methods[] = {
    ZEND_NAMED_ME(__invoke, vp_orig_invoke, vp_arginfo_invoke, ZEND_ACC_PUBLIC)
    ZEND_FE_END
};

/* ---- lifecycle ---- */

static zend_object *vp_orig_create(zend_class_entry *ce);
static void vp_orig_free(zend_object *obj);
#if PHP_VERSION_ID >= 80000
static HashTable *vp_orig_get_gc(zend_object *obj, zval **table, int *n);
#else
static HashTable *vp_orig_get_gc(zval *obj, zval **table, int *n);
#endif
static void vp_entry_dtor(zval *zv);
static void vp_orig_rec_dtor(zval *zv);
static void vp_restore_handlers(HashTable *function_table);
static void *vp_lookup(HashTable *ht, zend_function *func);

void ddtrace_vp_internal_minit(void) {
    zend_hash_init(&vp_orig_table, 8, NULL, vp_orig_rec_dtor, 1);
    vp_orig_table_init = true;
#if PHP_VERSION_ID >= 80000
    /* Only pay the zend_execute_internal cost (disables JIT-baked handler pointers) when virtual patches are in use. */
    if (getenv("DD_VIRTUAL_PATCHES_FILE") || getenv("DD_VIRTUAL_PATCHES_FORCE")) {
        vp_prev_execute_internal = zend_execute_internal;
        zend_execute_internal = vp_execute_internal;
    }
#endif

    zend_class_entry ce;
    INIT_CLASS_ENTRY(ce, "DDTrace\\VirtualPatches\\OriginalCall", vp_orig_methods);
    vp_orig_ce = zend_register_internal_class(&ce);
    vp_orig_ce->create_object = vp_orig_create;
    vp_orig_ce->ce_flags |= ZEND_ACC_FINAL;
    memcpy(&vp_orig_handlers, zend_get_std_object_handlers(), sizeof vp_orig_handlers);
    vp_orig_handlers.offset = XtOffsetOf(vp_orig_obj, std);
    vp_orig_handlers.free_obj = vp_orig_free;
    vp_orig_handlers.clone_obj = NULL;
    vp_orig_handlers.get_gc = vp_orig_get_gc;
}

void ddtrace_vp_internal_rinit(void) {
    zend_hash_init(&vp_registry, 8, NULL, vp_entry_dtor, 0);
    vp_registry_init = true;
}

void ddtrace_vp_internal_rshutdown(void) {
    if (vp_registry_init) {
        vp_registry_init = false;
        zend_hash_destroy(&vp_registry);
    }
}

void ddtrace_vp_internal_mshutdown(void) {
    if (!vp_orig_table_init) {
        return;
    }
#if PHP_VERSION_ID >= 80000
    if (zend_execute_internal == vp_execute_internal) {
        zend_execute_internal = vp_prev_execute_internal;
    }
#endif
    /* Restore the functions that still exist (under ZTS the copies swapped by other threads are gone with them). */
    if (CG(function_table)) {
        vp_restore_handlers(CG(function_table));
    }
    if (CG(class_table)) {
        zend_class_entry *ce;
        ZEND_HASH_FOREACH_PTR(CG(class_table), ce) {
            if (ce->type == ZEND_INTERNAL_CLASS) {
                vp_restore_handlers(&ce->function_table);
            }
        } ZEND_HASH_FOREACH_END();
    }
    zend_hash_destroy(&vp_orig_table);
    vp_orig_table_init = false;
}

static void vp_restore_handlers(HashTable *function_table) {
    zend_function *f;
    ZEND_HASH_FOREACH_PTR(function_table, f) {
        if (f->type == ZEND_INTERNAL_FUNCTION && f->internal_function.handler == vp_handler) {
            vp_orig_rec *rec = vp_lookup(&vp_orig_table, f);
            if (rec) {
                f->internal_function.handler = rec->orig;
            }
        }
    } ZEND_HASH_FOREACH_END();
}

#if PHP_VERSION_ID >= 80000
/* Makes the engine call internal functions through EX(func)->internal_function.handler at run time (see above). */
static void vp_execute_internal(zend_execute_data *execute_data, zval *return_value) {
    if (vp_prev_execute_internal) {
        vp_prev_execute_internal(execute_data, return_value);
    } else {
        execute_internal(execute_data, return_value);
    }
}
#endif

/* ---- registries ---- */

static void vp_orig_rec_dtor(zval *zv) {
    pefree(Z_PTR_P(zv), 1);
}

static void vp_entry_dtor(zval *zv) {
    vp_entry *e = Z_PTR_P(zv);
    zval_ptr_dtor(&e->closure);
    efree(e);
}

static vp_key vp_key_of(zend_function *func) {
    vp_key k;
    memset(&k, 0, sizeof k);
    k.name = func->common.function_name;
    k.scope = func->common.scope;
    return k;
}

/* Looks up by (name, scope); on a miss retries with the scope's ancestors, so that copies of the zend_function made
 * when a class inherits an internal method after the handler was swapped still resolve. */
static void *vp_lookup(HashTable *ht, zend_function *func) {
    vp_key k = vp_key_of(func);
    zend_class_entry *ce = func->common.scope;
    for (;;) {
        void *p = zend_hash_str_find_ptr(ht, (const char *) &k, sizeof k);
        if (p || !ce || !(ce = ce->parent)) {
            return p;
        }
        k.scope = ce;
    }
}

static zif_handler vp_find_orig_by_name(zend_function *func);
static zif_handler vp_find_orig(zend_function *func) {
    zif_handler h = NULL;
    VP_LOCK();
    vp_orig_rec *rec = vp_lookup(&vp_orig_table, func);
    if (rec) {
        h = rec->orig;
    }
    VP_UNLOCK();
    return h ? h : vp_find_orig_by_name(func);
}

/* Slow path: this process never swapped the key of func, but func carries vp_handler (it was copied from a swapped
 * function in another process sharing opcache SHM). The function with the same name in this process (its declaring
 * class for methods) still has the original handler. */
static zif_handler vp_find_orig_by_name(zend_function *func) {
    if (!func->common.function_name) {
        return NULL;
    }
    HashTable *ht = func->common.scope ? &func->common.scope->function_table : EG(function_table);
    zend_string *lc = zend_string_tolower(func->common.function_name);
    zend_function *f = zend_hash_find_ptr(ht, lc);
    zend_string_release(lc);
    if (f && f->type == ZEND_INTERNAL_FUNCTION && f->internal_function.handler != vp_handler) {
        return f->internal_function.handler;
    }
    return NULL;
}

static vp_entry *vp_find_entry(zend_function *func) {
    if (!vp_registry_init) {
        return NULL;
    }
    return vp_lookup(&vp_registry, func);
}

/* ---- target resolution ---- */

static zend_function *vp_resolve(zend_string *target) {
    const char *s = ZSTR_VAL(target);
    size_t len = ZSTR_LEN(target);
    const char *sep = zend_memnstr(s, "::", 2, s + len);
    zend_function *func = NULL;

    if (sep) {
        zend_string *cname = zend_string_init(s, sep - s, 0);
        if (ZSTR_VAL(cname)[0] == '\\') {
            zend_string *t = zend_string_init(ZSTR_VAL(cname) + 1, ZSTR_LEN(cname) - 1, 0);
            zend_string_release(cname);
            cname = t;
        }
        zend_string *lc = zend_string_tolower(cname);
        zend_class_entry *ce = zend_hash_find_ptr(EG(class_table), lc);
        zend_string_release(lc);
        zend_string_release(cname);
        if (ce && ce->type == ZEND_INTERNAL_CLASS) {
            zend_string *m = zend_string_init(sep + 2, len - (sep - s) - 2, 0);
            lc = zend_string_tolower(m);
            func = zend_hash_find_ptr(&ce->function_table, lc);
            zend_string_release(lc);
            zend_string_release(m);
        }
    } else {
        if (len && s[0] == '\\') {
            s++;
            len--;
        }
        zend_string *n = zend_string_init(s, len, 0);
        zend_string *lc = zend_string_tolower(n);
        func = zend_hash_find_ptr(EG(function_table), lc);
        zend_string_release(lc);
        zend_string_release(n);
    }
    if (!func || func->type != ZEND_INTERNAL_FUNCTION || !func->internal_function.handler
        || (func->common.fn_flags & ZEND_ACC_ABSTRACT)) {
        return NULL;
    }
    return func;
}

static void vp_swap_internal_copies(zend_function *func, zif_handler orig);

/* Swaps the handler of func (and of the copies of the method in internal subclasses). The original handler is
 * recorded per key: copies of the same function (other ZTS threads, inherited copies) share it. */
static bool vp_install(zend_function *func) {
    vp_key k = vp_key_of(func);
    bool ok = true;
    VP_LOCK();
    if (func->internal_function.handler != vp_handler) {
        vp_orig_rec *rec = zend_hash_str_find_ptr(&vp_orig_table, (const char *) &k, sizeof k);
        if (rec) {
            /* same key already swapped through another copy: swap this copy if it is a copy of the same original */
            if (func->internal_function.handler == rec->orig) {
                func->internal_function.handler = vp_handler;
            } else {
                ok = false;
            }
        } else {
            rec = pemalloc(sizeof *rec, 1);
            rec->orig = func->internal_function.handler;
            zend_hash_str_add_ptr(&vp_orig_table, (const char *) &k, sizeof k, rec);
            func->internal_function.handler = vp_handler;
            if (func->common.scope) {
                vp_swap_internal_copies(func, rec->orig);
            }
        }
    }
    VP_UNLOCK();
    return ok;
}

/* Internal classes inheriting the method got a copy of the zend_function at MINIT (same name and scope); when func
 * is itself such a copy, the declaring class's function is swapped as well: wrapping is per key. */
static void vp_swap_internal_copies(zend_function *func, zif_handler orig) {
    zend_string *lc = zend_string_tolower(func->common.function_name);
    zend_class_entry *ce;
    ZEND_HASH_FOREACH_PTR(EG(class_table), ce) {
        if (ce->type != ZEND_INTERNAL_CLASS) {
            continue;
        }
        zend_function *f = zend_hash_find_ptr(&ce->function_table, lc);
        if (f && f != func && f->type == ZEND_INTERNAL_FUNCTION && f->common.function_name == func->common.function_name
            && f->common.scope == func->common.scope && f->internal_function.handler == orig) {
            f->internal_function.handler = vp_handler;
        }
    } ZEND_HASH_FOREACH_END();
    zend_string_release(lc);
}

/* ---- PHP functions ---- */

static ZEND_NAMED_FUNCTION(zif_ddtrace_vp_wrap_internal) {
    zend_string *target;
    zval *closure;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "SO", &target, &closure, zend_ce_closure) == FAILURE) {
        return;
    }
    zend_function *func;
    if (!vp_registry_init || !(func = vp_resolve(target)) || !vp_install(func)) {
        RETURN_FALSE;
    }
    vp_key k = vp_key_of(func);
    vp_entry *e = zend_hash_str_find_ptr(&vp_registry, (const char *) &k, sizeof k);
    if (!e) {
        e = emalloc(sizeof *e);
        ZVAL_UNDEF(&e->closure);
        e->active = false;
        zend_hash_str_add_ptr(&vp_registry, (const char *) &k, sizeof k, e);
    }
    zval old = e->closure;
    ZVAL_COPY(&e->closure, closure);
    zval_ptr_dtor(&old);
    RETURN_TRUE;
}

static ZEND_NAMED_FUNCTION(zif_ddtrace_vp_unwrap_internal) {
    zend_string *target;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "S", &target) == FAILURE) {
        return;
    }
    zend_function *func = vp_registry_init ? vp_resolve(target) : NULL;
    vp_entry *e = func ? vp_find_entry(func) : NULL;
    if (!e || Z_TYPE(e->closure) == IS_UNDEF) {
        RETURN_FALSE;
    }
    /* the entry is kept until RSHUTDOWN: a running wrapper may still refer to it */
    zval old = e->closure;
    ZVAL_UNDEF(&e->closure);
    zval_ptr_dtor(&old);
    RETURN_TRUE;
}

/* ---- calling the original handler ---- */

/* Calls orig on a fresh frame. When o has the caller of the wrapped call, the frame is linked to it, skipping the
 * wrapper's frames: EG(current_execute_data)-based lookups (executed/called scope, $this, symbol table, file/line,
 * backtraces) behave as if the caller had called the original directly. */
static void vp_call_original(zif_handler orig, vp_orig_obj *o, zval *thisv, zend_class_entry *scope, HashTable *args,
                             zval *rv) {
    zend_function *func = o->func;
    uint32_t argc = zend_hash_num_elements(args);
    uint32_t info = ZEND_CALL_TOP_FUNCTION | (thisv ? ZEND_CALL_HAS_THIS : 0) | (o->has_caller ? o->call_flags : 0);
    zend_object *obj = thisv ? Z_OBJ_P(thisv) : NULL;
#if PHP_VERSION_ID >= 70400
    zend_execute_data *call = zend_vm_stack_push_call_frame(info, func, argc, obj ? (void *) obj : (void *) scope);
#else
    zend_execute_data *call = zend_vm_stack_push_call_frame(info, func, argc, obj ? obj->ce : scope, obj);
#endif
    uint32_t i = 0;
    zval *v;
    ZEND_HASH_FOREACH_VAL(args, v) {
        i++;
        zval *p = ZEND_CALL_ARG(call, i);
        if (ARG_SHOULD_BE_SENT_BY_REF(func, i)) {
            if (Z_ISREF_P(v)) {
                ZVAL_COPY(p, v);
            } else {
                ZVAL_COPY(p, v);
                ZVAL_NEW_REF(p, p);
            }
        } else {
            ZVAL_COPY_DEREF(p, v);
        }
    } ZEND_HASH_FOREACH_END();

    ZVAL_NULL(rv);
    zend_execute_data *saved = EG(current_execute_data);
    call->prev_execute_data = o->has_caller ? o->caller : saved;
#if PHP_VERSION_ID < 70100
    zend_class_entry *saved_scope = EG(scope);
    if (o->has_caller) {
        EG(scope) = o->eg_scope;
    }
#endif
    EG(current_execute_data) = call;
    zend_try {
        orig(call, rv);
    } zend_catch {
        EG(current_execute_data) = saved;
#if PHP_VERSION_ID < 70100
        EG(scope) = saved_scope;
#endif
        zend_bailout();
    } zend_end_try();
    EG(current_execute_data) = saved;
#if PHP_VERSION_ID < 70100
    EG(scope) = saved_scope;
#endif
    zend_vm_stack_free_args(call);
    zend_vm_stack_free_call_frame(call);
}

static ZEND_NAMED_FUNCTION(vp_orig_invoke) {
    HashTable *args;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "h", &args) == FAILURE) {
        return;
    }
    vp_orig_obj *o = (vp_orig_obj *) ((char *) Z_OBJ_P(getThis()) - XtOffsetOf(vp_orig_obj, std));
    zif_handler orig = o->func ? vp_find_orig(o->func) : NULL;
    if (!orig) {
        zend_throw_error(NULL, "Original handler is not available");
        return;
    }
    vp_entry *e = vp_find_entry(o->func);
    bool was_active = e && e->active;
    if (e) {
        e->active = false;
    }
    zval *thisv = Z_TYPE(o->this_) == IS_OBJECT ? &o->this_ : NULL;
    zend_class_entry *scope = thisv ? Z_OBJCE_P(thisv) : o->func->common.scope;
    vp_call_original(orig, o, thisv, scope, args, return_value);
    if (e && vp_registry_init) {
        e->active = was_active;
    }
}

static zend_object *vp_orig_create(zend_class_entry *ce) {
    vp_orig_obj *o = ecalloc(1, sizeof(vp_orig_obj) + zend_object_properties_size(ce));
    zend_object_std_init(&o->std, ce);
    object_properties_init(&o->std, ce);
    o->std.handlers = &vp_orig_handlers;
    ZVAL_UNDEF(&o->this_);
    return &o->std;
}

static void vp_orig_free(zend_object *obj) {
    vp_orig_obj *o = (vp_orig_obj *) ((char *) obj - XtOffsetOf(vp_orig_obj, std));
    zval_ptr_dtor(&o->this_);
    zend_object_std_dtor(obj);
}

/* exposes the bound $this to the cycle collector (object -> $callOriginal -> object cycles) */
#if PHP_VERSION_ID >= 80000
static HashTable *vp_orig_get_gc(zend_object *obj, zval **table, int *n) {
#else
static HashTable *vp_orig_get_gc(zval *zobj, zval **table, int *n) {
    zend_object *obj = Z_OBJ_P(zobj);
#endif
    vp_orig_obj *o = (vp_orig_obj *) ((char *) obj - XtOffsetOf(vp_orig_obj, std));
    *table = Z_TYPE(o->this_) == IS_OBJECT ? &o->this_ : NULL;
    *n = *table ? 1 : 0;
    return obj->properties;
}

/* creates the $callOriginal closure for the wrapped call execute_data; the caller must clear has_caller when that call
 * returns */
static vp_orig_obj *vp_make_callorig(zval *out, zend_execute_data *execute_data, zval *thisv) {
    zval holder;
    object_init_ex(&holder, vp_orig_ce);
    vp_orig_obj *o = (vp_orig_obj *) ((char *) Z_OBJ(holder) - XtOffsetOf(vp_orig_obj, std));
    o->func = EX(func);
    o->has_caller = true;
    o->caller = EX(prev_execute_data);
    o->call_flags = ZEND_CALL_INFO(execute_data) & ZEND_CALL_DYNAMIC;
#if PHP_VERSION_ID < 70100
    o->eg_scope = EG(scope);
#endif
    if (thisv) {
        ZVAL_COPY(&o->this_, thisv);
    }
    zend_function *m = zend_hash_str_find_ptr(&vp_orig_ce->function_table, "__invoke", sizeof("__invoke") - 1);
#if PHP_VERSION_ID >= 80600
    zend_create_closure(out, m, vp_orig_ce, vp_orig_ce, Z_OBJ(holder));
#else
    zend_create_closure(out, m, vp_orig_ce, vp_orig_ce, &holder);
#endif
    zval_ptr_dtor(&holder);
    return o;
}

/* ---- the replacement handler ---- */

/* The optimizer (SCCP) evaluates calls with constant arguments at compile time by calling the handler with a dummy
 * frame. The wrapper must not run there: the result would be folded into the (cached, shared) op_array. */
static bool vp_in_sccp(zend_execute_data *execute_data) {
#if PHP_VERSION_ID >= 80100
    (void) execute_data;
    return EG(capture_warnings_during_sccp) != 0;
#else
    /* 7.2-7.4: zeroed frame without a previous frame; 8.0: its previous frame is a zeroed dummy frame. Real frames
     * have call info flags (ZEND_CALL_TOP*) when they have no previous frame. */
    zend_execute_data *prev = EX(prev_execute_data);
    if (ZEND_CALL_INFO(execute_data) != 0) {
        return false;
    }
    return !prev || (!prev->prev_execute_data && ZEND_CALL_INFO(prev) == 0);
#endif
}

#if PHP_VERSION_ID >= 80000
static bool vp_return_type_ok(zend_function *func, zval *rv) {
    if (!(func->common.fn_flags & ZEND_ACC_HAS_RETURN_TYPE) || !func->internal_function.arg_info) {
        return true;
    }
    zend_type t = func->internal_function.arg_info[-1].type;
    if (!ZEND_TYPE_IS_SET(t)) {
        return true;
    }
    uint32_t mask = ZEND_TYPE_PURE_MASK(t);
    uint8_t ty = Z_TYPE_P(rv);
    if (mask & (1u << ty)) {
        return true;
    }
    switch (ty) {
        case IS_NULL:
            return (mask & MAY_BE_VOID) != 0;
        case IS_OBJECT:
            if (ZEND_TYPE_IS_COMPLEX(t) || (mask & MAY_BE_STATIC)) {
                return true;
            }
            ZEND_FALLTHROUGH;
        case IS_STRING:
        case IS_ARRAY:
#ifdef MAY_BE_ITERABLE
            if ((mask & MAY_BE_ITERABLE) && ty != IS_STRING) {
                return true;
            }
#endif
            return (mask & MAY_BE_CALLABLE) != 0;
    }
    return false;
}
#endif

/* The engine (optimizer type inference, JIT) trusts the internal function's return type and func_info, which says
 * e.g. that returned strings/arrays have refcount 1. The wrapper's value is made to comply. */
static void vp_fix_return_value(zend_function *func, zval *rv) {
    if (Z_TYPE_P(rv) == IS_UNDEF) {
        ZVAL_NULL(rv);
        return;
    }
    if (Z_ISREF_P(rv)) {
        zval tmp;
        ZVAL_COPY(&tmp, Z_REFVAL_P(rv));
        zval_ptr_dtor(rv);
        ZVAL_COPY_VALUE(rv, &tmp);
    }
    if (EG(exception)) {
        return;
    }
#if PHP_VERSION_ID >= 80000
    if (!vp_return_type_ok(func, rv)) {
        const char *cls = func->common.scope ? ZSTR_VAL(func->common.scope->name) : "";
        zend_type_error("%s%s%s(): Return value of the virtual patch wrapper must not be of type %s", cls,
                        func->common.scope ? "::" : "", ZSTR_VAL(func->common.function_name), zend_zval_type_name(rv));
        zval_ptr_dtor(rv);
        ZVAL_NULL(rv);
        return;
    }
#else
    (void) func;
#endif
    if (Z_TYPE_P(rv) == IS_STRING && Z_REFCOUNTED_P(rv) && Z_REFCOUNT_P(rv) > 1) {
        zend_string *dup = zend_string_init(Z_STRVAL_P(rv), Z_STRLEN_P(rv), 0);
        zval_ptr_dtor(rv);
        ZVAL_NEW_STR(rv, dup);
    } else if (Z_TYPE_P(rv) == IS_ARRAY && (!Z_REFCOUNTED_P(rv) || Z_REFCOUNT_P(rv) > 1)) {
        zend_array *dup = zend_array_dup(Z_ARRVAL_P(rv));
        zval_ptr_dtor(rv);
        ZVAL_ARR(rv, dup);
    }
}

static ZEND_NAMED_FUNCTION(vp_handler) {
    zend_function *func = EX(func);
    zif_handler orig = vp_find_orig(func);
    if (!orig) {
        zend_throw_error(NULL, "Original handler is not available");
        return;
    }
    vp_entry *e = vp_in_sccp(execute_data) ? NULL : vp_find_entry(func);
    if (!e || e->active || Z_TYPE(e->closure) == IS_UNDEF) {
        orig(INTERNAL_FUNCTION_PARAM_PASSTHRU);
        return;
    }

    zval closure, params[3];
    ZVAL_COPY(&closure, &e->closure);

    uint32_t argc = ZEND_NUM_ARGS();
    array_init_size(&params[0], argc);
    for (uint32_t i = 1; i <= argc; i++) {
        zval tmp;
        ZVAL_COPY(&tmp, ZEND_CALL_ARG(execute_data, i));
        zend_hash_next_index_insert(Z_ARRVAL(params[0]), &tmp);
    }
    zval *thisv = getThis();
    if (thisv) {
        ZVAL_COPY(&params[1], thisv);
    } else {
        ZVAL_NULL(&params[1]);
    }
    vp_orig_obj *callorig = vp_make_callorig(&params[2], execute_data, thisv);

    zend_fcall_info fci;
    zend_fcall_info_cache fcc;
    char *err = NULL;
    if (zend_fcall_info_init(&closure, 0, &fci, &fcc, NULL, &err) == SUCCESS) {
        fci.retval = return_value;
        fci.params = params;
        fci.param_count = 3;
        e->active = true;
        zend_try {
            zend_call_function(&fci, &fcc);
        } zend_catch {
            /* fatal error / exit (7.x) in the wrapper: shutdown functions still see the wrapper */
            callorig->has_caller = false;
            if (vp_registry_init) {
                e->active = false;
            }
            zend_bailout();
        } zend_end_try();
        if (vp_registry_init) {
            e->active = false;
        }
        vp_fix_return_value(func, return_value);
    }
    if (err) {
        efree(err);
    }
    callorig->has_caller = false; /* the caller frame may be gone when a stashed $callOriginal is called */
    zval_ptr_dtor(&params[0]);
    zval_ptr_dtor(&params[1]);
    zval_ptr_dtor(&params[2]);
    zval_ptr_dtor(&closure);
}
