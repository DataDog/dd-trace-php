/* Standalone mini extension wrapping tracer/vp/vp_native.c, so the native part can be
 * tested without building the whole tracer. Must be the first include (vp_native.c defines
 * _GNU_SOURCE before any system header). */
#include "../../vp_native.c"
#include "../../vp_ini.c" /* set_ini() */

#include <Zend/zend_extensions.h>
#include <fcntl.h>
#include <unistd.h>
#include <sys/wait.h>

/* VP_ORDER_LOG=<file>: append one line per lifecycle step (tests/native/order.php) */
static void vpmini_order_log(const char *what) {
    const char *path = getenv("VP_ORDER_LOG");
    if (!path || !*path) {
        return;
    }
    int fd = open(path, O_WRONLY | O_APPEND | O_CREAT | O_CLOEXEC, 0644);
    if (fd >= 0) {
        char line[128];
        int n = snprintf(line, sizeof line, "%s\n", what);
        ssize_t w = write(fd, line, (size_t)n);
        (void)w;
        close(fd);
    }
}

/* Like the tracer (ext/datadog.c): a zend_extension registered at MINIT whose deactivate
 * hook runs the native request_shutdown point. */
static void vpmini_deactivate(void) {
    ddtrace_vp_native_deactivate();
    ddtrace_vp_ini_deactivate();
}

static zend_extension vpmini_zend_extension = {
    .name = "vpmini",
    .version = "0.1",
    .deactivate = vpmini_deactivate,
    .resource_number = -1,
};

static PHP_MINIT_FUNCTION(vpmini) {
    (void)type;
    (void)module_number;
    ddtrace_vp_native_minit();
    zend_register_functions(NULL, ddtrace_vp_ini_functions, NULL, MODULE_PERSISTENT);
    zend_register_extension(&vpmini_zend_extension, NULL);
    return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(vpmini) {
    (void)type;
    (void)module_number;
    ddtrace_vp_native_mshutdown();
    ddtrace_vp_ini_mshutdown();
    return SUCCESS;
}

static PHP_RINIT_FUNCTION(vpmini) {
    (void)type;
    (void)module_number;
    ddtrace_vp_ini_rinit();
    ddtrace_vp_native_rinit();
    ddtrace_vp_native_set_phase(2); /* as ddtrace_vp_rinit after the PHP engine bootstrap */
    return SUCCESS;
}

static PHP_RSHUTDOWN_FUNCTION(vpmini) {
    (void)type;
    (void)module_number;
    ddtrace_vp_native_rshutdown();
    vpmini_order_log("rshutdown:vpmini");
    return SUCCESS;
}

/* After the request is closed (phase NONE): with VPMINI_POST_DEACTIVATE_FIRE=1, run the
 * request_startup handlers again (held.php: their reports are held for the next request, or
 * written at MSHUTDOWN); with VPMINI_POST_DEACTIVATE_FORK=1 also fork, and the child exit()s
 * (its atexit flush must find nothing: the parent wrote its held reports at the fork). */
static ZEND_MODULE_POST_ZEND_DEACTIVATE_D(vpmini) {
    const char *fire = getenv("VPMINI_POST_DEACTIVATE_FIRE");
    if (fire && *fire == '1') {
        dd_vp_run_point(DD_VP_POINT_STARTUP, 0, NULL, NULL, 0);
        const char *fk = getenv("VPMINI_POST_DEACTIVATE_FORK");
        if (fk && *fk == '1') {
            pid_t pid = fork();
            if (pid == 0) {
                exit(0);
            }
            if (pid > 0) {
                waitpid(pid, NULL, 0);
            }
        }
    }
    return SUCCESS;
}

zend_module_entry vpmini_module_entry = {
    STANDARD_MODULE_HEADER,
    "vpmini",
    ddtrace_vp_native_functions,
    PHP_MINIT(vpmini),
    PHP_MSHUTDOWN(vpmini),
    PHP_RINIT(vpmini),
    PHP_RSHUTDOWN(vpmini),
    NULL,
    "0.1",
    NO_MODULE_GLOBALS,
    ZEND_MODULE_POST_ZEND_DEACTIVATE_N(vpmini),
    STANDARD_MODULE_PROPERTIES_EX
};

ZEND_GET_MODULE(vpmini)
