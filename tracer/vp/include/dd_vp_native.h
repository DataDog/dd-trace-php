/* Virtual patches: the native handler API (PATCH_MODEL.md "Native code and engine hooks" >
 * "Native API"), version 2. The one definition of the API: included by the tracer
 * (tracer/vp/vp_native.c, which defines DD_VP_ENGINE first) and by every native patch
 * library (built with -I<this directory>).
 *
 * A library includes this header once, in the translation unit that defines
 * dd_vp_native_init(). The header then also defines the exported constant
 * dd_vp_native_api_version: the API version the library requires (DD_VP_API_VERSION of the
 * header it was built with, or DD_VP_REQUIRED_API_VERSION when defined before the include).
 * The tracer refuses a library without it or requiring a newer version than the tracer
 * provides. */
#ifndef DD_VP_NATIVE_H
#define DD_VP_NATIVE_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#define DD_VP_API_VERSION 2

typedef enum { DD_VP_MONITOR = 1, DD_VP_ENFORCE = 2 } dd_vp_mode;
typedef enum { DD_VP_ANOMALY = 1, DD_VP_ATTACK = 2 } dd_vp_level;
typedef enum {
    DD_VP_PHASE_NONE = 0,
    DD_VP_PHASE_STARTING = 1,
    DD_VP_PHASE_ACTIVE = 2,
    DD_VP_PHASE_ENDING = 3
} dd_vp_phase;

/* What the handler does when report() returns true; the event's outcome follows from it. */
typedef enum {
    DD_VP_ACTION_NONE = 0,   /* detection only            -> detected */
    DD_VP_ACTION_BLOCK = 1,  /* handler stops the call    -> blocked / would_block */
    DD_VP_ACTION_MODIFY = 2, /* handler corrects a value  -> modified / would_modify */
} dd_vp_action;

/* NUL-terminated strings, copied during the report() call. */
typedef struct {
    const char *key;
    const char *value;
} dd_vp_detail;

typedef struct {
    dd_vp_level level;
    dd_vp_action action;         /* what the handler does if report() returns true */
    size_t n_details;
    const dd_vp_detail *details; /* may be NULL when n_details == 0 */
} dd_vp_report;

/* dd_vp_report r = {DD_VP_ATTACK, DD_VP_ACTION_BLOCK, DD_VP_DETAILS(details)}; */
#define DD_VP_DETAILS(arr) (sizeof(arr) / sizeof((arr)[0])), (arr)

/* The members valid from dd_vp_native_init on (one definition, used twice below). */
#define DD_VP_API_INIT_MEMBERS                                                                     \
    uint32_t api_version;                                                                          \
    dd_vp_mode (*mode)(void);                                                                      \
    dd_vp_phase (*request_phase)(void);                                                            \
    bool (*report)(const dd_vp_report *r);                                                         \
    int64_t (*param_int)(const char *name, int64_t dflt);                                          \
    bool (*param_bool)(const char *name, bool dflt);                                               \
    const char *(*param_string)(const char *name, const char *dflt);                               \
    bool (*set_ini)(const char *name, const char *value, bool pin); /* PHP */

/* Valid from dd_vp_native_init on.
 *   mode()           the patch's mode, always (inside and outside requests).
 *   request_phase()  the request phase of the calling thread (requestPhase() of PHP handlers).
 *   report(r)        files the event (one per patch per request, as for PHP handlers) and
 *                    records the stated action (the outcome follows from the mode). Returns
 *                    true when the handler must perform the action now: in enforce, in any
 *                    phase (a handler that must act only inside a request checks
 *                    request_phase()). Always false for ACTION_NONE and in monitor.
 *                    The tracer performs nothing itself.
 *   param_*(name, dflt)  the declared param, dflt when absent or of another type.
 *   set_ini(name, value, pin)  setIni(): a no-op in monitor; returns whether it was set. */
struct dd_vp_api_init {
    DD_VP_API_INIT_MEMBERS
};

/* Valid inside handler calls; starts with the init members. The tracer passes &api.init to
 * dd_vp_native_init; init being the first member, the pointer converts back to the whole
 * struct (C11 6.7.2.1p15). */
struct dd_vp_api {
    union {
        struct dd_vp_api_init init;
        struct {
            DD_VP_API_INIT_MEMBERS
        };
    };
    /* the pointer the probe (0-based index in the patch, YAML order) replaced; non-NULL
     * whenever that probe's handler runs; not available at init */
    void *(*original)(uint32_t probe);
};

int dd_vp_native_init(const struct dd_vp_api_init *api); /* 0 = ok */

/* ---- engine hook points: native handler signatures ------------------------------------- */

/* request_startup, request_shutdown, user_request_end: called with NULL. */
typedef void dd_vp_request_handler(void *unused);

/* error (pre, zend_error_cb): no Zend allocation, no PHP calls. */
typedef void dd_vp_error_handler(int type, const char *message, const char *file, uint32_t line);

/* stream_open: <scheme>, phases pre and post (post: on every return of the opener, also
 * failures). The strings are valid during the call. */
struct dd_vp_stream_open_call {
    const char *path;
    const char *mode;
    int options;  /* pre and post */
    bool opened;  /* post: the opener produced a stream */
    /* Post only, enforce only (a no-op in monitor and in pre): once the post handlers have
     * returned, the tracer closes the stream the opener returned and the open fails
     * ("Failed to open stream"). Counts as a block action. */
    void (*discard_stream)(struct dd_vp_stream_open_call *call);
};
typedef void dd_vp_stream_open_handler(struct dd_vp_stream_open_call *call);

/* ---- the library's version stamp (see the top of this file) ---------------------------- */

#ifndef DD_VP_ENGINE
#ifndef DD_VP_REQUIRED_API_VERSION
#define DD_VP_REQUIRED_API_VERSION DD_VP_API_VERSION
#endif
__attribute__((visibility("default"), used)) const uint32_t dd_vp_native_api_version = DD_VP_REQUIRED_API_VERSION;
#endif

#endif /* DD_VP_NATIVE_H */
