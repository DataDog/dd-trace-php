#include <SAPI.h>
#if PHP_VERSION_ID >= 80600
#include <Zend/zend_compile.h>
#endif
#include <Zend/zend_extensions.h>
#include <Zend/zend_exceptions.h>
#include <Zend/zend_types.h>
#if CFG_FIBERS // defined by build.rs
#include <Zend/zend_fibers.h>
#endif
#include <Zend/zend_generators.h>
#include <Zend/zend_globals_macros.h>
#include <Zend/zend_modules.h>
#include <Zend/zend_alloc.h>
#include <main/php_main.h>
#include <php.h>
#include <stdbool.h>
#include <stddef.h>

#include <ext/standard/info.h>

#ifdef __linux__
#include <elf.h>
#endif

// Needed for `zend_observer_error_register` starting from PHP 8
#if CFG_ZEND_ERROR_OBSERVER // defined by build.rs
#include <Zend/zend_errors.h>
#include <Zend/zend_observer.h>
#endif

// Profiling needs ZAI config for INI support.
#include <config/config.h>
// And json to cleanup json state for graceful restart
#include <json/json.h>

// Exception profiling needs to get the message of the exception (and ZAI
// provides `zai_exception_message()`)
#include <exceptions/exceptions.h>

// Used to communicate strings from C -> Rust.
#include <zai_string/string.h>

#if PHP_VERSION_ID < 80600
/* C11 allows a duplicate typedef provided they are the same, so this should be
 * fine as long as we compile with C11 or higher.
 */
typedef ZEND_RESULT_CODE zend_result;
#endif

/**
 * Returns macro expansion of ZEND_EXTENSION_BUILD_ID, which bindgen cannot
 * currently handle.
 */
const char *datadog_extension_build_id(void);

/**
 * Returns macro expansion of ZEND_MODULE_BUILD_ID, which bindgen cannot
 * currently handle.
 */
const char *datadog_module_build_id(void);

/**
 * Returns the `sapi_request_info` from the SAPI_GLOBALS
 */
sapi_request_info datadog_sapi_globals_request_info();

/**
 * Lookup a module in the registry. Returns NULL if it is not loaded.
 */
zend_module_entry *datadog_get_module_entry(const char *str, uintptr_t len);

/**
 * Fetches the VM interrupt address of the calling PHP thread.
 */
void *datadog_php_profiling_vm_interrupt_addr(void);

/** Visits each string key/value in a decoded map configuration. */
typedef bool (*ddog_php_prof_config_map_visitor)(void *context,
                                                 const char *key, size_t key_len,
                                                 const char *value, size_t value_len);
bool ddog_php_prof_config_visit_map(uint16_t config_id, bool memoized,
                                    void *context,
                                    ddog_php_prof_config_map_visitor visitor);

/**
 * For Code Hotspots, we need the tracer's local root span id and the current
 * span id. This is a cross-product struct, so keep it in sync with tracer's
 * version of this struct.
 * todo: re-use the tracer's header?
 */
typedef struct ddtrace_profiling_context_s {
    uint64_t local_root_span_id, span_id;
} ddtrace_profiling_context;

/**
 * Context providers used by profiler code. Combined builds install direct
 * tracer/common providers during Zend startup; standalone builds retain the
 * no-op providers.
 */
extern ddtrace_profiling_context (*datadog_php_profiling_get_profiling_context)(void);
extern zend_string *(*datadog_php_profiling_get_process_tags_serialized)(void);

/**
 * Returns the calling thread's record published through the standard Linux
 * `otel_thread_ctx_v1` TLS symbol, or NULL when unavailable.
 */
#ifdef __linux__
const void *datadog_php_profiling_get_otel_thread_context(void);
#endif

/** Installs the direct combined-build context providers, when available. */
void datadog_php_profiling_startup(zend_extension *extension);

/**
 * Used to hold information for overwriting the internal function handler
 * pointer in the Zend Engine.
 */
typedef struct {
    const char *name;
    size_t name_len;
    void (**old_handler)(INTERNAL_FUNCTION_PARAMETERS);
    void (*new_handler)(INTERNAL_FUNCTION_PARAMETERS);
} datadog_php_profiling_internal_function_handler;

void datadog_php_profiling_install_internal_function_handler(
    datadog_php_profiling_internal_function_handler handler);

/**
 * Copies the number in `num` into a zval, which is stored in `dest`
 *
 * `dest` is expected to be uninitialized. Any existing content will not be
 * dtor'.
 */
void ddog_php_prof_copy_long_into_zval(zval *dest, long num);

/**
 * Wrapper to PHP's `zend_mm_set_custom_handlers()`. Starting from PHP 7.3
 * onwards the upstream `zend_mm_set_custom_handlers()` function will restore
 * the `use_custom_heap` flag on the `zend_mm_heap` to
 * `ZEND_MM_CUSTOM_HEAP_NONE` when you pass in three null pointers. PHP
 * versions prior to 7.3 (e.g. 7.2 and 7.1) which we currently do support don't
 * do this. This leads to a situation where null pointers are being called
 * which leads to segfaults. To circumvent this bug we will manually reset the
 * `use_custom_heap` flag back to normal when null pointers are being passed
 * in on those PHP versions.
 */
#if PHP_VERSION_ID >= 80400 && ZEND_DEBUG
typedef void *(*ddog_php_prof_zend_mm_malloc)(size_t ZEND_FILE_LINE_DC ZEND_FILE_LINE_ORIG_DC);
typedef void (*ddog_php_prof_zend_mm_free)(void * ZEND_FILE_LINE_DC ZEND_FILE_LINE_ORIG_DC);
typedef void *(*ddog_php_prof_zend_mm_realloc)(void *, size_t ZEND_FILE_LINE_DC ZEND_FILE_LINE_ORIG_DC);
#else
typedef void *(*ddog_php_prof_zend_mm_malloc)(size_t);
typedef void (*ddog_php_prof_zend_mm_free)(void *);
typedef void *(*ddog_php_prof_zend_mm_realloc)(void *, size_t);
#endif

void ddog_php_prof_zend_mm_set_custom_handlers(zend_mm_heap *heap,
                                               ddog_php_prof_zend_mm_malloc _malloc,
                                               ddog_php_prof_zend_mm_free _free,
                                               ddog_php_prof_zend_mm_realloc _realloc);

zend_execute_data* ddog_php_prof_get_current_execute_data();

/**
 * The phase the engine is in when there is no PHP frame, i.e. when
 * `EG(current_execute_data)` is NULL.
 */
typedef enum {
    DDOG_PHP_PROF_NO_FRAME_ENGINE = 0,
    DDOG_PHP_PROF_NO_FRAME_REQUEST_STARTUP,
    DDOG_PHP_PROF_NO_FRAME_COMPILE,
    DDOG_PHP_PROF_NO_FRAME_REQUEST_SHUTDOWN,
} ddog_php_prof_no_frame_phase;

/**
 * Returns the engine phase for code running without a PHP frame. Must be
 * called on a PHP thread while a request is active.
 */
ddog_php_prof_no_frame_phase ddog_php_prof_get_no_frame_phase(void);

#if CFG_FRAMELESS
void ddog_php_prof_post_startup();
#endif

#if CFG_FIBERS
zend_fiber* ddog_php_prof_get_active_fiber();
#endif

void ddog_php_opcache_init_handle();
bool ddog_php_jit_enabled();

/**
 * Detects if the current thread is a parallel extension thread.
 * Returns true if the thread was spawned by the parallel extension.
 */
bool ddog_php_prof_is_parallel_thread();
