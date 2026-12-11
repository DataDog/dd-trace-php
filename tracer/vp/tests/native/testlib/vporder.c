/* Ordering probe for tests/native/order.php: a PHP extension (built twice, as vporder_a and
 * vporder_b, loaded before and after vpmini) that appends its RSHUTDOWN, its post_deactivate
 * and the SAPI's deactivate (wrapped at MINIT) to $VP_ORDER_LOG. */
#include <php.h>
#include <SAPI.h>
#include <fcntl.h>
#include <unistd.h>

#ifndef VPORDER_NAME
#define VPORDER_NAME "vporder"
#endif

static void vporder_log(const char *what) {
    const char *path = getenv("VP_ORDER_LOG");
    if (!path || !*path) {
        return;
    }
    int fd = open(path, O_WRONLY | O_APPEND | O_CREAT | O_CLOEXEC, 0644);
    if (fd >= 0) {
        char line[128];
        int n = snprintf(line, sizeof line, "%s:%s\n", what, VPORDER_NAME);
        ssize_t w = write(fd, line, (size_t)n);
        (void)w;
        close(fd);
    }
}

static int (*vporder_prev_sapi_deactivate)(void);

static int vporder_sapi_deactivate(void) {
    vporder_log("sapi_deactivate");
    return vporder_prev_sapi_deactivate ? vporder_prev_sapi_deactivate() : SUCCESS;
}

static PHP_MINIT_FUNCTION(vporder) {
    (void)type;
    (void)module_number;
    vporder_prev_sapi_deactivate = sapi_module.deactivate;
    sapi_module.deactivate = vporder_sapi_deactivate;
    return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(vporder) {
    (void)type;
    (void)module_number;
    if (sapi_module.deactivate == vporder_sapi_deactivate) {
        sapi_module.deactivate = vporder_prev_sapi_deactivate;
    }
    return SUCCESS;
}

static PHP_RSHUTDOWN_FUNCTION(vporder) {
    (void)type;
    (void)module_number;
    vporder_log("rshutdown");
    return SUCCESS;
}

static ZEND_MODULE_POST_ZEND_DEACTIVATE_D(vporder) {
    vporder_log("post_deactivate");
    return SUCCESS;
}

zend_module_entry vporder_module_entry = {
    STANDARD_MODULE_HEADER,
    VPORDER_NAME,
    NULL,
    PHP_MINIT(vporder),
    PHP_MSHUTDOWN(vporder),
    NULL,
    PHP_RSHUTDOWN(vporder),
    NULL,
    "0.1",
    NO_MODULE_GLOBALS,
    ZEND_MODULE_POST_ZEND_DEACTIVATE_N(vporder),
    STANDARD_MODULE_PROPERTIES_EX
};

ZEND_GET_MODULE(vporder)
