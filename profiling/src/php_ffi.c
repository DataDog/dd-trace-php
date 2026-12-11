#include "php_ffi.h"

#ifdef PROFILING
#include <ext/configuration.h>
#ifdef TRACER
#include <ext/process_tags.h>
#include <tracer/profiling.h>
#endif
#endif

#include <assert.h>
#include <stdlib.h>
#include <stdint.h>
#include <stdio.h>
#include <string.h>
#include "SAPI.h"

const char *datadog_extension_build_id(void) { return ZEND_EXTENSION_BUILD_ID; }
const char *datadog_module_build_id(void) { return ZEND_MODULE_BUILD_ID; }

#ifdef __linux__
// Standard OTel context providers export this TLS symbol globally. Cache its
// address per thread because dynamic TLS addresses differ between threads.
static void *datadog_php_profiling_inactive_otel_thread_context = NULL;
static __thread void **datadog_php_profiling_otel_thread_context_slot = NULL;

const void *datadog_php_profiling_get_otel_thread_context(void) {
    if (!datadog_php_profiling_otel_thread_context_slot) {
        datadog_php_profiling_otel_thread_context_slot =
            DL_FETCH_SYMBOL(NULL, "otel_thread_ctx_v1");
        if (!datadog_php_profiling_otel_thread_context_slot) {
            datadog_php_profiling_otel_thread_context_slot =
                &datadog_php_profiling_inactive_otel_thread_context;
        }
    }
    return *datadog_php_profiling_otel_thread_context_slot;
}
#endif

static ddtrace_profiling_context noop_get_profiling_context(void) {
    return (ddtrace_profiling_context){0, 0};
}

static zend_string *noop_get_process_tags_serialized(void) {
    return NULL;
}

#if PHP_VERSION_ID >= 80300
const char *php_version(void);
unsigned int php_version_id(void);
#else
// Forward declare zend_get_constant_str which will be used to polyfill the
// php_version_id function.
zval *zend_get_constant_str(const char *name, size_t name_len);

// Error helper in rare case of error for `php_version_id` shim.
ZEND_COLD zend_never_inline ZEND_NORETURN static void exit_php_version_id(zval *constant_str) {
    const char *message = constant_str != NULL
        ? "error looking up PHP_VERSION_ID: expected lval return type"
        : "error looking up PHP_VERSION_ID: constant not found";
    fprintf(stderr, "%s", message);
    exit(EXIT_FAILURE);
}

static unsigned int php_version_id(void) {
    zval *constant_str = zend_get_constant_str(ZEND_STRL("PHP_VERSION_ID"));
    if (EXPECTED(constant_str && Z_TYPE_P(constant_str))) {
        return Z_LVAL_P(constant_str);
    }

    // This branch should be dead code, just being defensive. The constant
    // PHP_VERSION_ID is registered before modules are ever registered:
    // https://heap.space/xref/PHP-7.1/main/main.c?r=ccd4716e#2180
    exit_php_version_id(constant_str);
}
#endif

sapi_request_info datadog_sapi_globals_request_info() {
    return SG(request_info);
}

/**
 * Returns the PHP_VERSION_ID of the engine at run-time, not the version the
 * extension was built against at compile-time.
 */
uint32_t ddog_php_prof_php_version_id(void) { return php_version_id(); }

/**
 * Returns the PHP_VERSION of the engine at run-time, not the version the
 * extension was built against at compile-time.
 */
const char *ddog_php_prof_php_version(void) {
#if PHP_VERSION_ID >= 80300
    return php_version();
#else
    // Reflection uses the PHP_VERSION as its version, see:
    // https://github.com/php/php-src/blob/PHP-8.1.4/ext/reflection/php_reflection.h#L25
    // https://github.com/php/php-src/blob/PHP-8.1.4/ext/reflection/php_reflection.c#L7157
    // It goes back to at least PHP 7.1:
    // https://github.com/php/php-src/blob/PHP-7.1/ext/reflection/php_reflection.h
    return zend_get_module_version("Reflection");
#endif
}

#if CFG_POST_STARTUP_CB // defined by build.rs
static bool _is_post_startup = false;

bool ddog_php_prof_is_post_startup(void) {
    return _is_post_startup;
}

#if PHP_VERSION_ID < 80000
#define post_startup_cb_result int
#else
#define post_startup_cb_result zend_result
#endif

static post_startup_cb_result (*orig_post_startup_cb)(void) = NULL;

static post_startup_cb_result ddog_php_prof_post_startup_cb(void) {
#if CFG_FRAMELESS
    ddog_php_prof_post_startup(); // before preload+JIT (which may hardcode the flf handlers)
#endif

    if (orig_post_startup_cb) {
        post_startup_cb_result (*cb)(void) = orig_post_startup_cb;

        orig_post_startup_cb = NULL;
        if (cb() != SUCCESS) {
            return FAILURE;
        }
    }

    _is_post_startup = true;

    return SUCCESS;
}
#endif


#if CFG_RUN_TIME_CACHE // defined by build.rs
/**
 * Currently used to ignore run_time_cache on CLI SAPI as a precaution against
 * unbounded memory growth. Unbounded growth is more likely there since it's
 * always one PHP request, and we only reset it on each new request.
 */
static bool _ignore_run_time_cache = false;
#endif

#if defined(TRACER) && defined(PROFILING)
static ddtrace_profiling_context combined_get_profiling_context(void) {
    struct ddtrace_profiling_context context = ddtrace_get_profiling_context();
    return (ddtrace_profiling_context){context.local_root_span_id, context.span_id};
}
#endif

void datadog_php_profiling_startup(zend_extension *extension) {
#if CFG_RUN_TIME_CACHE  // defined by build.rs
    _ignore_run_time_cache = strcmp(sapi_module.name, "cli") == 0;
#endif

    (void)extension;
#if defined(TRACER) && defined(PROFILING)
    datadog_php_profiling_get_profiling_context = combined_get_profiling_context;
    datadog_php_profiling_get_process_tags_serialized = datadog_process_tags_get_serialized;
#endif

#if CFG_POST_STARTUP_CB // defined by build.rs
    _is_post_startup = false;

    orig_post_startup_cb = zend_post_startup_cb;
    zend_post_startup_cb = ddog_php_prof_post_startup_cb;
#endif
}

void *datadog_php_profiling_vm_interrupt_addr(void) { return &EG(vm_interrupt); }

zend_module_entry *datadog_get_module_entry(const char *str, uintptr_t len) {
    return zend_hash_str_find_ptr(&module_registry, str, len);
}

void datadog_php_profiling_config_count_error(uint16_t c_count, uintptr_t rust_count) {
    php_error_docref(NULL, E_CORE_WARNING,
                     "generated configuration table mismatch (C=%u, Rust=%zu)",
                     (unsigned)c_count, (size_t)rust_count);
}

bool ddog_php_prof_config_visit_map(uint16_t config_id, bool memoized,
                                    void *context,
                                    ddog_php_prof_config_map_visitor visitor) {
    zval *map = memoized
        ? &zai_config_memoized_entries[config_id].decoded_value
        : zai_config_get_value(config_id);
    if (!map || Z_TYPE_P(map) != IS_ARRAY || !visitor) {
        return false;
    }

    zend_string *key;
    zval *value;
    ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARRVAL_P(map), key, value) {
        if (!key || Z_TYPE_P(value) != IS_STRING ||
            !visitor(context, ZSTR_VAL(key), ZSTR_LEN(key),
                     Z_STRVAL_P(value), Z_STRLEN_P(value))) {
            return false;
        }
    } ZEND_HASH_FOREACH_END();

    return true;
}

#ifdef PROFILING
uint16_t ddog_php_prof_config_count(void) { return DATADOG_CONFIG_COUNT; }
#endif

ddtrace_profiling_context (*datadog_php_profiling_get_profiling_context)(void) =
    noop_get_profiling_context;

zend_string *(*datadog_php_profiling_get_process_tags_serialized)(void) =
    noop_get_process_tags_serialized;

void datadog_php_profiling_install_internal_function_handler(
    datadog_php_profiling_internal_function_handler handler) {
    zend_function *old_handler;
    old_handler = zend_hash_str_find_ptr(CG(function_table), handler.name, handler.name_len);
    if (old_handler != NULL) {
        *handler.old_handler = old_handler->internal_function.handler;
        old_handler->internal_function.handler = handler.new_handler;
    }
}

void ddog_php_prof_copy_long_into_zval(zval *dest, long num) {
    ZEND_ASSERT(dest);
    ZVAL_LONG(dest, num);
    return;
}

void ddog_php_prof_zend_mm_set_custom_handlers(zend_mm_heap *heap,
                                               ddog_php_prof_zend_mm_malloc _malloc,
                                               ddog_php_prof_zend_mm_free _free,
                                               ddog_php_prof_zend_mm_realloc _realloc) {
    zend_mm_set_custom_handlers(heap, _malloc, _free, _realloc);
#if PHP_VERSION_ID < 70300
    if (!_malloc && !_free && !_realloc) {
        memset(heap, ZEND_MM_CUSTOM_HEAP_NONE, sizeof(int));
    }
#endif
}

#if CFG_FRAMELESS
bool ddog_php_prof_has_disabled_functions(void) {
    const char *disabled = zend_ini_string("disable_functions", sizeof("disable_functions") - 1, 0);
    return disabled && *disabled != '\0';
}
#endif

zend_execute_data* ddog_php_prof_get_current_execute_data() {
    return EG(current_execute_data);
}

ddog_php_prof_no_frame_phase ddog_php_prof_get_no_frame_phase(void) {
#ifdef EG_FLAGS_IN_SHUTDOWN
    // Set by php_request_shutdown(). Older PHP versions, e.g. 7.1, lack it.
    if (EG(flags) & EG_FLAGS_IN_SHUTDOWN) {
        return DDOG_PHP_PROF_NO_FRAME_REQUEST_SHUTDOWN;
    }
#endif
    // Without a PHP frame, this is the main script (or auto_prepend_file,
    // `php -r` code, ...) being compiled. Checked before request startup
    // because `php -r` compiles while PG(during_request_startup) is still set.
    if (CG(in_compilation)) {
        return DDOG_PHP_PROF_NO_FRAME_COMPILE;
    }
    // PG(modules_activated) is set after all RINITs ran, and
    // PG(during_request_startup) is cleared right before the main script is
    // executed.
    if (PG(during_request_startup) || !PG(modules_activated)) {
        return DDOG_PHP_PROF_NO_FRAME_REQUEST_STARTUP;
    }
    return DDOG_PHP_PROF_NO_FRAME_ENGINE;
}

#if CFG_FIBERS // defined by build.rs
zend_fiber* ddog_php_prof_get_active_fiber()
{
    return EG(active_fiber);
}
#endif

#if CFG_RUN_TIME_CACHE // defined by build.rs
static int _user_run_time_cache_handle = -1;

// On PHP 8.4+, the internal cache slots need to be registered separately from
// the user ones.
#if PHP_VERSION_ID >= 80400
static int _internal_run_time_cache_handle = -1;
#endif

#endif

void ddog_php_prof_function_run_time_cache_init(const char *module_name) {
#if CFG_RUN_TIME_CACHE // defined by build.rs
    // Grab 1 slot for the full module|class::method name.
    // Grab 1 slot for caching filename, as it turns out the utf-8 validity
    // check is worth caching.
#if PHP_VERSION_ID < 80200
    _user_run_time_cache_handle =
        zend_get_op_array_extension_handle(module_name);
    int second = zend_get_op_array_extension_handle(module_name);
    ZEND_ASSERT(_user_run_time_cache_handle + 1 == second);
#else
    _user_run_time_cache_handle =
        zend_get_op_array_extension_handles(module_name, 2);

#if PHP_VERSION_ID >= 80400
    // On PHP 8.4+, the internal cache slots need to be registered separately
    // from the user ones.
    _internal_run_time_cache_handle =
        zend_get_internal_function_extension_handles(module_name, 2);
#endif

#endif
#else
    (void)module_name;
#endif

    /* It's possible to work on PHP 7.4 as well, but there are opcache bugs
     * that weren't truly fixed until PHP 8:
     * https://github.com/php/php-src/pull/5871
     * I would rather avoid these bugs for now.
     */
}

// defined by build.rs
#if CFG_RUN_TIME_CACHE
static bool has_invalid_run_time_cache(zend_function const *func) {
    bool ignore_cache = _ignore_run_time_cache;
    bool inv_user_handle = _user_run_time_cache_handle < 0;

    // The bitwise-ors are intentional here. We don't expect any of these
    // things to be true, except if we're on CLI and in that case it's okay
    // to pessimize since it'll predict well after it gets it wrong the first
    // time.
#if PHP_VERSION_ID < 80400
    bool fast_skip = ignore_cache | inv_user_handle;
#else
    bool inv_internal_handle = _internal_run_time_cache_handle < 0;
    bool fast_skip = ignore_cache | inv_user_handle | inv_internal_handle;
#endif

    if (UNEXPECTED(fast_skip))
        return true;

    // during an `include()`/`require()` with enabled OPcache, OPcache is
    // persisting the compiled file and puts a fake frame on the stack where the
    // runtime cache is not yet initialized.
#if PHP_VERSION_ID < 80200
    bool is_file_compile = ZEND_MAP_PTR(func->op_array.run_time_cache) == NULL;
#else
    bool is_file_compile = ZEND_MAP_PTR(func->common.run_time_cache) == NULL;
#endif

    // Trampolines use the extension slot for internal things.
    bool is_trampoline = func->common.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE;

#if PHP_VERSION_ID < 80200
    // Internal functions don't have a runtime cache until PHP 8.2.
    bool is_internal = func->type == ZEND_INTERNAL_FUNCTION;

    // The bitwise-or is intentional. Branch prediction is not going to be great
    // on either of these, so reducing the number of branches is preferred.
    return is_trampoline | is_internal | is_file_compile;
#else
    return is_trampoline | is_file_compile;
#endif
}
#endif

uintptr_t *ddog_php_prof_function_run_time_cache(zend_function const *func) {
#if CFG_RUN_TIME_CACHE
    if (UNEXPECTED(has_invalid_run_time_cache(func))) return NULL;

#if PHP_VERSION_ID < 80200
    // Internal functions don't have a runtime cache until PHP 8.2.
    uintptr_t *cache_addr = RUN_TIME_CACHE(&func->op_array);
#else
    uintptr_t *cache_addr = RUN_TIME_CACHE(&func->common);
#endif

    /* The above checks, including has_invalid_run_time_cache, protect this.
     * It's better to fail now on the null, than to wait for the returned addr
     * to get used, in the event future code changes screw this up.
     */
    ZEND_ASSERT(cache_addr);

#if PHP_VERSION_ID < 80400
    int handle_offset = _user_run_time_cache_handle;
#else
    int handle_offset = ZEND_USER_CODE(func->type)
        ? _user_run_time_cache_handle
        : _internal_run_time_cache_handle;
#endif
    return cache_addr + handle_offset;

#else
    (void)func;
    /* It's possible to work on PHP 7.4 as well, but there are opcache bugs
     * that weren't truly fixed until PHP 8:
     * https://github.com/php/php-src/pull/5871
     * I would rather avoid these bugs for now.
     */
    return NULL;
#endif
}

void *opcache_handle = NULL;

// OPcache NULLs its handle, so this function will only get the handle during
// MINIT phase. You as the caller has to make sure to only call this function
// during MINIT and not later.
void ddog_php_opcache_init_handle() {
#if PHP_VERSION_ID < 80500 // 8.5+ has OPcache built in, without a handle: see ddog_php_jit_enabled()
    const zend_llist *list = &zend_extensions;
    zend_extension *maybe_opcache = NULL;
    for (const zend_llist_element *item = list->head; item; item = item->next) {
        maybe_opcache = (zend_extension *)item->data;
        if (maybe_opcache->name && strcmp(maybe_opcache->name, "Zend OPcache") == 0) {
            opcache_handle = maybe_opcache->handle;
            break;
        }
    }
#endif
}

// Detects if JIT is enabled by checking OPcache settings.
//
// This function uses two different detection methods based on PHP version:
// 1. For PHP versions with the zend_jit_status() crash fix
//    - Calls zend_jit_status() directly to get accurate JIT state
// 2. For PHP versions where zend_jit_status() can crash in Apache mod_php:
//    - Uses INI-based detection to avoid the crash
//    - Checks opcache.enable, opcache.enable_cli, opcache.jit_buffer_size, and opcache.jit
//
// The INI fallback may have false positives (e.g., if JIT is enabled via INI but disabled because
// user opcode handlers are installed) but avoids false negatives and prevents crashes.
//
// Note: This function should be called in RINIT or later, after OPcache initialization.
// Returns true if JIT is potentially active, false otherwise.
bool ddog_php_jit_enabled() {
#if PHP_VERSION_ID < 80000
    // JIT was introduced in PHP 8.0
    return false;
#else
#if PHP_VERSION_ID >= 80500
    void *symbol_handle = RTLD_DEFAULT;
#else
    // No OPcache -> no JIT
    if (!opcache_handle) {
        return false;
    }
    void *symbol_handle = opcache_handle;
#endif

    // Check if we can safely use zend_jit_status() based on PHP version
    bool can_use_zend_jit_status = false; // Upstream PR has not yet been merged
        // Most likely those will be the versions that will have the fix:
        // PHP_VERSION_ID >= 80500 || // PHP 8.5+
        // (PHP_VERSION_ID >= 80230 && PHP_VERSION_ID < 80300) || // PHP 8.2.30+
        // (PHP_VERSION_ID >= 80324 && PHP_VERSION_ID < 80400) || // PHP 8.3.24+
        // (PHP_VERSION_ID >= 80411 && PHP_VERSION_ID < 80500);   // PHP 8.4.11+

    if (can_use_zend_jit_status) {
        // Safe to use zend_jit_status() on these versions
        void (*zend_jit_status)(zval *ret) = DL_FETCH_SYMBOL(symbol_handle, "zend_jit_status");
        if (zend_jit_status == NULL) {
            zend_jit_status = DL_FETCH_SYMBOL(symbol_handle, "_zend_jit_status");
        }
        if (zend_jit_status) {
            zval jit_stats_arr;
            array_init(&jit_stats_arr);
            zend_jit_status(&jit_stats_arr);

            zval *jit_stats = zend_hash_str_find(Z_ARR(jit_stats_arr), ZEND_STRL("jit"));
            zval *jit_buffer = zend_hash_str_find(Z_ARR_P(jit_stats), ZEND_STRL("buffer_size"));
            bool jit = Z_LVAL_P(jit_buffer) > 0; // JIT is active!

            zval_ptr_dtor(&jit_stats_arr);
            return jit;
        }
        // zend_jit_status() symbol not found, this is weird, but let's fallback to INI based
        // detection
    }

    // For versions with the bug, use INI-based detection

    zend_string *key = zend_string_init(ZEND_STRL("opcache.enable"), 0);
    zend_string *opcache_enable_str = zend_ini_get_value(key);
    zend_string_release(key);
    if (opcache_enable_str && !zend_ini_parse_bool(opcache_enable_str)) {
        return false;
    }

    // For CLI SAPI, also check opcache.enable_cli
    if (strcmp("cli", sapi_module.name) == 0) {
        key = zend_string_init(ZEND_STRL("opcache.enable_cli"), 0);
        zend_string *opcache_enable_cli_str = zend_ini_get_value(key);
        zend_string_release(key);
        if (!opcache_enable_cli_str || !zend_ini_parse_bool(opcache_enable_cli_str)) {
            return false;
        }
    }

    // Check opcache.jit_buffer_size, no buffer -> no JIT
    const char *buffer_size_str = zend_ini_string("opcache.jit_buffer_size", sizeof("opcache.jit_buffer_size") - 1, 0);
    if (!buffer_size_str || strlen(buffer_size_str) == 0 || strcmp(buffer_size_str, "0") == 0) {
        return false;
    }

    // Parse buffer size, handle suffixes like K, M, G
    long buffer_size = ZEND_STRTOL(buffer_size_str, NULL, 10);
    if (buffer_size <= 0) {
        return false;
    }

    // Finally check the opcache.jit setting
    const char *jit_str = zend_ini_string("opcache.jit", sizeof("opcache.jit") - 1, 0);
    if (!jit_str || strlen(jit_str) == 0 ||
        strcmp(jit_str, "disable") == 0 ||
        strcmp(jit_str, "off") == 0 ||
        strcmp(jit_str, "0") == 0) {
        return false;
    }

    // At this point:
    // - opcache is loaded and enabled
    // - buffer_size > 0 (JIT memory allocated)
    // - opcache.jit is truthy
    return true;
#endif // PHP_VERSION_ID >= 80000
}

#if PHP_VERSION_ID < 70200
#define zend_parse_parameters_none_throw() \
    (EXPECTED(ZEND_NUM_ARGS() == 0) ? SUCCESS : zend_parse_parameters_throw(ZEND_NUM_ARGS(), ""))
#elif PHP_VERSION_ID >= 80600
#define zend_parse_parameters_none_throw() zend_parse_parameters_none()
#endif

#if CFG_TRIGGER_TIME_SAMPLE
// Provided by Rust.
void ddog_php_prof_trigger_time_sample(void);

static ZEND_FUNCTION(Datadog_Profiling_trigger_time_sample) {
    zend_parse_parameters_none_throw();
    ddog_php_prof_trigger_time_sample();
    RETURN_NULL();
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_Datadog_Profiling_trigger_time_sample, 0, 0, 0)
ZEND_END_ARG_INFO()
#endif

#if CFG_TEST && !defined(ZTS)
#include <pthread.h>

typedef struct {
    zend_fcall_info fci;
    zend_fcall_info_cache fcc;
} native_thread_call;

static void* native_thread_call_func(void* arg) {
    native_thread_call *call = arg;
    zend_call_function(&call->fci, &call->fcc);
    return NULL;
}

// Simulate ext-grpc executing PHP on a native thread in NTS. The main thread
// must wait for the callback: both threads share the same PHP globals.
static ZEND_FUNCTION(Datadog_Profiling_run_on_native_thread) {
    native_thread_call call = {0};
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "f", &call.fci, &call.fcc) == FAILURE) {
        return;
    }
    call.fci.retval = return_value;

    pthread_t thread;
    if (pthread_create(&thread, NULL, native_thread_call_func, &call) != 0) {
        php_error_docref(NULL, E_WARNING, "Failed to create native thread");
        RETURN_FALSE;
    }

    pthread_join(thread, NULL);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_Datadog_Profiling_run_on_native_thread, 0, 0, 1)
    ZEND_ARG_CALLABLE_INFO(0, callback, 0)
ZEND_END_ARG_INFO()
#endif

static const zend_function_entry functions[] = {
#if CFG_TRIGGER_TIME_SAMPLE
    ZEND_NS_NAMED_FE(
        "Datadog\\Profiling",
        trigger_time_sample,
        ZEND_FN(Datadog_Profiling_trigger_time_sample),
        arginfo_Datadog_Profiling_trigger_time_sample
    )
#endif
#if CFG_TEST && !defined(ZTS)
    ZEND_NS_NAMED_FE(
        "Datadog\\Profiling",
        run_on_native_thread,
        ZEND_FN(Datadog_Profiling_run_on_native_thread),
        arginfo_Datadog_Profiling_run_on_native_thread
    )
#endif
    ZEND_FE_END
};
const zend_function_entry* ddog_php_prof_functions = functions;

zval *ddog_php_prof_get_memoized_config(uint16_t config_id) {
    return &zai_config_memoized_entries[config_id].decoded_value;
}

bool ddog_php_prof_config_is_set_by_user(uint16_t config_id) {
    return zai_config_memoized_entries[config_id].name_index != ZAI_CONFIG_ORIGIN_DEFAULT;
}

/**
 * Returns true if the thread was spawned by the parallel extension, false otherwise.
 *
 * This function is meant to be called in the GINIT phase of a PHP request, it is also safe to be
 * called in RINIT or during request processing, but its outcome won't change anymore after GINIT.
 * That being said, it being a costly function (module registry lookup, `dlsym()`,
 * `__tls_get_addr()` in the fallback branch), the best usage pattern is to call this in GINIT and
 * cache the result in a thread local.
 */
bool ddog_php_prof_is_parallel_thread() {
    // Check if parallel extension is loaded to retrieve it's dl handle
    zend_module_entry *parallel_module = zend_hash_str_find_ptr(&module_registry, ZEND_STRL("parallel"));

    if (parallel_module == NULL || parallel_module->handle == NULL) {
        return false;
    }

    // Try to find the new public API function first (available in parallel >= 1.2.9)
    zend_bool (*is_worker)(void) = DL_FETCH_SYMBOL(parallel_module->handle, "php_parallel_is_parallel_worker_thread");
    if (is_worker) {
        return is_worker();
    }

    // Fallback: for older versions of parallel, we can access the TLS variable
    // `php_parallel_scheduler_context` and do a NULL check.

    // Why not just `__attribute__((weak)) php_parallel_scheduler_context;`?
    // This would work if we could enforce the order of `dlopen()` calls for extensions (which we
    // can't). If the parallel extension is loaded before the profiler extension it works just nice
    // but if the profiler gets loaded first this will not resolve correct. Luckily `dlsym()`
    // behaves as a safe wrapper around this.
    void *tls_symbol = DL_FETCH_SYMBOL(parallel_module->handle, "php_parallel_scheduler_context");

    if (tls_symbol == NULL) {
        return false;
    }

    void **tls_ptr;
#ifdef __APPLE__
    // On macOS TLS variables accessed via dlsym return a descriptor structure containing a
    // function pointer (thunk) that must be called to get the actual thread-local address.
    // see https://github.com/apple-oss-distributions/dyld/blob/637911768f664e38e7e50b4fbf17e303e14fdc01/libdyld/ThreadLocalVariables.h#L110-L115
    typedef struct {
        void* (*thunk)(void* desc);
        unsigned long key;
        unsigned long offset;
    } tls_descriptor;

    tls_descriptor *desc = (tls_descriptor*)tls_symbol;

    if (desc->thunk == NULL) {
        return false;
    }

    tls_ptr = (void**)desc->thunk(desc);
#else
    // Linux (musl and glibc) are nice to us, `dlsym()` detects that this symbol is a STT_TLS
    // (Symbol Table Type Thread-Local Storage) and calls `__tls_get_addr()` on it.
    //
    // musl implemenation at
    // https://git.musl-libc.org/cgit/musl/tree/ldso/dynlink.c?h=v1.2.5#n2287
    // glibc implementation at
    // https://github.com/bminor/glibc/blob/56d0e2cca1e5ac4a9ed9332c46c64d7021ab011f/elf/dl-sym.c#L162-L165
    //
    // So in the end it just returns a pointer to the correct TLS variable for `this` thread we are
    // in, which makes it an easy pointer deref to get the value.
    tls_ptr = (void**)tls_symbol;
#endif

    if (tls_ptr == NULL) {
        return false;
    }

    // The parallel context is non-NULL when this is a parallel thread, see the
    // `php_parallel_scheduler_setup()` function in `src/scheduler.c` in the parallel extension.
    // This inits the `php_parallel_scheduler_context` TLS to point to a `php_parallel_runtime_t`
    // struct right before triggering `GINIT`.
    return (*tls_ptr != NULL);
}
