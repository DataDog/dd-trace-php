#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "php.h"
#include "ext/standard/info.h"
#include "../../vp_internal.c"

static PHP_MINIT_FUNCTION(vpmini) {
    zend_register_functions(NULL, ddtrace_vp_internal_functions, NULL, MODULE_PERSISTENT);
    ddtrace_vp_internal_minit();
    return SUCCESS;
}
static PHP_RINIT_FUNCTION(vpmini) {
#if defined(ZTS) && defined(COMPILE_DL_VPMINI)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    ddtrace_vp_internal_rinit();
    return SUCCESS;
}
static PHP_RSHUTDOWN_FUNCTION(vpmini) { ddtrace_vp_internal_rshutdown(); return SUCCESS; }
static PHP_MSHUTDOWN_FUNCTION(vpmini) { ddtrace_vp_internal_mshutdown(); return SUCCESS; }

zend_module_entry vpmini_module_entry = {
    STANDARD_MODULE_HEADER, "vpmini", NULL,
    PHP_MINIT(vpmini), PHP_MSHUTDOWN(vpmini), PHP_RINIT(vpmini), PHP_RSHUTDOWN(vpmini), NULL, "0.1",
    STANDARD_MODULE_PROPERTIES
};
#ifdef COMPILE_DL_VPMINI
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(vpmini)
#endif
