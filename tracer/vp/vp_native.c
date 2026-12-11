/* Virtual patches: native handlers (Linux only).
 *
 * See mitigation-analysis/patch-model/operationalization/DESIGN.md ("C API exposed to PHP",
 * native part) and PATCH_MODEL.md ("Native code and engine hooks").
 *
 * PHP API (namespace DDTrace\VirtualPatches):
 *   native_load(string $id, string $so_bytes, string $sha256_hex): bool
 *   native_install(string $id, string $handler_symbol, array $target, string $phase = 'pre',
 *                  int $probe = -1, ?array &$modules = null): string
 *       installed | pending | failed:<why>; $probe: the probe's 0-based index in the patch
 *       (YAML order), what the handler passes to original(); got targets set $modules to
 *       ['patched' => [module basenames with a slot], 'skipped' => ['<module> (no_slot)']]
 *       (loaded listed modules, as of the target's last resolution)
 *       targets: ['got' => ['symbol' => ..., 'in_any_of' | 'in_all_of' => [modules]]]
 *                (symbol: a name or ['any_of' => [aliases]]; `in` is refused: failed:bad_target),
 *                ['php_engine' => request_startup|request_shutdown|user_request_end|error],
 *       ['php_engine' => ['stream_open' => <scheme>]] ($phase pre|post, see below)
 *   native_set_mode(string $id, bool $enforce): bool
 *   native_set_params(string $id, array $params): bool   int|bool|string values
 *   native_remove(string $id): bool
 *   native_set_report_sink(?\Closure $cb): bool        cb(string $id, string $level, array $kv)
 *   native_drain(): int                                 deliver queued reports to the sink now
 *   native_set_phase(int $phase): bool                  this thread's request phase (0..3)
 *   native_set_active(string $id, bool $active): bool   the patch's state: only an active
 *       patch's probes are in effect (inactive at load: GOT slots stay unswapped, i.e.
 *       pass straight through; engine-point handlers skipped; reports dropped)
 *   native_retry_pending(): int                         (also run at every RINIT)
 *   native_fire(string $point, array $args = []): int   TEST-ONLY
 *   native_info(string $id): array|false                diagnostics (targets, slots, barrier)
 *   native_last_error(): string                         diagnostics
 *   native_test_dlopen(string $path, bool $lazy = true, int $rtld_global_deepbind = 0): bool  TEST-ONLY
 *   native_test_call(string $path, string $sym, int $a, int $b, bool $drain = true): int|false
 *                                                       TEST-ONLY, needs env
 *       (both refuse to work unless DD_VIRTUAL_PATCHES_NATIVE_TEST=1)
 *
 * Native API: PATCH_MODEL.md "Native code and engine hooks" > "Native API" (version 2), defined
 * once in include/dd_vp_native.h (also included by the patch libraries). The library exports
 * dd_vp_native_api_version (the header defines it: the version it requires) and int
 * dd_vp_native_init(const struct dd_vp_api_init *api) (0 = ok, anything else: the library is
 * refused and its probes fail with failed:init) and receives &api.init of a static, never-freed
 * struct dd_vp_api {init members; void *(*original)(uint32_t probe)}. A library without
 * dd_vp_native_api_version, or requiring a version outside DD_VP_MIN_API_VERSION ..
 * DD_VP_API_VERSION, is refused without calling its init (failed:init).
 *   mode()        the patch's mode: DD_VP_MONITOR (1, also before native_set_mode) or
 *                 DD_VP_ENFORCE (2), inside and outside requests
 *   request_phase()  this thread's request phase (prototype mapping, PATCH_MODEL "patch"
 *                 requestPhase()): NONE (0) no request on this thread (foreign threads,
 *                 between requests: before RINIT and after the request_shutdown dispatch),
 *                 STARTING (1) RINIT until the vp PHP engine bootstrap finished
 *                 (ddtrace_vp_rinit), ACTIVE (2) while the script runs, ENDING (3) from the
 *                 tracer's RSHUTDOWN (PHP shutdown functions and destructors already ran)
 *                 through user_request_end and request_shutdown handlers. The PHP engine may
 *                 move it with native_set_phase() (ACTIVE after its bootstrap, ENDING in
 *                 Engine::endRequest()).
 *   report(&r)    files the event (level DD_VP_ANOMALY (1) / DD_VP_ATTACK (2), details copied)
 *                 and records r.action (BLOCK: terminating, MODIFY: not) as an action of the
 *                 patch (see "Reports"). Returns true when the handler must perform the action
 *                 now: enforce (any phase; a handler that may act only inside a request
 *                 checks request_phase() itself); always false for ACTION_NONE, in monitor
 *                 and for an inactive patch. The tracer performs nothing itself.
 *   param_int/param_bool/param_string(name, dflt)   dflt when absent or of another type;
 *                 param_string's pointer stays valid for the life of the process (parameter
 *                 blocks are retired, never freed)
 *   set_ini(name, value, pin)  setIni for native handlers (vp_ini.c does the change): monitor:
 *                 changes nothing, returns false; enforce: sets the INI entry for the rest of
 *                 the request (pin: the application cannot change it anymore) and returns
 *                 whether it was set. Either way the action is recorded for the report outcome
 *                 (would_modify / modified; see "Reports"). Refused (false, nothing recorded)
 *                 outside a PHP request on this thread (phase NONE: foreign threads, between
 *                 requests) and for an inactive patch; allowed in STARTING / ACTIVE / ENDING.
 *                 Allocates on the Zend heap and runs the entry's on_modify handler: not from
 *                 allocator-level hooks.
 *   original(probe)  the pointer that probe replaced: the GOT slot's function (got), the
 *                 previous opener (stream_open), the previous zend_error_cb (error), a no-op
 *                 function (request points). NULL for a probe never installed. It is kept
 *                 after removal (a thread may still be inside the handler).
 *
 * Handlers run whenever their probe is hit, inside or outside a request.
 * Handler signatures: got: the replaced function's; request_startup / request_shutdown /
 * user_request_end: void h(void *unused) (NULL); error: void h(int type, const char *message,
 * const char *file, uint32_t line); stream_open: void h(struct dd_vp_stream_open_call *call)
 * (include/dd_vp_native.h has typedefs for all of them).
 *
 * Native stream_open handlers: called before (phase pre) and after (phase post, on every
 * return, also failures) the scheme's wrapper opener with a struct dd_vp_stream_open_call *
 * (path, mode, options; post: opened). Post handlers may call call->discard_stream(call):
 * in enforce (a no-op in monitor) the wrapper, once every post handler has returned, closes
 * the stream the opener returned and returns NULL (the caller reports "Failed to open
 * stream"); recorded as an applied terminating action (outcome blocked). The wrapper is
 * installed process-wide on the first such probe for the scheme and stays (pass-through
 * without active handlers) until MSHUTDOWN, as vp_engine_hooks.c does for PHP stream_open
 * callbacks.
 *
 * Per-library context: the API functions take no context argument and GOT handlers are
 * called directly by application code (no trampoline of ours runs around them), so each
 * library gets its own table built from a static set of thunks (one set per library slot,
 * DD_VP_MAX_LIBS of them) that bake the library index in. This works for every call path
 * (engine points, GOT calls, calls from foreign threads) without thread-local "current
 * library" tracking.
 *
 * Reports: report() never calls into PHP (it may run inside zend_error_cb, an allocator,
 * a foreign thread, ...). In phase ACTIVE it appends to a thread-local queue (libc malloc,
 * bounded: DD_VP_MAX_QUEUE entries); the queue is delivered to the PHP sink by native_drain()
 * (the PHP engine calls it when it ends the request, before flushing its reports), when the
 * phase becomes ACTIVE and at the end of the native_* functions that change state (delivery
 * happens only in ACTIVE / ENDING with a sink registered); what is still queued at RSHUTDOWN
 * is written as JSONL to DD_VIRTUAL_PATCHES_REPORT_FILE (stderr when unset; one write(2) per
 * line, from a stack buffer, no allocation).
 * Held reports: on a thread that runs PHP requests (NTS: the MINIT thread and any thread
 * that ran RINIT; ZTS: also any thread with a TSRM context), a report made in phase NONE
 * (before the thread's first request, or after a request ended: its deactivate ran) or
 * STARTING belongs to the request that starts (NONE) or is starting (STARTING) on that
 * thread: it is queued like an ACTIVE one, with its action record, and delivered to the
 * sink once that request is ACTIVE (PHP engine: merged into the request's event, outcome
 * from the recorded action). On a long-lived worker a report made between two requests thus
 * goes to the next one (intended). Beyond the queue bound held reports and action records
 * are dropped and counted (native_info()['held_dropped']). They become telemetry (JSONL with
 * the phase they were made in) only if they reach no sink: at RSHUTDOWN when still queued
 * (that request registered no sink), MSHUTDOWN, thread exit (pthread key destructor), exit()
 * (atexit) and when a process forks in phase NONE (a master process: its children start
 * with an empty queue). The actions of held action records count for this request's JSONL
 * outcomes (RINIT starts from them).
 * Written to the JSONL sink immediately ("telemetry" in PATCH_MODEL), with the phase
 * recorded: reports in phase ENDING, from foreign threads (no request follows there), and
 * from handlers that may end the process (dd_vp_sync_reports: request_shutdown,
 * user_request_end, error, e.g. an out-of-memory error before RINIT) outside ACTIVE; in
 * ACTIVE, when DD_VIRTUAL_PATCHES_REPORT_FILE is set, reports of those handlers and reports
 * made during an unclean shutdown after a bailout (the handler may end the process right
 * after, e.g. _exit() in enforce).
 * Actions (report() with BLOCK / MODIFY, set_ini(), discard_stream()): in ACTIVE and when
 * held, queued with the reports (in order; a report's action before the report) and handed
 * to the PHP sink as cb($id, 'action', ['type' => block|modify|setIni|discard_stream,
 * ['name' => ..,] 'applied' => '0'|'1', 'terminating' => '0'|'1']), which the PHP engine adds
 * to the patch's actions (outcome blocked / would_block / modified / would_modify,
 * Report::outcome()). For the JSONL sink, a patch's lines carry the outcome of the actions it
 * recorded so far in the request (thread-local, reset at RINIT (to the held actions) /
 * deactivate), computed the same way.
 *
 * Request end points:
 *   user_request_end  end of each user request. In worker mode (FrankenPHP, CLI servers
 *                     using DDTrace\UserRequest) the tracer calls
 *                     ddtrace_vp_native_user_request_end() when it finishes the user request
 *                     (ddtrace_user_req_notify_finish, where appsec closes it). Otherwise a
 *                     user request is the PHP request: it fires at RSHUTDOWN (the tracer's),
 *                     unless a user request already ended during this PHP request.
 *   request_shutdown  ddtrace_vp_native_deactivate(), called from a zend_extension
 *                     `deactivate` hook (the tracer's, ext/datadog.c): after every module's
 *                     RSHUTDOWN, before post_deactivate and SAPI deactivation. PHP is not
 *                     usable there (object store and symbol tables are gone).
 *   Both run in phase ENDING; the phase is NONE once request_shutdown handlers have run.
 *
 * Libraries are never dlclose()d; memfds stay open for the life of the process (see
 * dd_vp_dlopen_bytes for why).
 */
#ifndef _GNU_SOURCE
#define _GNU_SOURCE 1
#endif
#include "vp.h"

#include <stdbool.h>
#include <stdint.h>
#include <string.h>
#include <Zend/zend_closures.h>

#define DD_VP_NS "DDTrace\\VirtualPatches"

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_load, 0, 0, 3)
    ZEND_ARG_INFO(0, id)
    ZEND_ARG_INFO(0, so_bytes)
    ZEND_ARG_INFO(0, sha256_hex)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_install, 0, 0, 3)
    ZEND_ARG_INFO(0, id)
    ZEND_ARG_INFO(0, handler_symbol)
    ZEND_ARG_INFO(0, target)
    ZEND_ARG_INFO(0, phase)
    ZEND_ARG_INFO(0, probe)
    ZEND_ARG_INFO(1, modules)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_set_mode, 0, 0, 2)
    ZEND_ARG_INFO(0, id)
    ZEND_ARG_INFO(0, enforce)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_set_params, 0, 0, 2)
    ZEND_ARG_INFO(0, id)
    ZEND_ARG_INFO(0, params)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_id, 0, 0, 1)
    ZEND_ARG_INFO(0, id)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_set_report_sink, 0, 0, 1)
    ZEND_ARG_INFO(0, cb)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_none, 0, 0, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_set_phase, 0, 0, 1)
    ZEND_ARG_INFO(0, phase)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_fire, 0, 0, 1)
    ZEND_ARG_INFO(0, point)
    ZEND_ARG_INFO(0, args)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_test_dlopen, 0, 0, 1)
    ZEND_ARG_INFO(0, path)
    ZEND_ARG_INFO(0, lazy)
    ZEND_ARG_INFO(0, extra_flags)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO_EX(arginfo_dd_vp_native_test_call, 0, 0, 4)
    ZEND_ARG_INFO(0, path)
    ZEND_ARG_INFO(0, symbol)
    ZEND_ARG_INFO(0, a)
    ZEND_ARG_INFO(0, b)
    ZEND_ARG_INFO(0, drain)
ZEND_END_ARG_INFO()

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_load);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_install);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_mode);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_params);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_remove);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_report_sink);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_retry_pending);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_drain);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_phase);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_active);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_fire);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_info);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_last_error);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_test_dlopen);
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_test_call);

const zend_function_entry ddtrace_vp_native_functions[] = {
    ZEND_NS_NAMED_FE(DD_VP_NS, native_load, dd_vp_zif_native_load, arginfo_dd_vp_native_load)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_install, dd_vp_zif_native_install, arginfo_dd_vp_native_install)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_set_mode, dd_vp_zif_native_set_mode, arginfo_dd_vp_native_set_mode)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_set_params, dd_vp_zif_native_set_params, arginfo_dd_vp_native_set_params)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_remove, dd_vp_zif_native_remove, arginfo_dd_vp_native_id)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_set_report_sink, dd_vp_zif_native_set_report_sink,
                     arginfo_dd_vp_native_set_report_sink)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_retry_pending, dd_vp_zif_native_retry_pending, arginfo_dd_vp_native_none)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_drain, dd_vp_zif_native_drain, arginfo_dd_vp_native_none)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_set_phase, dd_vp_zif_native_set_phase, arginfo_dd_vp_native_set_phase)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_set_active, dd_vp_zif_native_set_active, arginfo_dd_vp_native_set_mode)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_fire, dd_vp_zif_native_fire, arginfo_dd_vp_native_fire)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_info, dd_vp_zif_native_info, arginfo_dd_vp_native_id)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_last_error, dd_vp_zif_native_last_error, arginfo_dd_vp_native_none)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_test_dlopen, dd_vp_zif_native_test_dlopen, arginfo_dd_vp_native_test_dlopen)
    ZEND_NS_NAMED_FE(DD_VP_NS, native_test_call, dd_vp_zif_native_test_call, arginfo_dd_vp_native_test_call)
    ZEND_FE_END
};

#ifdef __linux__

#include <dlfcn.h>
#include <elf.h>
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <link.h>
#include <pthread.h>
#include <stdio.h>
#include <stdlib.h>
#include <sys/mman.h>
#include <sys/stat.h>
#include <sys/syscall.h>
#include <time.h>
#include <strings.h>
#include <unistd.h>
#include <main/php_streams.h>

#define DD_VP_ENGINE 1 /* the header then does not define the library's version stamp */
#include "include/dd_vp_native.h"

#define DD_VP_MIN_API_VERSION 2 /* libraries requiring an older version are refused */
#define DD_VP_MAX_LIBS 64 /* must match the thunk list below */
#define DD_VP_MAX_HANDLERS 32
#define DD_VP_MAX_ENGINE 64
#define DD_VP_MAX_TARGETS 128
#define DD_VP_MAX_SLOTS 16
#define DD_VP_MAX_IN 32 /* bundle targets list up to 25 alternative module names */
#define DD_VP_IN_NAME_MAX 64
#define DD_VP_MAX_NOTED 8 /* got target: loaded listed modules recorded for the status */
#define DD_VP_MAX_ALIASES 4 /* got symbol: { any_of: [...] } */
#define DD_VP_NAME_MAX 128
#define DD_VP_MAX_QUEUE 128
#define DD_VP_MAX_KV 32
#define DD_VP_MAX_STR 1024

/* --------------------------------------------------------------------------------------
 * Types
 * ------------------------------------------------------------------------------------ */

/* the API types (dd_vp_mode, dd_vp_report, struct dd_vp_api, ...): include/dd_vp_native.h */
typedef struct dd_vp_api dd_vp_api;

#define DD_VP_MAX_PROBES 64 /* per patch */

enum { DD_VP_PARAM_INT, DD_VP_PARAM_BOOL, DD_VP_PARAM_STRING };

typedef struct {
    char name[64];
    int type;          /* DD_VP_PARAM_* */
    int64_t value;     /* int, bool (0/1) */
    const char *str;   /* string: points into the same block */
    size_t len;
} dd_vp_param;

typedef struct dd_vp_params {
    struct dd_vp_params *retired; /* previous block: kept (reachable) since readers are lock-free */
    size_t n;
    dd_vp_param p[];
} dd_vp_params;

typedef struct {
    char symbol[DD_VP_NAME_MAX];
    void *fn;
} dd_vp_handler;

typedef struct {
    char id[DD_VP_NAME_MAX];
    unsigned char sha[32];
    bool replaced; /* a newer delivery of the same id replaced it */
    bool init_ok;
    uint32_t api_version; /* dd_vp_native_api_version of the library (0: not exported) */
    void *handle;
    int (*init)(const struct dd_vp_api_init *);
    void *probe_orig[DD_VP_MAX_PROBES]; /* atomic; original(probe); first value kept, never cleared */
    int enforce;            /* atomic */
    int active;             /* atomic; the patch is active (native_set_active): only then do its
                             * GOT slots point at the handlers and its engine-point handlers run */
    dd_vp_params *params;   /* atomic pointer to an immutable block; old blocks are leaked */
    dd_vp_handler handlers[DD_VP_MAX_HANDLERS];
    uint32_t nhandlers;     /* atomic; entries are filled before the count is published */
    uint32_t held_dropped;  /* atomic; held reports / action records dropped (queue full) */
} dd_vp_lib;

enum {
    DD_VP_POINT_STARTUP,
    DD_VP_POINT_SHUTDOWN,
    DD_VP_POINT_USER_REQ_END,
    DD_VP_POINT_ERROR,
    DD_VP_POINT_STREAM_PRE,
    DD_VP_POINT_STREAM_POST,
    DD_VP_NPOINTS
};

#define DD_VP_SCHEME_MAX 16

typedef struct {
    int lib;
    void *fn;
    int probe;  /* index in the patch's probes (-1: unknown) */
    int active; /* atomic */
    char scheme[DD_VP_SCHEME_MAX]; /* stream_open points only */
} dd_vp_engine_entry;

/* argument of native stream_open handlers: the public struct dd_vp_stream_open_call first
 * (handlers get a pointer to it), then the wrapper's private state */
typedef struct {
    struct dd_vp_stream_open_call pub;
    int phase;          /* 0 pre, 1 post */
    const char *scheme;
    php_stream *stream; /* post: the stream returned by the opener (NULL: failed) */
    int lib;            /* library of the handler being called (discard_stream's mode) */
    bool discard;       /* discard_stream() applied: closed by the wrapper after the post handlers */
} dd_vp_stream_call;

typedef php_stream *(*dd_vp_opener_fn)(php_stream_wrapper *wrapper, const char *filename, const char *mode,
                                       int options, zend_string **opened_path,
                                       php_stream_context *context STREAMS_DC);

/* a scheme whose wrapper opener is wrapped (process-wide, until MSHUTDOWN) */
typedef struct {
    char scheme[DD_VP_SCHEME_MAX];
    php_stream_wrapper *orig;            /* wrapper found in the global hash */
    php_stream_wrapper copy;             /* private copy installed in the hash (not for "file") */
    const php_stream_wrapper_ops *orig_wops;
    php_stream_wrapper_ops ops;          /* copy of the ops with our stream_opener */
    dd_vp_opener_fn orig_opener;
    bool in_place;                       /* "file": the engine references the struct directly */
} dd_vp_stream_slot;

#define DD_VP_MAX_STREAM_SLOTS 8

typedef struct {
    void **slot;
    void *prev; /* raw slot value before the swap: what removal restores */
    void *module_handle; /* pins the module (one dlopen reference; released at MSHUTDOWN) */
    char module[256];
    int restored;
} dd_vp_slot;

/* SUSPENDED: resolved (slots found) but not swapped, because the library is inactive */
enum { DD_VP_T_PENDING, DD_VP_T_INSTALLED, DD_VP_T_REMOVED, DD_VP_T_FAILED, DD_VP_T_SUSPENDED };

typedef struct {
    int lib;
    int handler;
    int probe; /* index in the patch's probes (-1: unknown) */
    void *orig; /* the symbol's resolved address in the matched modules (all must agree) */
    char symbol[DD_VP_NAME_MAX];      /* label: the symbol, or the any_of aliases joined by '|' */
    char syms[DD_VP_MAX_ALIASES][DD_VP_NAME_MAX]; /* the symbol, or its any_of aliases */
    int nsyms;
    char in[DD_VP_MAX_IN][DD_VP_IN_NAME_MAX];
    int nin;
    bool all; /* in_all_of: every loaded listed module must have a slot; else in_any_of */
    /* last resolution: loaded listed modules with a slot (patched, or resolved while suspended)
     * and without one (skipped); basenames, the first DD_VP_MAX_NOTED of each */
    char patched[DD_VP_MAX_NOTED][DD_VP_IN_NAME_MAX];
    int npatched;
    char skipped[DD_VP_MAX_NOTED][DD_VP_IN_NAME_MAX];
    int nskipped;
    int state;
    char failure[64];
    dd_vp_slot slots[DD_VP_MAX_SLOTS];
    int nslots;
    unsigned long long gen; /* module-set generation of the last resolution (0: none) */
    unsigned epoch;         /* dd_vp_epoch at the last resolution */
    const char *last;       /* its result (a string literal) */
} dd_vp_got_target;

typedef struct dd_vp_report_entry {
    struct dd_vp_report_entry *next;
    int lib;
    int level;
    int enforce;
    bool held;   /* made before the request became ACTIVE (dd_vp_holding()) */
    int phase;   /* the phase it was made in (JSONL "phase" of a held entry) */
    uint8_t act; /* action record: the DD_VP_ACT_* bits it recorded */
    size_t n;
    char *kv[]; /* 2n pointers into the same allocation */
} dd_vp_report_entry;

/* --------------------------------------------------------------------------------------
 * State
 * ------------------------------------------------------------------------------------ */

static pthread_mutex_t dd_vp_mu = PTHREAD_MUTEX_INITIALIZER; /* serializes all mutations */
static dd_vp_lib dd_vp_libs[DD_VP_MAX_LIBS];
static uint32_t dd_vp_nlibs; /* atomic */
static dd_vp_engine_entry dd_vp_engine[DD_VP_NPOINTS][DD_VP_MAX_ENGINE];
static dd_vp_stream_slot dd_vp_stream_slots[DD_VP_MAX_STREAM_SLOTS];
static uint32_t dd_vp_nstream_slots; /* atomic; slots are filled before the count is published */
static uint32_t dd_vp_nengine[DD_VP_NPOINTS]; /* atomic */
static dd_vp_got_target dd_vp_targets[DD_VP_MAX_TARGETS];
static int dd_vp_ntargets;
static int dd_vp_npending; /* atomic; lets RINIT skip the module walk */
static unsigned dd_vp_epoch; /* bumped when probes are removed (slot ownership changes) */
static const char *dd_vp_last_barrier = "none";
static char dd_vp_last_err[256];

static __thread int dd_vp_phase_cur; /* dd_vp_phase of this thread (NONE: no request) */
#define DD_VP_IN_REQUEST() (dd_vp_phase_cur != DD_VP_PHASE_NONE)
static __thread bool dd_vp_user_req_ended; /* user_request_end fired in this PHP request */
static __thread bool dd_vp_in_error_handlers;
static __thread bool dd_vp_sync_reports; /* inside handlers that may end the process */
static __thread bool dd_vp_request_thread; /* this thread runs PHP requests (dd_vp_holding()) */
static pthread_key_t dd_vp_exit_key;       /* thread exit: flush held reports (value: non-NULL) */
static bool dd_vp_exit_key_ok;
static bool dd_vp_process_hooks_done;      /* atexit / pthread_atfork registered */
/* actions recorded this request (report() actions, set_ini(), discard_stream()), per library:
 * DD_VP_ACT_* bits, for the outcome of JSONL lines (the PHP sink gets action records) */
static __thread uint8_t dd_vp_act[DD_VP_MAX_LIBS];
enum { DD_VP_ACT_TERM = 1, DD_VP_ACT_TERM_APPLIED = 2, DD_VP_ACT_MOD = 4, DD_VP_ACT_MOD_APPLIED = 8 };
static __thread dd_vp_report_entry *dd_vp_q_head, *dd_vp_q_tail;
static __thread unsigned dd_vp_q_len;
static __thread zval dd_vp_sink; /* IS_UNDEF (all zero) when unset */

#define DD_VP_TEST_HANDLES 16
static void *dd_vp_test_handles[DD_VP_TEST_HANDLES];

#if PHP_VERSION_ID < 80000
typedef void (*dd_vp_error_cb_t)(int, const char *, const uint32_t, const char *, va_list);
#elif PHP_VERSION_ID < 80100
typedef void (*dd_vp_error_cb_t)(int, const char *, const uint32_t, zend_string *);
#else
typedef void (*dd_vp_error_cb_t)(int, zend_string *, const uint32_t, zend_string *);
#endif
static dd_vp_error_cb_t dd_vp_prev_error_cb;

/* forward declarations: implementation details below */
static dd_vp_mode dd_vp_lib_mode(int lib);
static bool dd_vp_lib_report(int lib, const dd_vp_report *r);
static void dd_vp_record_action(int lib, const char *type, const char *name, bool terminating, bool applied,
                                bool enforce);
static void dd_vp_stream_discard(struct dd_vp_stream_open_call *pub);
static const dd_vp_param *dd_vp_lib_param(int lib, const char *name);
static int64_t dd_vp_lib_param_int(int lib, const char *name, int64_t dflt);
static bool dd_vp_lib_param_bool(int lib, const char *name, bool dflt);
static const char *dd_vp_lib_param_string(int lib, const char *name, const char *dflt);
static bool dd_vp_lib_set_ini(int lib, const char *name, const char *value, bool pin);
static void *dd_vp_lib_original(int lib, uint32_t probe);
static void dd_vp_publish_original(int lib, int probe, void *orig);
static void dd_vp_noop_handler(void *unused);
static dd_vp_stream_slot *dd_vp_stream_slot_by_scheme(const char *scheme);
static dd_vp_lib *dd_vp_find_lib(const char *id, int *idx);
static void dd_vp_set_error(const char *fmt, ...);
static bool dd_vp_sha256_hex_ok(const unsigned char *data, size_t len, const char *hex, size_t hexlen,
                                unsigned char out[32]);
static void *dd_vp_dlopen_bytes(const char *id, const char *bytes, size_t len);
static int dd_vp_point_from_name(const char *name);
static const char *dd_vp_got_resolve(dd_vp_got_target *t);
static void dd_vp_got_unpatch(dd_vp_got_target *t);
static void dd_vp_got_unpatch_from(dd_vp_got_target *t, int from);
static const char *dd_vp_got_resolve_counted(dd_vp_got_target *t);
static void dd_vp_got_modules(const dd_vp_got_target *t, zval *out);
static void dd_vp_note_module(char (*list)[DD_VP_IN_NAME_MAX], int *n, const char *path);
static int dd_vp_retry_pending_locked(void);
static int dd_vp_run_point(int point, int type, const char *msg, const char *file, uint32_t line);
static void dd_vp_drain(bool final);
static bool dd_vp_holding(void);
static void dd_vp_flush_held(void);
static void dd_vp_thread_exit(void *unused);
static void dd_vp_atfork_prepare(void);
static bool dd_vp_queue_entry(int lib, int level, int enforce, uint8_t act, const char *const *kv, size_t n);
static void dd_vp_remove_lib_locked(int lib);
static void dd_vp_set_active_locked(int lib, bool active);
static bool dd_vp_stream_install_locked(const char *scheme);
static void dd_vp_stream_uninstall_all(void);
static int dd_vp_run_stream(int point, const char *scheme, dd_vp_stream_call *call);
static void dd_vp_error_cb(int type,
#if PHP_VERSION_ID < 80100
                           const char *file,
#else
                           zend_string *file,
#endif
                           const uint32_t line,
#if PHP_VERSION_ID < 80000
                           const char *format, va_list args
#else
                           zend_string *message
#endif
);

/* --------------------------------------------------------------------------------------
 * Per-library API tables, built from static thunks (see header comment)
 * ------------------------------------------------------------------------------------ */

static dd_vp_phase dd_vp_api_request_phase(void) { return (dd_vp_phase)dd_vp_phase_cur; }

#define DD_VP_THUNK(i)                                                                              \
    static dd_vp_mode dd_vp_t_mode_##i(void) { return dd_vp_lib_mode(i); }                          \
    static bool dd_vp_t_report_##i(const dd_vp_report *r) { return dd_vp_lib_report(i, r); }        \
    static int64_t dd_vp_t_pint_##i(const char *s, int64_t d) { return dd_vp_lib_param_int(i, s, d); } \
    static bool dd_vp_t_pbool_##i(const char *s, bool d) { return dd_vp_lib_param_bool(i, s, d); }  \
    static const char *dd_vp_t_pstr_##i(const char *s, const char *d) { return dd_vp_lib_param_string(i, s, d); } \
    static bool dd_vp_t_setini_##i(const char *n, const char *v, bool p) { return dd_vp_lib_set_ini(i, n, v, p); } \
    static void *dd_vp_t_orig_##i(uint32_t probe) { return dd_vp_lib_original(i, probe); }
#define DD_VP_TABLE(i)                                                                              \
    {{{DD_VP_API_VERSION, dd_vp_t_mode_##i, dd_vp_api_request_phase, dd_vp_t_report_##i, dd_vp_t_pint_##i, \
       dd_vp_t_pbool_##i, dd_vp_t_pstr_##i, dd_vp_t_setini_##i}},                                   \
     dd_vp_t_orig_##i},
#define DD_VP_REPEAT_64(X)                                                                          \
    X(0) X(1) X(2) X(3) X(4) X(5) X(6) X(7) X(8) X(9) X(10) X(11) X(12) X(13) X(14) X(15)           \
    X(16) X(17) X(18) X(19) X(20) X(21) X(22) X(23) X(24) X(25) X(26) X(27) X(28) X(29) X(30) X(31) \
    X(32) X(33) X(34) X(35) X(36) X(37) X(38) X(39) X(40) X(41) X(42) X(43) X(44) X(45) X(46) X(47) \
    X(48) X(49) X(50) X(51) X(52) X(53) X(54) X(55) X(56) X(57) X(58) X(59) X(60) X(61) X(62) X(63)

DD_VP_REPEAT_64(DD_VP_THUNK)
static const dd_vp_api dd_vp_api_tables[DD_VP_MAX_LIBS] = {DD_VP_REPEAT_64(DD_VP_TABLE)};

/* --------------------------------------------------------------------------------------
 * Lifecycle
 * ------------------------------------------------------------------------------------ */

void ddtrace_vp_native_minit(void) {
    /* The zend_error_cb wrapper is installed once, at MINIT, and stays (pass-through while
     * no `error` handler is active): unwrapping at runtime would break any wrapper installed
     * on top of ours later. php_error_cb is set before extensions' MINIT. */
    dd_vp_prev_error_cb = zend_error_cb;
    zend_error_cb = dd_vp_error_cb;
    /* held reports (see "Reports"): this thread runs the requests (NTS; ZTS threads are also
     * recognized by their TSRM context), flushed as JSONL when no request follows */
    dd_vp_request_thread = true;
    dd_vp_exit_key_ok = pthread_key_create(&dd_vp_exit_key, dd_vp_thread_exit) == 0;
    if (!dd_vp_process_hooks_done) { /* both are unregistered when this DSO is unloaded */
        dd_vp_process_hooks_done = true;
        atexit(dd_vp_flush_held);
        pthread_atfork(dd_vp_atfork_prepare, NULL, NULL);
    }
}

void ddtrace_vp_native_set_phase(int phase) {
    if (phase >= DD_VP_PHASE_NONE && phase <= DD_VP_PHASE_ENDING) {
        dd_vp_phase_cur = phase;
        if (phase == DD_VP_PHASE_ACTIVE) {
            dd_vp_drain(false); /* held reports reach the sink, if one is registered already */
        }
    }
}

void ddtrace_vp_native_rinit(void) {
    if (DD_VP_IN_REQUEST()) {
        /* Defensive: the previous request's deactivate hook did not run. Its sink closure was
         * freed with that request's heap: forget it without a dtor, and flush leftover reports. */
        ZVAL_UNDEF(&dd_vp_sink);
        dd_vp_drain(true);
    }
    /* STARTING until ddtrace_vp_rinit() finished the PHP engine bootstrap (it then sets
     * ACTIVE with ddtrace_vp_native_set_phase) */
    dd_vp_phase_cur = DD_VP_PHASE_STARTING;
    dd_vp_request_thread = true;
    dd_vp_user_req_ended = false;
    /* this request's actions: the held ones (made since the previous request ended) count */
    memset(dd_vp_act, 0, sizeof dd_vp_act);
    for (const dd_vp_report_entry *e = dd_vp_q_head; e; e = e->next) {
        if (e->held && e->level == 0) {
            dd_vp_act[e->lib] |= e->act;
        }
    }
    if (__atomic_load_n(&dd_vp_npending, __ATOMIC_ACQUIRE) > 0) {
        pthread_mutex_lock(&dd_vp_mu);
        dd_vp_retry_pending_locked();
        pthread_mutex_unlock(&dd_vp_mu);
    }
    dd_vp_run_point(DD_VP_POINT_STARTUP, 0, NULL, NULL, 0);
    /* reports stay queued (held): the PHP engine registers its sink later, in STARTING, and
     * they are delivered once the request is ACTIVE */
}

/* RSHUTDOWN (the tracer's): phase ENDING, user_request_end for a non-worker request, then the
 * sink (a closure: needs the object store) is released. The request stays open (ENDING) until
 * ddtrace_vp_native_deactivate(). */
void ddtrace_vp_native_rshutdown(void) {
    if (DD_VP_IN_REQUEST()) {
        dd_vp_phase_cur = DD_VP_PHASE_ENDING;
    }
    if (DD_VP_IN_REQUEST() && !dd_vp_user_req_ended) {
        dd_vp_run_point(DD_VP_POINT_USER_REQ_END, 0, NULL, NULL, 0);
    }
    dd_vp_drain(true);
    if (Z_TYPE(dd_vp_sink) != IS_UNDEF) {
        zval_ptr_dtor(&dd_vp_sink);
        ZVAL_UNDEF(&dd_vp_sink);
    }
}

/* End of a user request in worker mode (see the header comment). The reports stay queued:
 * this can run inside RSHUTDOWN's span flush, where calling the PHP sink is not safe; they
 * reach the sink at the next native_* call, else the JSONL file at RSHUTDOWN. */
void ddtrace_vp_native_user_request_end(void) {
    if (!DD_VP_IN_REQUEST()) {
        return;
    }
    dd_vp_user_req_ended = true;
    /* the user request is ending; the worker's PHP request goes on afterwards (there is no
     * user-request-start hook here, so the phase goes back to what it was, not to NONE) */
    int prev = dd_vp_phase_cur;
    dd_vp_phase_cur = DD_VP_PHASE_ENDING;
    dd_vp_run_point(DD_VP_POINT_USER_REQ_END, 0, NULL, NULL, 0);
    dd_vp_phase_cur = prev;
}

/* zend_extension deactivate: request_shutdown handlers, then the request is closed. Their
 * reports go to the C-side sink (dd_vp_drain(true)): PHP cannot run anymore. */
void ddtrace_vp_native_deactivate(void) {
    if (!DD_VP_IN_REQUEST()) {
        return; /* RINIT did not run (e.g. vp not initialized: ddtrace disabled at MINIT) */
    }
    dd_vp_phase_cur = DD_VP_PHASE_ENDING;
    dd_vp_run_point(DD_VP_POINT_SHUTDOWN, 0, NULL, NULL, 0);
    dd_vp_drain(true);
    /* if RSHUTDOWN was skipped, the sink closure is already freed: forget it, no dtor */
    ZVAL_UNDEF(&dd_vp_sink);
    dd_vp_phase_cur = DD_VP_PHASE_NONE;
    dd_vp_user_req_ended = false;
    memset(dd_vp_act, 0, sizeof dd_vp_act);
}

void ddtrace_vp_native_mshutdown(void) {
    /* held reports of this thread: no request follows */
    dd_vp_flush_held();
    if (dd_vp_exit_key_ok) {
        dd_vp_exit_key_ok = false;
        pthread_key_delete(dd_vp_exit_key);
    }
    /* The API thunks live in this extension, which PHP may dlclose after MSHUTDOWN: restore
     * every GOT slot and deactivate engine handlers so no handler can reach them afterwards
     * (e.g. from a later module's MSHUTDOWN or an atexit hook). Handler libraries stay
     * mapped; param blocks are not freed (a thread could still be inside a handler). */
    pthread_mutex_lock(&dd_vp_mu);
    uint32_t n = __atomic_load_n(&dd_vp_nlibs, __ATOMIC_ACQUIRE);
    for (uint32_t i = 0; i < n; i++) {
        dd_vp_remove_lib_locked((int)i);
    }
    /* every slot is restored: drop the module pins, so PHP can unload (and, on e.g. an
     * Apache graceful restart, freshly reload) the extensions whose GOT we patched */
    for (int i = 0; i < dd_vp_ntargets; i++) {
        for (int s = 0; s < dd_vp_targets[i].nslots; s++) {
            if (dd_vp_targets[i].slots[s].module_handle) {
                dlclose(dd_vp_targets[i].slots[s].module_handle);
                dd_vp_targets[i].slots[s].module_handle = NULL;
            }
        }
    }
    dd_vp_stream_uninstall_all();
    pthread_mutex_unlock(&dd_vp_mu);
    if (zend_error_cb == dd_vp_error_cb) {
        zend_error_cb = dd_vp_prev_error_cb;
    }
}

/* --------------------------------------------------------------------------------------
 * PHP functions
 * ------------------------------------------------------------------------------------ */

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_load) {
    char *id, *hex;
    size_t id_len, hex_len;
    zend_string *bytes;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "sSs", &id, &id_len, &bytes, &hex, &hex_len) == FAILURE) {
        RETURN_FALSE;
    }
    if (id_len == 0 || id_len >= DD_VP_NAME_MAX || memchr(id, 0, id_len)) {
        dd_vp_set_error("native_load: bad id");
        RETURN_FALSE;
    }
    unsigned char sha[32];
    if (!dd_vp_sha256_hex_ok((const unsigned char *)ZSTR_VAL(bytes), ZSTR_LEN(bytes), hex, hex_len, sha)) {
        dd_vp_set_error("native_load(%s): sha256 mismatch", id);
        RETURN_FALSE;
    }

    bool ok = false;
    pthread_mutex_lock(&dd_vp_mu);
    int old_idx;
    dd_vp_lib *old = dd_vp_find_lib(id, &old_idx);
    if (old && memcmp(old->sha, sha, sizeof sha) == 0) {
        ok = true; /* same delivery again: idempotent */
        goto out;
    }
    uint32_t n = __atomic_load_n(&dd_vp_nlibs, __ATOMIC_RELAXED);
    if (n >= DD_VP_MAX_LIBS) {
        dd_vp_set_error("native_load(%s): too many libraries", id);
        goto out;
    }
    void *handle = dd_vp_dlopen_bytes(id, ZSTR_VAL(bytes), ZSTR_LEN(bytes));
    if (!handle) {
        goto out;
    }
    void *init = dlsym(handle, "dd_vp_native_init");
    if (!init) {
        /* the handle is deliberately leaked: constructors already ran */
        dd_vp_set_error("native_load(%s): no dd_vp_native_init", id);
        goto out;
    }
    if (old) {
        /* a new delivery of the same id replaces the old one as a whole; the old library
         * stays mapped (never unloaded) but its probes are removed */
        dd_vp_remove_lib_locked(old_idx);
        old->replaced = true;
    }
    dd_vp_lib *lib = &dd_vp_libs[n];
    memset(lib, 0, sizeof *lib);
    memcpy(lib->id, id, id_len);
    memcpy(lib->sha, sha, sizeof sha);
    lib->handle = handle;
    lib->init = (int (*)(const struct dd_vp_api_init *))init;
    /* the API version the library requires (include/dd_vp_native.h defines it); 0 when the
     * library does not export it */
    const uint32_t *ver = dlsym(handle, "dd_vp_native_api_version");
    lib->api_version = ver ? *ver : 0;
    /* publish the slot before init so the thunks of index n see a valid entry */
    __atomic_store_n(&dd_vp_nlibs, n + 1, __ATOMIC_RELEASE);
    if (lib->api_version < DD_VP_MIN_API_VERSION || lib->api_version > DD_VP_API_VERSION) {
        /* refused without calling init: native_install then fails with failed:init */
        dd_vp_set_error("%s: native API version %u not supported (tracer: %d..%d)", lib->id,
                        (unsigned)(lib->api_version ? lib->api_version : 1), DD_VP_MIN_API_VERSION, DD_VP_API_VERSION);
    } else {
        /* original() is not available at init (no probe installed yet). A non-zero result
         * (e.g. the library's own environment check) refuses the library: native_install
         * then fails with failed:init. */
        lib->init_ok = lib->init(&dd_vp_api_tables[n].init) == 0;
        if (!lib->init_ok) {
            dd_vp_set_error("%s: dd_vp_native_init refused", lib->id);
        }
    }
    ok = true;
out:
    pthread_mutex_unlock(&dd_vp_mu);
    dd_vp_drain(false);
    RETURN_BOOL(ok);
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_install) {
    char *id, *sym, *phase = "pre";
    size_t id_len, sym_len, phase_len = 3;
    zval *target, *modules = NULL;
    zend_long probe_l = -1;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "ssa|slz", &id, &id_len, &sym, &sym_len, &target, &phase, &phase_len,
                              &probe_l, &modules) == FAILURE) {
        RETURN_STRING("failed:bad_arguments");
    }
    if (probe_l < -1 || probe_l >= DD_VP_MAX_PROBES) {
        RETURN_STRING("failed:bad_probe_index");
    }
    int probe = (int)probe_l;
    bool post = phase_len == 4 && memcmp(phase, "post", 4) == 0;
    if (!post && !(phase_len == 3 && memcmp(phase, "pre", 3) == 0)) {
        RETURN_STRING("failed:unsupported_phase");
    }
    const char *result = "failed:bad_target";
    pthread_mutex_lock(&dd_vp_mu);
    int li;
    dd_vp_lib *lib = dd_vp_find_lib(id, &li);
    if (!lib) {
        result = "failed:unknown_library";
        goto out;
    }
    if (sym_len == 0 || sym_len >= DD_VP_NAME_MAX || memchr(sym, 0, sym_len)) {
        result = "failed:no_symbol";
        goto out;
    }
    if (!lib->init_ok) {
        result = "failed:init"; /* dd_vp_native_init refused (see native_load) */
        goto out;
    }
    void *fn = dlsym(lib->handle, sym);
    if (!fn) {
        result = "failed:no_symbol";
        goto out;
    }
    uint32_t nh = __atomic_load_n(&lib->nhandlers, __ATOMIC_RELAXED), hi;
    for (hi = 0; hi < nh; hi++) {
        if (strcmp(lib->handlers[hi].symbol, sym) == 0) {
            break;
        }
    }
    if (hi == nh) {
        if (nh >= DD_VP_MAX_HANDLERS) {
            result = "failed:too_many_handlers";
            goto out;
        }
        dd_vp_handler *h = &lib->handlers[nh];
        memset(h, 0, sizeof *h);
        memcpy(h->symbol, sym, sym_len);
        h->fn = fn;
        __atomic_store_n(&lib->nhandlers, nh + 1, __ATOMIC_RELEASE);
    }

    HashTable *ht = Z_ARRVAL_P(target);
    zval *eng = zend_hash_str_find(ht, ZEND_STRL("php_engine"));
    zval *got = zend_hash_str_find(ht, ZEND_STRL("got"));
    if (eng && !got) {
        int point = -1;
        char scheme[DD_VP_SCHEME_MAX] = "";
        if (Z_TYPE_P(eng) == IS_STRING) {
            point = dd_vp_point_from_name(Z_STRVAL_P(eng));
        } else if (Z_TYPE_P(eng) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(eng)) == 1) {
            /* {stream_open: <scheme>} */
            zval *sch = zend_hash_str_find(Z_ARRVAL_P(eng), ZEND_STRL("stream_open"));
            if (sch && Z_TYPE_P(sch) == IS_STRING && Z_STRLEN_P(sch) > 0 && Z_STRLEN_P(sch) < DD_VP_SCHEME_MAX &&
                !memchr(Z_STRVAL_P(sch), 0, Z_STRLEN_P(sch))) {
                memcpy(scheme, Z_STRVAL_P(sch), Z_STRLEN_P(sch));
                point = post ? DD_VP_POINT_STREAM_POST : DD_VP_POINT_STREAM_PRE;
            }
        }
        if (point < 0) { /* the phase only matters for stream_open (other points have one) */
            result = "failed:unsupported_point";
            goto out;
        }
        if (scheme[0] && !dd_vp_stream_install_locked(scheme)) {
            result = "failed:no_stream_wrapper"; /* scheme not registered, or no opener */
            goto out;
        }
        /* original(probe) for an engine point: the previous pointer of the hook */
        void *prev = (void *)dd_vp_noop_handler;
        if (point == DD_VP_POINT_ERROR) {
            prev = (void *)dd_vp_prev_error_cb;
        } else if (scheme[0]) {
            dd_vp_stream_slot *ss = dd_vp_stream_slot_by_scheme(scheme);
            prev = ss ? (void *)ss->orig_opener : NULL;
        }
        if (probe >= 0 && prev) {
            dd_vp_publish_original(li, probe, prev); /* before the handler can run */
        }
        uint32_t ne = __atomic_load_n(&dd_vp_nengine[point], __ATOMIC_RELAXED);
        for (uint32_t i = 0; i < ne; i++) {
            dd_vp_engine_entry *e = &dd_vp_engine[point][i];
            if (e->lib == li && e->fn == fn && e->probe == probe && strcmp(e->scheme, scheme) == 0) {
                __atomic_store_n(&e->active, 1, __ATOMIC_RELEASE);
                result = "installed";
                goto out;
            }
        }
        if (ne >= DD_VP_MAX_ENGINE) {
            result = "failed:too_many_handlers";
            goto out;
        }
        dd_vp_engine_entry *e = &dd_vp_engine[point][ne];
        e->lib = li;
        e->fn = fn;
        e->probe = probe;
        memcpy(e->scheme, scheme, sizeof e->scheme);
        e->active = 1;
        __atomic_store_n(&dd_vp_nengine[point], ne + 1, __ATOMIC_RELEASE);
        result = "installed";
        goto out;
    }
    if (!got || eng || Z_TYPE_P(got) != IS_ARRAY) {
        goto out;
    }
    if (probe < 0) {
        result = "failed:bad_probe_index"; /* the handler finds its original by probe index */
        goto out;
    }
    zval *gsym = zend_hash_str_find(Z_ARRVAL_P(got), ZEND_STRL("symbol"));
    /* exactly one of in_any_of / in_all_of (the old `in` is refused: its strict meaning is
     * in_all_of, but most bundle lists are alternatives) */
    zval *gany = zend_hash_str_find(Z_ARRVAL_P(got), ZEND_STRL("in_any_of"));
    zval *gall = zend_hash_str_find(Z_ARRVAL_P(got), ZEND_STRL("in_all_of"));
    if (!gsym || (gany ? 1 : 0) + (gall ? 1 : 0) != 1 || zend_hash_num_elements(Z_ARRVAL_P(got)) != 2) {
        goto out;
    }
    zval *gin = gany ? gany : gall;
    bool all = gall != NULL;
    /* symbol: a name, or ['any_of' => [names]] (aliases of one function, e.g. pwrite/pwrite64) */
    char syms[DD_VP_MAX_ALIASES][DD_VP_NAME_MAX], label[DD_VP_NAME_MAX];
    int nsyms = 0;
    memset(syms, 0, sizeof syms);
    if (gsym && Z_TYPE_P(gsym) == IS_STRING) {
        if (Z_STRLEN_P(gsym) && Z_STRLEN_P(gsym) < DD_VP_NAME_MAX && !memchr(Z_STRVAL_P(gsym), 0, Z_STRLEN_P(gsym))) {
            memcpy(syms[nsyms++], Z_STRVAL_P(gsym), Z_STRLEN_P(gsym));
        }
    } else if (gsym && Z_TYPE_P(gsym) == IS_ARRAY) {
        zval *alts = zend_hash_str_find(Z_ARRVAL_P(gsym), ZEND_STRL("any_of"));
        if (alts && Z_TYPE_P(alts) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(gsym)) == 1 &&
            zend_hash_num_elements(Z_ARRVAL_P(alts)) >= 1 && zend_hash_num_elements(Z_ARRVAL_P(alts)) <= DD_VP_MAX_ALIASES) {
            zval *a;
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(alts), a) {
                if (Z_TYPE_P(a) != IS_STRING || !Z_STRLEN_P(a) || Z_STRLEN_P(a) >= DD_VP_NAME_MAX ||
                    memchr(Z_STRVAL_P(a), 0, Z_STRLEN_P(a))) {
                    nsyms = -1;
                    break;
                }
                memcpy(syms[nsyms++], Z_STRVAL_P(a), Z_STRLEN_P(a));
            }
            ZEND_HASH_FOREACH_END();
        }
    }
    size_t lpos = 0;
    label[0] = 0;
    for (int k = 0; k < nsyms; k++) {
        lpos += (size_t)snprintf(label + lpos, lpos < sizeof label ? sizeof label - lpos : 0, "%s%s", k ? "|" : "",
                                 syms[k]);
        if (lpos >= sizeof label) {
            nsyms = -1; /* label too long */
            break;
        }
    }
    if (nsyms <= 0 ||
        !gin || Z_TYPE_P(gin) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(gin)) == 0 ||
        zend_hash_num_elements(Z_ARRVAL_P(gin)) > DD_VP_MAX_IN) {
        goto out;
    }
    /* The same target again (the PHP engine re-installs every probe on every request):
     * reuse its entry. Installed: rescan for newly loaded matching modules (slots already
     * ours are kept); pending/failed: retry. */
    for (int k = 0; k < dd_vp_ntargets; k++) {
        dd_vp_got_target *t = &dd_vp_targets[k];
        if (t->state == DD_VP_T_REMOVED || t->lib != li || t->handler != (int)hi || t->probe != probe ||
            t->all != all || strcmp(t->symbol, label) != 0 || t->nin != (int)zend_hash_num_elements(Z_ARRVAL_P(gin))) {
            continue;
        }
        bool same = true;
        int j = 0;
        zval *m;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(gin), m) {
            same = same && Z_TYPE_P(m) == IS_STRING && strcmp(t->in[j], Z_STRVAL_P(m)) == 0;
            j++;
        }
        ZEND_HASH_FOREACH_END();
        if (same) {
            result = dd_vp_got_resolve_counted(t);
            dd_vp_got_modules(t, modules);
            goto out;
        }
    }
    /* removed targets are recycled (only ever touched under dd_vp_mu; their slots are
     * restored and the handler/original records they referenced live in the library) */
    int ti;
    for (ti = 0; ti < dd_vp_ntargets && dd_vp_targets[ti].state != DD_VP_T_REMOVED; ti++) {
    }
    if (ti == DD_VP_MAX_TARGETS) {
        result = "failed:too_many_targets";
        goto out;
    }
    dd_vp_got_target *t = &dd_vp_targets[ti];
    memset(t, 0, sizeof *t);
    t->state = DD_VP_T_FAILED; /* until resolved below */
    t->lib = li;
    t->handler = (int)hi;
    t->probe = probe;
    memcpy(t->symbol, label, strlen(label));
    memcpy(t->syms, syms, sizeof t->syms);
    t->nsyms = nsyms;
    t->all = all;
    zval *m;
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(gin), m) {
        if (Z_TYPE_P(m) != IS_STRING || Z_STRLEN_P(m) == 0 || Z_STRLEN_P(m) >= DD_VP_IN_NAME_MAX) {
            goto out;
        }
        memcpy(t->in[t->nin++], Z_STRVAL_P(m), Z_STRLEN_P(m));
    }
    ZEND_HASH_FOREACH_END();
    if (ti == dd_vp_ntargets) {
        dd_vp_ntargets++;
    }
    result = dd_vp_got_resolve_counted(t); /* FAILED -> whatever it resolves to */
    dd_vp_got_modules(t, modules);
out:
    pthread_mutex_unlock(&dd_vp_mu);
    dd_vp_drain(false);
    RETURN_STRING(result);
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_mode) {
    char *id;
    size_t id_len;
    zend_bool enforce;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "sb", &id, &id_len, &enforce) == FAILURE) {
        RETURN_FALSE;
    }
    pthread_mutex_lock(&dd_vp_mu);
    dd_vp_lib *lib = dd_vp_find_lib(id, NULL);
    if (lib) {
        __atomic_store_n(&lib->enforce, enforce ? 1 : 0, __ATOMIC_RELEASE);
    }
    pthread_mutex_unlock(&dd_vp_mu);
    dd_vp_drain(false);
    RETURN_BOOL(lib != NULL);
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_params) {
    char *id;
    size_t id_len;
    zval *arr;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "sa", &id, &id_len, &arr) == FAILURE) {
        RETURN_FALSE;
    }
    HashTable *ht = Z_ARRVAL_P(arr);
    size_t cap = zend_hash_num_elements(ht), strbytes = 0;
    zend_string *key;
    zval *v;
    ZEND_HASH_FOREACH_STR_KEY_VAL(ht, key, v) {
        (void)key;
        ZVAL_DEREF(v);
        if (Z_TYPE_P(v) == IS_STRING) {
            strbytes += Z_STRLEN_P(v) + 1;
        }
    }
    ZEND_HASH_FOREACH_END();
    /* one immutable block: entries, then the string values */
    size_t entries = sizeof(dd_vp_params) + (cap ? cap : 1) * sizeof(dd_vp_param);
    dd_vp_params *p = calloc(1, entries + strbytes);
    if (!p) {
        RETURN_FALSE;
    }
    char *strs = (char *)p + entries;
    ZEND_HASH_FOREACH_STR_KEY_VAL(ht, key, v) {
        if (!key || ZSTR_LEN(key) == 0 || ZSTR_LEN(key) >= sizeof p->p[0].name || p->n >= cap) {
            continue;
        }
        ZVAL_DEREF(v);
        dd_vp_param *e = &p->p[p->n];
        switch (Z_TYPE_P(v)) {
            case IS_LONG: e->type = DD_VP_PARAM_INT; e->value = Z_LVAL_P(v); break;
            case IS_TRUE: e->type = DD_VP_PARAM_BOOL; e->value = 1; break;
            case IS_FALSE: e->type = DD_VP_PARAM_BOOL; e->value = 0; break;
            case IS_DOUBLE: /* JSON numbers may decode as floats: an int param */
                e->type = DD_VP_PARAM_INT;
                e->value = (int64_t)zend_dval_to_lval(Z_DVAL_P(v)); /* no UB on NaN/huge */
                break;
            case IS_STRING:
                e->type = DD_VP_PARAM_STRING;
                e->len = Z_STRLEN_P(v);
                memcpy(strs, Z_STRVAL_P(v), e->len);
                strs[e->len] = 0;
                e->str = strs;
                strs += e->len + 1;
                break;
            default: continue; /* lists: not readable through param_* */
        }
        memcpy(e->name, ZSTR_VAL(key), ZSTR_LEN(key));
        p->n++;
    }
    ZEND_HASH_FOREACH_END();
    pthread_mutex_lock(&dd_vp_mu);
    dd_vp_lib *lib = dd_vp_find_lib(id, NULL);
    const dd_vp_params *cur = lib ? lib->params : NULL;
    bool same = cur && cur->n == p->n;
    for (size_t k = 0; same && k < p->n; k++) {
        const dd_vp_param *a = &cur->p[k], *b = &p->p[k];
        same = strcmp(a->name, b->name) == 0 && a->type == b->type && a->value == b->value && a->len == b->len &&
               (a->type != DD_VP_PARAM_STRING || memcmp(a->str, b->str, a->len) == 0);
    }
    if (same) {
        free(p); /* unchanged (the PHP engine sets the params on every request) */
    } else if (lib) {
        /* Readers (handlers, any thread) load the pointer without a lock, and param_string
         * hands out pointers into the block: the previous block is retired, never freed
         * (small, and only an actual change of the params retires one). */
        p->retired = lib->params;
        __atomic_store_n(&lib->params, p, __ATOMIC_RELEASE);
    } else {
        free(p);
    }
    pthread_mutex_unlock(&dd_vp_mu);
    dd_vp_drain(false);
    RETURN_BOOL(lib != NULL);
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_remove) {
    char *id;
    size_t id_len;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "s", &id, &id_len) == FAILURE) {
        RETURN_FALSE;
    }
    pthread_mutex_lock(&dd_vp_mu);
    int li;
    dd_vp_lib *lib = dd_vp_find_lib(id, &li);
    if (lib) {
        dd_vp_remove_lib_locked(li);
    }
    pthread_mutex_unlock(&dd_vp_mu);
    dd_vp_drain(false);
    RETURN_BOOL(lib != NULL);
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_report_sink) {
    zval *cb = NULL;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "O!", &cb, zend_ce_closure) == FAILURE) {
        RETURN_FALSE;
    }
    if (Z_TYPE(dd_vp_sink) != IS_UNDEF) {
        zval_ptr_dtor(&dd_vp_sink);
        ZVAL_UNDEF(&dd_vp_sink);
    }
    if (cb) {
        ZVAL_COPY(&dd_vp_sink, cb);
    }
    dd_vp_drain(false);
    RETURN_TRUE;
}

/* Deliver the reports queued on this thread to the sink now (the PHP engine calls it when it
 * ends the request, before flushing its reports). Returns how many were queued, 0 before the
 * request is ACTIVE (held reports stay queued). */
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_drain) {
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "") == FAILURE) {
        RETURN_LONG(0);
    }
    zend_long n = dd_vp_phase_cur == DD_VP_PHASE_ACTIVE || dd_vp_phase_cur == DD_VP_PHASE_ENDING ? (zend_long)dd_vp_q_len : 0;
    dd_vp_drain(false);
    RETURN_LONG(n);
}

/* Activate / deactivate a library's probes with its patch's state (the PHP engine: active only
 * while the patch is active). Inactive: GOT slots restored (targets suspended, re-swapped on
 * activation), engine-point handlers skipped, reports dropped. Only a change swaps slots. */
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_active) {
    char *id;
    size_t id_len;
    zend_bool active;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "sb", &id, &id_len, &active) == FAILURE) {
        RETURN_FALSE;
    }
    pthread_mutex_lock(&dd_vp_mu);
    int li;
    dd_vp_lib *lib = dd_vp_find_lib(id, &li);
    if (lib && __atomic_load_n(&lib->active, __ATOMIC_RELAXED) != (active ? 1 : 0)) {
        dd_vp_set_active_locked(li, active);
    }
    pthread_mutex_unlock(&dd_vp_mu);
    dd_vp_drain(false);
    RETURN_BOOL(lib != NULL);
}

/* The PHP engine moves the phase (ACTIVE after its bootstrap, ENDING in endRequest()); tests
 * use it to simulate the other phases. */
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_phase) {
    zend_long phase;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "l", &phase) == FAILURE) {
        RETURN_FALSE;
    }
    if (phase < DD_VP_PHASE_NONE || phase > DD_VP_PHASE_ENDING) {
        RETURN_FALSE;
    }
    if (phase != DD_VP_PHASE_ACTIVE) {
        dd_vp_drain(false); /* what ACTIVE queued goes to the sink first, if there is one */
    }
    dd_vp_phase_cur = (int)phase;
    if (phase == DD_VP_PHASE_ACTIVE) {
        dd_vp_drain(false); /* held reports (made in NONE / STARTING) reach the sink now */
    }
    RETURN_TRUE;
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_retry_pending) {
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "") == FAILURE) {
        RETURN_LONG(0);
    }
    pthread_mutex_lock(&dd_vp_mu);
    int n = dd_vp_retry_pending_locked();
    pthread_mutex_unlock(&dd_vp_mu);
    dd_vp_drain(false);
    RETURN_LONG(n);
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_fire) {
    char *point_name;
    size_t point_len;
    zval *args = NULL;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "s|a", &point_name, &point_len, &args) == FAILURE) {
        RETURN_LONG(0);
    }
    if (strcmp(point_name, "stream_open") == 0) {
        /* [scheme, path, phase] */
        zval *z;
        const char *scheme = "http", *path = "http://dd-vp.invalid/", *ph = "pre";
        if (args && (z = zend_hash_index_find(Z_ARRVAL_P(args), 0)) && Z_TYPE_P(z) == IS_STRING) scheme = Z_STRVAL_P(z);
        if (args && (z = zend_hash_index_find(Z_ARRVAL_P(args), 1)) && Z_TYPE_P(z) == IS_STRING) path = Z_STRVAL_P(z);
        if (args && (z = zend_hash_index_find(Z_ARRVAL_P(args), 2)) && Z_TYPE_P(z) == IS_STRING) ph = Z_STRVAL_P(z);
        bool post = strcmp(ph, "post") == 0;
        dd_vp_stream_call call = {{path, "rb", 0, false, dd_vp_stream_discard}, post, scheme, NULL, -1, false};
        int n = dd_vp_run_stream(post ? DD_VP_POINT_STREAM_POST : DD_VP_POINT_STREAM_PRE, scheme, &call);
        dd_vp_drain(false);
        RETURN_LONG(n);
    }
    int point = dd_vp_point_from_name(point_name);
    if (point < 0) {
        RETURN_LONG(0);
    }
    /* benign synthetic error arguments; [type, message, file, line] override them */
    int type = E_USER_NOTICE;
    char msg[DD_VP_MAX_STR] = "dd_vp synthetic error", file[DD_VP_MAX_STR] = "dd_vp_synthetic.php";
    uint32_t line = 1;
    if (args) {
        zval *z;
        if ((z = zend_hash_index_find(Z_ARRVAL_P(args), 0)) && Z_TYPE_P(z) == IS_LONG) {
            type = (int)Z_LVAL_P(z);
        }
        if ((z = zend_hash_index_find(Z_ARRVAL_P(args), 1)) && Z_TYPE_P(z) == IS_STRING) {
            snprintf(msg, sizeof msg, "%s", Z_STRVAL_P(z));
        }
        if ((z = zend_hash_index_find(Z_ARRVAL_P(args), 2)) && Z_TYPE_P(z) == IS_STRING) {
            snprintf(file, sizeof file, "%s", Z_STRVAL_P(z));
        }
        if ((z = zend_hash_index_find(Z_ARRVAL_P(args), 3)) && Z_TYPE_P(z) == IS_LONG) {
            line = (uint32_t)Z_LVAL_P(z);
        }
    }
    int n = dd_vp_run_point(point, type, msg, file, line);
    dd_vp_drain(false);
    RETURN_LONG(n);
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_info) {
    char *id;
    size_t id_len;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "s", &id, &id_len) == FAILURE) {
        RETURN_FALSE;
    }
    pthread_mutex_lock(&dd_vp_mu);
    int li;
    dd_vp_lib *lib = dd_vp_find_lib(id, &li);
    if (!lib) {
        pthread_mutex_unlock(&dd_vp_mu);
        RETURN_FALSE;
    }
    array_init(return_value);
    add_assoc_bool(return_value, "init_ok", lib->init_ok);
    add_assoc_long(return_value, "api_version", (zend_long)lib->api_version);
    add_assoc_bool(return_value, "enforce", __atomic_load_n(&lib->enforce, __ATOMIC_ACQUIRE));
    add_assoc_string(return_value, "barrier", (char *)dd_vp_last_barrier);
    zend_long nblocks = 0;
    for (const dd_vp_params *pb = lib->params; pb; pb = pb->retired) {
        nblocks++;
    }
    add_assoc_long(return_value, "params_blocks", nblocks);
    add_assoc_long(return_value, "held_dropped", (zend_long)__atomic_load_n(&lib->held_dropped, __ATOMIC_RELAXED));
    zval handlers, targets;
    array_init(&handlers);
    for (int i = 0; i < DD_VP_MAX_PROBES; i++) { /* probe index => original(probe) */
        void *o = __atomic_load_n(&lib->probe_orig[i], __ATOMIC_ACQUIRE);
        if (o) {
            add_index_long(&handlers, i, (zend_long)(uintptr_t)o);
        }
    }
    add_assoc_zval(return_value, "originals", &handlers);
    array_init(&targets);
    static const char *const states[] = {"pending", "installed", "removed", "failed", "suspended"};
    for (int i = 0; i < dd_vp_ntargets; i++) {
        dd_vp_got_target *t = &dd_vp_targets[i];
        if (t->lib != li) {
            continue;
        }
        zval tz, slots;
        array_init(&tz);
        add_assoc_string(&tz, "symbol", t->symbol);
        add_assoc_string(&tz, "handler", lib->handlers[t->handler].symbol);
        add_assoc_long(&tz, "probe", t->probe);
        add_assoc_string(&tz, "state", (char *)states[t->state]);
        add_assoc_string(&tz, "failure", t->failure);
        add_assoc_string(&tz, "in", t->all ? "in_all_of" : "in_any_of");
        zval mods;
        ZVAL_NULL(&mods);
        dd_vp_got_modules(t, &mods);
        add_assoc_zval(&tz, "modules", &mods);
        array_init(&slots);
        for (int s = 0; s < t->nslots; s++) {
            zval sz;
            array_init(&sz);
            add_assoc_string(&sz, "module", t->slots[s].module);
            add_assoc_long(&sz, "slot", (zend_long)(uintptr_t)t->slots[s].slot);
            add_assoc_long(&sz, "prev", (zend_long)(uintptr_t)t->slots[s].prev);
            add_assoc_long(&sz, "current", (zend_long)(uintptr_t)__atomic_load_n(t->slots[s].slot, __ATOMIC_ACQUIRE));
            add_next_index_zval(&slots, &sz);
        }
        add_assoc_zval(&tz, "slots", &slots);
        add_next_index_zval(&targets, &tz);
    }
    add_assoc_zval(return_value, "targets", &targets);
    pthread_mutex_unlock(&dd_vp_mu);
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_last_error) {
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "") == FAILURE) {
        RETURN_EMPTY_STRING();
    }
    pthread_mutex_lock(&dd_vp_mu);
    char copy[sizeof dd_vp_last_err];
    memcpy(copy, dd_vp_last_err, sizeof copy);
    pthread_mutex_unlock(&dd_vp_mu);
    RETURN_STRING(copy);
}

static bool dd_vp_test_enabled(void) {
    const char *e = getenv("DD_VIRTUAL_PATCHES_NATIVE_TEST");
    return e && strcmp(e, "1") == 0;
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_test_dlopen) {
    char *path;
    size_t path_len;
    zend_bool lazy = 1;
    zend_long extra = 0; /* only RTLD_GLOBAL / RTLD_DEEPBIND are honoured */
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "p|bl", &path, &path_len, &lazy, &extra) == FAILURE ||
        !dd_vp_test_enabled()) {
        RETURN_FALSE;
    }
    int flags = (lazy ? RTLD_LAZY : RTLD_NOW) | ((extra & RTLD_GLOBAL) ? RTLD_GLOBAL : RTLD_LOCAL);
#ifdef RTLD_DEEPBIND
    flags |= (int)(extra & RTLD_DEEPBIND);
#endif
    void *h = dlopen(path, flags);
    if (!h) {
        pthread_mutex_lock(&dd_vp_mu);
        dd_vp_set_error("dlopen: %s", dlerror());
        pthread_mutex_unlock(&dd_vp_mu);
        RETURN_FALSE;
    }
    pthread_mutex_lock(&dd_vp_mu);
    for (int i = 0; i < DD_VP_TEST_HANDLES; i++) {
        if (!dd_vp_test_handles[i] || dd_vp_test_handles[i] == h) {
            dd_vp_test_handles[i] = h; /* kept: test libraries are never closed either */
            break;
        }
    }
    pthread_mutex_unlock(&dd_vp_mu);
    RETURN_TRUE;
}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_test_call) {
    char *path, *sym;
    size_t path_len, sym_len;
    zend_long a, b;
    zend_bool drain = 1;
    if (zend_parse_parameters(ZEND_NUM_ARGS(), "psll|b", &path, &path_len, &sym, &sym_len, &a, &b, &drain) == FAILURE ||
        !dd_vp_test_enabled()) {
        RETURN_FALSE;
    }
    void *h = dlopen(path, RTLD_LAZY | RTLD_NOLOAD);
    if (!h) {
        RETURN_FALSE;
    }
    int (*fn)(int, int) = (int (*)(int, int))dlsym(h, sym);
    dlclose(h); /* balances the NOLOAD reference; the test handle keeps it loaded */
    if (!fn) {
        RETURN_FALSE;
    }
    zend_long r = fn((int)a, (int)b);
    if (drain) { /* !$drain: like plain PHP code reaching a GOT handler (native_drain() test) */
        dd_vp_drain(false);
    }
    RETURN_LONG(r);
}

/* --------------------------------------------------------------------------------------
 * API implementation (called through the per-library thunks; any thread, any context)
 * ------------------------------------------------------------------------------------ */

static dd_vp_mode dd_vp_lib_mode(int lib) {
    /* the patch's mode, always (handlers check request_phase() themselves where they must
     * only report); monitor until native_set_mode() says otherwise */
    return __atomic_load_n(&dd_vp_libs[lib].enforce, __ATOMIC_ACQUIRE) ? DD_VP_ENFORCE : DD_VP_MONITOR;
}

static const dd_vp_param *dd_vp_lib_param(int lib, const char *name) {
    if (!name) {
        return NULL;
    }
    const dd_vp_params *p = __atomic_load_n(&dd_vp_libs[lib].params, __ATOMIC_ACQUIRE);
    for (size_t i = 0; p && i < p->n; i++) {
        if (strcmp(p->p[i].name, name) == 0) {
            return &p->p[i];
        }
    }
    return NULL;
}

static int64_t dd_vp_lib_param_int(int lib, const char *name, int64_t dflt) {
    const dd_vp_param *e = dd_vp_lib_param(lib, name);
    return e && e->type == DD_VP_PARAM_INT ? e->value : dflt;
}

static bool dd_vp_lib_param_bool(int lib, const char *name, bool dflt) {
    const dd_vp_param *e = dd_vp_lib_param(lib, name);
    return e && e->type == DD_VP_PARAM_BOOL ? e->value != 0 : dflt;
}

static const char *dd_vp_lib_param_string(int lib, const char *name, const char *dflt) {
    const dd_vp_param *e = dd_vp_lib_param(lib, name);
    return e && e->type == DD_VP_PARAM_STRING ? e->str : dflt;
}

/* set_ini(): see the header comment. Only on a thread inside a PHP request (the INI table and
 * the Zend heap of a foreign thread do not exist, and between requests a change would outlive
 * the request). */
static bool dd_vp_lib_set_ini(int lib, const char *name, const char *value, bool pin) {
    if (!name || !value || dd_vp_phase_cur == DD_VP_PHASE_NONE ||
        !__atomic_load_n(&dd_vp_libs[lib].active, __ATOMIC_ACQUIRE)) {
        return false;
    }
    bool enforce = dd_vp_lib_mode(lib) == DD_VP_ENFORCE;
    bool ok = enforce && ddtrace_vp_ini_set(name, strlen(name), value, strlen(value), pin);
    dd_vp_record_action(lib, "setIni", name, false, ok, enforce);
    return ok;
}

/* Record an action of library lib in this request (report() actions, set_ini(),
 * discard_stream()): for the outcome of its JSONL lines, and, in ACTIVE, queued (in order with
 * the reports) for the PHP sink as cb($id, 'action', ['type' => .., ['name' => ..,] 'applied' =>
 * '0'|'1', 'terminating' => '0'|'1']), which the PHP engine adds to the patch's actions. */
static void dd_vp_record_action(int lib, const char *type, const char *name, bool terminating, bool applied,
                                bool enforce) {
    uint8_t bits = terminating ? (DD_VP_ACT_TERM | (applied ? DD_VP_ACT_TERM_APPLIED : 0))
                               : (DD_VP_ACT_MOD | (applied ? DD_VP_ACT_MOD_APPLIED : 0));
    dd_vp_act[lib] |= bits;
    bool hold = dd_vp_holding();
    if (hold && dd_vp_q_len >= DD_VP_MAX_QUEUE) {
        __atomic_add_fetch(&dd_vp_libs[lib].held_dropped, 1, __ATOMIC_RELAXED);
        return;
    }
    if ((hold || dd_vp_phase_cur == DD_VP_PHASE_ACTIVE) && dd_vp_q_len < DD_VP_MAX_QUEUE) {
        const char *kv[8] = {"type", type};
        size_t n = 1;
        if (name) {
            kv[2 * n] = "name";
            kv[2 * n + 1] = name;
            n++;
        }
        kv[2 * n] = "applied";
        kv[2 * n + 1] = applied ? "1" : "0";
        n++;
        kv[2 * n] = "terminating";
        kv[2 * n + 1] = terminating ? "1" : "0";
        n++;
        dd_vp_queue_entry(lib, 0, enforce, bits, kv, n);
    }
}

/* The outcome of a JSONL line of library lib: as Report::outcome() on the PHP side. */
static const char *dd_vp_outcome(int lib, bool enforce) {
    uint8_t a = dd_vp_act[lib];
    if (a & DD_VP_ACT_TERM_APPLIED) {
        return "blocked";
    }
    if (a & DD_VP_ACT_MOD_APPLIED) {
        return "modified";
    }
    if (!enforce && (a & DD_VP_ACT_TERM)) {
        return "would_block";
    }
    if (!enforce && (a & DD_VP_ACT_MOD)) {
        return "would_modify";
    }
    return "detected";
}

static void *dd_vp_lib_original(int lib, uint32_t probe) {
    return probe < DD_VP_MAX_PROBES ? __atomic_load_n(&dd_vp_libs[lib].probe_orig[probe], __ATOMIC_ACQUIRE) : NULL;
}

/* original(probe) for a probe about to be installed (release: published before the handler
 * becomes reachable). Never cleared: a thread may still be inside the handler after removal.
 * All slots of a got probe have the same original (else failed:originals_differ). */
static void dd_vp_publish_original(int lib, int probe, void *orig) {
    if (probe < 0 || probe >= DD_VP_MAX_PROBES || !orig) {
        return;
    }
    __atomic_store_n(&dd_vp_libs[lib].probe_orig[probe], orig, __ATOMIC_RELEASE);
}

/* original() of request points: nothing was replaced, a callable no-op */
static void dd_vp_noop_handler(void *unused) { (void)unused; }

/* Append s to buf[*pos .. cap): quote=true writes an escaped JSON string, quote=false copies raw
 * JSON syntax. Truncates (keeping room for the line terminator). */
static void dd_vp_json_put(char *buf, size_t cap, size_t *pos, const char *s, bool quote) {
    static const char hex[] = "0123456789abcdef";
    if (quote && *pos + 1 < cap) {
        buf[(*pos)++] = '"';
    }
    for (; s && *s && *pos + 8 < cap; s++) {
        unsigned char c = (unsigned char)*s;
        if (!quote) {
            buf[(*pos)++] = (char)c; /* raw JSON syntax */
        } else if (c == '"' || c == '\\') {
            buf[(*pos)++] = '\\';
            buf[(*pos)++] = (char)c;
        } else if (c < 0x20) {
            buf[(*pos)++] = '\\';
            buf[(*pos)++] = 'u';
            buf[(*pos)++] = '0';
            buf[(*pos)++] = '0';
            buf[(*pos)++] = hex[c >> 4];
            buf[(*pos)++] = hex[c & 15];
        } else {
            buf[(*pos)++] = (char)c;
        }
    }
    if (quote && *pos + 1 < cap) {
        buf[(*pos)++] = '"';
    }
}

/* C-side sink: one JSONL line to DD_VIRTUAL_PATCHES_REPORT_FILE, else stderr. Uses only a
 * stack buffer and raw syscalls (safe in allocator / error-callback contexts). */
static void dd_vp_write_report_line(int lib, int level, int enforce, int phase, const char *const *kv, size_t n) {
    char buf[8192];
    size_t pos = 0;
    char num[64];
    dd_vp_json_put(buf, sizeof buf, &pos, "{\"patch_id\":", false);
    dd_vp_json_put(buf, sizeof buf, &pos, dd_vp_libs[lib].id, true);
    dd_vp_json_put(buf, sizeof buf, &pos, ",\"level\":", false);
    dd_vp_json_put(buf, sizeof buf, &pos, level == DD_VP_ATTACK ? "attack" : "anomaly", true);
    dd_vp_json_put(buf, sizeof buf, &pos, ",\"outcome\":", false);
    dd_vp_json_put(buf, sizeof buf, &pos, dd_vp_outcome(lib, enforce), true);
    dd_vp_json_put(buf, sizeof buf, &pos, ",\"source\":\"native\",\"mode\":", false);
    dd_vp_json_put(buf, sizeof buf, &pos, enforce ? "enforce" : "monitor", true);
    static const char *const phases[] = {"none", "starting", "active", "ending"};
    dd_vp_json_put(buf, sizeof buf, &pos, ",\"phase\":", false);
    dd_vp_json_put(buf, sizeof buf, &pos, phases[phase & 3], true);
    dd_vp_json_put(buf, sizeof buf, &pos, ",\"details\":{", false);
    for (size_t i = 0; i < n; i++) {
        if (i) {
            dd_vp_json_put(buf, sizeof buf, &pos, ",", false);
        }
        dd_vp_json_put(buf, sizeof buf, &pos, kv[2 * i] ? kv[2 * i] : "", true);
        dd_vp_json_put(buf, sizeof buf, &pos, ":", false);
        dd_vp_json_put(buf, sizeof buf, &pos, kv[2 * i + 1] ? kv[2 * i + 1] : "", true);
    }
    struct timespec ts;
    clock_gettime(CLOCK_REALTIME, &ts);
    snprintf(num, sizeof num, "},\"pid\":%ld,\"ts\":%ld.%03ld}", (long)getpid(), (long)ts.tv_sec,
             (long)(ts.tv_nsec / 1000000));
    if (pos + strlen(num) + 2 > sizeof buf) {
        pos = sizeof buf - strlen(num) - 2; /* truncated details: keep the line parseable-ish */
    }
    memcpy(buf + pos, num, strlen(num));
    pos += strlen(num);
    buf[pos++] = '\n';

    const char *path = getenv("DD_VIRTUAL_PATCHES_REPORT_FILE");
    int fd = STDERR_FILENO;
    if (path && *path) {
        fd = open(path, O_WRONLY | O_APPEND | O_CREAT | O_CLOEXEC, 0644);
        if (fd < 0) {
            fd = STDERR_FILENO;
        }
    }
    /* O_APPEND + a single write: lines from concurrent processes do not interleave */
    ssize_t w = write(fd, buf, pos);
    (void)w;
    if (fd != STDERR_FILENO) {
        close(fd);
    }
}

/* report(): files the event and records its action; returns whether the handler must perform
 * the action now (enforce and an action, in any phase). The tracer performs nothing. */
static bool dd_vp_lib_report(int lib, const dd_vp_report *r) {
    if (!r || !__atomic_load_n(&dd_vp_libs[lib].active, __ATOMIC_ACQUIRE)) {
        return false; /* patch not active (pending, or deactivated while this handler ran) */
    }
    int level = r->level == DD_VP_ATTACK ? DD_VP_ATTACK : DD_VP_ANOMALY;
    size_t n = r->details ? r->n_details : 0;
    if (n > DD_VP_MAX_KV) {
        n = DD_VP_MAX_KV;
    }
    int enforce = dd_vp_lib_mode(lib) == DD_VP_ENFORCE;
    bool act = false;
    if (r->action == DD_VP_ACTION_BLOCK || r->action == DD_VP_ACTION_MODIFY) {
        bool block = r->action == DD_VP_ACTION_BLOCK;
        act = enforce; /* any phase: the handler acts itself; it checks request_phase() if it must */
        /* before the report: its outcome (JSONL) and the sink's order (action, then report) */
        dd_vp_record_action(lib, block ? "block" : "modify", NULL, block, act, enforce);
    }
    const char *kv[2 * DD_VP_MAX_KV];
    for (size_t i = 0; i < n; i++) {
        kv[2 * i] = r->details[i].key;
        kv[2 * i + 1] = r->details[i].value;
    }
    /* Before the request is ACTIVE (NONE / STARTING on a request thread, outside handlers
     * that may end the process): held for the thread's next request (dd_vp_holding()); beyond
     * the queue bound dropped and counted. Otherwise outside ACTIVE (ENDING, foreign threads,
     * handlers that may end the process): telemetry, i.e. the JSONL sink, now. In ACTIVE,
     * where the handler may end the process right after reporting (error handlers, which e.g.
     * _exit() in enforce; or the unclean shutdown that follows a bailout), a queued report
     * would be lost: write it now when a report file is configured. CG() only on a thread in
     * a PHP request (never from a foreign thread, where the TSRM globals do not exist). */
    if (dd_vp_holding()) {
        if (dd_vp_q_len >= DD_VP_MAX_QUEUE) {
            __atomic_add_fetch(&dd_vp_libs[lib].held_dropped, 1, __ATOMIC_RELAXED);
        } else if (!dd_vp_queue_entry(lib, level, enforce, 0, kv, n)) {
            dd_vp_write_report_line(lib, level, enforce, dd_vp_phase_cur, kv, n);
        }
        return act;
    }
    bool active = dd_vp_phase_cur == DD_VP_PHASE_ACTIVE;
    bool sync = active && (dd_vp_sync_reports || CG(unclean_shutdown));
    if (sync) {
        const char *path = getenv("DD_VIRTUAL_PATCHES_REPORT_FILE");
        sync = path && *path;
    }
    if (!active || sync || dd_vp_q_len >= DD_VP_MAX_QUEUE) {
        dd_vp_write_report_line(lib, level, enforce, dd_vp_phase_cur, kv, n);
        return act;
    }
    if (!dd_vp_queue_entry(lib, level, enforce, 0, kv, n)) {
        dd_vp_write_report_line(lib, level, enforce, dd_vp_phase_cur, kv, n);
    }
    return act;
}

/* Append a copy (libc heap, never the Zend heap) to this thread's queue; level 0: an action
 * record (dd_vp_record_action, act: its DD_VP_ACT_* bits). Held (see dd_vp_holding()) when
 * made before the request is ACTIVE. False when it cannot be queued (allocation failure). */
static bool dd_vp_queue_entry(int lib, int level, int enforce, uint8_t act, const char *const *kv, size_t n) {
    size_t lens[2 * DD_VP_MAX_KV], total = sizeof(dd_vp_report_entry) + 2 * n * sizeof(char *);
    for (size_t i = 0; i < 2 * n; i++) {
        lens[i] = kv[i] ? strnlen(kv[i], DD_VP_MAX_STR) : 0;
        total += lens[i] + 1;
    }
    dd_vp_report_entry *e = malloc(total);
    if (!e) {
        return false;
    }
    e->next = NULL;
    e->lib = lib;
    e->level = level;
    e->enforce = enforce;
    e->held = dd_vp_phase_cur != DD_VP_PHASE_ACTIVE;
    e->phase = dd_vp_phase_cur;
    e->act = act;
    e->n = n;
    char *p = (char *)&e->kv[2 * n];
    for (size_t i = 0; i < 2 * n; i++) {
        e->kv[i] = p;
        if (lens[i]) {
            memcpy(p, kv[i], lens[i]);
        }
        p[lens[i]] = 0;
        p += lens[i] + 1;
    }
    if (dd_vp_q_tail) {
        dd_vp_q_tail->next = e;
    } else {
        dd_vp_q_head = e;
    }
    dd_vp_q_tail = e;
    dd_vp_q_len++;
    if (e->held && dd_vp_exit_key_ok) {
        pthread_setspecific(dd_vp_exit_key, (void *)1); /* dd_vp_thread_exit flushes them */
    }
    return true;
}

/* Deliver queued reports. !final (end of native_* PHP functions, the move to ACTIVE): to the
 * PHP sink, only in ACTIVE / ENDING; kept queued while no sink is registered and before the
 * request is ACTIVE (held reports wait for it). final (RSHUTDOWN, RINIT cleanup, MSHUTDOWN,
 * thread and process exit, fork of a process outside a request): always to the C-side
 * sink, never into PHP: the PHP engine flushes its reports from a shutdown function, which
 * runs before any RSHUTDOWN, so a report handed to it here would be silently dropped (and
 * running userland from an extension's RSHUTDOWN is fragile anyway). */
static void dd_vp_drain(bool final) {
    if (!dd_vp_q_head || (!final && (Z_TYPE(dd_vp_sink) == IS_UNDEF || dd_vp_phase_cur == DD_VP_PHASE_NONE ||
                                     dd_vp_phase_cur == DD_VP_PHASE_STARTING))) {
        return;
    }
    /* detach first: a handler reached from the sink (re)fills a fresh queue */
    dd_vp_report_entry *e = dd_vp_q_head;
    dd_vp_q_head = dd_vp_q_tail = NULL;
    dd_vp_q_len = 0;
    while (e) {
        dd_vp_report_entry *next = e->next;
        bool delivered = false;
        if (!final && Z_TYPE(dd_vp_sink) != IS_UNDEF && !EG(exception)) {
            zval args[3], rv;
            ZVAL_STRING(&args[0], dd_vp_libs[e->lib].id);
            ZVAL_STRING(&args[1], e->level == 0 ? "action" : e->level == DD_VP_ATTACK ? "attack" : "anomaly");
            array_init(&args[2]);
            for (size_t i = 0; i < e->n; i++) {
                add_assoc_string(&args[2], e->kv[2 * i], e->kv[2 * i + 1]);
            }
            ZVAL_UNDEF(&rv);
            delivered = call_user_function(CG(function_table), NULL, &dd_vp_sink, &rv, 3, args) == SUCCESS;
            zval_ptr_dtor(&rv);
            zval_ptr_dtor(&args[0]);
            zval_ptr_dtor(&args[1]);
            zval_ptr_dtor(&args[2]);
        }
        if (!delivered && e->level != 0) { /* action records only feed the outcome there */
            dd_vp_write_report_line(e->lib, e->level, e->enforce, e->held ? e->phase : dd_vp_phase_cur,
                                    (const char *const *)e->kv, e->n);
        }
        free(e);
        e = next;
    }
}

/* Whether a report / action made now is held for this thread's next request: phase NONE
 * (before the first request, between requests) or STARTING, on a thread that runs PHP
 * requests (not a foreign thread: no request ever follows there), outside handlers that may
 * end the process (dd_vp_sync_reports: written at once, as before). */
static bool dd_vp_holding(void) {
    if ((dd_vp_phase_cur != DD_VP_PHASE_NONE && dd_vp_phase_cur != DD_VP_PHASE_STARTING) || dd_vp_sync_reports) {
        return false;
    }
#ifdef ZTS
    return dd_vp_request_thread || tsrm_get_ls_cache() != NULL;
#else
    return dd_vp_request_thread;
#endif
}

/* No request follows (MSHUTDOWN, exit()): what this thread still holds becomes telemetry. */
static void dd_vp_flush_held(void) {
    dd_vp_drain(true);
}

/* pthread key destructor: a request thread ends with held reports */
static void dd_vp_thread_exit(void *unused) {
    (void)unused;
    dd_vp_flush_held();
}

/* A process forking outside a request (a master / manager process: FPM, Apache, php-cgi
 * with PHP_FCGI_CHILDREN) writes what it holds now, so its children do not inherit
 * (and deliver) copies and it does not wait for its own exit. */
static void dd_vp_atfork_prepare(void) {
    if (dd_vp_phase_cur == DD_VP_PHASE_NONE && dd_vp_q_head) {
        dd_vp_flush_held();
    }
}

/* --------------------------------------------------------------------------------------
 * Engine points
 * ------------------------------------------------------------------------------------ */

static int dd_vp_point_from_name(const char *name) {
    if (strcmp(name, "request_startup") == 0) return DD_VP_POINT_STARTUP;
    if (strcmp(name, "request_shutdown") == 0) return DD_VP_POINT_SHUTDOWN;
    if (strcmp(name, "user_request_end") == 0) return DD_VP_POINT_USER_REQ_END;
    if (strcmp(name, "error") == 0) return DD_VP_POINT_ERROR;
    return -1;
}

/* Handler signatures (see the header comment): request points void(void *) with NULL,
 * error void(int type, const char *message, const char *file, uint32_t line). Handlers of
 * request_shutdown, user_request_end and error may end the process (e.g. _exit() in
 * enforce): their reports are written synchronously (dd_vp_lib_report). */
static int dd_vp_run_point(int point, int type, const char *msg, const char *file, uint32_t line) {
    int count = 0;
    bool was_sync = dd_vp_sync_reports;
    if (point != DD_VP_POINT_STARTUP) {
        dd_vp_sync_reports = true;
    }
    uint32_t n = __atomic_load_n(&dd_vp_nengine[point], __ATOMIC_ACQUIRE);
    for (uint32_t i = 0; i < n; i++) {
        dd_vp_engine_entry *e = &dd_vp_engine[point][i];
        if (!__atomic_load_n(&e->active, __ATOMIC_ACQUIRE) ||
            !__atomic_load_n(&dd_vp_libs[e->lib].active, __ATOMIC_ACQUIRE)) {
            continue;
        }
        if (point == DD_VP_POINT_ERROR) {
            ((void (*)(int, const char *, const char *, uint32_t))e->fn)(type, msg, file, line);
        } else {
            ((void (*)(void *))e->fn)(NULL);
        }
        count++;
    }
    dd_vp_sync_reports = was_sync;
    return count;
}

/* ---- native stream_open ----------------------------------------------------------------- */

static int dd_vp_run_stream(int point, const char *scheme, dd_vp_stream_call *call) {
    int count = 0;
    uint32_t n = __atomic_load_n(&dd_vp_nengine[point], __ATOMIC_ACQUIRE);
    for (uint32_t i = 0; i < n; i++) {
        dd_vp_engine_entry *e = &dd_vp_engine[point][i];
        if (!__atomic_load_n(&e->active, __ATOMIC_ACQUIRE) || strcmp(e->scheme, scheme) != 0 ||
            !__atomic_load_n(&dd_vp_libs[e->lib].active, __ATOMIC_ACQUIRE)) {
            continue;
        }
        call->lib = e->lib;
        ((dd_vp_stream_open_handler *)e->fn)(&call->pub);
        count++;
    }
    call->lib = -1;
    return count;
}

/* discard_stream(): post only; a no-op in monitor (and in pre, and without a stream). In
 * enforce, recorded as an applied terminating action; the wrapper closes the stream once the
 * post handlers have returned. */
static void dd_vp_stream_discard(struct dd_vp_stream_open_call *pub) {
    dd_vp_stream_call *call = (dd_vp_stream_call *)pub; /* pub is its first member */
    int lib = call ? call->lib : -1;
    if (lib < 0 || call->phase != 1 || !call->stream || !__atomic_load_n(&dd_vp_libs[lib].active, __ATOMIC_ACQUIRE) ||
        dd_vp_lib_mode(lib) != DD_VP_ENFORCE) {
        return;
    }
    if (!call->discard) {
        dd_vp_record_action(lib, "discard_stream", NULL, true, true, true);
    }
    call->discard = true;
}

/* Which slot an opener call belongs to: by wrapper pointer; else (another extension copied
 * the wrapper and our ops after us, and chains with its own struct) by ops label plus the
 * scheme of the path (http and https share one wrapper struct and label). */
static dd_vp_stream_slot *dd_vp_stream_slot_by_scheme(const char *scheme) {
    uint32_t n = __atomic_load_n(&dd_vp_nstream_slots, __ATOMIC_ACQUIRE);
    for (uint32_t i = 0; i < n; i++) {
        if (strcmp(dd_vp_stream_slots[i].scheme, scheme) == 0) {
            return &dd_vp_stream_slots[i];
        }
    }
    return NULL;
}

static dd_vp_stream_slot *dd_vp_stream_slot_for(php_stream_wrapper *wrapper, const char *filename) {
    uint32_t n = __atomic_load_n(&dd_vp_nstream_slots, __ATOMIC_ACQUIRE);
    for (uint32_t i = 0; i < n; i++) {
        dd_vp_stream_slot *s = &dd_vp_stream_slots[i];
        if (wrapper == &s->copy || (s->in_place && wrapper == s->orig)) {
            return s;
        }
    }
    const char *label = wrapper && wrapper->wops ? wrapper->wops->label : NULL;
    for (uint32_t i = 0; label && i < n; i++) {
        dd_vp_stream_slot *s = &dd_vp_stream_slots[i];
        size_t sl = strlen(s->scheme);
        if (s->orig_wops->label && strcmp(s->orig_wops->label, label) == 0 &&
            (s->in_place || (filename && strncasecmp(filename, s->scheme, sl) == 0 && filename[sl] == ':'))) {
            return s;
        }
    }
    return NULL;
}

static php_stream *dd_vp_stream_opener(php_stream_wrapper *wrapper, const char *filename, const char *mode, int options,
                                       zend_string **opened_path, php_stream_context *context STREAMS_DC) {
    dd_vp_stream_slot *s = dd_vp_stream_slot_for(wrapper, filename);
    if (!s) {
        return NULL; /* only our ops (or copies of them) point here */
    }
    dd_vp_stream_call call = {{filename ? filename : "", mode ? mode : "", options, false, dd_vp_stream_discard},
                              0, s->scheme, NULL, -1, false};
    dd_vp_run_stream(DD_VP_POINT_STREAM_PRE, s->scheme, &call);
    php_stream *stream = s->orig_opener(wrapper, filename, mode, options, opened_path, context STREAMS_REL_CC);
    call.phase = 1;
    call.stream = stream;
    call.pub.opened = stream != NULL;
    dd_vp_run_stream(DD_VP_POINT_STREAM_POST, s->scheme, &call);
    if (call.discard && stream) {
        /* discard_stream() (enforce): the open fails as if the opener had failed; the caller
         * reports "Failed to open stream" */
        php_stream_close(stream);
        stream = NULL;
        if (opened_path && *opened_path) {
            zend_string_release(*opened_path);
            *opened_path = NULL;
        }
    }
    return stream;
}

/* Wrap the scheme's opener (dd_vp_mu held). Same technique as vp_engine_hooks.c: the "file"
 * wrapper struct is referenced directly by the engine, so its ops pointer is patched in
 * place; any other wrapper may live in .rodata, so a private copy (with private ops) replaces
 * it in the global hash, and in this request's hash copy if userland made one. */
static bool dd_vp_stream_install_locked(const char *scheme) {
    uint32_t n = __atomic_load_n(&dd_vp_nstream_slots, __ATOMIC_RELAXED);
    for (uint32_t i = 0; i < n; i++) {
        if (strcmp(dd_vp_stream_slots[i].scheme, scheme) == 0) {
            return true;
        }
    }
    if (n >= DD_VP_MAX_STREAM_SLOTS) {
        return false;
    }
    HashTable *global = php_stream_get_url_stream_wrappers_hash_global();
    zval *z = global ? zend_hash_str_find(global, scheme, strlen(scheme)) : NULL;
    php_stream_wrapper *w = z ? (php_stream_wrapper *)Z_PTR_P(z) : NULL;
    if (!w || !w->wops || !w->wops->stream_opener) {
        return false;
    }
    dd_vp_stream_slot *s = &dd_vp_stream_slots[n];
    memset(s, 0, sizeof *s);
    memcpy(s->scheme, scheme, strlen(scheme) + 1);
    s->orig = w;
    s->orig_wops = w->wops;
    memcpy(&s->ops, w->wops, sizeof s->ops);
    s->orig_opener = (dd_vp_opener_fn)w->wops->stream_opener;
    s->ops.stream_opener = dd_vp_stream_opener;
    s->in_place = strcmp(scheme, "file") == 0;
    if (!s->in_place) {
        memcpy(&s->copy, w, sizeof s->copy);
        s->copy.wops = &s->ops;
    }
    /* publish the slot before the engine can reach dd_vp_stream_opener through it */
    __atomic_store_n(&dd_vp_nstream_slots, n + 1, __ATOMIC_RELEASE);
    if (s->in_place) {
        s->orig->wops = (void *)&s->ops; /* wops is non-const before 7.3 */
    } else {
        Z_PTR_P(z) = &s->copy;
        HashTable *req = php_stream_get_url_stream_wrappers_hash();
        if (req && req != global) {
            zval *rz = zend_hash_str_find(req, scheme, strlen(scheme));
            if (rz && Z_PTR_P(rz) == s->orig) {
                Z_PTR_P(rz) = &s->copy;
            }
        }
    }
    return true;
}

/* MSHUTDOWN (dd_vp_mu held): undo, in reverse order, the wrappers still ours */
static void dd_vp_stream_uninstall_all(void) {
    HashTable *global = php_stream_get_url_stream_wrappers_hash_global();
    uint32_t n = __atomic_load_n(&dd_vp_nstream_slots, __ATOMIC_RELAXED);
    while (n-- > 0) {
        dd_vp_stream_slot *s = &dd_vp_stream_slots[n];
        if (s->in_place) {
            if (s->orig->wops == &s->ops) {
                s->orig->wops = (void *)s->orig_wops;
            }
        } else if (global) {
            zval *z = zend_hash_str_find(global, s->scheme, strlen(s->scheme));
            if (z && Z_PTR_P(z) == &s->copy) {
                Z_PTR_P(z) = s->orig;
            }
        }
    }
    /* the slots stay valid: a wrapper installed on top of ours (and restored after us) may
     * still chain into dd_vp_stream_opener, which then passes through */
}

static bool dd_vp_error_handlers_active(void) {
    uint32_t n = __atomic_load_n(&dd_vp_nengine[DD_VP_POINT_ERROR], __ATOMIC_ACQUIRE);
    for (uint32_t i = 0; i < n; i++) {
        if (__atomic_load_n(&dd_vp_engine[DD_VP_POINT_ERROR][i].active, __ATOMIC_ACQUIRE)) {
            return true;
        }
    }
    return false;
}

/* zend_error_cb wrapper (phase pre). Runs inside the engine's error path, possibly inside
 * zend_mm_safe_error(): no Zend allocation, no PHP calls (reports are queued). */
static void dd_vp_error_cb(int type,
#if PHP_VERSION_ID < 80100
                           const char *file,
#else
                           zend_string *file,
#endif
                           const uint32_t line,
#if PHP_VERSION_ID < 80000
                           const char *format, va_list args
#else
                           zend_string *message
#endif
) {
    if (!dd_vp_in_error_handlers && dd_vp_error_handlers_active()) {
        dd_vp_in_error_handlers = true; /* an error raised by a handler is not re-dispatched */
#if PHP_VERSION_ID < 80000
        char msg[2048];
        va_list copy;
        va_copy(copy, args);
        vsnprintf(msg, sizeof msg, format, copy);
        va_end(copy);
        const char *m = msg;
#else
        const char *m = message ? ZSTR_VAL(message) : "";
#endif
#if PHP_VERSION_ID < 80100
        const char *f = file ? file : "";
#else
        const char *f = file ? ZSTR_VAL(file) : "";
#endif
        dd_vp_run_point(DD_VP_POINT_ERROR, type, m, f, line);
        dd_vp_in_error_handlers = false;
    }
#if PHP_VERSION_ID < 80000
    dd_vp_prev_error_cb(type, file, line, format, args);
#else
    dd_vp_prev_error_cb(type, file, line, message);
#endif
}

/* --------------------------------------------------------------------------------------
 * Registry helpers (dd_vp_mu held)
 * ------------------------------------------------------------------------------------ */

static dd_vp_lib *dd_vp_find_lib(const char *id, int *idx) {
    uint32_t n = __atomic_load_n(&dd_vp_nlibs, __ATOMIC_ACQUIRE);
    for (uint32_t i = 0; i < n; i++) {
        if (!dd_vp_libs[i].replaced && strcmp(dd_vp_libs[i].id, id) == 0) {
            if (idx) {
                *idx = (int)i;
            }
            return &dd_vp_libs[i];
        }
    }
    return NULL;
}

static void dd_vp_set_error(const char *fmt, ...) {
    va_list ap;
    va_start(ap, fmt);
    vsnprintf(dd_vp_last_err, sizeof dd_vp_last_err, fmt, ap);
    va_end(ap);
}

static void dd_vp_set_active_locked(int li, bool active) {
    dd_vp_epoch++; /* slot ownership changes: cached resolutions are stale */
    if (active) {
        /* published before the swaps, so the handlers find their patch active */
        __atomic_store_n(&dd_vp_libs[li].active, 1, __ATOMIC_RELEASE);
        for (int i = 0; i < dd_vp_ntargets; i++) {
            dd_vp_got_target *t = &dd_vp_targets[i];
            if (t->lib == li && t->state == DD_VP_T_SUSPENDED) {
                t->gen = 0;
                dd_vp_got_resolve_counted(t); /* swaps now (or fails / goes pending) */
            }
        }
        return;
    }
    __atomic_store_n(&dd_vp_libs[li].active, 0, __ATOMIC_RELEASE);
    for (int i = 0; i < dd_vp_ntargets; i++) {
        dd_vp_got_target *t = &dd_vp_targets[i];
        if (t->lib != li || t->state != DD_VP_T_INSTALLED) {
            continue;
        }
        dd_vp_got_unpatch(t); /* restores the slots, then a process-wide barrier */
        for (int s = 0; s < t->nslots; s++) {
            if (t->slots[s].module_handle) {
                dlclose(t->slots[s].module_handle);
            }
        }
        t->nslots = 0;
        t->orig = NULL;
        t->gen = 0;
        t->state = DD_VP_T_SUSPENDED;
    }
}

static void dd_vp_remove_lib_locked(int li) {
    dd_vp_epoch++;
    for (int p = 0; p < DD_VP_NPOINTS; p++) {
        uint32_t n = __atomic_load_n(&dd_vp_nengine[p], __ATOMIC_RELAXED);
        for (uint32_t i = 0; i < n; i++) {
            if (dd_vp_engine[p][i].lib == li) {
                __atomic_store_n(&dd_vp_engine[p][i].active, 0, __ATOMIC_RELEASE);
            }
        }
    }
    for (int i = 0; i < dd_vp_ntargets; i++) {
        dd_vp_got_target *t = &dd_vp_targets[i];
        if (t->lib != li || t->state == DD_VP_T_REMOVED || t->state == DD_VP_T_FAILED) {
            continue;
        }
        if (t->state == DD_VP_T_PENDING) {
            __atomic_sub_fetch(&dd_vp_npending, 1, __ATOMIC_RELEASE);
        }
        dd_vp_got_unpatch(t);
        t->state = DD_VP_T_REMOVED;
    }
}

/* --------------------------------------------------------------------------------------
 * Loading: sha256, memfd, dlopen
 * ------------------------------------------------------------------------------------ */

typedef struct {
    uint32_t h[8];
    uint64_t len;
    unsigned char buf[64];
    size_t fill;
} dd_vp_sha256_ctx;

static const uint32_t dd_vp_sha256_k[64] = {
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2};

#define DD_VP_ROR(x, n) (((x) >> (n)) | ((x) << (32 - (n))))

static void dd_vp_sha256_block(dd_vp_sha256_ctx *c, const unsigned char *p) {
    uint32_t w[64];
    for (int i = 0; i < 16; i++) {
        w[i] = (uint32_t)p[4 * i] << 24 | (uint32_t)p[4 * i + 1] << 16 | (uint32_t)p[4 * i + 2] << 8 | p[4 * i + 3];
    }
    for (int i = 16; i < 64; i++) {
        uint32_t s0 = DD_VP_ROR(w[i - 15], 7) ^ DD_VP_ROR(w[i - 15], 18) ^ (w[i - 15] >> 3);
        uint32_t s1 = DD_VP_ROR(w[i - 2], 17) ^ DD_VP_ROR(w[i - 2], 19) ^ (w[i - 2] >> 10);
        w[i] = w[i - 16] + s0 + w[i - 7] + s1;
    }
    uint32_t a = c->h[0], b = c->h[1], cc = c->h[2], d = c->h[3], e = c->h[4], f = c->h[5], g = c->h[6], h = c->h[7];
    for (int i = 0; i < 64; i++) {
        uint32_t S1 = DD_VP_ROR(e, 6) ^ DD_VP_ROR(e, 11) ^ DD_VP_ROR(e, 25);
        uint32_t ch = (e & f) ^ (~e & g);
        uint32_t t1 = h + S1 + ch + dd_vp_sha256_k[i] + w[i];
        uint32_t S0 = DD_VP_ROR(a, 2) ^ DD_VP_ROR(a, 13) ^ DD_VP_ROR(a, 22);
        uint32_t mj = (a & b) ^ (a & cc) ^ (b & cc);
        uint32_t t2 = S0 + mj;
        h = g; g = f; f = e; e = d + t1; d = cc; cc = b; b = a; a = t1 + t2;
    }
    c->h[0] += a; c->h[1] += b; c->h[2] += cc; c->h[3] += d;
    c->h[4] += e; c->h[5] += f; c->h[6] += g; c->h[7] += h;
}

static void dd_vp_sha256(const unsigned char *data, size_t len, unsigned char out[32]) {
    dd_vp_sha256_ctx c = {{0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab,
                           0x5be0cd19}, 0, {0}, 0};
    c.len = (uint64_t)len * 8;
    while (len >= 64) {
        dd_vp_sha256_block(&c, data);
        data += 64;
        len -= 64;
    }
    unsigned char tail[128] = {0};
    memcpy(tail, data, len);
    tail[len] = 0x80;
    size_t tl = len + 1 + 8 <= 64 ? 64 : 128;
    for (int i = 0; i < 8; i++) {
        tail[tl - 1 - i] = (unsigned char)(c.len >> (8 * i));
    }
    dd_vp_sha256_block(&c, tail);
    if (tl == 128) {
        dd_vp_sha256_block(&c, tail + 64);
    }
    for (int i = 0; i < 8; i++) {
        out[4 * i] = (unsigned char)(c.h[i] >> 24);
        out[4 * i + 1] = (unsigned char)(c.h[i] >> 16);
        out[4 * i + 2] = (unsigned char)(c.h[i] >> 8);
        out[4 * i + 3] = (unsigned char)c.h[i];
    }
}

static int dd_vp_hexval(char c) {
    if (c >= '0' && c <= '9') return c - '0';
    if (c >= 'a' && c <= 'f') return c - 'a' + 10;
    if (c >= 'A' && c <= 'F') return c - 'A' + 10;
    return -1;
}

static bool dd_vp_sha256_hex_ok(const unsigned char *data, size_t len, const char *hex, size_t hexlen,
                                unsigned char out[32]) {
    if (hexlen != 64) {
        return false;
    }
    unsigned char want[32];
    for (int i = 0; i < 32; i++) {
        int hi = dd_vp_hexval(hex[2 * i]), lo = dd_vp_hexval(hex[2 * i + 1]);
        if (hi < 0 || lo < 0) {
            return false;
        }
        want[i] = (unsigned char)(hi << 4 | lo);
    }
    dd_vp_sha256(data, len, out);
    return memcmp(out, want, 32) == 0;
}

static bool dd_vp_write_all(int fd, const char *p, size_t len) {
    while (len) {
        ssize_t w = write(fd, p, len);
        if (w < 0 && errno == EINTR) {
            continue;
        }
        if (w <= 0) {
            return false;
        }
        p += w;
        len -= (size_t)w;
    }
    return true;
}

#ifndef F_ADD_SEALS /* old glibc headers (e.g. CentOS 7 build images) */
#define F_ADD_SEALS 1033
#define F_SEAL_SEAL 0x0001
#define F_SEAL_SHRINK 0x0002
#define F_SEAL_GROW 0x0004
#define F_SEAL_WRITE 0x0008
#endif

#ifndef __NR_memfd_create
#if defined(__x86_64__)
#define __NR_memfd_create 319
#elif defined(__aarch64__)
#define __NR_memfd_create 279
#endif
#endif

/* Write the library to an anonymous memfd and dlopen it through /proc/self/fd/N.
 *
 * The memfd is never closed: glibc matches dlopen() paths against the names of already
 * loaded objects, so if fd N were closed and reused for a later library, dlopen of the same
 * "/proc/self/fd/N" string would return the earlier library. Keeping the fd open makes every
 * path unique for the life of the process.
 *
 * Fallback (no memfd_create, or /proc unavailable): a private directory created by mkdtemp
 * (mode 0700) under $TMPDIR, /dev/shm, /tmp, /var/tmp — the first where dlopen succeeds
 * (a noexec mount makes dlopen fail with EPERM: try the next one). The file is written 0700
 * with O_EXCL, dlopened, then unlinked together with the directory (the mapping survives). */
static void *dd_vp_dlopen_bytes(const char *id, const char *bytes, size_t len) {
#ifdef __NR_memfd_create
    char name[DD_VP_NAME_MAX + 8];
    snprintf(name, sizeof name, "dd_vp_%s", id);
    /* MFD_CLOEXEC 1 | MFD_ALLOW_SEALING 2 | MFD_EXEC 0x10 (explicitly executable: with
     * vm.memfd_noexec=1 the default is a non-executable memfd); kernels before 6.3 reject
     * MFD_EXEC with EINVAL, retry without it */
    int fd = (int)syscall(__NR_memfd_create, name, 1 | 2 | 0x10);
    if (fd < 0 && errno == EINVAL) {
        fd = (int)syscall(__NR_memfd_create, name, 1 | 2);
    }
    if (fd >= 0) {
        /* seal before dlopen: the bytes whose sha256 was verified are exactly what gets
         * mapped (nobody can rewrite the file through /proc/<pid>/fd afterwards) */
        if (dd_vp_write_all(fd, bytes, len) &&
            fcntl(fd, F_ADD_SEALS, F_SEAL_SEAL | F_SEAL_SHRINK | F_SEAL_GROW | F_SEAL_WRITE) == 0) {
            char path[64];
            snprintf(path, sizeof path, "/proc/self/fd/%d", fd);
            void *h = dlopen(path, RTLD_NOW | RTLD_LOCAL);
            if (h) {
                return h; /* fd deliberately kept open (see above) */
            }
            dd_vp_set_error("dlopen(memfd): %s", dlerror());
        }
        close(fd);
    }
#endif
    const char *dirs[] = {getenv("TMPDIR"), "/dev/shm", "/tmp", "/var/tmp"};
    for (size_t i = 0; i < sizeof dirs / sizeof dirs[0]; i++) {
        if (!dirs[i] || !*dirs[i]) {
            continue;
        }
        char dir[PATH_MAX], file[PATH_MAX];
        if (snprintf(dir, sizeof dir, "%s/dd-vp-XXXXXX", dirs[i]) >= (int)sizeof dir || !mkdtemp(dir)) {
            continue;
        }
        snprintf(file, sizeof file, "%s/lib.so", dir);
        int ffd = open(file, O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC | O_NOFOLLOW, 0700);
        void *h = NULL;
        if (ffd >= 0) {
            bool ok = dd_vp_write_all(ffd, bytes, len);
            close(ffd);
            if (ok) {
                h = dlopen(file, RTLD_NOW | RTLD_LOCAL);
                if (!h) {
                    dd_vp_set_error("dlopen(%s): %s", file, dlerror());
                }
            }
            unlink(file);
        }
        rmdir(dir);
        if (h) {
            return h;
        }
    }
    return NULL;
}

/* --------------------------------------------------------------------------------------
 * GOT rerouting
 * ------------------------------------------------------------------------------------ */

#if UINTPTR_MAX > 0xffffffffu
#define DD_VP_R_TYPE ELF64_R_TYPE
#define DD_VP_R_SYM ELF64_R_SYM
#else
#define DD_VP_R_TYPE ELF32_R_TYPE
#define DD_VP_R_SYM ELF32_R_SYM
#endif

#if defined(__x86_64__)
#define DD_VP_R_JUMP_SLOT R_X86_64_JUMP_SLOT
#define DD_VP_R_GLOB_DAT R_X86_64_GLOB_DAT
#elif defined(__aarch64__)
#define DD_VP_R_JUMP_SLOT R_AARCH64_JUMP_SLOT
#define DD_VP_R_GLOB_DAT R_AARCH64_GLOB_DAT
#endif

typedef struct {
    char path[512];
    ElfW(Addr) base;
    const ElfW(Phdr) *phdr;
    ElfW(Half) phnum;
    bool is_main;
} dd_vp_module;

typedef struct {
    dd_vp_module *mods;
    size_t n, cap;
} dd_vp_module_list;

static int dd_vp_phdr_cb(struct dl_phdr_info *info, size_t size, void *data) {
    (void)size;
    dd_vp_module_list *l = data;
    if (l->n == l->cap) {
        size_t cap = l->cap ? l->cap * 2 : 64;
        dd_vp_module *m = realloc(l->mods, cap * sizeof *m);
        if (!m) {
            return 1;
        }
        l->mods = m;
        l->cap = cap;
    }
    dd_vp_module *m = &l->mods[l->n];
    const char *name = info->dlpi_name ? info->dlpi_name : "";
    m->is_main = l->n == 0 && name[0] == 0;
    if (m->is_main) {
        ssize_t r = readlink("/proc/self/exe", m->path, sizeof m->path - 1);
        m->path[r > 0 ? r : 0] = 0;
    } else if (snprintf(m->path, sizeof m->path, "%s", name) >= (int)sizeof m->path) {
        return 0; /* truncated name: cannot be matched or reopened reliably */
    }
    m->base = info->dlpi_addr;
    m->phdr = info->dlpi_phdr;
    m->phnum = info->dlpi_phnum;
    l->n++;
    return 0;
}

static bool dd_vp_in_module(const dd_vp_module *m, uintptr_t addr, size_t len) {
    for (ElfW(Half) i = 0; i < m->phnum; i++) {
        const ElfW(Phdr) *p = &m->phdr[i];
        if (p->p_type != PT_LOAD) {
            continue;
        }
        uintptr_t lo = m->base + p->p_vaddr, hi = lo + p->p_memsz;
        if (addr >= lo && addr + len <= hi && addr + len >= addr) {
            return true;
        }
    }
    return false;
}

/* d_ptr values: glibc relocates some dynamic entries in place (DT_STRTAB, DT_SYMTAB,
 * DT_RELA, DT_JMPREL, DT_VERSYM, ...) but not others (DT_VERNEED), and musl relocates none.
 * A value already inside the module's mapping is absolute; anything else is a vaddr. */
static uintptr_t dd_vp_dptr(const dd_vp_module *m, ElfW(Addr) v) {
    if (!v) {
        return 0;
    }
    return dd_vp_in_module(m, v, 1) ? v : m->base + v;
}

/* basename match against an `in_any_of` / `in_all_of` entry; when the entry has no
 * ".so.<ver>" suffix the module's version suffix is ignored (libfoo.so matches libfoo.so.2). */
static bool dd_vp_name_matches(const char *entry, const char *name) {
    if (!name || !*name) {
        return false;
    }
    const char *b = strrchr(name, '/');
    b = b ? b + 1 : name;
    if (strcmp(entry, b) == 0) {
        return true;
    }
    if (!strstr(entry, ".so.")) {
        const char *p = strstr(b, ".so.");
        if (p) {
            size_t len = (size_t)(p + 3 - b);
            if (strlen(entry) == len && memcmp(entry, b, len) == 0) {
                return true;
            }
        }
    }
    return false;
}

typedef struct {
    void **slots[DD_VP_MAX_SLOTS];
    bool jump[DD_VP_MAX_SLOTS]; /* JUMP_SLOT (may be lazily bound) vs GLOB_DAT (bound at load) */
    int nslots;
    const char *version; /* symbol version needed (GLIBC_2.2.5 ...) or NULL */
    uintptr_t self_def;  /* address of the module's own definition of the symbol, or 0 */
} dd_vp_scan;

static const char *dd_vp_sym_version(const ElfW(Half) *versym, const void *verneed, size_t verneednum,
                                     const char *strtab, size_t strsz, size_t symi) {
    if (!versym || !verneed) {
        return NULL;
    }
    ElfW(Half) v = versym[symi] & 0x7fff;
    if (v < 2) {
        return NULL;
    }
    const ElfW(Verneed) *vn = verneed;
    for (size_t i = 0; i < verneednum && i < 1024; i++) {
        const ElfW(Vernaux) *a = (const void *)((const char *)vn + vn->vn_aux);
        for (unsigned k = 0; k < vn->vn_cnt && k < 1024; k++) {
            if (a->vna_other == v) {
                return (!strsz || a->vna_name < strsz) ? strtab + a->vna_name : NULL;
            }
            if (!a->vna_next) {
                break;
            }
            a = (const void *)((const char *)a + a->vna_next);
        }
        if (!vn->vn_next) {
            break;
        }
        vn = (const void *)((const char *)vn + vn->vn_next);
    }
    return NULL;
}

static const ElfW(Dyn) *dd_vp_module_dynamic(const dd_vp_module *m) {
    for (ElfW(Half) i = 0; i < m->phnum; i++) {
        if (m->phdr[i].p_type == PT_DYNAMIC) {
            return (const ElfW(Dyn) *)(m->base + m->phdr[i].p_vaddr);
        }
    }
    return NULL;
}

/* DT_SONAME of module m, or NULL. Cheap (no relocation scan): used to match every loaded
 * module against a target's module list. */
static const char *dd_vp_module_soname(const dd_vp_module *m) {
    const ElfW(Dyn) *dyn = dd_vp_module_dynamic(m);
    uintptr_t strtab = 0;
    size_t strsz = 0, soname = (size_t)-1;
    for (size_t i = 0; dyn && dyn[i].d_tag != DT_NULL && i < 4096; i++) {
        switch (dyn[i].d_tag) {
            case DT_STRTAB: strtab = dd_vp_dptr(m, dyn[i].d_un.d_ptr); break;
            case DT_STRSZ: strsz = dyn[i].d_un.d_val; break;
            case DT_SONAME: soname = dyn[i].d_un.d_val; break;
        }
    }
    return strtab && soname != (size_t)-1 && (!strsz || soname < strsz) ? (const char *)strtab + soname : NULL;
}

/* Find the GOT slots (JUMP_SLOT and GLOB_DAT relocations) bound to `symbol` in module m. */
static void dd_vp_scan_module(const dd_vp_module *m, const char *symbol, dd_vp_scan *out) {
    memset(out, 0, sizeof *out);
#ifdef DD_VP_R_JUMP_SLOT
    const ElfW(Dyn) *dyn = dd_vp_module_dynamic(m);
    if (!dyn) {
        return;
    }
    uintptr_t strtab = 0, symtab = 0, rela = 0, jmprel = 0, versym = 0, verneed = 0;
    size_t strsz = 0, relasz = 0, pltrelsz = 0, verneednum = 0;
    ElfW(Sxword) pltrel = DT_RELA;
    for (size_t i = 0; dyn[i].d_tag != DT_NULL && i < 4096; i++) {
        switch (dyn[i].d_tag) {
            case DT_STRTAB: strtab = dd_vp_dptr(m, dyn[i].d_un.d_ptr); break;
            case DT_SYMTAB: symtab = dd_vp_dptr(m, dyn[i].d_un.d_ptr); break;
            case DT_STRSZ: strsz = dyn[i].d_un.d_val; break;
            case DT_RELA: rela = dd_vp_dptr(m, dyn[i].d_un.d_ptr); break;
            case DT_RELASZ: relasz = dyn[i].d_un.d_val; break;
            case DT_JMPREL: jmprel = dd_vp_dptr(m, dyn[i].d_un.d_ptr); break;
            case DT_PLTRELSZ: pltrelsz = dyn[i].d_un.d_val; break;
            case DT_PLTREL: pltrel = (ElfW(Sxword))dyn[i].d_un.d_val; break;
            case DT_VERSYM: versym = dd_vp_dptr(m, dyn[i].d_un.d_ptr); break;
            case DT_VERNEED: verneed = dd_vp_dptr(m, dyn[i].d_un.d_ptr); break;
            case DT_VERNEEDNUM: verneednum = dyn[i].d_un.d_val; break;
        }
    }
    if (!strtab || !symtab) {
        return;
    }
    struct {
        uintptr_t p;
        size_t sz;
    } tables[2] = {{pltrel == DT_RELA ? jmprel : 0, pltrelsz}, {rela, relasz}};
    for (int t = 0; t < 2; t++) {
        const ElfW(Rela) *r = (const ElfW(Rela) *)tables[t].p;
        size_t cnt = r ? tables[t].sz / sizeof(ElfW(Rela)) : 0;
        for (size_t i = 0; i < cnt; i++) {
            unsigned long type = DD_VP_R_TYPE(r[i].r_info);
            size_t symi = DD_VP_R_SYM(r[i].r_info);
            if ((type != DD_VP_R_JUMP_SLOT && type != DD_VP_R_GLOB_DAT) || symi == 0) {
                continue;
            }
            const ElfW(Sym) *s = &((const ElfW(Sym) *)symtab)[symi];
            if (strsz && s->st_name >= strsz) {
                continue;
            }
            if (strcmp((const char *)strtab + s->st_name, symbol) != 0) {
                continue;
            }
            uintptr_t slot = m->base + r[i].r_offset;
            /* the slot must be a naturally aligned pointer inside this module's mapping */
            if ((slot & (sizeof(void *) - 1)) || !dd_vp_in_module(m, slot, sizeof(void *))) {
                continue;
            }
            bool dup = false;
            for (int k = 0; k < out->nslots; k++) {
                dup |= out->slots[k] == (void **)slot;
            }
            if (s->st_shndx != SHN_UNDEF && s->st_value && ELF64_ST_TYPE(s->st_info) != STT_GNU_IFUNC) {
                out->self_def = m->base + s->st_value; /* exported and called through its GOT */
            }
            if (!dup && out->nslots < DD_VP_MAX_SLOTS) {
                out->jump[out->nslots] = type == DD_VP_R_JUMP_SLOT;
                out->slots[out->nslots++] = (void **)slot;
                if (!out->version) {
                    out->version = dd_vp_sym_version((const ElfW(Half) *)versym, (const void *)verneed, verneednum,
                                                     (const char *)strtab, strsz, symi);
                }
            }
        }
    }
#else
    (void)m;
    (void)symbol;
#endif
}

/* Current protection of the page holding addr, from /proc/self/maps (so it can be restored
 * exactly, whatever RELRO/PT_GNU_RELRO did to it). */
static bool dd_vp_page_prot(uintptr_t addr, int *prot) {
    FILE *f = fopen("/proc/self/maps", "re");
    if (!f) {
        return false;
    }
    char line[512];
    bool found = false, at_line_start = true;
    while (fgets(line, sizeof line, f)) {
        bool starts = at_line_start;
        at_line_start = strchr(line, '\n') != NULL; /* long paths split a line across reads */
        unsigned long lo, hi;
        char perms[5];
        if (starts && sscanf(line, "%lx-%lx %4s", &lo, &hi, perms) == 3 && addr >= lo && addr < hi) {
            *prot = (perms[0] == 'r' ? PROT_READ : 0) | (perms[1] == 'w' ? PROT_WRITE : 0) |
                    (perms[2] == 'x' ? PROT_EXEC : 0);
            found = true;
            break;
        }
    }
    fclose(f);
    return found;
}

#ifndef __NR_membarrier
#if defined(__x86_64__)
#define __NR_membarrier 324
#elif defined(__aarch64__)
#define __NR_membarrier 283
#endif
#endif

/* Process-wide barrier after a pointer swap: once it returns, every thread of the process
 * has executed a full memory barrier, so none can still act on a pre-swap view (the swap
 * is "installed" only after this). Best effort: PRIVATE_EXPEDITED (registered on first
 * use), else GLOBAL, else a local full fence. Called with dd_vp_mu held. */
static const char *dd_vp_barrier(void) {
#ifdef __NR_membarrier
    enum { QUERY = 0, GLOBAL = 1, PRIVATE_EXPEDITED = 8, REGISTER_PRIVATE_EXPEDITED = 16 };
    static long supported = -2;
    static bool registered;
    if (supported == -2) {
        supported = syscall(__NR_membarrier, QUERY, 0);
        if (supported > 0 && (supported & PRIVATE_EXPEDITED) && (supported & REGISTER_PRIVATE_EXPEDITED)) {
            registered = syscall(__NR_membarrier, REGISTER_PRIVATE_EXPEDITED, 0) == 0;
        }
    }
    if (registered && syscall(__NR_membarrier, PRIVATE_EXPEDITED, 0) == 0) {
        return "membarrier_private_expedited";
    }
    if (supported > 0 && (supported & GLOBAL) && syscall(__NR_membarrier, GLOBAL, 0) == 0) {
        return "membarrier_global";
    }
#endif
    __sync_synchronize();
    return "fence_only";
}

/* Write `val` into a GOT slot, expecting it to hold `expect`. Sequence:
 *   1. read the page protection (/proc/self/maps); if not writable (RELRO), mprotect it
 *      to prot|PROT_WRITE (other threads only read the page: keeping PROT_READ/EXEC bits
 *      means they never fault);
 *   2. compare-and-swap expect -> val, release ordering: the handler's published original
 *      pointer (stored before this) is visible to any thread that reads the new slot value.
 *      A naturally aligned pointer CAS is a single atomic store on x86_64 and aarch64, so a
 *      concurrent caller reads either the old or the new pointer, never a torn one. The CAS
 *      (rather than a plain store) catches a concurrent lazy-binding fixup by ld.so;
 *   3. restore the exact previous protection;
 * The caller issues the process-wide barrier after its batch of swaps.
 * Returns 1 swapped, 0 slot value changed under us (*expect updated), -1 error. */
static int dd_vp_swap_slot(void **slot, void **expect, void *val) {
    long ps = sysconf(_SC_PAGESIZE);
    if (ps <= 0) {
        ps = 4096;
    }
    uintptr_t page = (uintptr_t)slot & ~((uintptr_t)ps - 1);
    int prot;
    if (!dd_vp_page_prot((uintptr_t)slot, &prot)) {
        dd_vp_set_error("slot %p: page not mapped", (void *)slot);
        return -1;
    }
    bool changed = false;
    if (!(prot & PROT_WRITE)) {
        if (mprotect((void *)page, (size_t)ps, prot | PROT_WRITE) != 0) {
            dd_vp_set_error("mprotect(RW) failed: %s", strerror(errno));
            return -1;
        }
        changed = true;
    }
    bool ok = __atomic_compare_exchange_n(slot, expect, val, false, __ATOMIC_ACQ_REL, __ATOMIC_ACQUIRE);
    if (changed && mprotect((void *)page, (size_t)ps, prot) != 0) {
        /* cannot restore RELRO protection: the swap itself is done and valid */
        dd_vp_set_error("mprotect(restore) failed: %s", strerror(errno));
    }
    return ok ? 1 : 0;
}

/* The real function an unresolved (lazy) JUMP_SLOT will bind to. ld.so searches the global
 * scope then the module's local scope (itself and its dependencies), or the other way round
 * for a module loaded with RTLD_DEEPBIND (as PHP loads extensions), which cannot be told from
 * outside ld.so. So both are looked up, and when they disagree (duplicate definitions, e.g.
 * an LD_PRELOADed interposer or two versions of a library) the original is ambiguous: chaining
 * to the wrong one could call a function of another ABI, so the target fails instead. */
static void *dd_vp_lookup(void *handle, const char *sym, const char *version) {
    void *r = NULL;
#ifdef __GLIBC__
    if (version) {
        r = dlvsym(handle, sym, version);
    }
#else
    (void)version;
#endif
    return r ? r : dlsym(handle, sym);
}

/* Whether another installed got target of the same probe chains to a different original
 * (original(probe) is one pointer per probe). */
static bool dd_vp_probe_original_conflict(const dd_vp_got_target *t, void *orig) {
    for (int i = 0; i < dd_vp_ntargets; i++) {
        const dd_vp_got_target *o = &dd_vp_targets[i];
        if (o != t && o->lib == t->lib && o->probe == t->probe && o->state == DD_VP_T_INSTALLED && o->orig &&
            o->orig != orig) {
            return true;
        }
    }
    return false;
}

static void *dd_vp_resolve_symbol(void *module_handle, const char *sym, const char *version, bool *ambiguous) {
    void *global = dd_vp_lookup(RTLD_DEFAULT, sym, version);
    void *local = module_handle ? dd_vp_lookup(module_handle, sym, version) : NULL;
    *ambiguous = global && local && global != local;
    return *ambiguous ? NULL : global ? global : local;
}

/* Whether an installed target other than `except` holds slot (swapped, not restored). */
static bool dd_vp_slot_owned(void **slot, const dd_vp_got_target *except) {
    for (int i = 0; i < dd_vp_ntargets; i++) {
        const dd_vp_got_target *o = &dd_vp_targets[i];
        if (o == except || o->state != DD_VP_T_INSTALLED) {
            continue;
        }
        for (int s = 0; s < o->nslots; s++) {
            if (o->slots[s].slot == slot && !o->slots[s].restored) {
                return true;
            }
        }
    }
    return false;
}

/* Patch every slot found in module m for target t. Returns NULL on success or a failure
 * reason; on failure the slots patched by this call are rolled back by the caller.
 * *already: a slot already holds this handler (installed by an earlier call). */
static const char *dd_vp_patch_module(dd_vp_got_target *t, const dd_vp_module *m, const dd_vp_scan *sc,
                                      const char *symbol, bool *already) {
    dd_vp_lib *lib = &dd_vp_libs[t->lib];
    dd_vp_handler *h = &lib->handlers[t->handler];
    if (t->probe < 0) {
        return "failed:bad_probe_index"; /* the handler could not find its original */
    }
    /* pin the module: it must not be unloaded while its GOT points at us. The reference is
     * owned by the first slot recorded below (released at MSHUTDOWN), else dropped here. */
    void *mh = m->is_main ? dlopen(NULL, RTLD_LAZY) : dlopen(m->path, RTLD_LAZY | RTLD_NOLOAD);
    if (!mh) {
        return "failed:module_handle";
    }
    const char *fail = NULL;
    bool fenced = false, pin_owned = false;
    /* The symbol's address as this module's own lookup scope bound it, when one of its slots
     * is already bound: a GLOB_DAT (bound at load even under lazy binding; what -fno-plt call
     * sites go through) or a JUMP_SLOT already resolved. ld.so binds every reference of one
     * module to the same definition, so this is the exact original for its unbound lazy
     * JUMP_SLOTs too, whatever the module's scope order (RTLD_DEEPBIND included). Slots
     * holding one of our handlers are skipped. */
    void *bound = NULL;
    for (int i = 0; i < sc->nslots && !bound; i++) {
        void *v = __atomic_load_n(sc->slots[i], __ATOMIC_ACQUIRE);
        bool unbound = sc->jump[i] && dd_vp_in_module(m, (uintptr_t)v, 1) && (uintptr_t)v != sc->self_def;
        if (v && !unbound && v != h->fn && !dd_vp_slot_owned(sc->slots[i], t)) {
            bound = v;
        }
    }
    for (int i = 0; i < sc->nslots && !fail; i++) {
        void **slot = sc->slots[i];
        for (int attempt = 0;; attempt++) {
            /* (a) capture the original before the swap */
            void *cur = __atomic_load_n(slot, __ATOMIC_ACQUIRE);
            if (cur == h->fn) {
                *already = true;
                break;
            }
            /* Another installed probe of ours owns the slot: no stacking. A stacked handler
             * would chain through the lower one, so removing the lower one could not take
             * effect (nor restore the slot correctly) while the upper one is installed. */
            if (dd_vp_slot_owned(slot, t)) {
                fail = "failed:slot_in_use";
                break;
            }
            void *orig = cur;
            /* A JUMP_SLOT still pointing into this module, but not at the module's own
             * definition of the symbol, is not bound yet (it points at the PLT stub).
             * Chaining to the stub would re-run the resolver, which rewrites the slot:
             * chain to the function it would bind to instead: the module's already bound
             * value if it has one, else a lookup (refused when ambiguous). GLOB_DAT is bound
             * at load. */
            if (sc->jump[i] && dd_vp_in_module(m, (uintptr_t)cur, 1) && (uintptr_t)cur != sc->self_def) {
                bool ambiguous = false;
                orig = bound ? bound : dd_vp_resolve_symbol(mh, symbol, sc->version, &ambiguous);
                if (!orig || orig == h->fn) {
                    /* ambiguous: the global and the module's local scope resolve the symbol
                     * to different addresses and nothing tells which one this module binds */
                    fail = ambiguous ? "failed:originals_differ" : "failed:unresolved_original";
                    break;
                }
            }
            /* every matched module must resolve the symbol to the same address: the handler
             * gets one original(probe) */
            if (t->orig ? t->orig != orig : dd_vp_probe_original_conflict(t, orig)) {
                fail = "failed:originals_differ";
                break;
            }
            t->orig = orig;
            /* (b) publish original(probe) (release) before the handler becomes reachable, so
             * a thread entering the handler right after the swap finds it (all slots of the
             * probe share it: checked above). */
            dd_vp_publish_original(t->lib, t->probe, orig);
            if (t->nslots >= DD_VP_MAX_SLOTS) {
                fail = "failed:too_many_slots";
                break;
            }
            /* (d) process-wide barrier before the first swap: a thread reaching the handler
             * through the new slot value does not use an acquire load (a PLT jump is a plain
             * load + indirect branch), so on weakly ordered CPUs (aarch64) it could otherwise
             * read a stale original pointer */
            if (!fenced) {
                dd_vp_last_barrier = dd_vp_barrier();
                fenced = true;
            }
            /* (e) swap (see dd_vp_swap_slot for the mprotect / CAS / restore sequence) */
            void *expect = cur;
            int r = dd_vp_swap_slot(slot, &expect, h->fn);
            if (r < 0) {
                fail = "failed:mprotect";
                break;
            }
            if (r == 0) {
                if (attempt < 3) {
                    continue; /* ld.so fixed the slot up concurrently: recompute */
                }
                fail = "failed:slot_unstable";
                break;
            }
            dd_vp_slot *s = &t->slots[t->nslots++];
            memset(s, 0, sizeof *s);
            s->slot = slot;
            s->prev = cur;
            s->module_handle = pin_owned ? NULL : mh;
            pin_owned = true;
            snprintf(s->module, sizeof s->module, "%s", m->path);
            break;
        }
    }
    if (!pin_owned) {
        dlclose(mh);
    }
    return fail;
}

/* Install target t into every loaded module listed in t->in (also for an installed target:
 * picks up matching modules loaded since). Called with dd_vp_mu held. */
static const char *dd_vp_got_resolve(dd_vp_got_target *t) {
#ifndef DD_VP_R_JUMP_SLOT
    t->state = DD_VP_T_FAILED;
    snprintf(t->failure, sizeof t->failure, "failed:unsupported_arch");
    return "failed:unsupported_arch";
#else
    dd_vp_module_list l = {0};
    dl_iterate_phdr(dd_vp_phdr_cb, &l);
    bool already = false, suspended = false;
    bool listed_loaded[DD_VP_MAX_IN] = {0}; /* per `in_*` entry: a loaded module matches it */
    const char *fail = NULL;
    int base = t->nslots; /* slots of an earlier resolution: kept whatever happens here */
    t->npatched = t->nskipped = 0;
    for (size_t i = 0; i < l.n && !fail; i++) {
        dd_vp_module *m = &l.mods[i];
        /* file name or soname match (e.g. the file is libfoo.so.1.2.3, the entry libfoo.so.1) */
        const char *soname = dd_vp_module_soname(m);
        bool match = false;
        for (int k = 0; k < t->nin; k++) {
            if (dd_vp_name_matches(t->in[k], m->path) || (soname && dd_vp_name_matches(t->in[k], soname))) {
                listed_loaded[k] = match = true;
            }
        }
        if (!match) {
            continue;
        }
        /* slots of every alias (any_of) in this module; all must resolve to one original
         * (checked in dd_vp_patch_module across aliases and modules) */
        bool any_slot = false;
        for (int a = 0; a < t->nsyms && !fail; a++) {
            dd_vp_scan sc;
            dd_vp_scan_module(m, t->syms[a], &sc);
            if (!sc.nslots) {
                continue;
            }
            any_slot = true;
            if (!__atomic_load_n(&dd_vp_libs[t->lib].active, __ATOMIC_ACQUIRE)) {
                suspended = true; /* inactive patch: resolved, swapped by native_set_active() */
            } else {
                fail = dd_vp_patch_module(t, m, &sc, t->syms[a], &already);
            }
        }
        if (!fail) {
            /* without a slot (neither a JUMP_SLOT nor a GLOB_DAT for the symbol, for none of
             * its aliases): static, hidden, direct-bound or uncalled there; decided below */
            dd_vp_note_module(any_slot ? t->patched : t->skipped, any_slot ? &t->npatched : &t->nskipped, m->path);
        }
    }
    free(l.mods);
    if (!fail && t->nskipped) {
        bool all_loaded = true;
        for (int k = 0; k < t->nin; k++) {
            all_loaded = all_loaded && listed_loaded[k];
        }
        /* in_all_of: a loaded listed module without a slot fails the whole target. in_any_of:
         * skipped, unless no loaded listed module has a slot and every listed module is
         * loaded (definite: none can load later); with some not loaded yet it stays pending
         * (re-checked when modules load) */
        if (t->all || (!t->npatched && all_loaded)) {
            fail = "failed:symbol_not_in_got";
        }
    }
    if (!fail && suspended && !t->nslots && !already) {
        t->state = DD_VP_T_SUSPENDED;
        t->failure[0] = 0;
        return "installed";
    }
    if (fail && (strcmp(fail, "failed:originals_differ") == 0 || strcmp(fail, "failed:symbol_not_in_got") == 0)) {
        base = 0; /* the whole target fails: nothing stays patched in any module */
        already = false;
        t->orig = NULL;
        t->npatched = 0;
    }
    if (fail) {
        dd_vp_got_unpatch_from(t, base);
        for (int i = base; i < t->nslots; i++) {
            if (t->slots[i].module_handle) {
                dlclose(t->slots[i].module_handle);
            }
        }
        t->nslots = base;
        if (!base) {
            t->orig = NULL;
        }
        snprintf(t->failure, sizeof t->failure, "%s", fail);
        if (base || already) {
            return "installed"; /* still installed where it was; t->failure says what failed */
        }
        t->state = DD_VP_T_FAILED;
        return fail;
    }
    if (t->nslots > base) {
        /* all swaps of this target done: one process-wide barrier before "installed" */
        dd_vp_last_barrier = dd_vp_barrier();
        /* A thread that read a lazy slot's PLT-stub value just before our swap may still be
         * inside ld.so's _dl_fixup, which then stores the resolved function over our handler
         * (a plain store, not a CAS). After the barrier, re-swap any such slot. */
        void *fn = dd_vp_libs[t->lib].handlers[t->handler].fn;
        void *orig = dd_vp_lib_original(t->lib, (uint32_t)t->probe);
        bool again = false;
        for (int i = base; i < t->nslots; i++) {
            void *expect = orig;
            if (t->slots[i].prev != orig && dd_vp_swap_slot(t->slots[i].slot, &expect, fn) == 1) {
                again = true;
            }
        }
        if (again) {
            dd_vp_last_barrier = dd_vp_barrier();
        }
    }
    if (t->nslots || already) {
        t->state = DD_VP_T_INSTALLED;
        t->failure[0] = 0;
        return "installed";
    }
    /* no listed module loaded, or (in_any_of) only modules without a slot while others may
     * still load */
    t->state = DD_VP_T_PENDING;
    return "pending";
#endif
}

/* Record module path's basename in a target's patched / skipped list (deduplicated; names
 * past DD_VP_MAX_NOTED are dropped, truncated to DD_VP_IN_NAME_MAX - 1). */
static void dd_vp_note_module(char (*list)[DD_VP_IN_NAME_MAX], int *n, const char *path) {
    const char *b = strrchr(path, '/');
    b = b ? b + 1 : path;
    for (int i = 0; i < *n; i++) {
        if (strncmp(list[i], b, DD_VP_IN_NAME_MAX - 1) == 0) {
            return;
        }
    }
    if (*n < DD_VP_MAX_NOTED) {
        snprintf(list[(*n)++], DD_VP_IN_NAME_MAX, "%s", b);
    }
}

/* native_install()'s $modules: ['patched' => [...], 'skipped' => ['<module> (no_slot)', ...]]
 * as of t's last resolution. out: NULL (not passed), or the by-reference argument. */
static void dd_vp_got_modules(const dd_vp_got_target *t, zval *out) {
    if (!out) {
        return;
    }
    ZVAL_DEREF(out);
    zval_ptr_dtor(out);
    array_init(out);
    zval patched, skipped;
    array_init(&patched);
    array_init(&skipped);
    for (int i = 0; i < t->npatched; i++) {
        add_next_index_string(&patched, t->patched[i]);
    }
    for (int i = 0; i < t->nskipped; i++) {
        char buf[DD_VP_IN_NAME_MAX + 16];
        snprintf(buf, sizeof buf, "%s (no_slot)", t->skipped[i]);
        add_next_index_string(&skipped, buf);
    }
    add_assoc_zval(out, "patched", &patched);
    add_assoc_zval(out, "skipped", &skipped);
}

static unsigned long long dd_vp_dl_gen(void);

/* dd_vp_got_resolve, keeping dd_vp_npending in sync with the target's state change. While
 * no module was loaded or unloaded since the target's last resolution, that result stands:
 * the per-request re-install by the PHP engine and the RINIT retry of pending targets then
 * cost one dl_iterate_phdr step instead of a scan of the loaded modules. */
static const char *dd_vp_got_resolve_counted(dd_vp_got_target *t) {
    unsigned long long gen = dd_vp_dl_gen();
    if (gen && gen == t->gen && t->epoch == dd_vp_epoch && t->last) {
        return t->last;
    }
    bool was_pending = t->state == DD_VP_T_PENDING;
    const char *r = dd_vp_got_resolve(t);
    t->gen = gen;
    t->epoch = dd_vp_epoch;
    t->last = r;
    bool is_pending = t->state == DD_VP_T_PENDING;
    if (was_pending != is_pending) {
        __atomic_add_fetch(&dd_vp_npending, is_pending ? 1 : -1, __ATOMIC_RELEASE);
    }
    return r;
}

/* Restore every slot of t that still points at our handler (same mprotect discipline).
 * A slot rerouted again on top of ours (its value is no longer our handler) is left alone:
 * the later hook captured our handler as its original, and our library is never unloaded. */
static void dd_vp_got_unpatch(dd_vp_got_target *t) { dd_vp_got_unpatch_from(t, 0); }

static void dd_vp_got_unpatch_from(dd_vp_got_target *t, int from) {
    void *fn = dd_vp_libs[t->lib].handlers[t->handler].fn;
    bool any = false;
    for (int i = from; i < t->nslots; i++) {
        dd_vp_slot *s = &t->slots[i];
        if (s->restored) {
            continue;
        }
        void *expect = fn;
        if (dd_vp_swap_slot(s->slot, &expect, s->prev) == 1) {
            any = true;
        }
        s->restored = 1;
    }
    if (any) {
        /* after this, no thread enters the handler through these slots; threads already
         * inside it finish normally (code and original pointers stay valid forever) */
        dd_vp_last_barrier = dd_vp_barrier();
    }
}

/* dl_iterate_phdr generation: objects added + removed so far (0 if unknown). */
static int dd_vp_gen_cb(struct dl_phdr_info *info, size_t size, void *data) {
    *(unsigned long long *)data =
        size >= offsetof(struct dl_phdr_info, dlpi_subs) + sizeof info->dlpi_subs
            ? (unsigned long long)info->dlpi_adds + (unsigned long long)info->dlpi_subs
            : 0;
    return 1;
}

static unsigned long long dd_vp_dl_gen(void) {
    unsigned long long gen = 0;
    dl_iterate_phdr(dd_vp_gen_cb, &gen);
    return gen;
}

static int dd_vp_retry_pending_locked(void) {
    int installed = 0;
    for (int i = 0; i < dd_vp_ntargets; i++) {
        dd_vp_got_target *t = &dd_vp_targets[i];
        if (t->state != DD_VP_T_PENDING) {
            continue;
        }
        dd_vp_got_resolve_counted(t);
        installed += t->state == DD_VP_T_INSTALLED;
    }
    return installed;
}

#else /* !__linux__ : native handlers are unsupported; every function fails cleanly */

void ddtrace_vp_native_minit(void) {}
void ddtrace_vp_native_rinit(void) {}
void ddtrace_vp_native_set_phase(int phase) { (void)phase; }
void ddtrace_vp_native_rshutdown(void) {}
void ddtrace_vp_native_user_request_end(void) {}
void ddtrace_vp_native_deactivate(void) {}
void ddtrace_vp_native_mshutdown(void) {}

static ZEND_NAMED_FUNCTION(dd_vp_zif_native_load) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_install) { RETURN_STRING("failed:unsupported"); }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_mode) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_params) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_remove) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_report_sink) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_retry_pending) { RETURN_LONG(0); }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_drain) { RETURN_LONG(0); }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_phase) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_set_active) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_fire) { RETURN_LONG(0); }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_info) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_last_error) { RETURN_STRING("unsupported"); }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_test_dlopen) { RETURN_FALSE; }
static ZEND_NAMED_FUNCTION(dd_vp_zif_native_test_call) { RETURN_FALSE; }

#endif
