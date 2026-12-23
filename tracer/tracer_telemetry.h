#ifndef DD_TRACER_TELEMETRY_H
#define DD_TRACER_TELEMETRY_H

#include <ext/telemetry.h>
#include "ddtrace.h"

void ddtrace_telemetry_first_init(void);
void ddtrace_telemetry_rinit(void);
void ddtrace_telemetry_rshutdown(void);
void ddtrace_integration_error_telemetryf(ddog_Log source, const char *format, ...);
void ddtrace_telemetry_notify_integration(const char *name, size_t name_len);
void ddtrace_telemetry_notify_integration_version(const char *name, size_t name_len, const char *version, size_t version_len);

enum { DDTRACE_CONTEXT_STYLE_DATADOG, DDTRACE_CONTEXT_STYLE_TRACECONTEXT };
enum { DDTRACE_CONTEXT_EXTRACTED, DDTRACE_CONTEXT_MISSING, DDTRACE_CONTEXT_MALFORMED, DDTRACE_CONTEXT_MISMATCH };

void ddtrace_telemetry_inc_spans_created(ddtrace_span_data *span);
// Fixed request-local counters only; no logging, allocation, or sidecar calls.
void ddtrace_telemetry_count_ffe_rejection(ddog_FfeSubmissionStatus status);
// Called by the background sender thread (coms.c) to accumulate metrics atomically.
// Never touches the sidecar; the request thread flushes via ddtrace_telemetry_flush_bgs_metrics_if_due().
void ddtrace_telemetry_send_trace_api_metrics(trace_api_metrics metrics);
// Called from datadog_telemetry_finalize() to flush accumulated BGS metrics through
// the current thread's sidecar connection, at most once per flush interval.
void ddtrace_telemetry_flush_bgs_metrics_if_due(zend_datadog_globals *datadog_globals);
// Force-flush accumulated BGS metrics regardless of the time gate. Call once per process from
// MSHUTDOWN, while the main thread's sidecar connection still exists.
void ddtrace_telemetry_flush_bgs_metrics_final(void);

#endif // DD_TRACER_TELEMETRY_H
