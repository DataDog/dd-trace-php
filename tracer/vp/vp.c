#include "vp.h"
#include <php_ini.h>
#include <stdlib.h>
#include <string.h>
#include <limits.h>
#include <ext/standard/php_filestat.h>
#include "../configuration.h"
#include "../autoload_php_files.h"

int dd_execute_php_file(const char *filename, zval *result, bool try);

static bool dd_vp_enabled;

static void dd_vp_early_boot(void);
static bool dd_vp_bootstrap_path(char *path, size_t size);

static const char *dd_vp_bundle_path(void) {
    const char *p = getenv("DD_VIRTUAL_PATCHES_FILE");
    if (!p || !*p) {
        char *ini = NULL;
        if (cfg_get_string("datadog.virtual_patches_file", &ini) == SUCCESS) {
            p = ini;
        }
    }
    return p && *p ? p : NULL;
}

void ddtrace_vp_minit(void) {
    dd_vp_enabled = dd_vp_bundle_path() != NULL || getenv("DD_VIRTUAL_PATCHES_FORCE");
    /* functions are always registered (harmless), so test harnesses can use them */
    zend_register_functions(NULL, ddtrace_vp_internal_functions, NULL, MODULE_PERSISTENT);
    zend_register_functions(NULL, ddtrace_vp_engine_hooks_functions, NULL, MODULE_PERSISTENT);
    zend_register_functions(NULL, ddtrace_vp_native_functions, NULL, MODULE_PERSISTENT);
    zend_register_functions(NULL, ddtrace_vp_ini_functions, NULL, MODULE_PERSISTENT);
    ddtrace_vp_internal_minit();
    ddtrace_vp_engine_hooks_minit();
    if (dd_vp_enabled) {
        /* request bodies are parsed before RINIT: see vp_engine_hooks.c */
        ddtrace_vp_engine_hooks_arm_upload_progress(dd_vp_early_boot);
    }
    ddtrace_vp_native_minit();
    ddtrace_vp_ini_minit();
}

void ddtrace_vp_rinit(void) {
    ddtrace_vp_ini_rinit();
    ddtrace_vp_internal_rinit();
    ddtrace_vp_engine_hooks_rinit();
    ddtrace_vp_native_rinit(); /* request phase STARTING */
    if (!dd_vp_enabled) {
        ddtrace_vp_native_set_phase(2); /* ACTIVE: no PHP engine to bootstrap */
        return;
    }
    /* Load the PHP engine: <DD_TRACE_SOURCES_PATH>/vp/bootstrap.php; it reads DD_VIRTUAL_PATCHES_FILE itself. */
    char path[PATH_MAX];
    if (!dd_vp_bootstrap_path(path, sizeof path)) {
        ddtrace_vp_native_set_phase(2); /* ACTIVE */
        return;
    }
    zval result;
    dd_execute_php_file(path, &result, false);
    zval_ptr_dtor(&result);
    ddtrace_vp_native_set_phase(2); /* ACTIVE: the PHP engine bootstrap finished */
}

/* First rfc1867 event of a request body parsed before RINIT (vp_engine_hooks.c): bootstrap.php sees
 * engine_early_boot() true and registers the session_upload_progress closures only (Engine::bootEarly()). */
static void dd_vp_early_boot(void) {
    char path[PATH_MAX];
    if (!dd_vp_bootstrap_path(path, sizeof path)) {
        return;
    }
    zval result;
    dd_execute_php_file(path, &result, false);
    zval_ptr_dtor(&result);
    /* basic's RINIT (still to come) resets the stat cache pointers without releasing them */
    php_clear_stat_cache(0, NULL, 0);
}

static bool dd_vp_bootstrap_path(char *path, size_t size) {
    zend_string *sources = get_global_DD_TRACE_SOURCES_PATH();
    return ZSTR_LEN(sources) && snprintf(path, size, "%s/vp/bootstrap.php", ZSTR_VAL(sources)) < (int) size;
}

void ddtrace_vp_rshutdown(void) {
    /* The PHP engine's shutdown (reports flush) is done by a PHP shutdown function it registers. */
    ddtrace_vp_native_rshutdown();
    ddtrace_vp_engine_hooks_rshutdown();
    ddtrace_vp_internal_rshutdown();
}

/* zend_extension deactivate (the tracer's, ext/datadog.c): native request_shutdown handlers, then
 * setIni's pins are lifted (the engine restores the INI values right after, zend_ini_deactivate).
 * Not at RSHUTDOWN: modules whose RSHUTDOWN runs after the tracer's must still see the values. */
void ddtrace_vp_deactivate(void) {
    ddtrace_vp_native_deactivate();
    ddtrace_vp_ini_deactivate();
}

void ddtrace_vp_mshutdown(void) {
    ddtrace_vp_ini_mshutdown();
    ddtrace_vp_native_mshutdown();
    ddtrace_vp_engine_hooks_mshutdown();
    ddtrace_vp_internal_mshutdown();
}
