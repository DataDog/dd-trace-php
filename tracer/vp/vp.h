#ifndef DD_VP_H
#define DD_VP_H
/* Virtual patches prototype: C glue. See mitigation-analysis/patch-model/operationalization/DESIGN.md
 *
 * PHP API (namespace DDTrace\VirtualPatches), registered by vp.c from the tables below:
 *   vp_internal.c   : wrap_internal(), unwrap_internal()
 *   vp_engine_hooks.c: engine_hook(), engine_unhook_all()
 *   vp_native.c     : native_*()
 *   vp_ini.c        : ini_set_internal(), ini_restore_all()
 * Lifecycle: every component implements minit/rinit/rshutdown/mshutdown; ddtrace_vp_deactivate()
 * runs from the tracer's zend_extension deactivate hook (ext/datadog.c), after every module's
 * RSHUTDOWN and before SAPI deactivation. */
#include <php.h>
#include <stdbool.h>

extern const zend_function_entry ddtrace_vp_internal_functions[];
extern const zend_function_entry ddtrace_vp_engine_hooks_functions[];
extern const zend_function_entry ddtrace_vp_native_functions[];
extern const zend_function_entry ddtrace_vp_ini_functions[];

void ddtrace_vp_minit(void);
void ddtrace_vp_rinit(void);
void ddtrace_vp_rshutdown(void);
void ddtrace_vp_deactivate(void);
void ddtrace_vp_mshutdown(void);

void ddtrace_vp_internal_minit(void);
void ddtrace_vp_internal_rinit(void);
void ddtrace_vp_internal_rshutdown(void);
void ddtrace_vp_internal_mshutdown(void);

void ddtrace_vp_engine_hooks_minit(void);
void ddtrace_vp_engine_hooks_arm_upload_progress(void (*early_boot)(void));  /* MINIT, see vp_engine_hooks.c */
void ddtrace_vp_engine_hooks_rinit(void);
void ddtrace_vp_engine_hooks_rshutdown(void);
void ddtrace_vp_engine_hooks_mshutdown(void);

void ddtrace_vp_native_minit(void);
void ddtrace_vp_native_rinit(void);  /* request phase STARTING */
void ddtrace_vp_native_set_phase(int phase);  /* 0 none, 1 starting, 2 active, 3 ending */
void ddtrace_vp_native_rshutdown(void);  /* user_request_end outside worker mode; releases the sink */
void ddtrace_vp_native_user_request_end(void);  /* worker mode: end of a user request */
void ddtrace_vp_native_deactivate(void);  /* runs native request_shutdown handlers */
void ddtrace_vp_native_mshutdown(void);

void ddtrace_vp_ini_minit(void);
void ddtrace_vp_ini_rinit(void);       /* drops leftovers of a skipped deactivate, keeps pre-RINIT sets */
void ddtrace_vp_ini_deactivate(void);  /* request end (after native request_shutdown handlers) */
void ddtrace_vp_ini_mshutdown(void);
/* setIni for native handlers (vp_native.c applies the mode); on a PHP request thread only */
bool ddtrace_vp_ini_set(const char *name, size_t name_len, const char *value, size_t value_len, bool pin);

#endif
