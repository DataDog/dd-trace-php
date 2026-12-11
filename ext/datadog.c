#include "datadog.h"
#include <SAPI.h>
#include <php.h>
#include <stdio.h>
#include <json/json.h>
#include <components-rs/datadog.h>
#include <components-rs/sidecar.h>

#include <tracer/tracer_api.h>
#ifdef PROFILING
#include <profiling/src/lifecycle.h>
#endif
#ifdef APPSEC
#include <appsec/src/extension/ddappsec_api.h>
#endif

#include "configuration.h"
#ifdef TRACER
#include <tracer/configuration.h>
#endif
#include "excluded_modules.h"
#include "agent_info.h"
#include "logging.h"
#include "ffi_utils.h"
#include "phpinfo.h"
#include "process_tags.h"
#include "remote_config.h"
#include "sidecar.h"
#include "signals.h"
#include "startup_logging.h"
#include "telemetry.h"
#include "zend_hrtime.h"
#include <ext/date/php_date.h>
#ifndef _WIN32
#include <dlfcn.h>
#include <limits.h>
#include <pthread.h>
#else
#include <components/pthread_polyfill.h>
#include "crashtracking_windows.h"
#endif
#include <hook/hook.h>
#if PHP_VERSION_ID < 80000
#include <interceptor/php7/interceptor.h>
#endif

// Used by both products for startup diagnostics; not a telemetry service.
DATADOG_PUBLIC bool datadog_loaded_by_ssi = false;
bool datadog_has_excluded_module;
zend_module_entry *datadog_module;
#ifdef SIDECAR
static int dd_main_pid;
#endif
#if PHP_VERSION_ID >= 80000 && PHP_VERSION_ID < 80200
static bool dd_has_other_observers;
static int dd_observer_extension_backup = -1;

void datadog_patch_zend_call_known_function();
#endif

datadog_php_sapi datadog_active_sapi = DATADOG_PHP_SAPI_UNKNOWN;

ddog_CharSlice php_version_rt;

ZEND_DECLARE_MODULE_GLOBALS(datadog)

#ifdef PROFILING
static bool datadog_profiling_initialized;
#endif
#ifdef APPSEC
static bool datadog_appsec_initialized;
#endif

#ifdef COMPILE_DL_DDTRACE
#ifdef PROFILING
ZEND_DLEXPORT zend_module_entry *get_module(void) {
    datadog_module_entry.functions = ddog_php_prof_functions;
    return &datadog_module_entry;
}
#else
ZEND_GET_MODULE(datadog)
#endif
#ifdef ZTS
TSRM_TLS void *TSRMLS_CACHE = NULL;
#endif
#endif

int datadog_disable = 0; // 0 = enabled, 1 = disabled via INI, 2 = disabled, but MINIT was fully executed
static ZEND_INI_MH(dd_OnUpdateDisabled) {
    UNUSED(entry, mh_arg1, mh_arg2, mh_arg3, stage);
    if (!datadog_disable) {
        datadog_disable = zend_ini_parse_bool(new_value);
    }
    return SUCCESS;
}

PHP_INI_BEGIN()
    ZEND_INI_ENTRY("ddtrace.disable", "0", PHP_INI_SYSTEM, dd_OnUpdateDisabled)

    // Exposed for testing only
    STD_PHP_INI_ENTRY("ddtrace.cgroup_file", "/proc/self/cgroup", PHP_INI_SYSTEM, OnUpdateString, cgroup_file,
                      zend_datadog_globals, datadog_globals)
PHP_INI_END()

#if PHP_VERSION_ID >= 70300 && PHP_VERSION_ID < 70400
static void datadog_sort_modules(void *base, size_t count, size_t siz, compare_func_t compare, swap_func_t swp) {
    UNUSED(siz);
    UNUSED(compare);
    UNUSED(swp);

    // swap ddtrace and opcache for the rest of the modules lifecycle, so that opcache is always executed after ddtrace
    for (Bucket *module = base, *end = module + count, *datadog_module = NULL; module < end; ++module) {
        zend_module_entry *m = (zend_module_entry *)Z_PTR(module->val);
        // Compare by value to avoid confusion with the SSI replaced name
        if (strcmp(m->name, PHP_DDTRACE_EXTNAME) == 0) {
            datadog_module = module;
        }
        if (datadog_module && strcmp(m->name, "Zend OPcache") == 0) {
            Bucket tmp = *datadog_module;
            *datadog_module = *module;
            *module = tmp;
            break;
        }
    }
}
#endif

#ifndef _WIN32
void datadog_signal_block_handlers_startup(void);
void datadog_signal_block_post_deactivate(void);

// The module needs this on Linux even when no sidecar signal handlers are built.
void datadog_set_coredumpfilter(void) {
    FILE *fp = fopen("/proc/self/coredump_filter", "r+");
    if (!fp) {
        return;
    }
    char buf[10];
    if (fread(buf + 2, 1, 8, fp) != 8) {
        fclose(fp);
        return;
    }
    buf[0] = '0';
    buf[1] = 'x';
    buf[9] = 'f';
    fseek(fp, 0, SEEK_SET);
    fwrite(buf, 10, 1, fp);
    fclose(fp);
}
#endif
void datadog_pcntl_handlers_startup(void);

// put this into startup so that other extensions running code as part of rinit do not crash
static int datadog_startup(zend_extension *extension) {
    UNUSED(extension);

#if PHP_VERSION_ID >= 70300 && PHP_VERSION_ID < 70400
    // Turns out with zai config we have dynamically allocated INI entries. This does not play well with PHP 7.3
    // As of PHP 7.3 opcache stores INI entry values in SHM. However, only as of PHP 7.4 opcache delays detaching SHM.
    // In PHP 7.3 SHM is freed in MSHUTDOWN, which may be executed before our extension, if we do not force an order.
    // We have to sort this manually here, as opcache only registers itself as extension during zend_extension.startup.
    zend_hash_sort_ex(&module_registry, datadog_sort_modules, NULL, 0);
#endif

#if PHP_VERSION_ID >= 80000 && PHP_VERSION_ID < 80200
    dd_has_other_observers = ZEND_OBSERVER_ENABLED;
#endif

#if PHP_VERSION_ID >= 80000 && PHP_VERSION_ID < 80200
#if PHP_VERSION_ID < 80100
#define BUG_STACK_ALLOCATED_CALL_PATCH_VERSION 16
#else
#define BUG_STACK_ALLOCATED_CALL_PATCH_VERSION 3
#endif
    zend_long patch_version = Z_LVAL_P(zend_get_constant_str(ZEND_STRL("PHP_RELEASE_VERSION")));
    if (patch_version < BUG_STACK_ALLOCATED_CALL_PATCH_VERSION) {
        datadog_patch_zend_call_known_function();
    }
#endif

    if (!datadog_disable) {
        datadog_excluded_modules_startup();

        // pcntl handlers keep profiler runtime IDs correct across forks too.
        datadog_pcntl_handlers_startup();

#if defined(SIDECAR) && !defined(_WIN32)
        // Block remote-config signals of some functions.
        datadog_signal_block_handlers_startup();
#endif
    }

#ifdef TRACER
    if (ddtrace_startup() != SUCCESS) {
        return FAILURE;
    }
#endif
#ifdef APPSEC
    if (datadog_appsec_initialized) {
        dd_appsec_zend_startup();
    }
#endif
#ifdef PROFILING
    if (datadog_profiling_initialized && ddog_php_prof_zend_startup(extension) != SUCCESS) {
        return FAILURE;
    }
#endif

    return SUCCESS;
}

static void datadog_shutdown(zend_extension *extension) {
#ifdef PROFILING
    if (datadog_profiling_initialized) {
        ddog_php_prof_zend_shutdown(extension);
    }
#endif
#ifdef TRACER
    ddtrace_shutdown();
#endif
    UNUSED(extension);
}

static void dd_activate_once(void) {
    datadog_config_first_rinit();
#ifdef SIDECAR
    if (dd_main_pid != getpid()) {
        datadog_generate_runtime_id();
    }

#endif
#ifdef TRACER
    // Collect process tags independently of the sidecar, but before its first
    // connection so that each connection is configured with them.
    if (datadog_disable != 1 && get_global_DD_EXPERIMENTAL_PROPAGATE_PROCESS_TAGS_ENABLED()) {
        datadog_process_tags_first_rinit();
    }
#endif

#ifdef SIDECAR
    // Must run before the first zai_hook_activate: tracer telemetry installs a global hook.
    if (!datadog_disable) {
        ddog_RemoteConfigFlags flags = {0};
        if (datadog_sidecar_should_enable(&flags)) {
            datadog_sidecar_setup(flags);
        }
    }

#ifdef TRACER
    // This must run on the thread whose runtime config was initialized above.
    // A separate once callback can be won by another thread before its RINIT.
    // Complete default changes before other threads snapshot configuration.
    ddtrace_activate_once();
#endif
#endif
}

static pthread_once_t dd_activate_once_control = PTHREAD_ONCE_INIT;
#ifndef ZTS
static zend_module_entry *dd_date_module;
static void dd_clear_stale_date_tzcache(void);
#endif
#ifdef TRACER
static pthread_once_t dd_tracer_first_rinit_control = PTHREAD_ONCE_INIT;
#endif
static pthread_once_t dd_rinit_once_control = PTHREAD_ONCE_INIT;

// opcache.preload runs a request in the process that later forks the workers or serves the
// requests (e.g. the FPM master). It runs the once-only init, which its post-deactivate undoes.
static bool dd_preload_request;

static bool dd_is_preload_request(void) {
#if PHP_VERSION_ID >= 80000
    return php_during_module_startup();
#elif PHP_VERSION_ID >= 70400
    // php_during_module_startup() is not exported; OPcache sets this flag around the preload request.
    return (CG(compiler_options) & ZEND_COMPILE_PRELOAD) != 0;
#else
    return false;
#endif
}

bool datadog_in_preload_request(void) {
    return dd_preload_request;
}

static bool dd_is_cli_autodisabled(const char *arg) {
    const char *slashend = strrchr(arg, '/');
    const char *backslashend = strrchr(arg, '\\');
    if (slashend) {
        arg = slashend + 1;
    }
    if (backslashend && (!slashend || backslashend > slashend)) {
        arg = backslashend + 1;
    }
    return strcmp(arg, "composer") == 0 || strcmp(arg, "composer.phar") == 0;
}

static void datadog_activate(void) {
#ifndef ZTS
    // Before anything that may log; see dd_clear_stale_date_tzcache().
    dd_clear_stale_date_tzcache();
#endif

    ddog_reset_logger();

    if (!datadog_disable && datadog_has_excluded_module == true) {
        datadog_disable = 2;
    }

    // Process-global: write only when detected (ZTS).
    if (UNEXPECTED(dd_is_preload_request())) {
        dd_preload_request = true;
    }

#ifdef SIDECAR
    datadog_telemetry_rinit();
#endif

    // ZAI config is always set up
    pthread_once(&dd_activate_once_control, dd_activate_once);
    zai_config_rinit();

#ifdef SIDECAR
    if (!datadog_disable) {
        datadog_sidecar_ensure_active();
    }
    datadog_sidecar_activate();
#endif

    if (!datadog_disable && strcmp(sapi_module.name, "cli") == 0) {
        if (zai_config_memoized_entries[DATADOG_CONFIG_DD_TRACE_CLI_ENABLED].name_index == ZAI_CONFIG_ORIGIN_DEFAULT && SG(request_info).argv && dd_is_cli_autodisabled(SG(request_info).argv[0])) {
            zend_string *zero = zend_string_init("0", 1, 0);
            zend_alter_ini_entry(zai_config_memoized_entries[DATADOG_CONFIG_DD_TRACE_CLI_ENABLED].ini_entries[0]->name, zero,
                                 ZEND_INI_USER, ZEND_INI_STAGE_RUNTIME);
            zend_string_release(zero);
        }
        if (!get_DD_TRACE_CLI_ENABLED()) {
            datadog_disable = 2;
        }
    }

#ifdef TRACER
    ddtrace_activate_early();
    ddtrace_activate_late();
#endif
#ifdef PROFILING
    if (datadog_profiling_initialized) {
        ddog_php_prof_zend_activate();
    }
#endif
}

#ifndef ZTS
// ext/date caches parsed timezones in a table at DATEG(tzcache), created by
// the first timezone lookup. Date's RINIT sets the pointer to NULL without
// freeing anything, and date's post-deactivate (RSHUTDOWN before PHP 7.4.23
// and 8.0.10) frees the table.
//
// When error_log names a file, NTS builds timestamp every logged line in
// local time, which looks the timezone up (ZTS builds use UTC until module
// startup ends). A line logged during module startup, such as the SSI
// loader's debug output, then creates the table on a heap that
// php_module_startup() discards before it returns. The pointer dangles until
// date's first RINIT, in the startup process and in every worker forked from
// it. Any line logged in that first request before the module RINITs then
// looks a timezone up in the freed table, a warning that the POST data
// exceeds post_max_size for instance. If the request fails before
// the RINITs, such as with a fatal while PHP parses its POST data, date's
// post-deactivate also frees the table ("zend_mm_heap corrupted").
//
// This hook runs before PHP parses the request data and before any module
// RINIT, so reset the pointer here, as date's RINIT would. A live table that
// another zend_extension's activate hook created is merely left to the
// end-of-request heap reset, as date's RINIT would leave it too.
static void dd_clear_stale_date_tzcache(void) {
    if (!dd_date_module) {
        return;
    }
    zend_date_globals *globals = dd_date_module->globals_ptr;
    globals->tzcache = NULL;
}
#endif

static void datadog_deactivate(void) {
#ifdef PROFILING
    if (datadog_profiling_initialized) {
        ddog_php_prof_zend_deactivate();
    }
#endif
#if PHP_VERSION_ID >= 80000 && PHP_VERSION_ID < 80200
    if (dd_observer_extension_backup != -1) {
        zend_observer_fcall_op_array_extension = dd_observer_extension_backup;
        dd_observer_extension_backup = -1;
    }
#endif
}

static zend_extension dd_zend_extension_entry = {
    .name = PHP_DDTRACE_EXTNAME,
    .version = PHP_DDTRACE_VERSION,
    .author = "Datadog",
    .URL = "https://github.com/DataDog/dd-trace-php",
    .copyright = "Copyright Datadog",
    .startup = datadog_startup,
    .shutdown = datadog_shutdown,
    .activate = datadog_activate,
    .deactivate = datadog_deactivate,
#if PHP_VERSION_ID < 80000 && defined(TRACER)
    .op_array_handler = zai_interceptor_op_array_pass_two,
    .op_array_ctor = zai_interceptor_op_array_ctor,
#endif
#if PHP_VERSION_ID >= 80100 && defined(TRACER)
    .op_array_persist_calc = zai_hook_op_array_persist_calc,
#endif
#ifdef TRACER
    .op_array_dtor = zai_hook_unresolve_op_array,
#endif
    .resource_number = -1,
};

static void php_datadog_init_globals(zend_datadog_globals *ng) { memset(ng, 0, sizeof(zend_datadog_globals)); }

static PHP_GINIT_FUNCTION(datadog) {
#if defined(COMPILE_DL_DDTRACE) && defined(ZTS)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    php_datadog_init_globals(datadog_globals);
#if ZTS
    datadog_thread_ginit();
#endif
    zend_hash_init(&datadog_globals->git_metadata, 8, unused, (dtor_func_t)datadog_git_metadata_dtor, 1);

#ifdef TRACER
    ddtrace_ginit(datadog_globals);
#endif
#ifdef APPSEC
    dd_appsec_ginit(&datadog_globals->appsec);
#endif
#ifdef PROFILING
    datadog_globals->profiling_globals = pemalloc(ddog_php_prof_globals_size(), true);
    if (datadog_globals->profiling_globals) {
        ddog_php_prof_ginit(datadog_globals->profiling_globals);
    }
#endif
}

#ifdef PROFILING
void *datadog_php_profiling_globals(void) {
    return DATADOG_G(profiling_globals);
}
#endif

// Rust code will call __cxa_thread_atexit_impl. This is a weak symbol; it's defined by glibc.
// The problem is that calls to __cxa_thread_atexit_impl cause shared libraries to remain referenced until the calling thread terminates.
// However in NTS builds the calling thread is the main thread and thus the shared object (i.e. ddtrace.so) WILL remain loaded.
// This is problematic with e.g. apache which, upon reloading will unload all PHP modules including PHP itself, then reload.
// This prevents us from a) having the weak symbols updated to the new locations and b) having ddtrace updates going live without hard restart.
// Thus, we need to intercept it: define it ourselves so that the linker will force the rust code to call our code here.
// Then we can collect the callbacks and invoke them ourselves right at thread shutdown, i.e. GSHUTDOWN.
#ifdef CXA_THREAD_ATEXIT_WRAPPER
#define CXA_THREAD_ATEXIT_PHP ((void *)0)
#define CXA_THREAD_ATEXIT_UNINITIALIZED ((void *)1)
#define CXA_THREAD_ATEXIT_UNAVAILABLE ((void *)2)

static int (*glibc__cxa_thread_atexit_impl)(void (*func)(void *), void *obj, void *dso_symbol) = CXA_THREAD_ATEXIT_UNINITIALIZED;
static pthread_key_t dd_cxa_thread_atexit_key; // fallback for sidecar threads
static pthread_once_t dd_cxa_thread_atexit_key_once = PTHREAD_ONCE_INIT;

struct dd_rust_thread_destructor {
    void (*dtor)(void *);
    void *obj;
    struct dd_rust_thread_destructor *next;
};
// Use __thread explicitly: ZEND_TLS is empty on NTS builds.
static __thread struct dd_rust_thread_destructor *dd_rust_thread_destructors = NULL;
static __thread bool dd_is_main_thread = false;
static __thread bool dd_cxa_thread_atexit_key_registered = false;

void dd_run_rust_thread_destructors(void *unused) {
    UNUSED(unused);
    // GSHUTDOWN may run without ending the PHP thread (e.g. Apache reload).
    // Do not leave a pthread destructor pointing into an unloaded ddtrace.so.
    if (dd_cxa_thread_atexit_key_registered) {
        pthread_setspecific(dd_cxa_thread_atexit_key, NULL);
        dd_cxa_thread_atexit_key_registered = false;
    }
    struct dd_rust_thread_destructor *entry = dd_rust_thread_destructors;
    dd_rust_thread_destructors = NULL; // destructors _may_ be invoked multiple times. We need to reset thus.
    while (entry) {
        struct dd_rust_thread_destructor *cur = entry;
        cur->dtor(cur->obj);
        entry = entry->next;
        free(cur);
    }
}

static void dd_init_cxa_thread_atexit_key(void) {
    pthread_key_create(&dd_cxa_thread_atexit_key, dd_run_rust_thread_destructors);
}

// Note: this symbol is not public
int __cxa_thread_atexit_impl(void (*func)(void *), void *obj, void *dso_symbol) {
    if (glibc__cxa_thread_atexit_impl == CXA_THREAD_ATEXIT_UNINITIALIZED) {
        glibc__cxa_thread_atexit_impl = NULL; // DL_FETCH_SYMBOL(RTLD_DEFAULT, "__cxa_thread_atexit_impl");
        if (glibc__cxa_thread_atexit_impl == NULL) {
            // no race condition here: logging is initialized in MINIT, at which point only a single thread lives
            glibc__cxa_thread_atexit_impl = CXA_THREAD_ATEXIT_UNAVAILABLE;
        }
    }

    if (glibc__cxa_thread_atexit_impl != CXA_THREAD_ATEXIT_PHP && glibc__cxa_thread_atexit_impl != CXA_THREAD_ATEXIT_UNAVAILABLE) {
        return glibc__cxa_thread_atexit_impl(func, obj, dso_symbol);
    }

    // PHP runs destructors for its own thread at shutdown. Tokio and sidecar
    // worker threads have no PHP GSHUTDOWN, even when PHP mode is active: they
    // must register a pthread destructor to free their Rust TLS on thread exit.
    if (glibc__cxa_thread_atexit_impl == CXA_THREAD_ATEXIT_UNAVAILABLE || !dd_is_main_thread) {
        pthread_once(&dd_cxa_thread_atexit_key_once, dd_init_cxa_thread_atexit_key);
        // The key is also cleared by dd_run_rust_thread_destructors at GSHUTDOWN.
        dd_cxa_thread_atexit_key_registered = pthread_setspecific(dd_cxa_thread_atexit_key, (void *)0x1) == 0;
    }

    struct dd_rust_thread_destructor *entry = malloc(sizeof(struct dd_rust_thread_destructor));
    entry->dtor = func;
    entry->obj = obj;
    entry->next = dd_rust_thread_destructors;
    dd_rust_thread_destructors = entry;
    return 0;
}

// Rust also registers a pthread key for std::rt::thread_cleanup, independently of
// __cxa_thread_atexit_impl. Track the destructors of all keys created within ddtrace.so,
// indexed by key, to remove them when ddtrace.so is unloaded. Note: these symbols are not public
static void (*dd_pthread_key_destructors[PTHREAD_KEYS_MAX])(void *);

#ifdef __GLIBC__
int __pthread_key_create(pthread_key_t *key, void (*destructor)(void *));
#define dd_next_pthread_key_create __pthread_key_create
#define DD_PTHREAD_KEY_LOOKUP RTLD_NEXT
#else
// musl's RTLD_NEXT only searches the objects loaded after ddtrace.so, which do not include libc.
// Our pthread_key_* definitions are hidden, so RTLD_DEFAULT finds the libc ones.
#define DD_PTHREAD_KEY_LOOKUP RTLD_DEFAULT
// musl has no __pthread_key_create, and fails to load ddtrace.so on undefined symbols.
static int dd_next_pthread_key_create(pthread_key_t *key, void (*destructor)(void *)) {
    static int (*next_pthread_key_create)(pthread_key_t *, void (*)(void *));
    if (!next_pthread_key_create) {
        next_pthread_key_create = dlsym(DD_PTHREAD_KEY_LOOKUP, "pthread_key_create");
    }
    return next_pthread_key_create(key, destructor);
}
#endif

int pthread_key_create(pthread_key_t *key, void (*destructor)(void *)) {
    int ret = dd_next_pthread_key_create(key, destructor);
    if (ret == 0 && *key < PTHREAD_KEYS_MAX) {
        dd_pthread_key_destructors[*key] = destructor;
    }
    return ret;
}

int pthread_key_delete(pthread_key_t key) {
    static int (*next_pthread_key_delete)(pthread_key_t);
    if (!next_pthread_key_delete) {
        next_pthread_key_delete = dlsym(DD_PTHREAD_KEY_LOOKUP, "pthread_key_delete");
    }
    if (key < PTHREAD_KEYS_MAX) {
        dd_pthread_key_destructors[key] = NULL;
    }
    return next_pthread_key_delete(key);
}

static void dd_clean_main_thread_locals(void *unused) {
    dd_run_rust_thread_destructors(unused);
    // FrankenPHP unloads ddtrace on php-main before pthreads runs its TLS destructors.
    // No key may retain a callback into the unloaded extension.
    for (pthread_key_t key = 0; key < PTHREAD_KEYS_MAX; ++key) {
        void (*destructor)(void *) = dd_pthread_key_destructors[key];
        if (destructor) {
            void *value = pthread_getspecific(key);
            if (value) {
                pthread_setspecific(key, NULL);
                destructor(value);
            }
            pthread_key_delete(key);
        }
    }
}

extern void *__dso_handle;
int __cxa_atexit(void (*func)(void *), void *arg, void *dso_symbol);
#endif

static PHP_GSHUTDOWN_FUNCTION(datadog) {
#ifdef APPSEC
    dd_appsec_gshutdown(&datadog_globals->appsec);
#endif
#ifdef PROFILING
    if (datadog_globals->profiling_globals) {
        ddog_php_prof_gshutdown(datadog_globals->profiling_globals);
        pefree(datadog_globals->profiling_globals, true);
        datadog_globals->profiling_globals = NULL;
    }
#endif
#ifdef TRACER
    ddtrace_gshutdown(datadog_globals);
#endif
#if ZTS
    datadog_thread_gshutdown();
#endif
#ifdef SIDECAR
    if (datadog_globals->remote_config_state) {
        ddog_shutdown_remote_config(datadog_globals->remote_config_state);
    }
    if (datadog_globals->agent_info_reader) {
        ddog_drop_agent_info_reader(datadog_globals->agent_info_reader);
    }
    if (datadog_globals->telemetry_buffer) {
        ddog_sidecar_telemetry_buffer_drop(datadog_globals->telemetry_buffer);
    }

    if (datadog_globals->telemetry_cache) {
        ddog_sidecar_telemetry_cache_drop(datadog_globals->telemetry_cache);
    }

    zend_hash_destroy(&datadog_globals->git_metadata);

    // Drop the per-thread sidecar transport (thread-lifetime, one per thread).
    datadog_sidecar_gshutdown(datadog_globals);

#endif

#ifdef CXA_THREAD_ATEXIT_WRAPPER
    // FrankenPHP calls `ts_free_thread()` in rshutdown
    if (!dd_is_main_thread && datadog_active_sapi != DATADOG_PHP_SAPI_FRANKENPHP) {
        dd_run_rust_thread_destructors(NULL);
    }
#endif
}

static bool dd_is_compatible_sapi() {
    switch (datadog_active_sapi) {
        case DATADOG_PHP_SAPI_APACHE2HANDLER:
        case DATADOG_PHP_SAPI_CGI_FCGI:
        case DATADOG_PHP_SAPI_CLI:
        case DATADOG_PHP_SAPI_CLI_SERVER:
        case DATADOG_PHP_SAPI_FPM_FCGI:
        case DATADOG_PHP_SAPI_FRANKENPHP:
        case DATADOG_PHP_SAPI_TEA:
            return true;

        default:
            return false;
    }
}

static void dd_disable_if_incompatible_sapi_detected(void) {
    if (UNEXPECTED(!dd_is_compatible_sapi())) {
        LOG(WARN, "Incompatible SAPI detected '%s'; disabling ddtrace", sapi_module.name);
        datadog_disable = 1;
    }
}

static PHP_MSHUTDOWN_FUNCTION(datadog);

static int datadog_register_zend_extension(void) {
    /* Allow extension=ddtrace.so to install Zend Engine hooks without being
     * loadable as zend_extension=ddtrace.so. Normal startup registers only
     * after product MINIT succeeds; the legacy hard-disabled path registers
     * after creating only the tracer's required hook infrastructure. */
    zend_module_entry *mod_ptr =
        zend_hash_str_find_ptr(&module_registry, PHP_DDTRACE_EXTNAME, sizeof(PHP_DDTRACE_EXTNAME) - 1);
    if (mod_ptr == NULL) {
        zend_error(E_CORE_WARNING,
                   "Failed to find ddtrace extension in registered modules. "
                   "Please open a bug report.");
        return FAILURE;
    }
    zend_register_extension(&dd_zend_extension_entry, datadog_module_entry.handle);
    mod_ptr->handle = NULL;
    return SUCCESS;
}

static PHP_MINIT_FUNCTION(datadog) {
    UNUSED(type);
#ifndef ZTS
    // ext/date is always compiled in, so it is registered before ddtrace.
    dd_date_module = zend_hash_str_find_ptr(&module_registry, ZEND_STRL("date"));
#endif
#ifdef PROFILING
    datadog_profiling_initialized = false;
#endif
#if defined(PROFILING) && !defined(TRACER)
    if (zend_hash_str_exists(&module_registry, ZEND_STRL("ddtrace"))) {
        zend_error(E_CORE_WARNING,
                   "datadog-profiling cannot be loaded alongside ddtrace; "
                   "use combined ddtrace profiling support instead");
        return FAILURE;
    }
#else
    if (zend_hash_str_exists(&module_registry, ZEND_STRL("datadog-profiling"))) {
        zend_error(E_CORE_WARNING,
                   "datadog-profiling cannot be loaded alongside ddtrace; "
                   "use combined ddtrace profiling support instead");
        return FAILURE;
    }
#endif
#ifdef APPSEC
    if (zend_hash_str_exists(&module_registry, ZEND_STRL("ddappsec"))) {
        zend_error(E_CORE_ERROR,
                   "ddappsec cannot be loaded alongside ddtrace, which includes AppSec support; "
                   "remove extension=ddappsec.so from the PHP configuration");
        return FAILURE;
    }
    datadog_appsec_initialized = false;
#endif

    zval *php_version = zend_get_constant_str(ZEND_STRL("PHP_VERSION"));
    if (php_version && Z_TYPE_P(php_version) == IS_STRING) {
        php_version_rt = (ddog_CharSlice){Z_STRVAL_P(php_version), Z_STRLEN_P(php_version)};
    } else {
        zend_error(E_CORE_WARNING, "Failed to get PHP_VERSION constant");
        return FAILURE;
    }

    datadog_active_sapi = datadog_php_sapi_from_name(datadog_php_string_view_from_cstr(sapi_module.name));

#ifdef CXA_THREAD_ATEXIT_WRAPPER
    // FrankenPHP calls `ts_free_thread()` in rshutdown
    if (datadog_active_sapi != DATADOG_PHP_SAPI_FRANKENPHP) {
        dd_is_main_thread = true;
        glibc__cxa_thread_atexit_impl = CXA_THREAD_ATEXIT_PHP;
    }
    __cxa_atexit(dd_clean_main_thread_locals, NULL, __dso_handle);
#endif

    // Reset on every minit for `apachectl graceful`.
    dd_activate_once_control = (pthread_once_t)PTHREAD_ONCE_INIT;
#ifdef TRACER
    dd_tracer_first_rinit_control = (pthread_once_t)PTHREAD_ONCE_INIT;
#endif

#if PHP_VERSION_ID < 70300 || (defined(_WIN32) && PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80400)
    datadog_startup_hrtime();
#endif

    REGISTER_INI_ENTRIES();

    zval *datadog_module_zv = zend_hash_str_find(&module_registry, ZEND_STRL("ddtrace"));
    if (datadog_module_zv) {
        datadog_module = Z_PTR_P(datadog_module_zv);
    }

#ifdef SIDECAR
    dd_main_pid = getpid();
    datadog_generate_session_id();
#endif

    // config initialization needs to be at the top
    // This also initialiyzed logging, so no logs may be emitted before this.
    datadog_log_init();
#ifdef TRACER
    ddtrace_pre_config_minit();
#endif
#ifdef APPSEC
    dd_appsec_minit_before_config();
#endif
    if (!datadog_config_minit(module_number)) {
        return FAILURE;
    }

    dd_disable_if_incompatible_sapi_detected();

    if (datadog_disable) {
#ifdef TRACER
        // Preserve the legacy hard-disabled module's PHP API and hook
        // infrastructure without starting either product.
        ddtrace_minit_early(module_number);
#endif
#ifdef APPSEC
        // AppSec's PHP API stays available too; it disables itself.
        dd_appsec_minit(module_number);
        datadog_appsec_initialized = true;
#endif
        return datadog_register_zend_extension();
    }

#ifndef _WIN32
    datadog_set_coredumpfilter();
#endif

    datadog_log_minit();

#ifdef SIDECAR
    datadog_sidecar_minit();
    datadog_minit_remote_config();
#ifndef _WIN32
    datadog_signals_minit();
#endif
    ddtrace_set_container_cgroup_path((ddog_CharSlice){ .ptr = DATADOG_G(cgroup_file), .len = strlen(DATADOG_G(cgroup_file)) });
#endif
#if defined(__linux__) && defined(TRACER)
    // Publishing from the master lets worker children reuse inferred TLS offsets.
    // Process tags are added on the first request in each process.
    datadog_publish_otel_process_context(DDOG_CHARSLICE_C(""));
#endif

#ifdef TRACER
    ddtrace_minit_early(module_number);
    ddtrace_minit_late();
#endif
#ifdef PROFILING
    if (ddog_php_prof_minit(type, module_number) != SUCCESS) {
        PHP_MSHUTDOWN(datadog)(type, module_number);
        return FAILURE;
    }
    datadog_profiling_initialized = true;
#endif
#ifdef APPSEC
    dd_appsec_minit(module_number);
    datadog_appsec_initialized = true;
#endif
    if (datadog_register_zend_extension() != SUCCESS) {
        PHP_MSHUTDOWN(datadog)(type, module_number);
        return FAILURE;
    }
    return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(datadog) {
    UNUSED(module_number, type);

#ifdef APPSEC
    if (datadog_appsec_initialized) {
        dd_appsec_mshutdown();
    }
#endif

#ifdef PROFILING
    int profiler_result = datadog_profiling_initialized ? ddog_php_prof_mshutdown(type, module_number) : SUCCESS;
#endif
#ifdef TRACER
    ddtrace_mshutdown();
#endif

    UNREGISTER_INI_ENTRIES();

    if (datadog_disable == 1) {
        zai_config_mshutdown();
        zai_json_shutdown_bindings();
#ifdef PROFILING
        return profiler_result;
#else
        return SUCCESS;
#endif
    }

#ifdef SIDECAR
    datadog_mshutdown_remote_config();
#ifndef _WIN32
    datadog_signals_mshutdown();
#endif
#endif

    zai_config_mshutdown();
    zai_json_shutdown_bindings();

#ifdef SIDECAR
    datadog_sidecar_shutdown();
#endif
    datadog_log_mshutdown();
#ifdef TRACER
    datadog_process_tags_mshutdown();
#endif

#ifdef PROFILING
    return profiler_result;
#else
    return SUCCESS;
#endif
}

static void dd_rinit_once(void) {
    /* datadog_disable == 1 returns early from MINIT, so skip first-RINIT
     * setup entirely. State 2 completes MINIT but may skip activation (e.g.
     * for excluded modules) */
    if (datadog_disable == 1) {
        return;
    }

#if defined(__linux__) && defined(TRACER)
    zend_string *process_tags = datadog_process_tags_get_serialized();
    datadog_publish_otel_process_context(dd_zend_string_to_CharSlice(process_tags));
#endif

#ifdef SIDECAR
    // Uses config, cannot run earlier.
#ifndef _WIN32
    datadog_signals_first_rinit();
#else
    if (get_DD_INSTRUMENTATION_TELEMETRY_ENABLED() && get_DD_CRASHTRACKING_ENABLED()) {
        datadog_init_crash_tracking();
    }
#endif
    datadog_startup_logging_first_rinit();
#endif
}

#ifdef SIDECAR
// Mirrors GSHUTDOWN: these are created on demand by the next RINIT, from its configuration.
static void dd_drop_readers_after_preload(void) {
    if (DATADOG_G(remote_config_state)) {
        ddog_shutdown_remote_config(DATADOG_G(remote_config_state));
        DATADOG_G(remote_config_state) = NULL;
    }
    if (DATADOG_G(agent_info_reader)) {
        ddog_drop_agent_info_reader(DATADOG_G(agent_info_reader));
        DATADOG_G(agent_info_reader) = NULL;
    }
    if (DATADOG_G(telemetry_buffer)) {
        ddog_sidecar_telemetry_buffer_drop(DATADOG_G(telemetry_buffer));
        DATADOG_G(telemetry_buffer) = NULL;
    }
    if (DATADOG_G(metrics_buffer)) {
        ddog_sidecar_telemetry_buffer_drop(DATADOG_G(metrics_buffer));
        DATADOG_G(metrics_buffer) = NULL;
    }
    if (DATADOG_G(telemetry_cache)) {
        ddog_sidecar_telemetry_cache_drop(DATADOG_G(telemetry_cache));
        DATADOG_G(telemetry_cache) = NULL;
    }
    zend_hash_clean(&DATADOG_G(git_metadata));
}
#endif

// The preload request runs in the process that later forks the workers or serves the requests
// (FPM master, Apache parent, CLI). Everything in dd_activate_once, dd_rinit_once and
// ddtrace_first_rinit runs again after it: each step must be idempotent or be undone here.
static void dd_reset_once_state_after_preload(void) {
    if (datadog_disable == 1) {
        return;
    }
#ifdef APPSEC
    if (datadog_appsec_initialized) {
        // Before the transport drop. No goodbye: dropping the connection ends the helper's client.
        dd_appsec_reset_after_preload();
        LOG(DEBUG, "Preload teardown: reset AppSec connection, backoff and enablement");
    }
#endif
#ifdef TRACER
    bool tracer_reset = ddtrace_reset_after_preload();
    LOG(DEBUG, "Preload teardown: reset tracer state%s", tracer_reset ? "" : "; the background sender could not be joined");
#endif
#if defined(SIDECAR) && !defined(_WIN32)
    bool crashtracker_disabled = datadog_crashtracker_reset_after_preload();
    LOG(DEBUG, "Preload teardown: %s", crashtracker_disabled ? "disabled the crashtracker until the next init" : "no crashtracker to disable");
#endif
#if defined(__linux__) && defined(TRACER)
    // As MINIT: a long-lived master must not advertise the preload request's tags.
    datadog_publish_otel_process_context(DDOG_CHARSLICE_C(""));
    LOG(DEBUG, "Preload teardown: published an empty OTel process context");
#endif
#ifdef SIDECAR
    dd_drop_readers_after_preload();
    LOG(DEBUG, "Preload teardown: dropped the remote config, agent info and telemetry readers");
    datadog_sidecar_reset_after_preload();
    LOG(DEBUG, "Preload teardown: closed the sidecar connection");
#endif
#ifdef TRACER
    datadog_process_tags_mshutdown();
    LOG(DEBUG, "Preload teardown: cleared the process tags");
#endif
    // Last log line: the error_log fd it goes to may be closed here.
    LOG(DEBUG, "Preload teardown: closing the error_log fd and re-arming the once-only init");
    datadog_log_reset_rinit_fd();

    dd_activate_once_control = (pthread_once_t)PTHREAD_ONCE_INIT;
    dd_rinit_once_control = (pthread_once_t)PTHREAD_ONCE_INIT;
#ifdef TRACER
    if (tracer_reset) {
        dd_tracer_first_rinit_control = (pthread_once_t)PTHREAD_ONCE_INIT;
    }
#endif
}

static PHP_RINIT_FUNCTION(datadog) {
    UNUSED(module_number, type);

#ifdef APPSEC
    DATADOG_G(rshutdown_products_done) = false;
#endif

#ifdef SIDECAR
    if (!DATADOG_G(remote_config_state) && datadog_endpoint) {
        DATADOG_G(remote_config_state) = ddog_init_remote_config_state(datadog_endpoint, ddtrace_ffe_cdn_config(), ddtrace_dynamic_instrumentation_state() == DDOG_DYNAMIC_INSTRUMENTATION_CONFIG_STATE_ENABLED);
    }

    // We need to init RC for the sidecar to write to it immediately
    if (DATADOG_G(remote_config_state)) {
        datadog_rinit_remote_config();
    }

#endif
    // OTel process context and profiler tags also need first-RINIT setup
    // when no sidecar is present.
    pthread_once(&dd_rinit_once_control, dd_rinit_once);
#if PHP_VERSION_ID >= 80600
    datadog_log_rinit(PG(error_log) ? ZSTR_VAL(PG(error_log)) : NULL);
#else
    datadog_log_rinit(PG(error_log));
#endif

#ifdef SIDECAR
    datadog_agent_info_rinit();

    // Single combined read: applies env, container-hash, and concentrator config.
    datadog_apply_agent_info();
#endif

#ifdef TRACER
    pthread_once(&dd_tracer_first_rinit_control, ddtrace_first_rinit);
    // Before datadog_sidecar_rinit(): its Remote Config processing installs
    // live debugger probes into the request tables initialised here.
    ddtrace_rinit_early();
#endif

#ifdef SIDECAR
    // Do after env check, so that RC data is not updated before RC init
    DATADOG_G(request_initialized) = true;

    datadog_sidecar_rinit();
#endif

#ifdef TRACER
    ddtrace_rinit();
#endif
#ifdef PROFILING
    if (datadog_profiling_initialized) {
        if (ddog_php_prof_rinit(type, module_number) != SUCCESS) {
            return FAILURE;
        }
#ifdef TRACER
        ddtrace_set_profiling_notify_enabled(ddog_php_prof_is_enabled());
#endif
    }
#endif
#ifdef APPSEC
    // Last: it needs the root span, and aborting the request here assumes
    // everything else ran its RINIT.
    if (datadog_appsec_initialized) {
        dd_appsec_rinit();
    }
#endif

    return SUCCESS;
}

static void dd_shutdown_observer() {
#if PHP_VERSION_ID >= 80000 && PHP_VERSION_ID < 80200
#if PHP_VERSION_ID < 80100
#define RUN_TIME_CACHE_OBSERVER_PATCH_VERSION 18
#else
#define RUN_TIME_CACHE_OBSERVER_PATCH_VERSION 4
#endif

    zend_long patch_version = Z_LVAL_P(zend_get_constant_str(ZEND_STRL("PHP_RELEASE_VERSION")));
    if (patch_version < RUN_TIME_CACHE_OBSERVER_PATCH_VERSION) {
        // Just do it if we think to be the only observer ... don't want to break other functionalities
        if (!dd_has_other_observers) {
            // We really should not have to do it. But there is a bug before PHP 8.0.18 and 8.1.4 respectively, causing observer fcall info being freed before stream shutdown (which may still invoke user code)
            dd_observer_extension_backup = zend_observer_fcall_op_array_extension;
            zend_observer_fcall_op_array_extension = -1;
        }
    }
#endif

}

#ifdef APPSEC
int datadog_rshutdown_products(int type, int module_number) {
#else
static int datadog_rshutdown_products(int type, int module_number) {
#endif
    UNUSED(module_number, type);

#ifdef PROFILING
    int profiler_result = datadog_profiling_initialized ? ddog_php_prof_rshutdown(type, module_number) : SUCCESS;
#endif

    // We deliberately select to not free some data structures, as to avoid the overhead of freeing them.
    // Just proper destruction can have significant and easily measurable overhead on applications.
    // Prior to PHP 7.2 fast shutdown was an opcache only feature
#if ZEND_DEBUG || PHP_VERSION_ID < 70200
    bool fast_shutdown = 0;
#elif defined(__SANITIZE_ADDRESS__)
    char *force_fast_shutdown = getenv("ZEND_ASAN_FORCE_FAST_SHUTDOWN");
    bool fast_shutdown = (
        is_zend_mm()
        || (force_fast_shutdown && ZEND_ATOL(force_fast_shutdown))
    ) && !EG(full_tables_cleanup);
#else
    bool fast_shutdown = is_zend_mm() && !EG(full_tables_cleanup);
#endif

#ifdef TRACER
    ddtrace_rshutdown(fast_shutdown);
#ifdef PROFILING
    // Keep Endpoint Profiling notification available while tracer RSHUTDOWN
    // closes the request's automatic root span. Profiler request locals remain
    // valid until post-deactivate.
    ddtrace_set_profiling_notify_enabled(false);
#endif
#endif

    if (!datadog_disable) {
        dd_shutdown_observer();
    }

#ifdef SIDECAR
    datadog_sidecar_finalize(true);
    DATADOG_G(request_initialized) = false;
    /* A signal may have queued a Remote Config reread during RSHUTDOWN. */
    DATADOG_G(reread_remote_configuration) = 0;
    if (DATADOG_G(remote_config_state)) {
        datadog_rshutdown_remote_config();
#ifdef TRACER
        if (get_global_DD_EXPERIMENTAL_FLAGGING_PROVIDER_ENABLED()) {
            LOG(DEBUG, "Remote Configuration: request configuration updates stopped; shared sidecar polling may continue for other workers");
        }
#endif
    }

    datadog_telemetry_rshutdown();
    datadog_sidecar_rshutdown();
#endif

    datadog_git_rshutdown();

#ifdef APPSEC
    DATADOG_G(rshutdown_products_done) = true;
#endif

#ifdef PROFILING
    return profiler_result;
#else
    return SUCCESS;
#endif
}

static PHP_RSHUTDOWN_FUNCTION(datadog) {
#ifdef APPSEC
    // First: AppSec still adds to the root span, which the tracer closes.
    if (datadog_appsec_initialized) {
        dd_appsec_rshutdown_hook();
    }
    if (DATADOG_G(rshutdown_products_done)) {
        return SUCCESS;
    }
#endif
    return datadog_rshutdown_products(type, module_number);
}

#if PHP_VERSION_ID < 80000
int datadog_post_deactivate(void) {
#else
zend_result datadog_post_deactivate(void) {
#endif
#ifdef PROFILING
    int profiler_result = datadog_profiling_initialized ? ddog_php_prof_post_deactivate() : SUCCESS;
#endif
#ifdef TRACER
    ddtrace_post_deactivate();
#endif

    // These usually hold request-heap strings. Release them here rather than in RSHUTDOWN: PHP skips all RSHUTDOWNs
    // when a later module's RINIT bails out, but always runs post_deactivate before resetting the request heap.
    if (DATADOG_G(last_service_name)) {
        zend_string_release(DATADOG_G(last_service_name));
        DATADOG_G(last_service_name) = NULL;
    }
    if (DATADOG_G(last_env_name)) {
        zend_string_release(DATADOG_G(last_env_name));
        DATADOG_G(last_env_name) = NULL;
    }

    // While logging and the configuration still work.
    if (UNEXPECTED(dd_preload_request)) {
        dd_reset_once_state_after_preload();
        dd_preload_request = false;
    }

    // zai config may be accessed indirectly via other modules RSHUTDOWN, so delay this until the last possible time
    zai_config_rshutdown();

#if defined(SIDECAR) && !defined(_WIN32)
    // A bailout within a signal blocking function skips the unblocking
    datadog_signal_block_post_deactivate();
#endif

#ifdef PROFILING
    return profiler_result;
#else
    return SUCCESS;
#endif
}

static PHP_MINFO_FUNCTION(datadog) {
    // One section per component, each followed by its own INI entries
    unsigned tracer_groups = DATADOG_PHPINFO_INI_TRACER;
    bool appsec_loaded = false, profiler_loaded = false;
#ifdef APPSEC
    appsec_loaded = datadog_appsec_initialized;
#else
    tracer_groups |= DATADOG_PHPINFO_INI_APPSEC; // no dedicated section, don't hide the entries
#endif
#ifdef PROFILING
    profiler_loaded = datadog_profiling_initialized;
#else
    tracer_groups |= DATADOG_PHPINFO_INI_PROFILER;
#endif

    datadog_phpinfo(appsec_loaded, profiler_loaded);

    datadog_phpinfo_tracer();
    datadog_phpinfo_ini_entries(zend_module, tracer_groups);

#ifdef APPSEC
    datadog_phpinfo_section("Datadog Application Security");
    if (datadog_appsec_initialized) {
        dd_appsec_minfo();
    }
    datadog_phpinfo_ini_entries(zend_module, DATADOG_PHPINFO_INI_APPSEC);
#endif
#ifdef PROFILING
    datadog_phpinfo_section("Datadog Profiler");
    if (datadog_profiling_initialized) {
        ddog_php_prof_minfo(zend_module);
    }
    datadog_phpinfo_ini_entries(zend_module, DATADOG_PHPINFO_INI_PROFILER);
#endif
}

void datadog_internal_handle_fork(void) {
    // CHILD PROCESS
#ifdef SIDECAR
    datadog_force_new_instance_id();
    datadog_sidecar_handle_fork();
#endif
#if defined(__linux__) && defined(TRACER)
    zend_string *process_tags = datadog_process_tags_get_serialized();
    datadog_publish_otel_process_context(dd_zend_string_to_CharSlice(process_tags));
#endif

#ifdef TRACER
    ddtrace_internal_handle_fork();
#endif
}

static const zend_module_dep datadog_module_deps[] = {
    ZEND_MOD_REQUIRED("json")
    ZEND_MOD_REQUIRED("standard")
    ZEND_MOD_OPTIONAL("opentelemetry") // make sure we load after otel to insert the hook function if it doesn't exist yet
#ifdef PROFILING
    ZEND_MOD_OPTIONAL("ev")
    ZEND_MOD_OPTIONAL("event")
    ZEND_MOD_OPTIONAL("libevent")
    ZEND_MOD_OPTIONAL("uv")
#endif
    ZEND_MOD_END};

zend_module_entry datadog_module_entry = {STANDARD_MODULE_HEADER_EX, NULL,
                                          datadog_module_deps,       PHP_DDTRACE_EXTNAME,
                                          NULL,             PHP_MINIT(datadog),
                                          PHP_MSHUTDOWN(datadog),    PHP_RINIT(datadog),
                                          PHP_RSHUTDOWN(datadog),    PHP_MINFO(datadog),
                                          PHP_DDTRACE_VERSION,       PHP_MODULE_GLOBALS(datadog),
                                          PHP_GINIT(datadog),        PHP_GSHUTDOWN(datadog),
                                          datadog_post_deactivate,   STANDARD_MODULE_PROPERTIES_EX};
