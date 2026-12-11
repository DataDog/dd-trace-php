/* Test native handler library (Native API, tracer/vp/include/dd_vp_native.h; links no tracer
 * symbol). Probe indices used by test.php: vp_h_add 0 (lazy consumer) and 1 (RELRO
 * consumer), vp_h_add_quiet 2, vp_h_shutdown 3, vp_h_startup 4, vp_h_error 5,
 * vp_h_stream_pre 6 (http) and 7 (file), vp_h_stream_post 8, vp_h_order_ure 9,
 * vp_h_order_shutdown 10, vp_h_set_ini 11, vp_h_act 12, vp_h_stream_discard 13.
 * Build with -DDD_VP_REQUIRED_API_VERSION=3 for the refusal test (library requiring a newer
 * tracer: the tracer refuses it). */
#include "dd_vp_native.h"
#include <fcntl.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

#define EXPORT __attribute__((visibility("default")))

static const struct dd_vp_api_init *g_api;
#define API ((const struct dd_vp_api *)g_api) /* full table: inside handler calls only */

EXPORT int dd_vp_native_init(const struct dd_vp_api_init *a) {
    if (!a || a->api_version < DD_VP_REQUIRED_API_VERSION) {
        return -1; /* requires a newer tracer */
    }
    g_api = a; /* original() is not available here */
    return 0;
}

static const char *yn(bool b) { return b ? "1" : "0"; }

/* report(level, action, keys[n], values[n]) */
static bool report_kv(dd_vp_level level, dd_vp_action action, size_t n, const char *const *k, const char *const *v) {
    dd_vp_detail d[16];
    for (size_t i = 0; i < n && i < 16; i++) {
        d[i].key = k[i];
        d[i].value = v[i];
    }
    dd_vp_report r = {level, action, n, n ? d : NULL};
    return API->report(&r);
}

/* got: vp_testlib_add (probes 0 and 1: both slots resolve to the same function) */
EXPORT int vp_h_add(int x, int y) {
    char sx[16], sy[16], sp[24];
    snprintf(sx, sizeof sx, "%d", x);
    snprintf(sy, sizeof sy, "%d", y);
    int64_t answer = API->param_int("answer", 0);
    snprintf(sp, sizeof sp, "%lld", (long long)answer);
    char ph[8];
    snprintf(ph, sizeof ph, "%d", (int)API->request_phase());
    const char *k[] = {"reason", "x", "y", "param_answer", "orig_same", "phase"};
    const char *v[] = {"vp_h_add", sx, sy, sp, yn(API->original(1) == NULL || API->original(1) == API->original(0)), ph};
    report_kv(DD_VP_ATTACK, DD_VP_ACTION_NONE, 6, k, v);
    if (API->mode() == DD_VP_ENFORCE) {
        return answer ? (int)answer : 42;
    }
    int (*orig)(int, int) = (int (*)(int, int))API->original(0);
    return orig ? orig(x, y) : -1;
}

/* got: vp_testlib_add, no report (concurrency check from a foreign thread) */
EXPORT int vp_h_add_quiet(int x, int y) {
    if (API->mode() == DD_VP_ENFORCE && API->request_phase() == DD_VP_PHASE_ACTIVE) {
        return 42;
    }
    int (*orig)(int, int) = (int (*)(int, int))API->original(2);
    return orig ? orig(x, y) : -1;
}

/* php_engine: request_startup / request_shutdown (void(void *), NULL) */
EXPORT void vp_h_startup(void *unused) {
    (void)unused;
    const char *k[] = {"reason"};
    const char *v[] = {"startup"};
    report_kv(DD_VP_ANOMALY, DD_VP_ACTION_NONE, 1, k, v);
}

EXPORT void vp_h_shutdown(void *unused) {
    (void)unused;
    char ph[8];
    snprintf(ph, sizeof ph, "%d", (int)API->request_phase());
    const char *k[] = {"reason", "mode", "flag", "name", "int_of_string", "phase", "orig"};
    const char *v[] = {"shutdown", API->mode() == DD_VP_ENFORCE ? "enforce" : "monitor",
                       yn(API->param_bool("flag", false)), API->param_string("name", "dflt"),
                       API->param_int("name", -5) == -5 ? "dflt" : "typed", ph,
                       yn(API->original(3) != NULL)};
    report_kv(DD_VP_ANOMALY, DD_VP_ACTION_NONE, 7, k, v);
}

/* ordering test (order.php): append "native:<point> mode=<m>" to $VP_ORDER_LOG, and report */
static void vp_order_point(const char *point) {
    char line[128];
    int n = snprintf(line, sizeof line, "native:%s mode=%d phase=%d\n", point, (int)API->mode(),
                     (int)API->request_phase());
    const char *path = getenv("VP_ORDER_LOG");
    int fd = path ? open(path, O_WRONLY | O_APPEND | O_CREAT | O_CLOEXEC, 0644) : -1;
    if (fd >= 0) {
        ssize_t w = write(fd, line, (size_t)n);
        (void)w;
        close(fd);
    }
    const char *k[] = {"reason"};
    const char *v[] = {point};
    report_kv(DD_VP_ANOMALY, DD_VP_ACTION_NONE, 1, k, v);
}
EXPORT void vp_h_order_shutdown(void *unused) { (void)unused; vp_order_point("request_shutdown"); }
EXPORT void vp_h_order_ure(void *unused) { (void)unused; vp_order_point("user_request_end"); }

/* php_engine: error */
EXPORT void vp_h_error(int type, const char *message, const char *file, uint32_t line) {
    char st[16], sl[16];
    snprintf(st, sizeof st, "%d", type);
    snprintf(sl, sizeof sl, "%u", line);
    const char *k[] = {"reason", "type", "message", "file", "line", "orig"};
    const char *v[] = {"error", st, message ? message : "", file ? file : "", sl, yn(API->original(5) != NULL)};
    report_kv(DD_VP_ANOMALY, DD_VP_ACTION_NONE, 6, k, v);
}

/* php_engine: {stream_open: <scheme>}, phases pre and post */
static void vp_stream_report(const struct dd_vp_stream_open_call *c, const char *which, bool post) {
    /* one handler, two probes (6: http, 7: file): each has its own original (the opener) */
    void *o6 = API->original(6), *o7 = API->original(7);
    const char *scheme = strncmp(c->path, "http:", 5) == 0 ? "http" : strstr(c->path, "://") ? "other" : "file";
    char opt[16];
    snprintf(opt, sizeof opt, "%d", c->options);
    const char *k[] = {"reason", "scheme", "path", "phase", "stream", "orig6", "orig7", "orig_distinct", "mode", "options"};
    const char *v[] = {which, scheme, c->path, post ? "post" : "pre", c->opened ? "opened" : "null",
                       yn(o6 != NULL), yn(o7 != NULL), yn(o6 && o7 && o6 != o7), c->mode, opt};
    report_kv(DD_VP_ANOMALY, DD_VP_ACTION_NONE, 10, k, v);
}

EXPORT void vp_h_stream_pre(struct dd_vp_stream_open_call *c) {
    if (c) {
        vp_stream_report(c, "stream_pre", false);
    }
}

EXPORT void vp_h_stream_post(struct dd_vp_stream_open_call *c) {
    if (c) {
        vp_stream_report(c, "stream_post", true);
    }
}

/* php_engine: {stream_open: <scheme>} post: a path containing param "discard" (and opened) is
 * reported with ACTION_BLOCK; when report() says so, the stream is discarded. Param
 * "discard_always": call discard_stream() whatever report() returned (it must be a no-op in
 * monitor) and also in pre (always a no-op). */
EXPORT void vp_h_stream_discard(struct dd_vp_stream_open_call *c) {
    const char *needle = API->param_string("discard", NULL);
    if (!c || !needle || !strstr(c->path, needle)) {
        return;
    }
    bool always = API->param_bool("discard_always", false);
    if (!c->opened) {
        if (always) {
            c->discard_stream(c); /* pre, or the opener failed: no-op */
        }
        return;
    }
    const char *k[] = {"reason", "path"};
    const char *v[] = {"stream_discard", c->path};
    if (report_kv(DD_VP_ATTACK, DD_VP_ACTION_BLOCK, 2, k, v) || always) {
        c->discard_stream(c);
    }
}

/* php_engine: request_startup. report() with the action of param "action" (0 none, 1 block,
 * 2 modify) and level of param "level"; then a second report (ACTION_NONE) with what the first
 * returned: {reason: act_ret, ret: 0|1}. */
EXPORT void vp_h_act(void *unused) {
    (void)unused;
    dd_vp_detail d[] = {{"reason", "act"}};
    dd_vp_report r = {(dd_vp_level)API->param_int("level", DD_VP_ATTACK), (dd_vp_action)API->param_int("action", 0),
                      DD_VP_DETAILS(d)};
    bool ret = API->report(&r);
    dd_vp_detail d2[] = {{"reason", "act_ret"}, {"ret", yn(ret)}};
    dd_vp_report r2 = {DD_VP_ANOMALY, DD_VP_ACTION_NONE, DD_VP_DETAILS(d2)};
    API->report(&r2);
}

/* php_engine: request_startup; set_ini(param ini_name, param ini_value, param ini_pin) */
EXPORT void vp_h_set_ini(void *unused) {
    (void)unused;
    bool set = API->set_ini(API->param_string("ini_name", "precision"), API->param_string("ini_value", "5"),
                            API->param_bool("ini_pin", false));
    char ph[8];
    snprintf(ph, sizeof ph, "%d", (int)API->request_phase());
    const char *k[] = {"reason", "set", "phase"};
    const char *v[] = {"set_ini", yn(set), ph};
    report_kv(DD_VP_ANOMALY, DD_VP_ACTION_NONE, 3, k, v);
}
