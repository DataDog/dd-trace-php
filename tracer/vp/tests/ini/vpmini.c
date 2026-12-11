/* Standalone mini extension wrapping tracer/vp/vp_ini.c (setIni), with the tracer's lifecycle:
 * RINIT, a zend_extension deactivate hook (ext/datadog.c -> ddtrace_vp_deactivate) and MSHUTDOWN.
 * Test-only extra: DDTrace\VirtualPatches\ini_test_native_set(name, value, pin) calls
 * ddtrace_vp_ini_set() (the C entry point of vp_native.c's set_ini). VPMINI_PRE_RINIT_PIN=<name>=<value>:
 * sets and pins <name> right before ddtrace_vp_ini_rinit(), as a setIni from the early boot (first rfc1867
 * event of a body parsed before RINIT) does in the tracer; prerinit.php checks it survives RINIT. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "php.h"
#include <Zend/zend_extensions.h>
#include "../../vp_ini.c"

ZEND_BEGIN_ARG_INFO_EX(arginfo_vpmini_native_set, 0, 0, 3)
    ZEND_ARG_INFO(0, name)
    ZEND_ARG_INFO(0, value)
    ZEND_ARG_INFO(0, pin)
ZEND_END_ARG_INFO()

static ZEND_NAMED_FUNCTION(vpmini_native_set) {
    char *name, *value;
    size_t name_len, value_len;
#if PHP_VERSION_ID < 80000
    zend_bool pin;
#else
    bool pin;
#endif
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "ssb", &name, &name_len, &value, &value_len, &pin) == FAILURE) {
        RETURN_FALSE;
    }
    RETURN_BOOL(ddtrace_vp_ini_set(name, name_len, value, value_len, pin));
}

static const zend_function_entry vpmini_functions[] = {
    ZEND_NS_NAMED_FE("DDTrace\\VirtualPatches", ini_test_native_set, vpmini_native_set, arginfo_vpmini_native_set)
    ZEND_FE_END
};

static void vpmini_deactivate(void) { ddtrace_vp_ini_deactivate(); }

static zend_extension vpmini_zend_extension = {
    .name = "vpmini",
    .version = "0.1",
    .deactivate = vpmini_deactivate,
    .resource_number = -1,
};

static PHP_MINIT_FUNCTION(vpmini) {
#if defined(ZTS) && defined(COMPILE_DL_VPMINI)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    zend_register_functions(NULL, ddtrace_vp_ini_functions, NULL, MODULE_PERSISTENT);
    zend_register_functions(NULL, vpmini_functions, NULL, MODULE_PERSISTENT);
    ddtrace_vp_ini_minit();
    zend_register_extension(&vpmini_zend_extension, NULL);
    return SUCCESS;
}
static PHP_RINIT_FUNCTION(vpmini) {
#if defined(ZTS) && defined(COMPILE_DL_VPMINI)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    const char *pre = getenv("VPMINI_PRE_RINIT_PIN");
    const char *eq = pre ? strchr(pre, '=') : NULL;
    if (eq) {
        ddtrace_vp_ini_set(pre, (size_t)(eq - pre), eq + 1, strlen(eq + 1), true);
    }
    ddtrace_vp_ini_rinit();
    return SUCCESS;
}
static PHP_MSHUTDOWN_FUNCTION(vpmini) { ddtrace_vp_ini_mshutdown(); return SUCCESS; }

zend_module_entry vpmini_module_entry = {
    STANDARD_MODULE_HEADER, "vpmini", NULL,
    PHP_MINIT(vpmini), PHP_MSHUTDOWN(vpmini), PHP_RINIT(vpmini), NULL, NULL, "0.1",
    STANDARD_MODULE_PROPERTIES
};
#ifdef COMPILE_DL_VPMINI
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(vpmini)
#endif
