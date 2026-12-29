#ifndef DDTRACE_AUTO_FLUSH_H
#define DDTRACE_AUTO_FLUSH_H

#include <ext/compatibility.h>
#include <ext/datadog_export.h>
#include <php.h>
#include <stdbool.h>

struct ddog_TracerPayloadBytes;

zend_result ddtrace_send_v1_builder(struct ddog_TracerPayloadBytes *builder);
zend_result ddtrace_flush_tracer(bool force_on_startup, bool collect_cycles, bool fast_shutdown);

// This function is exported and used by appsec
void ddtrace_close_all_spans_and_flush(void);

#endif  // DDTRACE_AUTO_FLUSH_H
