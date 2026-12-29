#ifndef DD_SERIALIZER_H
#define DD_SERIALIZER_H
#include "components-rs/common.h"
#include "span.h"


// Returns the span's V1 builder node, or NULL when the span was dropped.
ddog_SpanBytes *ddtrace_serialize_span_to_rust_span(ddtrace_span_data *span, ddtrace_serialize_ctx *ctx, bool p0_trace, bool keep_error_chunk);
bool ddtrace_span_has_error(ddtrace_span_data *span);
zval dd_serialize_rust_to_zval(struct ddog_TracerPayloadBytes *builder);

// String span attribute setters shared with exception_serialize.c.
void dd_span_attr_str(ddog_SpanBytes *span, const char *key, const char *val);
void dd_span_attr_zstr(ddog_SpanBytes *span, const char *key, zend_string *val);

// Normalizes a value written through SpanData::$meta (strings) or $metrics (doubles) into `dst`.
void ddtrace_normalize_tag_value(zval *dst, zval *value, bool metric);

void ddtrace_save_active_error_to_metadata(void);
void ddtrace_set_global_span_properties(ddtrace_span_data *span);
void ddtrace_set_root_span_properties(ddtrace_root_span_data *span);
void ddtrace_update_root_id_properties(ddtrace_root_span_data *span);
// Builds the http.url value from a $_SERVER-like array, with the query string
// filtered/obfuscated. Returns an empty string if the URL can't be determined.
zend_string *ddtrace_build_req_url(zend_array *_server);
// The runtime id as a 36-char string (the root span's runtime-id tag).
zend_string *ddtrace_formatted_runtime_id(bool persistent);
void ddtrace_inherit_span_properties(ddtrace_span_data *span, ddtrace_span_data *parent);
zend_string *datadog_default_service_name(void);
zend_string *ddtrace_active_service_name(void);

void ddtrace_initialize_span_sampling_limiter(void);
void ddtrace_shutdown_span_sampling_limiter(void);

void ddtrace_serializer_startup(void);

// Single-call OTel-SDK engine chunk exporter: encodes into the native V1 builder,
// feeds the client-side stats concentrator, and optionally sends and/or returns the V1 view.
void ddtrace_export_otel_chunk(zval *return_value, zend_array *chunk_arr, bool send, bool return_view);

#endif  // DD_SERIALIZER_H
