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

// Above this attribute count, probe attributes by key instead of scanning the array linearly.
#define DDTRACE_ATTR_SCAN_THRESHOLD 32
// Above this attribute count, probe peer_tag_keys in the hash table rather than scanning peer_tag_keys per attribute.
#define DDTRACE_PEER_TAG_SCAN_THRESHOLD 16

#define DD_STR_EQ(ptr, len, lit) \
    ((len) == sizeof(lit) - 1 && memcmp((ptr), (lit), sizeof(lit) - 1) == 0)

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
    zval *is_measured = zend_hash_num_elements(pre->attributes) > 0
        ? zend_hash_str_find(pre->attributes, ZEND_STRL("_dd.measured"))
        : NULL;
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
    if (pre->attributes && zend_hash_num_elements(pre->attributes) > 0 &&
        (zend_hash_str_find(pre->attributes, ZEND_STRL("error.message")) ||
         zend_hash_str_find(pre->attributes, ZEND_STRL("error.type")))) {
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
    ddtrace_span_data *span;
    const ddtrace_span_precomputed *pre;
} ddtrace_concentrator_cb_data;

static inline void ddtrace_peer_tag_insert_sorted(
    ddog_PhpPeerTag *peer_tags,
    size_t *matched_idx,
    size_t *actual_peer_tags,
    size_t key_index,
    ddog_CharSlice key,
    ddog_CharSlice value
) {
    size_t pos = *actual_peer_tags;
    if (pos == DDTRACE_MAX_PEER_TAGS) {
        if (key_index >= matched_idx[DDTRACE_MAX_PEER_TAGS - 1]) {
            return;
        }
        pos = DDTRACE_MAX_PEER_TAGS - 1;
    } else {
        (*actual_peer_tags)++;
    }
    while (pos > 0 && matched_idx[pos - 1] > key_index) {
        matched_idx[pos] = matched_idx[pos - 1];
        peer_tags[pos]   = peer_tags[pos - 1];
        pos--;
    }
    matched_idx[pos]     = key_index;
    peer_tags[pos].key   = key;
    peer_tags[pos].value = value;
}

// Single-pass scan over pre->attributes for typical spans (<= DDTRACE_ATTR_SCAN_THRESHOLD entries).
// Extracts error, HTTP, gRPC, _dd.svc_src, and peer tags in one sequential walk, preserving
// peer_tag_keys ordering and DDTRACE_MAX_PEER_TAGS truncation.
static size_t ddtrace_extract_stats_attributes_scan(
    const ddtrace_span_precomputed *pre,
    const ddog_CharSlice *peer_tag_keys,
    size_t peer_tag_keys_count,
    bool want_base_service,
    ddog_PhpSpanStats *stats,
    ddog_PhpPeerTag *peer_tags
) {
    static const ddog_CharSlice BASE_SERVICE_KEY = DDOG_CHARSLICE_C_BARE("_dd.base_service");

    bool has_error_tag = false;
    size_t actual_peer_tags = 0;
    size_t matched_idx[DDTRACE_MAX_PEER_TAGS];

    zend_string *key;
    zval *val;
    ZEND_HASH_FOREACH_STR_KEY_VAL_IND(pre->attributes, key, val) {
        if (!key) {
            continue;
        }
        const char *kptr = ZSTR_VAL(key);
        size_t klen = ZSTR_LEN(key);
        zval *dval = val;
        ZVAL_DEREF(dval);

        if (klen > 0) {
            switch (kptr[0]) {
                case 'e':
                    if (!has_error_tag &&
                        (DD_STR_EQ(kptr, klen, "error.message") || DD_STR_EQ(kptr, klen, "error.type"))) {
                        has_error_tag = true;
                    }
                    break;
                case 'h':
                    if (Z_TYPE_P(dval) == IS_STRING) {
                        if (DD_STR_EQ(kptr, klen, "http.status_code")) {
                            stats->http_status_code = dd_zend_string_to_CharSlice(Z_STR_P(dval));
                        } else if (DD_STR_EQ(kptr, klen, "http.method")) {
                            stats->http_method = dd_zend_string_to_CharSlice(Z_STR_P(dval));
                        } else if (DD_STR_EQ(kptr, klen, "http.endpoint")) {
                            stats->http_endpoint = dd_zend_string_to_CharSlice(Z_STR_P(dval));
                        } else if (DD_STR_EQ(kptr, klen, "http.route")) {
                            stats->http_route = dd_zend_string_to_CharSlice(Z_STR_P(dval));
                        }
                    }
                    break;
                case '_':
                    if (Z_TYPE_P(dval) == IS_STRING) {
                        if (DD_STR_EQ(kptr, klen, "_dd.svc_src")) {
                            stats->service_source = dd_zend_string_to_CharSlice(Z_STR_P(dval));
                        } else if (want_base_service && DD_STR_EQ(kptr, klen, "_dd.base_service")) {
                            peer_tags[0].key   = BASE_SERVICE_KEY;
                            peer_tags[0].value = dd_zend_string_to_CharSlice(Z_STR_P(dval));
                            actual_peer_tags   = 1;
                        }
                    }
                    break;
                case 'g': {
                    int grpc_idx = -1;
                    if (DD_STR_EQ(kptr, klen, "grpc.code")) {
                        grpc_idx = 1;
                    } else if (DD_STR_EQ(kptr, klen, "grpc.status.code")) {
                        grpc_idx = 3;
                    }
                    if (grpc_idx >= 0) {
                        if (Z_TYPE_P(dval) == IS_STRING) {
                            stats->grpc_meta[grpc_idx] = dd_zend_string_to_CharSlice(Z_STR_P(dval));
                        } else {
                            stats->grpc_metrics[grpc_idx] = zval_get_double(dval);
                        }
                    }
                    break;
                }
                case 'r': {
                    int grpc_idx = -1;
                    if (DD_STR_EQ(kptr, klen, "rpc.grpc.status_code")) {
                        grpc_idx = 0;
                    } else if (DD_STR_EQ(kptr, klen, "rpc.grpc.status.code")) {
                        grpc_idx = 2;
                    }
                    if (grpc_idx >= 0) {
                        if (Z_TYPE_P(dval) == IS_STRING) {
                            stats->grpc_meta[grpc_idx] = dd_zend_string_to_CharSlice(Z_STR_P(dval));
                        } else {
                            stats->grpc_metrics[grpc_idx] = zval_get_double(dval);
                        }
                    }
                    break;
                }
                default:
                    break;
            }
        }

        if (peer_tag_keys_count > 0 && Z_TYPE_P(dval) == IS_STRING) {
            ddog_CharSlice val_slice = dd_zend_string_to_CharSlice(Z_STR_P(dval));
            for (size_t i = 0; i < peer_tag_keys_count; i++) {
                const ddog_CharSlice *k = &peer_tag_keys[i];
                if (k->len == klen && (klen == 0 || (k->ptr[0] == kptr[0] && memcmp(k->ptr, kptr, klen) == 0))) {
                    ddtrace_peer_tag_insert_sorted(peer_tags, matched_idx, &actual_peer_tags, i, *k, val_slice);
                }
            }
        }
    } ZEND_HASH_FOREACH_END();

    if (has_error_tag && !pre->ignore_error) {
        stats->is_error = true;
    }
    return actual_peer_tags;
}

// Direct hash lookups for peer_tag_keys when probing pre->attributes is cheaper than scanning
// peer_tag_keys per attribute.
static size_t ddtrace_extract_peer_tags_lookup(
    const ddtrace_span_precomputed *pre,
    const ddog_CharSlice *peer_tag_keys,
    size_t peer_tag_keys_count,
    ddog_PhpPeerTag *peer_tags
) {
    size_t actual_peer_tags = 0;
    for (size_t i = 0; i < peer_tag_keys_count && actual_peer_tags < DDTRACE_MAX_PEER_TAGS; i++) {
        const ddog_CharSlice *k = &peer_tag_keys[i];
        zval *val = zend_hash_str_find_deref(pre->attributes, k->ptr, k->len);
        if (val && Z_TYPE_P(val) == IS_STRING) {
            peer_tags[actual_peer_tags].key   = *k;
            peer_tags[actual_peer_tags].value = dd_zend_string_to_CharSlice(Z_STR_P(val));
            actual_peer_tags++;
        }
    }
    return actual_peer_tags;
}

// Direct hash lookups for spans with large attribute tables (> DDTRACE_ATTR_SCAN_THRESHOLD entries).
static size_t ddtrace_extract_stats_attributes_lookup(
    const ddtrace_span_precomputed *pre,
    const ddog_CharSlice *peer_tag_keys,
    size_t peer_tag_keys_count,
    bool want_base_service,
    ddog_PhpSpanStats *stats,
    ddog_PhpPeerTag *peer_tags
) {
    static const ddog_CharSlice BASE_SERVICE_KEY = DDOG_CHARSLICE_C_BARE("_dd.base_service");

    stats->is_error = dd_compute_span_is_error(pre);

    // Attributes may hold references (by-ref uses of $attributes or the $meta/$metrics views): read through them.
    zval *http_status_str_zv = zend_hash_str_find_deref(pre->attributes, ZEND_STRL("http.status_code"));
    if (http_status_str_zv && Z_TYPE_P(http_status_str_zv) == IS_STRING) {
        stats->http_status_code = dd_zend_string_to_CharSlice(Z_STR_P(http_status_str_zv));
    }

    zval *http_method_zv = zend_hash_str_find_deref(pre->attributes, ZEND_STRL("http.method"));
    if (http_method_zv && Z_TYPE_P(http_method_zv) == IS_STRING) {
        stats->http_method = dd_zend_string_to_CharSlice(Z_STR_P(http_method_zv));
    }

    zval *http_endpoint_zv = zend_hash_str_find_deref(pre->attributes, ZEND_STRL("http.endpoint"));
    if (http_endpoint_zv && Z_TYPE_P(http_endpoint_zv) == IS_STRING) {
        stats->http_endpoint = dd_zend_string_to_CharSlice(Z_STR_P(http_endpoint_zv));
    }

    zval *http_route_zv = zend_hash_str_find_deref(pre->attributes, ZEND_STRL("http.route"));
    if (http_route_zv && Z_TYPE_P(http_route_zv) == IS_STRING) {
        stats->http_route = dd_zend_string_to_CharSlice(Z_STR_P(http_route_zv));
    }

    zval *service_source_zv = zend_hash_str_find_deref(pre->attributes, ZEND_STRL("_dd.svc_src"));
    if (service_source_zv && Z_TYPE_P(service_source_zv) == IS_STRING) {
        stats->service_source = dd_zend_string_to_CharSlice(Z_STR_P(service_source_zv));
    }

    for (int i = 0; i < ddog_PHP_GRPC_KEY_COUNT; i++) {
        // A string tag lands in the meta slot, a number in the metrics slot.
        zval *ga = zend_hash_str_find_deref(pre->attributes, GRPC_META_KEYS[i], GRPC_META_KEY_LENS[i]);
        if (ga && Z_TYPE_P(ga) == IS_STRING) {
            stats->grpc_meta[i] = dd_zend_string_to_CharSlice(Z_STR_P(ga));
        } else if (ga) {
            stats->grpc_metrics[i] = zval_get_double(ga);
        }
    }

    if (peer_tag_keys_count > 0) {
        return ddtrace_extract_peer_tags_lookup(pre, peer_tag_keys, peer_tag_keys_count, peer_tags);
    }
    if (want_base_service) {
        zval *base_svc_zv = zend_hash_str_find_deref(pre->attributes, ZEND_STRL("_dd.base_service"));
        if (base_svc_zv && Z_TYPE_P(base_svc_zv) == IS_STRING) {
            peer_tags[0].key   = BASE_SERVICE_KEY;
            peer_tags[0].value = dd_zend_string_to_CharSlice(Z_STR_P(base_svc_zv));
            return 1;
        }
    }
    return 0;
}

// Build the stats fields for a span (including peer_tags).
// All CharSlice fields in the returned struct borrow from PHP memory valid for this call.
// span_kind_slice is passed in to avoid recomputing it when the caller already has it (e.g.
// for the eligibility check that precedes this call).
static ddog_PhpSpanStats ddtrace_build_span_stats_core(
    const ddog_SpanConcentrator *c,
    ddtrace_span_data *span,
    const ddtrace_span_precomputed *pre,
    ddog_CharSlice span_kind_slice,
    ddog_PhpPeerTag *peer_tags
) {
    ddog_CharSlice service_slice  = dd_zend_string_to_CharSlice(pre->service);
    ddog_CharSlice name_slice     = dd_zend_string_to_CharSlice(pre->name);
    ddog_CharSlice resource_slice = dd_zend_string_to_CharSlice(pre->resource);
    ddog_CharSlice type_slice     = dd_zend_string_to_CharSlice(pre->type);

    bool is_root_span  = span->std.ce == ddtrace_ce_root_span_data;
    bool is_trace_root = span->root->parent_id == 0
        && (span->std.ce == ddtrace_ce_inferred_span_data
            || (is_root_span && !ddtrace_get_inferred_span(span->root)));

    zval *origin_zv = &span->root->property_origin;
    ZVAL_DEREF(origin_zv);
    ddog_CharSlice origin_slice = Z_TYPE_P(origin_zv) == IS_STRING && ZSTR_LEN(Z_STR_P(origin_zv)) > 0
        ? dd_zend_string_to_CharSlice(Z_STR_P(origin_zv))
        : DDOG_CHARSLICE_C("");

    ddog_PhpSpanStats stats = {
        .service  = service_slice,
        .resource = resource_slice,
        .name     = name_slice,
        .type     = type_slice,

        .start    = (int64_t)span->start,
        .duration = (int64_t)span->duration,

        .is_error            = !pre->ignore_error && pre->has_exception,
        .is_trace_root       = is_trace_root,
        .is_measured         = pre->is_measured,
        .has_top_level       = pre->has_top_level,
        .is_partial_snapshot = pre->is_partial_snapshot,

        .span_kind        = span_kind_slice,
        .http_status_code = DDOG_CHARSLICE_C_BARE(""),
        .http_method      = DDOG_CHARSLICE_C_BARE(""),
        .http_endpoint    = DDOG_CHARSLICE_C_BARE(""),
        .http_route       = DDOG_CHARSLICE_C_BARE(""),
        .origin           = origin_slice,
        .service_source   = DDOG_CHARSLICE_C_BARE(""),

        .grpc_meta    = {
            DDOG_CHARSLICE_C_BARE(""),
            DDOG_CHARSLICE_C_BARE(""),
            DDOG_CHARSLICE_C_BARE(""),
            DDOG_CHARSLICE_C_BARE(""),
        },
        .grpc_metrics = {NAN, NAN, NAN, NAN},

        .peer_tags_count = 0,
        .peer_tags       = NULL,
    };

    uint32_t num_attrs = pre->attributes ? zend_hash_num_elements(pre->attributes) : 0;
    if (num_attrs == 0) {
        return stats;
    }

    // Peer tag extraction rules by span kind (spec: Peer Tags in Aggregation):
    //   client/producer/consumer → all configured peer tag keys
    //   server                   → no peer tags
    //   internal / no span.kind  → only _dd.base_service if a service override is present
    const ddog_CharSlice *peer_tag_keys = NULL;
    size_t peer_tag_keys_count = 0;
    bool want_base_service = false;
    if (pre->span_kind == DDTRACE_SPAN_KIND_CLIENT || pre->span_kind == DDTRACE_SPAN_KIND_PRODUCER || pre->span_kind == DDTRACE_SPAN_KIND_CONSUMER) {
        peer_tag_keys = ddog_span_concentrator_peer_tag_keys(c, &peer_tag_keys_count);
        if (!peer_tag_keys) {
            peer_tag_keys_count = 0;
        }
    } else if (pre->span_kind != DDTRACE_SPAN_KIND_SERVER) {
        want_base_service = true;
    }

    size_t actual_peer_tags;
    if (num_attrs <= DDTRACE_ATTR_SCAN_THRESHOLD) {
        bool scan_peer_tags = peer_tag_keys_count > 0 &&
            num_attrs <= DDTRACE_PEER_TAG_SCAN_THRESHOLD &&
            (size_t)num_attrs * 2 <= peer_tag_keys_count;
        actual_peer_tags = ddtrace_extract_stats_attributes_scan(
            pre,
            scan_peer_tags ? peer_tag_keys : NULL,
            scan_peer_tags ? peer_tag_keys_count : 0,
            want_base_service,
            &stats,
            peer_tags);
        if (peer_tag_keys_count > 0 && !scan_peer_tags) {
            actual_peer_tags = ddtrace_extract_peer_tags_lookup(
                pre, peer_tag_keys, peer_tag_keys_count, peer_tags);
        }
    } else {
        actual_peer_tags = ddtrace_extract_stats_attributes_lookup(
            pre, peer_tag_keys, peer_tag_keys_count, want_base_service, &stats, peer_tags);
    }

    stats.peer_tags_count = actual_peer_tags;
    stats.peer_tags = actual_peer_tags > 0 ? peer_tags : NULL;
    return stats;
}

static ddog_OwnedShmSpanInput *ddtrace_span_concentrator_feed_cb(const ddog_SpanConcentrator *c, void *data_ptr) {
    ddtrace_concentrator_cb_data *data = data_ptr;
    ddtrace_span_data *span = data->span;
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

    ddog_PhpPeerTag peer_tags[DDTRACE_MAX_PEER_TAGS];
    ddog_PhpSpanStats stats = ddtrace_build_span_stats_core(c, span, pre, span_kind_slice, peer_tags);

    // Additional metric tags: the configured keys present in the $meta view (incl. aliased properties
    // like component and span.kind), stringified. Arrays and objects have no scalar value of the key itself.
    const ddtrace_stats_additional_tags *configured = dd_stats_additional_tags();
    ddog_PhpPeerTag additional_tags[ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS];
    zend_string *additional_tag_values[ddog_PHP_STATS_ADDITIONAL_TAGS_MAX_KEYS];
    size_t actual_additional_tags = 0;
    for (uint32_t i = 0; i < configured->count; i++) {
        zval tmp;
        if (!ddtrace_span_read_tag(span, configured->keys[i], &tmp)) {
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

    ddtrace_concentrator_cb_data data = { .span = span, .pre = pre };
    ddog_span_concentrator_with(DATADOG_G(sidecar), env_slice, version_slice, service_slice,
                               ddtrace_span_concentrator_feed_cb, &data);
}
