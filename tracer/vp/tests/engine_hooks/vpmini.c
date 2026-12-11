/* Standalone test extension for tracer/vp/vp_engine_hooks.c: registers its function table like vp.c does and drives the
 * lifecycle functions. vpmini_cycle() simulates the end of a request and the start of the next one. With the env var
 * VPMINI_EARLY_BOOT=<file>, the upload progress point is armed at MINIT like vp.c does, and <file> stands in for
 * bootstrap.php (run at the first rfc1867 event of a request parsed before RINIT; see upload_test.sh). */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "../../vp_engine_hooks.c"
#include "../../vp_ini.c" /* setIni from the early boot (upload_test.sh, ini pass) */
#include <ext/standard/info.h>
#include <Zend/zend_extensions.h>

static ZEND_FUNCTION(vpmini_cycle) {
    ddtrace_vp_engine_hooks_rshutdown();
    ddtrace_vp_engine_hooks_rinit();
}
ZEND_BEGIN_ARG_INFO_EX(vpmini_arginfo_cycle, 0, 0, 0)
ZEND_END_ARG_INFO()
static const zend_function_entry vpmini_functions[] = {
    ZEND_FENTRY(vpmini_cycle, ZEND_FN(vpmini_cycle), vpmini_arginfo_cycle, 0)
    ZEND_FE_END
};

static void vpmini_early_boot(void) {
    const char *f = getenv("VPMINI_EARLY_BOOT");
    zend_string *name = zend_string_init(f, strlen(f), 0);
    zend_try {
#if PHP_VERSION_ID >= 80100
        zend_op_array *op_array = compile_filename(ZEND_INCLUDE, name);
#else
        zval zname;
        ZVAL_STR(&zname, name);
        zend_op_array *op_array = compile_filename(ZEND_INCLUDE, &zname);
#endif
        if (op_array) {
            zval ret;
            ZVAL_UNDEF(&ret);
            zend_execute(op_array, &ret);
            zval_ptr_dtor(&ret);
            destroy_op_array(op_array);
            efree(op_array);
        }
    } zend_end_try();
    zend_string_release(name);
}

/* like the tracer (ext/datadog.c -> ddtrace_vp_deactivate): setIni pins are lifted at deactivate */
static void vpmini_deactivate(void) { ddtrace_vp_ini_deactivate(); }
static zend_extension vpmini_zend_extension = {
    .name = "vpmini",
    .version = "0.1",
    .deactivate = vpmini_deactivate,
    .resource_number = -1,
};

static PHP_MINIT_FUNCTION(vpmini) {
    zend_register_functions(NULL, ddtrace_vp_engine_hooks_functions, NULL, MODULE_PERSISTENT);
    zend_register_functions(NULL, ddtrace_vp_ini_functions, NULL, MODULE_PERSISTENT);
    zend_register_extension(&vpmini_zend_extension, NULL);
    ddtrace_vp_engine_hooks_minit();
    const char *early = getenv("VPMINI_EARLY_BOOT");
    if (early && *early) {
        ddtrace_vp_engine_hooks_arm_upload_progress(vpmini_early_boot);
    }
    return SUCCESS;
}
static PHP_RINIT_FUNCTION(vpmini) { ddtrace_vp_ini_rinit(); ddtrace_vp_engine_hooks_rinit(); return SUCCESS; }
static PHP_RSHUTDOWN_FUNCTION(vpmini) { ddtrace_vp_engine_hooks_rshutdown(); return SUCCESS; }
static PHP_MSHUTDOWN_FUNCTION(vpmini) { ddtrace_vp_ini_mshutdown(); ddtrace_vp_engine_hooks_mshutdown(); return SUCCESS; }

zend_module_entry vpmini_module_entry = {
    STANDARD_MODULE_HEADER, "vpmini", vpmini_functions,
    PHP_MINIT(vpmini), PHP_MSHUTDOWN(vpmini), PHP_RINIT(vpmini), PHP_RSHUTDOWN(vpmini), NULL, "0.1",
    STANDARD_MODULE_PROPERTIES
};
#ifdef COMPILE_DL_VPMINI
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(vpmini)
#endif
