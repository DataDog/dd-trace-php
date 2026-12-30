#ifndef ZAI_UHOOK_H
#define ZAI_UHOOK_H

#include <php.h>
#include <sandbox/sandbox.h>

typedef struct {
    zend_object *closure;
    zend_fcall_info_cache fcc;
    bool is_static;
    // The scope fcc is currently rebound to, or NULL while fcc holds the callback's own closure.
    // fcc.called_scope cannot answer that: it follows the hooked late static binding either way.
    zend_class_entry *applied_scope;
    // The object the callback's own closure is bound to, if any.
    zend_object *bound_object;
    // Closures rebound to the scopes this callback has been called on, keyed by class entry and
    // owned by this callback. Only set for a non-static callback, i.e. once fcc.function_handler is
    // set and is_static is false, and allocated lazily on the first rebind.
    HashTable *rebound;
} dd_uhook_callback;

HashTable *dd_uhook_collect_args(zend_execute_data *execute_data);
bool dd_uhook_frame_is_live(zend_execute_data *frame);
HashTable *dd_uhook_symbol_table(zend_execute_data *frame);
void dd_uhook_report_sandbox_error(zend_execute_data *execute_data, zend_object *closure);
void dd_uhook_log_invocation(void (*log)(const char *, ...), zend_execute_data *execute_data, const char *type, zend_object *closure);

void zai_uhook_rinit();
#if PHP_VERSION_ID >= 80000
void zai_uhook_attributes_activate(void);
#endif
void zai_uhook_rshutdown();
void zai_uhook_minit(int module_number);
void zai_uhook_mshutdown();

void dd_uhook_callback_apply_scope(dd_uhook_callback *cb, zend_class_entry *scope);
bool dd_uhook_callback_use_closure(dd_uhook_callback *cb, zend_class_entry *called_scope);
// Note that we cannot access zend_get_called_scope(execute_data) here - we need to have it provided from earlier, it might have been invalidated by now, e.g. in ZEND_NAMED_FUNCTION(zend_closure_internal_handler).
static inline void dd_uhook_callback_ensure_scope(dd_uhook_callback *cb, zend_execute_data *execute_data, zend_class_entry *scope) {
    if (!cb->fcc.function_handler) {
        dd_uhook_callback_apply_scope(cb, scope);
    }
    if (cb->is_static) {
        // A static, internal-function or plain-function callback is never rebound to the hooked
        // object: dd_uhook_callback_apply_scope() has already set fcc up completely.
        return;
    }
    zend_object *this_obj = getThis() ? Z_OBJ(EX(This)) : NULL;
    if (!this_obj && dd_uhook_callback_use_closure(cb, scope)) {
        // A hook on a static method, with a callback that cannot run without its own object.
        return;
    }
    if (scope != cb->applied_scope) {
        dd_uhook_callback_apply_scope(cb, scope);
    }
    cb->fcc.object = this_obj;
}

static inline void dd_uhook_callback_destroy(dd_uhook_callback *cb) {
    if (cb->closure) {
        if (cb->fcc.function_handler && !cb->is_static && cb->rebound) {
            zend_object *rebound;
            ZEND_HASH_FOREACH_PTR(cb->rebound, rebound) {
                OBJ_RELEASE(rebound);
            } ZEND_HASH_FOREACH_END();
            zend_hash_destroy(cb->rebound);
            FREE_HASHTABLE(cb->rebound);
        }
        OBJ_RELEASE(cb->closure);
    }
}

PHP_FUNCTION(DDTrace_trace_function);
PHP_FUNCTION(DDTrace_trace_method);
PHP_FUNCTION(DDTrace_hook_function);
PHP_FUNCTION(DDTrace_hook_method);
PHP_FUNCTION(dd_untrace);
#endif
