// Copyright 2024-Present Datadog, Inc. https://www.datadoghq.com/
// SPDX-License-Identifier: Apache-2.0

#include "span_stats.h"

#include <math.h>  // NAN
#include <php.h>
#include <stdbool.h>
#include <Zend/zend_exceptions.h>
#include <Zend/zend_smart_str.h>

#include <components-rs/datadog.h>
#include <components/log/log.h>

#include <ext/string_utils.h>
#include <ext/ffi_utils.h>
#include "configuration.h"
#include "ddtrace.h"
#include <ext/sidecar.h>
#include "span.h"
#include "span_tags_view.h"

ZEND_EXTERN_MODULE_GLOBALS(datadog);

// gRPC status-code meta keys in the same order as PHP_GRPC_KEY_COUNT / grpc_meta[] in stats.rs.
static const char *const GRPC_META_KEYS[] = {
    "rpc.grpc.status_code",
    "grpc.code",
    "rpc.grpc.status.code",
    "grpc.status.code",
};
static const size_t GRPC_META_KEY_LENS[] = {
    sizeof("rpc.grpc.status_code") - 1,
    sizeof("grpc.code") - 1,
    sizeof("rpc.grpc.status.code") - 1,
    sizeof("grpc.status.code") - 1,
};

// Maximum number of peer tags we collect per span (a hard cap to bound stack usage).
// This bounds matched tags on a single span, not the number of peer tag keys configured by the
// agent, which is larger and must be scanned in full.
#define DDTRACE_MAX_PEER_TAGS 32

#define DD_STATS_ADDITIONAL_TAGS_DEFAULT_CARDINALITY_LIMIT 100
#define DD_STATS_ADDITIONAL_TAGS_MAX_CARDINALITY_LIMIT 1000000

// The configuration last warned about, so that it is reported once and not with every span.
ZEND_TLS zend_ulong dd_stats_additional_tags_warned_keys;
// We want to only warn once about that.
ZEND_TLS zend_long dd_stats_additional_tags_warned_limit = DD_STATS_ADDITIONAL_TAGS_DEFAULT_CARDINALITY_LIMIT;

static int dd_zend_string_cmp(const zend_string *a, const zend_string *b) {
    return zend_binary_strcmp(ZSTR_VAL(a), ZSTR_LEN(a), ZSTR_VAL(b), ZSTR_LEN(b));
}

// The configuration can differ per request (e.g. per vhost) and change mid-request. Startup values
// are interned, so their keys are hashed already and shared read-only across threads; runtime
// values belong to the request.
static void dd_stats_additional_tags_from_config(ddtrace_stats_additional_tags *tags) {
    zend_array *configured = get_DD_TRACE_STATS_ADDITIONAL_TAGS();
    tags->count = 0;
    tags->cardinality_limit = DD_STATS_ADDITIONAL_TAGS_DEFAULT_CARDINALITY_LIMIT;
    if (!zend_hash_num_elements(configured)) {
        return;
    }

    zend_string *key;
    ZEND_HASH_FOREACH_STR_KEY(configured, key) {
        if (!key) {
            continue;
        }
        // Insert into the sorted keys, dropping whichever ends up past the maximum.
        size_t pos = tags->count;
        while (pos > 0 && dd_zend_string_cmp(key, tags->keys[pos - 1]) < 0) {
            pos--;
        }
        if (pos == ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS) {
            continue;
        }
        if (tags->count < ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS) {
            tags->count++;
        }
        for (size_t i = tags->count - 1; i > pos; i--) {
            tags->keys[i] = tags->keys[i - 1];
        }
        tags->keys[pos] = key;
    } ZEND_HASH_FOREACH_END();

    if (zend_hash_num_elements(configured) > ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS) {
        zend_ulong signature = 0;
        ZEND_HASH_FOREACH_STR_KEY(configured, key) {
            if (key) {
                signature += zend_string_hash_val(key);
            }
        } ZEND_HASH_FOREACH_END();
        if (signature != dd_stats_additional_tags_warned_keys) {
            dd_stats_additional_tags_warned_keys = signature;
            zend_string *last_kept = tags->keys[ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS - 1];
            smart_str dropped = {0};
            ZEND_HASH_FOREACH_STR_KEY(configured, key) {
                if (key && dd_zend_string_cmp(key, last_kept) > 0) {
                    if (dropped.s) {
                        smart_str_appends(&dropped, ", ");
                    }
                    smart_str_append(&dropped, key);
                }
            } ZEND_HASH_FOREACH_END();
            smart_str_0(&dropped);
            LOG(WARN, "DD_TRACE_STATS_ADDITIONAL_TAGS has %u keys, more than the maximum of %d; dropping: %s",
                zend_hash_num_elements(configured), ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS, ZSTR_VAL(dropped.s));
            smart_str_free(&dropped);
        }
    }

    zend_long limit = get_DD_TRACE_STATS_ADDITIONAL_TAGS_CARDINALITY_LIMIT();
    if (limit <= 0 || limit > DD_STATS_ADDITIONAL_TAGS_MAX_CARDINALITY_LIMIT) {
        if (limit != dd_stats_additional_tags_warned_limit) {
            dd_stats_additional_tags_warned_limit = limit;
            LOG(WARN, "DD_TRACE_STATS_ADDITIONAL_TAGS_CARDINALITY_LIMIT must be positive and smaller than a million, got " ZEND_LONG_FMT "; using the default of %d",
                limit, DD_STATS_ADDITIONAL_TAGS_DEFAULT_CARDINALITY_LIMIT);
        }
        limit = DD_STATS_ADDITIONAL_TAGS_DEFAULT_CARDINALITY_LIMIT;
    }
    tags->cardinality_limit = (uint32_t)limit;
}

static const ddtrace_stats_additional_tags *dd_stats_additional_tags(void) {
    ddtrace_stats_additional_tags *tags = &DDTRACE_G(stats_additional_tags);
    if (!tags->computed) {
        dd_stats_additional_tags_from_config(tags);
        tags->computed = true;
    }
    return tags;
}

bool ddtrace_alter_stats_additional_tags(zval *old_value, zval *new_value, zend_string *new_str) {
    UNUSED(old_value, new_value, new_str);
    DDTRACE_G(stats_additional_tags).computed = false;
    return true;
}

bool ddtrace_span_service_differs_from_parent(ddtrace_span_data *parent_span, zend_string *service) {
    // Compare with the nearest non-dropped ancestor, the parent the serializer emits.
    while (parent_span->parent && ddtrace_span_is_dropped(parent_span)) {
        parent_span = SPANDATA(parent_span->parent);
    }
    zval *parent_service = &parent_span->property_service;
    ZVAL_DEREF(parent_service);
    if (Z_TYPE_P(parent_service) <= IS_NULL || !service) {
        return (Z_TYPE_P(parent_service) > IS_NULL) != (service != NULL);
    }
    zend_string *parent = datadog_convert_to_str(parent_service);
    zval *mapped = zend_hash_find(get_DD_SERVICE_MAPPING(), parent);
    bool differs = !zend_string_equals(service, mapped ? Z_STR_P(mapped) : parent);
    zend_string_release(parent);
    return differs;
}

void ddtrace_precompute_span(ddtrace_span_data *span, ddtrace_span_precomputed *pre) {
    pre->attributes = ddtrace_property_array(&span->property_attributes);

    // Service: span property, then apply DD_SERVICE_MAPPING.
    pre->service = NULL;
    zval *prop_service = &span->property_service;
    ZVAL_DEREF(prop_service);
    if (Z_TYPE_P(prop_service) > IS_NULL) {
        pre->service = datadog_convert_to_str(prop_service);
        zval *mapped = zend_hash_find(get_DD_SERVICE_MAPPING(), pre->service);
        if (mapped) {
            zend_string_release(pre->service);
            pre->service = zend_string_copy(Z_STR_P(mapped));
        }
    }

    pre->name = NULL;
    zval *prop_name = &span->property_name;
    ZVAL_DEREF(prop_name);
    if (Z_TYPE_P(prop_name) > IS_NULL) {
        pre->name = datadog_convert_to_str(prop_name);
    }

    // Resource: span property, falling back to name.
    pre->resource = NULL;
    zval *prop_resource = &span->property_resource;
    ZVAL_DEREF(prop_resource);
    if (Z_TYPE_P(prop_resource) > IS_FALSE &&
        (Z_TYPE_P(prop_resource) != IS_STRING || Z_STRLEN_P(prop_resource) > 0)) {
        pre->resource = datadog_convert_to_str(prop_resource);
    }
    if (!pre->resource && pre->name) {
        pre->resource = zend_string_copy(pre->name);
    }

    pre->type = NULL;
    zval *prop_type = &span->property_type;
    ZVAL_DEREF(prop_type);
    if (Z_TYPE_P(prop_type) > IS_NULL) {
        pre->type = datadog_convert_to_str(prop_type);
    }

    pre->env = NULL;
    zval *prop_env = &span->property_env;
    ZVAL_DEREF(prop_env);
    if (Z_TYPE_P(prop_env) == IS_STRING && Z_STRLEN_P(prop_env) > 0) {
        pre->env = zend_string_copy(Z_STR_P(prop_env));
    }

    pre->version = NULL;
    zval *prop_version = &span->property_version;
    ZVAL_DEREF(prop_version);
    if (Z_TYPE_P(prop_version) == IS_STRING && Z_STRLEN_P(prop_version) > 0) {
        pre->version = zend_string_copy(Z_STR_P(prop_version));
    }

    ddtrace_precompute_span_error(span, pre);

    // Stats eligibility fields — fetched once here to avoid duplicate lookups in the two
    // call sites (ddtrace_span_concentrator_feed_cb and ddtrace_feed_span_to_concentrator).
    // A root's parent is its inferred span, if any, as the serializer emits it.
    ddtrace_span_data *parent = span->parent ? SPANDATA(span->parent)
        : span->std.ce == ddtrace_ce_root_span_data ? ddtrace_get_inferred_span(ROOTSPANDATA(&span->std)) : NULL;
    pre->has_top_level = parent ? ddtrace_span_service_differs_from_parent(parent, pre->service)
        : span->std.ce == ddtrace_ce_inferred_span_data || ddtrace_span_is_entrypoint_root(span) || (span->std.ce == ddtrace_ce_root_span_data && ROOTSPANDATA(&span->std)->parent_id == 0);
    zval *is_measured = zend_hash_str_find(pre->attributes, ZEND_STRL("_dd.measured"));
    pre->is_measured = is_measured && zval_get_double(is_measured) != 0.0;
    pre->is_partial_snapshot = false;
    pre->span_kind = zval_get_long(&span->property_span_kind);
}

void ddtrace_precompute_span_error(ddtrace_span_data *span, ddtrace_span_precomputed *pre) {
    // The chunk error scan must not separate arrays or release invalid property values:
    // those operations can run destructors before the span rings have been drained.
    zval *attributes = &span->property_attributes;
    ZVAL_DEREF(attributes);
    pre->attributes = Z_TYPE_P(attributes) == IS_ARRAY ? Z_ARR_P(attributes) : NULL;
    zval *exception_zv = &span->property_exception;
    pre->has_exception = Z_TYPE_P(exception_zv) == IS_OBJECT &&
                         instanceof_function(Z_OBJCE_P(exception_zv), zend_ce_throwable);
    pre->ignore_error = zend_is_true(&span->property_ignore_error);
}

bool dd_compute_span_is_error(const ddtrace_span_precomputed *pre) {
    if (pre->ignore_error) {
        return false;
    }
    if (pre->attributes && (zend_hash_str_find(pre->attributes, ZEND_STRL("error.message")) || zend_hash_str_find(pre->attributes, ZEND_STRL("error.type")))) {
        return true;
    }
    return pre->has_exception;
}

void ddtrace_free_span_precomputed(ddtrace_span_precomputed *pre) {
    if (pre->service) {
        zend_string_release(pre->service);
    }
    if (pre->name) {
        zend_string_release(pre->name);
    }
    if (pre->resource) {
        zend_string_release(pre->resource);
    }
    if (pre->type) {
        zend_string_release(pre->type);
    }
    if (pre->env) {
        zend_string_release(pre->env);
    }
    if (pre->version) {
        zend_string_release(pre->version);
    }
}

typedef struct {
    ddtrace_span_data *span; /* NULL for OTel-engine spans */
    const ddtrace_span_precomputed *pre;
    uint64_t start;
    uint64_t duration;
    bool is_error;
    bool is_trace_root;
    zend_string *origin;
    zend_string *component;
} ddtrace_concentrator_cb_data;

// Build the stats fields for a span (all except peer_tags).
// All CharSlice fields in the returned struct borrow from PHP memory valid for this call.
// peer_tags_count = 0 and peer_tags = NULL in the returned struct; fill them in separately.
// span_kind_slice is passed in to avoid recomputing it when the caller already has it (e.g.
// for the eligibility check that precedes this call).
static ddog_PhpSpanStats ddtrace_build_span_stats_core(
    const ddtrace_concentrator_cb_data *data, ddog_CharSlice span_kind_slice
) {
    const ddtrace_span_precomputed *pre = data->pre;
    ddog_CharSlice service_slice  = dd_zend_string_to_CharSlice(pre->service);
    ddog_CharSlice name_slice     = dd_zend_string_to_CharSlice(pre->name);
    ddog_CharSlice resource_slice = dd_zend_string_to_CharSlice(pre->resource);
    ddog_CharSlice type_slice     = dd_zend_string_to_CharSlice(pre->type);

    // HTTP and gRPC fields only appear on service entry spans, which are always stats-eligible.
    // They are fetched here (after the eligibility check) rather than in ddtrace_precompute_span.
    // Attributes may hold references (by-ref uses of $attributes or the $meta/$metrics views): read through them.
    zval *http_status_str_zv = pre->attributes ? zend_hash_str_find_deref(pre->attributes, ZEND_STRL("http.status_code")) : NULL;
    ddog_CharSlice http_status_str_slice = http_status_str_zv && Z_TYPE_P(http_status_str_zv) == IS_STRING
        ? dd_zend_string_to_CharSlice(Z_STR_P(http_status_str_zv))
        : DDOG_CHARSLICE_C("");

    zval *http_method_zv = pre->attributes ? zend_hash_str_find_deref(pre->attributes, ZEND_STRL("http.method")) : NULL;
    ddog_CharSlice http_method_slice = http_method_zv && Z_TYPE_P(http_method_zv) == IS_STRING
        ? dd_zend_string_to_CharSlice(Z_STR_P(http_method_zv))
        : DDOG_CHARSLICE_C("");

    zval *http_endpoint_zv = pre->attributes ? zend_hash_str_find_deref(pre->attributes, ZEND_STRL("http.endpoint")) : NULL;
    ddog_CharSlice http_endpoint_slice = http_endpoint_zv && Z_TYPE_P(http_endpoint_zv) == IS_STRING
        ? dd_zend_string_to_CharSlice(Z_STR_P(http_endpoint_zv))
        : DDOG_CHARSLICE_C("");

    zval *http_route_zv = pre->attributes ? zend_hash_str_find_deref(pre->attributes, ZEND_STRL("http.route")) : NULL;
    ddog_CharSlice http_route_slice = http_route_zv && Z_TYPE_P(http_route_zv) == IS_STRING
        ? dd_zend_string_to_CharSlice(Z_STR_P(http_route_zv))
        : DDOG_CHARSLICE_C("");

    ddog_CharSlice origin_slice = data->origin && ZSTR_LEN(data->origin) > 0
        ? dd_zend_string_to_CharSlice(data->origin)
        : DDOG_CHARSLICE_C("");

    zval *service_source_zv = pre->attributes ? zend_hash_str_find_deref(pre->attributes, ZEND_STRL("_dd.svc_src")) : NULL;
    ddog_CharSlice service_source_slice = service_source_zv && Z_TYPE_P(service_source_zv) == IS_STRING
        ? dd_zend_string_to_CharSlice(Z_STR_P(service_source_zv))
        : DDOG_CHARSLICE_C("");

    ddog_CharSlice grpc_meta[ddog_PHP_GRPC_KEY_COUNT];
    double         grpc_metrics[ddog_PHP_GRPC_KEY_COUNT];
    for (int i = 0; i < ddog_PHP_GRPC_KEY_COUNT; i++) {
        grpc_meta[i]    = DDOG_CHARSLICE_C("");
        grpc_metrics[i] = NAN;
        // A string tag lands in the meta slot, a number in the metrics slot.
        zval *ga = pre->attributes ? zend_hash_str_find_deref(pre->attributes, GRPC_META_KEYS[i], GRPC_META_KEY_LENS[i]) : NULL;
        if (ga && Z_TYPE_P(ga) == IS_STRING) {
            grpc_meta[i] = dd_zend_string_to_CharSlice(Z_STR_P(ga));
        } else if (ga) {
            grpc_metrics[i] = zval_get_double(ga);
        }
    }

    ddog_PhpSpanStats stats = {
        .service  = service_slice,
        .resource = resource_slice,
        .name     = name_slice,
        .type     = type_slice,

        .start    = (int64_t)data->start,
        .duration = (int64_t)data->duration,

        .is_error            = data->is_error,
        .is_trace_root       = data->is_trace_root,
        .is_measured         = pre->is_measured,
        .has_top_level       = pre->has_top_level,
        .is_partial_snapshot = pre->is_partial_snapshot,

        .span_kind        = span_kind_slice,
        .http_status_code = http_status_str_slice,
        .http_method      = http_method_slice,
        .http_endpoint    = http_endpoint_slice,
        .http_route       = http_route_slice,
        .origin           = origin_slice,
        .service_source   = service_source_slice,

        .grpc_meta    = {grpc_meta[0], grpc_meta[1], grpc_meta[2], grpc_meta[3]},
        .grpc_metrics = {grpc_metrics[0], grpc_metrics[1], grpc_metrics[2], grpc_metrics[3]},

        .peer_tags_count = 0,
        .peer_tags       = NULL,
    };
    return stats;
}

static bool ddtrace_read_additional_tag(const ddtrace_concentrator_cb_data *data, zend_string *key, zval *out) {
    if (data->span) {
        return ddtrace_span_read_tag(data->span, key, out);
    }
    if (zend_string_equals_literal(key, "component") && data->component && ZSTR_LEN(data->component) > 0) {
        ZVAL_STR_COPY(out, data->component);
        return true;
    }
    if (zend_string_equals_literal(key, "span.kind")) {
        const char *sk = ddtrace_span_kind_str(data->pre->span_kind);
        if (sk) {
            ZVAL_STRING(out, sk);
            return true;
        }
    }
    if (zend_string_equals_literal(key, "env") && data->pre->env && ZSTR_LEN(data->pre->env) > 0) {
        ZVAL_STR_COPY(out, data->pre->env);
        return true;
    }
    if (zend_string_equals_literal(key, "version") && data->pre->version && ZSTR_LEN(data->pre->version) > 0) {
        ZVAL_STR_COPY(out, data->pre->version);
        return true;
    }
    if (data->pre->attributes) {
        zval *val = zend_hash_find_deref(data->pre->attributes, key);
        if (val) {
            ZVAL_COPY(out, val);
            return true;
        }
    }
    return false;
}

static ddog_OwnedShmSpanInput *ddtrace_span_concentrator_feed_cb(const ddog_SpanConcentrator *c, void *data_ptr) {
    ddtrace_concentrator_cb_data *data = data_ptr;
    const ddtrace_span_precomputed *pre = data->pre;

    // No ternary here: MSVC 2017 (PHP 7.x on Windows) dropped its NULL branch and ran strlen(NULL).
    const char *span_kind = ddtrace_span_kind_str(pre->span_kind);
    if (!span_kind) {
        span_kind = "";
    }
    ddog_CharSlice span_kind_slice = { .ptr = span_kind, .len = strlen(span_kind) };

    if (!ddog_span_concentrator_is_eligible(c, pre->has_top_level, pre->is_measured, span_kind_slice, pre->is_partial_snapshot)) {
        return NULL;
    }

    ddog_PhpSpanStats stats = ddtrace_build_span_stats_core(data, span_kind_slice);

    // Peer tag extraction rules by span kind (spec: Peer Tags in Aggregation):
    //   client/producer/consumer → all configured peer tag keys
    //   server                   → no peer tags
    //   internal / no span.kind  → only _dd.base_service if a service override is present
    ddog_PhpPeerTag peer_tags[DDTRACE_MAX_PEER_TAGS];
    size_t actual_peer_tags = 0;

    if (pre->attributes && (pre->span_kind == DDTRACE_SPAN_KIND_CLIENT || pre->span_kind == DDTRACE_SPAN_KIND_PRODUCER || pre->span_kind == DDTRACE_SPAN_KIND_CONSUMER)) {
        size_t peer_tag_keys_count = 0;
        const ddog_CharSlice *peer_tag_keys = ddog_span_concentrator_peer_tag_keys(c, &peer_tag_keys_count);
        if (peer_tag_keys_count > 0 && peer_tag_keys) {
            for (size_t i = 0; i < peer_tag_keys_count && actual_peer_tags < DDTRACE_MAX_PEER_TAGS; i++) {
                const ddog_CharSlice *k = &peer_tag_keys[i];
                zval *val = zend_hash_str_find_deref(pre->attributes, k->ptr, k->len);
                if (val && Z_TYPE_P(val) == IS_STRING) {
                    peer_tags[actual_peer_tags].key   = *k;
                    peer_tags[actual_peer_tags].value = dd_zend_string_to_CharSlice(Z_STR_P(val));
                    actual_peer_tags++;
                }
            }
        }
    } else if (pre->attributes && pre->span_kind != DDTRACE_SPAN_KIND_SERVER) {
        // internal or no span.kind: use _dd.base_service only if it marks a service override
        static const ddog_CharSlice BASE_SERVICE_KEY = DDOG_CHARSLICE_C_BARE("_dd.base_service");
        zval *base_svc_zv = zend_hash_str_find_deref(pre->attributes, ZEND_STRL("_dd.base_service"));
        if (base_svc_zv && Z_TYPE_P(base_svc_zv) == IS_STRING) {
            peer_tags[0].key   = BASE_SERVICE_KEY;
            peer_tags[0].value = dd_zend_string_to_CharSlice(Z_STR_P(base_svc_zv));
            actual_peer_tags   = 1;
        }
    }
    // "server" spans have no special handling
    stats.peer_tags_count = actual_peer_tags;
    stats.peer_tags = actual_peer_tags > 0 ? peer_tags : NULL;

    // Additional metric tags: the configured keys present in the $meta view (incl. aliased properties
    // like component and span.kind), stringified. Arrays and objects have no scalar value of the key itself.
    const ddtrace_stats_additional_tags *configured = dd_stats_additional_tags();
    ddog_PhpPeerTag additional_tags[ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS];
    zend_string *additional_tag_values[ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS];
    size_t actual_additional_tags = 0;
    for (uint32_t i = 0; i < configured->count; i++) {
        zval tmp;
        if (!ddtrace_read_additional_tag(data, configured->keys[i], &tmp)) {
            continue;
        }
        if (Z_TYPE(tmp) <= IS_NULL || Z_TYPE(tmp) == IS_LONG || Z_TYPE(tmp) == IS_DOUBLE || Z_TYPE(tmp) == IS_ARRAY || Z_TYPE(tmp) == IS_OBJECT) {
            zval_ptr_dtor(&tmp);
            continue;
        }
        zend_string *str = datadog_convert_to_str(&tmp);
        zval_ptr_dtor(&tmp);
        additional_tag_values[actual_additional_tags] = str;
        additional_tags[actual_additional_tags].key   = dd_zend_string_to_CharSlice(configured->keys[i]);
        additional_tags[actual_additional_tags].value = dd_zend_string_to_CharSlice(str);
        actual_additional_tags++;
    }
    stats.additional_tags_count = actual_additional_tags;
    stats.additional_tags = actual_additional_tags > 0 ? additional_tags : NULL;
    stats.additional_tags_cardinality_limit = configured->cardinality_limit;

    // The tags are copied into SHM, or into the returned span for IPC.
    ddog_OwnedShmSpanInput *owned_span = ddog_span_concentrator_add_php_span(c, &stats);
    for (size_t i = 0; i < actual_additional_tags; i++) {
        zend_string_release(additional_tag_values[i]);
    }
    return owned_span;
}

void ddtrace_feed_span_to_concentrator(ddtrace_span_data *span, const ddtrace_span_precomputed *pre) {
    // Client-side stats require the sidecar trace sender and APM tracing.
    if (!get_global_DD_TRACE_SIDECAR_TRACE_SENDER() || !get_global_DD_APM_TRACING_ENABLED()) {
        return;
    }

    ddog_CharSlice env_slice = dd_zend_string_to_CharSlice(pre->env);
    // versions can change per service, always look at root span
    zend_string *version_zstr;
    zval *root_version_zv = &span->root->property_version;
    ZVAL_DEREF(root_version_zv);
    if (Z_TYPE_P(root_version_zv) == IS_STRING && ZSTR_LEN(Z_STR_P(root_version_zv)) > 0) {
        version_zstr = Z_STR_P(root_version_zv);
    } else {
        version_zstr = get_DD_VERSION();
    }
    ddog_CharSlice version_slice = dd_zend_string_to_CharSlice(version_zstr);
    // Use the process-level DD_SERVICE as the concentrator key so all spans from this PHP
    // process share one SHM concentrator regardless of per-request service overrides.
    ddog_CharSlice service_slice = dd_zend_string_to_CharSlice(get_global_DD_SERVICE());

    bool is_root_span = span->std.ce == ddtrace_ce_root_span_data;
    bool is_trace_root = span->root->parent_id == 0
        && (span->std.ce == ddtrace_ce_inferred_span_data
            || (is_root_span && !ddtrace_get_inferred_span(span->root)));

    zval *origin_zv = &span->root->property_origin;
    ZVAL_DEREF(origin_zv);
    zend_string *origin = (Z_TYPE_P(origin_zv) == IS_STRING && ZSTR_LEN(Z_STR_P(origin_zv)) > 0)
        ? Z_STR_P(origin_zv)
        : NULL;

    ddtrace_concentrator_cb_data data = {
        .span = span,
        .pre = pre,
        .start = span->start,
        .duration = span->duration,
        .is_error = dd_compute_span_is_error(pre),
        .is_trace_root = is_trace_root,
        .origin = origin,
        .component = NULL,
    };
    ddog_span_concentrator_with(DATADOG_G(sidecar), env_slice, version_slice, service_slice,
                               ddtrace_span_concentrator_feed_cb, &data);
}

void ddtrace_feed_otel_span_to_concentrator(const ddtrace_otel_stats_input *input) {
    if (!get_global_DD_TRACE_SIDECAR_TRACE_SENDER() || !get_global_DD_APM_TRACING_ENABLED() || !DATADOG_G(sidecar)) {
        return;
    }

    ddog_CharSlice env_slice = dd_zend_string_to_CharSlice(input->pre->env);
    zend_string *version_zstr = (input->root_version && ZSTR_LEN(input->root_version) > 0)
        ? input->root_version
        : get_DD_VERSION();
    ddog_CharSlice version_slice = dd_zend_string_to_CharSlice(version_zstr);
    ddog_CharSlice service_slice = dd_zend_string_to_CharSlice(get_global_DD_SERVICE());

    ddtrace_concentrator_cb_data data = {
        .span = NULL,
        .pre = input->pre,
        .start = input->start,
        .duration = input->duration,
        .is_error = input->is_error,
        .is_trace_root = input->is_trace_root,
        .origin = input->origin,
        .component = input->component,
    };
    ddog_span_concentrator_with(DATADOG_G(sidecar), env_slice, version_slice, service_slice,
                               ddtrace_span_concentrator_feed_cb, &data);
}
