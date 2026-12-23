#include "distributed_tracing_headers.h"
#include "otel_sampling.h"
#include "configuration.h"
#ifdef __linux__
#include "otel_context.h"
#endif
#include "random.h"
#include "tracer_tag_propagation/tracer_tag_propagation.h"
#include "serializer.h"
#include "trace_context.h"
#include "tracer_telemetry.h"
#include "tracestate.h"
#include "zend_string.h"
#include <config/config_ini.h>
#include <headers/headers.h>

ZEND_EXTERN_MODULE_GLOBALS(datadog);

#define DDTRACE_TRACESTATE_MAX_VENDOR_MEMBERS 30

static inline bool dd_is_hex_char(char chr) {
    return (chr >= '0' && chr <= '9') || (chr >= 'a' && chr <= 'f');
}

static ddtrace_distributed_tracing_result dd_init_empty_result(void) {
    ddtrace_distributed_tracing_result result = {.otel_sampling = DDTRACE_OTEL_SAMPLING_STATE_INIT};
    result.priority_sampling = DDTRACE_PRIORITY_SAMPLING_UNKNOWN;
    zend_hash_init(&result.tracestate_unknown_dd_keys, 8, unused, ZVAL_PTR_DTOR, 0);
    zend_hash_init(&result.propagated_tags, 8, unused, ZVAL_PTR_DTOR, 0);
    zend_hash_init(&result.attributes, 8, unused, ZVAL_PTR_DTOR, 0);
    zend_hash_init(&result.baggage, 8, unused, ZVAL_PTR_DTOR, 0);
    return result;
}

static void dd_check_tid(ddtrace_distributed_tracing_result *result) {
    zval *tidzv = zend_hash_str_find(&result->attributes, ZEND_STRL("_dd.p.tid"));
    if (tidzv && result->trace_id.low) {
        uint64_t tid = ddtrace_parse_hex_span_id(tidzv);
        uint64_t cur_high = result->trace_id.high;
        if (tid && Z_TYPE_P(tidzv) == IS_STRING && Z_STRLEN_P(tidzv) == 16) {
            if (!cur_high || tid == cur_high) {
                result->trace_id.high = tid;
            } else {
                zval error;
                ZVAL_STR(&error, zend_strpprintf(0, "inconsistent_tid %s", Z_STRVAL_P(tidzv)));
                zend_hash_str_update(&result->attributes, ZEND_STRL("_dd.propagation_error"), &error);
            }
        } else if (Z_TYPE_P(tidzv) == IS_STRING && strcmp(Z_STRVAL_P(tidzv), "0") != 0) {
            zval error;
            ZVAL_STR(&error, zend_strpprintf(0, "malformed_tid %s", Z_STRVAL_P(tidzv)));
            zend_hash_str_update(&result->attributes, ZEND_STRL("_dd.propagation_error"), &error);
        }
        zend_hash_str_del(&result->attributes, ZEND_STRL("_dd.p.tid"));
        zend_hash_str_del(&result->propagated_tags, ZEND_STRL("_dd.p.tid"));
    }
}

static inline int hex2int(char c) {
    return (c >= '0' && c <= '9') ? c - '0' :
           (c >= 'a' && c <= 'f') ? c - 'a' + 10 :
           (c >= 'A' && c <= 'F') ? c - 'A' + 10 : -1;
}

static void ddtrace_parse_datadog_tracestate_member(ddtrace_distributed_tracing_result *result, char *member,
                                                     char *member_end, size_t *tags_size,
                                                     zend_string **span_parent_key) {
    while (member < member_end && *member != '=') {
        ++member;
    }

    while (member < member_end) {
        char *keystart = ++member;
        while (member < member_end && *member != ';' && *member != ':') {
            ++member;
        }
        size_t keylen = member - keystart;
        if (member >= member_end) {
            break;
        }

        char *valuestart = ++member;
        while (member < member_end && *member != ';') {
            ++member;
        }
        char *valueend = member;
        while (valueend > valuestart && (valueend[-1] == ' ' || valueend[-1] == '\t')) {
            --valueend;
        }
        size_t valuelen = valueend - valuestart;

        if (keylen == 1 && keystart[0] == 'p') {
            if (*span_parent_key) {
                zval zv;
                ZVAL_STRINGL(&zv, valuestart, valuelen);
                zend_hash_update(&result->attributes, *span_parent_key, &zv);
                zend_string_release(*span_parent_key);
                *span_parent_key = NULL;
            }
        } else if (keylen == 1 && keystart[0] == 's') {
            int extracted_priority = strtol(valuestart, NULL, 10);
            if ((result->priority_sampling > 0) == (extracted_priority > 0)) {
                result->priority_sampling = extracted_priority;
            } else {
                result->conflicting_sampling_priority = true;
            }
        } else if (keylen == 1 && keystart[0] == 'o') {
            if (result->origin) {
                zend_string_release(result->origin);
            }
            result->origin = zend_string_init(valuestart, valuelen, 0);
            for (char *valptr = ZSTR_VAL(result->origin), *valend = valptr + valuelen; valptr < valend; ++valptr) {
                if (*valptr == '~') {
                    *valptr = '=';
                }
            }
        } else if (keylen > 2 && keystart[0] == 't' && keystart[1] == '.') {
            *tags_size += keylen + sizeof("_dd.") + valuelen;
            if (*tags_size < 512) {
                zend_string *tag_name = zend_strpprintf(0, "_dd.p.%.*s", (int)keylen - 2, keystart + 2);
                zval zv;
                ZVAL_STRINGL(&zv, valuestart, valuelen);
                for (char *valptr = Z_STRVAL(zv), *valend = valptr + valuelen; valptr < valend; ++valptr) {
                    if (*valptr == '~') {
                        *valptr = '=';
                    }
                }
                zend_hash_update(&result->attributes, tag_name, &zv);
                zend_hash_add_empty_element(&result->propagated_tags, tag_name);
                zend_string_release(tag_name);
            } else {
                zval error_zv;
                ZVAL_STRING(&error_zv, "extract_max_size");
                zend_hash_str_update(&result->attributes, ZEND_STRL("_dd.propagation_error"), &error_zv);
            }
        } else if (zend_hash_num_elements(&result->tracestate_unknown_dd_keys) < 100) {
            zval zv;
            ZVAL_STRINGL(&zv, valuestart, valuelen);
            zend_hash_str_update(&result->tracestate_unknown_dd_keys, keystart, keylen, &zv);
        }

        if (member >= member_end || *member != ';') {
            break;
        }
    }
}

static void ddtrace_deserialize_baggage(char *baggage_ptr, char *baggage_end, HashTable *baggage) {
    bool is_malformed = false;
    uint64_t item_count = 0;
    uint64_t total_bytes = 0;
    uint64_t max_items = get_DD_TRACE_BAGGAGE_MAX_ITEMS();
    uint64_t max_bytes = get_DD_TRACE_BAGGAGE_MAX_BYTES();

    while (baggage_ptr < baggage_end) {
        // Extract key
        char *key_start = baggage_ptr;
        while (baggage_ptr < baggage_end && *baggage_ptr != '=' && *baggage_ptr != ',') {
            ++baggage_ptr;
        }

        if (baggage_ptr >= baggage_end || *baggage_ptr != '=') {
            is_malformed = true;
            break;
        }

        size_t key_len = baggage_ptr - key_start;
        if (key_len == 0) {  // Empty key is invalid
            is_malformed = true;
            break;
        }
        ++baggage_ptr; // Move past '='

        // Extract value
        char *value_start = baggage_ptr;
        while (baggage_ptr < baggage_end && *baggage_ptr != ',') {
            ++baggage_ptr;
        }

        size_t value_len = baggage_ptr - value_start;
        if (value_len == 0) {  // Empty value is invalid
            is_malformed = true;
            break;
        }

        size_t segment_bytes = key_len + 1 + value_len + (item_count > 0 ? 1 : 0);
        if (item_count >= max_items) {
            DDTRACE_G(baggage_extract_max_item_count) += 1;
            break;
        }
        if (total_bytes + segment_bytes > max_bytes) {
            DDTRACE_G(baggage_extract_max_byte_count) += 1;
            break;
        }

        // Allocate decoded key/value storage
        zend_string *decoded_key = zend_string_alloc(key_len, 0);
        zend_string *decoded_value = zend_string_alloc(value_len, 0);

        char *out_key = ZSTR_VAL(decoded_key);
        char *out_value = ZSTR_VAL(decoded_value);

        // Decode key (no validation, just decoding)
        char *in = key_start, *end = key_start + key_len;
        while (in < end) {
            if (*in == '%' && (in + 2 < end) && isxdigit((unsigned char)in[1]) && isxdigit((unsigned char)in[2])) {
                int high = hex2int(in[1]);
                int low = hex2int(in[2]);
                if (high == -1 || low == -1) {
                    is_malformed = true;  // Only discard if decoding fails
                    break;
                }
                *out_key++ = (char)((high << 4) + low);
                in += 3;
            } else {
                *out_key++ = *in++;
            }
        }
        ZSTR_LEN(decoded_key) = out_key - ZSTR_VAL(decoded_key);
        ZSTR_VAL(decoded_key)[ZSTR_LEN(decoded_key)] = '\0';

        // Decode value (same logic, no validation, just decoding)
        in = value_start, end = value_start + value_len;
        while (in < end) {
            if (*in == '%' && (in + 2 < end) && isxdigit((unsigned char)in[1]) && isxdigit((unsigned char)in[2])) {
                int high = hex2int(in[1]);
                int low = hex2int(in[2]);
                if (high == -1 || low == -1) {
                    is_malformed = true;
                    break;
                }
                *out_value++ = (char)((high << 4) + low);
                in += 3;
            } else {
                *out_value++ = *in++;
            }
        }
        ZSTR_LEN(decoded_value) = out_value - ZSTR_VAL(decoded_value);
        ZSTR_VAL(decoded_value)[ZSTR_LEN(decoded_value)] = '\0';

        // **Do not validate the key** after decoding, just store it.
        if (is_malformed) {
            zend_string_release(decoded_key);
            zend_string_release(decoded_value);
            break;
        }

        // Store key-value in baggage
        zval baggage_value;
        ZVAL_STR(&baggage_value, decoded_value);
        zend_symtable_update(baggage, decoded_key, &baggage_value);
        zend_string_release(decoded_key);
        total_bytes += segment_bytes;
        item_count++;

        // Move past ',' if it's there
        if (baggage_ptr < baggage_end && *baggage_ptr == ',') {
            ++baggage_ptr;
        }
    }

    if (is_malformed) {
        zend_hash_clean(baggage);
        DDTRACE_G(baggage_malformed_count) += 1;
    } else {
        DDTRACE_G(baggage_extract_count) += 1;
    }
}

static ddtrace_distributed_tracing_result ddtrace_read_distributed_tracing_ids_datadog(ddtrace_read_header *read_header, void *data) {
    zend_string *trace_id_str, *parent_id_str, *priority_str, *propagated_tags;
    ddtrace_distributed_tracing_result result = dd_init_empty_result();

    read_header((zai_str)ZAI_STRL("X_DATADOG_ORIGIN"), "x-datadog-origin", &result.origin, data);

    if (read_header((zai_str)ZAI_STRL("X_DATADOG_TRACE_ID"), "x-datadog-trace-id", &trace_id_str, data)) {
        result.header_present = true;
        zval trace_zv;
        ZVAL_STR(&trace_zv, trace_id_str);
        result.trace_id = (datadog_trace_id) {.low = ddtrace_parse_userland_span_id(&trace_zv)};
        zend_string_release(trace_id_str);
    }

    if (!result.trace_id.low && !result.trace_id.high) {
        return result;
    }

    if (read_header((zai_str)ZAI_STRL("X_DATADOG_PARENT_ID"), "x-datadog-parent-id", &parent_id_str, data)) {
        zval parent_zv;
        ZVAL_STR(&parent_zv, parent_id_str);
        result.parent_id = ddtrace_parse_userland_span_id(&parent_zv);
        zend_string_release(parent_id_str);
    }

    if (read_header((zai_str)ZAI_STRL("X_DATADOG_SAMPLING_PRIORITY"), "x-datadog-sampling-priority", &priority_str, data)) {
        result.priority_sampling = strtol(ZSTR_VAL(priority_str), NULL, 10);
        zend_string_release(priority_str);
    }

    if (read_header((zai_str)ZAI_STRL("X_DATADOG_TAGS"), "x-datadog-tags", &propagated_tags, data)) {
        ddtrace_add_tracer_tags_from_header(propagated_tags, &result.attributes, &result.propagated_tags);
        zend_string_release(propagated_tags);

        dd_check_tid(&result);
    }

    return result;
}

static ddtrace_distributed_tracing_result ddtrace_read_distributed_tracing_ids_b3_single_header(ddtrace_read_header *read_header, void *data) {
    zend_string *b3_header_str;
    ddtrace_distributed_tracing_result result = dd_init_empty_result();

    if (read_header((zai_str)ZAI_STRL("B3"), "b3", &b3_header_str, data)) {
        char *b3_ptr = ZSTR_VAL(b3_header_str), *b3_end = b3_ptr + ZSTR_LEN(b3_header_str);
        char *b3_traceid = b3_ptr;
        while (b3_ptr < b3_end && *b3_ptr != '-') {
            ++b3_ptr;
        }

        result.trace_id = ddtrace_parse_hex_trace_id(b3_traceid, b3_ptr - b3_traceid);

        char *b3_spanid = ++b3_ptr;
        while (b3_ptr < b3_end && *b3_ptr != '-') {
            ++b3_ptr;
        }

        result.parent_id = ddtrace_parse_hex_span_id_str(b3_spanid, b3_ptr - b3_spanid);

        char *b3_sampling = ++b3_ptr;
        while (b3_ptr < b3_end && *b3_ptr != '-') {
            ++b3_ptr;
        }

        if (b3_ptr - b3_sampling == 1) {
            if (*b3_sampling == '0') {
                result.priority_sampling = 0;
            } else if (*b3_sampling == '1') {
                result.priority_sampling = 1;
            } else if (*b3_sampling == 'd') {
                result.priority_sampling = PRIORITY_SAMPLING_USER_KEEP;
            }
        } else if (b3_ptr - b3_sampling == 4 && strncmp(b3_sampling, "true", 4) == 0) {
            result.priority_sampling = 1;
        } else if (b3_ptr - b3_sampling == 5 && strncmp(b3_sampling, "false", 5) == 0) {
            result.priority_sampling = 0;
        }
        zend_string_release(b3_header_str);
    }

    return result;
}

static ddtrace_distributed_tracing_result ddtrace_read_distributed_tracing_ids_b3(ddtrace_read_header *read_header, void *data) {
    zend_string *trace_id_str, *parent_id_str, *priority_str;
    ddtrace_distributed_tracing_result result = dd_init_empty_result();

    if (read_header((zai_str)ZAI_STRL("X_B3_TRACEID"), "x-b3-traceid", &trace_id_str, data)) {
        result.trace_id = ddtrace_parse_hex_trace_id(ZSTR_VAL(trace_id_str), ZSTR_LEN(trace_id_str));
        zend_string_release(trace_id_str);
    }

    if (!result.trace_id.low && !result.trace_id.high) {
        return result;
    }

    if (read_header((zai_str)ZAI_STRL("X_B3_SPANID"), "x-b3-spanid", &parent_id_str, data)) {
        zval parent_zv;
        ZVAL_STR(&parent_zv, parent_id_str);
        result.parent_id = ddtrace_parse_hex_span_id(&parent_zv);
        zend_string_release(parent_id_str);
    }

    if (read_header((zai_str)ZAI_STRL("X_B3_SAMPLED"), "x-b3-sampled", &priority_str, data)) {
        if (ZSTR_LEN(priority_str) == 1) {
            if (ZSTR_VAL(priority_str)[0] == '0') {
                result.priority_sampling = 0;
            } else if (ZSTR_VAL(priority_str)[0] == '1') {
                result.priority_sampling = 1;
            }
        } else if (zend_string_equals_literal(priority_str, "true")) {
            result.priority_sampling = 1;
        } else if (zend_string_equals_literal(priority_str, "false")) {
            result.priority_sampling = 0;
        }
        zend_string_release(priority_str);
    } else if (read_header((zai_str)ZAI_STRL("X_B3_FLAGS"), "x-b3-flags", &priority_str, data)) {
        if (ZSTR_LEN(priority_str) == 1 && ZSTR_VAL(priority_str)[1] == '1') {
            result.priority_sampling = PRIORITY_SAMPLING_USER_KEEP;
        }
        zend_string_release(priority_str);
    }

    return result;
}

static ddtrace_distributed_tracing_result ddtrace_read_distributed_tracing_ids_tracecontext(ddtrace_read_header *read_header, void *data) {
    zend_string *traceparent, *tracestate;
    ddtrace_distributed_tracing_result result = dd_init_empty_result();

    // "{version:2}-{trace-id:32}-{parent-id:16}-{trace-flags:2}"
    if (read_header((zai_str)ZAI_STRL("TRACEPARENT"), "traceparent", &traceparent, data)) {
        result.header_present = true;
        // skip whitespace
        char *ws = ZSTR_VAL(traceparent), *wsend = ws + ZSTR_LEN(traceparent);
        while (ws < wsend && isspace(*ws)) {
            ++ws;
        }
        if (ws == wsend) {
            zend_string_release(traceparent);
            return result;
        }
        while (isspace(*--wsend));

        size_t tracedata_len = wsend + 1 - ws;
        struct {
            char version[2];
            char version_hyphen;
            char trace_id[32];
            char trace_id_hyphen;
            char parent_id[16];
            char parent_id_hyphen;
            char trace_flags[2];
            char trailing_data[];
        } *tracedata = (void *)ws;

        if (tracedata_len < sizeof(*tracedata)
            || !dd_is_hex_char(tracedata->version[0]) || !dd_is_hex_char(tracedata->version[1])
            || *(uint16_t *)tracedata->version == ('f' << 8) + 'f' // 0xFF is invalid version
            || tracedata->version_hyphen != '-'
            || tracedata->trace_id_hyphen != '-'
            || tracedata->parent_id_hyphen != '-'
            || !dd_is_hex_char(tracedata->trace_flags[0]) || !dd_is_hex_char(tracedata->trace_flags[1])
            || (tracedata_len > sizeof(*tracedata)
                && ((tracedata->version[0] == '0' && tracedata->version[1] == '0') || tracedata->trailing_data[0] != '-'))
                ) {
            zend_string_release(traceparent);
            return result;
        }

        datadog_trace_id trace_id = {
                .high = ddtrace_parse_hex_span_id_str(tracedata->trace_id, 16),
                .low = ddtrace_parse_hex_span_id_str(&tracedata->trace_id[16], 16)
        };
        uint64_t parent_id = ddtrace_parse_hex_span_id_str(tracedata->parent_id, 16);
        uint8_t trace_flags = (uint8_t)ddtrace_parse_hex_span_id_str(tracedata->trace_flags, 2)
            & DDTRACE_TRACE_FLAGS_SUPPORTED;

        zend_string_release(traceparent);

        if ((!trace_id.low && !trace_id.high) || !parent_id) {
            return result;
        }

        result.trace_flags = trace_flags;
        result.trace_id = trace_id;
        result.parent_id = parent_id;
        result.priority_sampling = (result.trace_flags & DDTRACE_TRACE_FLAG_SAMPLED) != 0;

        zend_string *span_parent_key = zend_string_init("_dd.parent_id", strlen("_dd.parent_id"), 0);

        // header format: "[*,]dd=p:0000000000000111;s:1;o:rum;t.dm:-4;t.usr.id:12345[,*]"
        if (read_header((zai_str)ZAI_STRL("TRACESTATE"), "tracestate", &tracestate, data)) {
            result.tracestate = zend_string_alloc(ZSTR_LEN(tracestate), 0);
            char *persist = ZSTR_VAL(result.tracestate);
            size_t tags_size = 0;
            size_t vendor_member_count = 0;
            bool found_otel = false;
            char *end = ZSTR_VAL(tracestate) + ZSTR_LEN(tracestate);
            for (char *member = ZSTR_VAL(tracestate); member < end;) {
                char *member_end = memchr(member, ',', end - member);
                if (!member_end) {
                    member_end = end;
                }

                char *trimmed_member = member;
                while (trimmed_member < member_end && (*trimmed_member == ' ' || *trimmed_member == '\t')) {
                    ++trimmed_member;
                }
                char *trimmed_end = member_end;
                while (trimmed_end > trimmed_member && (trimmed_end[-1] == ' ' || trimmed_end[-1] == '\t')) {
                    --trimmed_end;
                }
                size_t trimmed_len = trimmed_end - trimmed_member;
                bool is_datadog_member = ddtrace_tracestate_member_is(trimmed_member, trimmed_len, "dd") ||
                                         (trimmed_len >= 3 && trimmed_member[0] == 'd' && trimmed_member[1] == 'd' &&
                                          (trimmed_member[2] == ' ' || trimmed_member[2] == '\t'));

                if (ddtrace_tracestate_member_is(trimmed_member, trimmed_len, "ot")) {
                    if (!found_otel) {
                        ddtrace_otel_sampling_parse(&result.otel_sampling, trimmed_member + 3, trimmed_len - 3);
                        found_otel = true;
                    }
                } else if (is_datadog_member) {
                    // If there's a dd member, ignore x-datadog-tags fully.
                    ddtrace_parse_datadog_tracestate_member(&result, trimmed_member, trimmed_end, &tags_size,
                                                             &span_parent_key);
                } else if (trimmed_len && vendor_member_count < DDTRACE_TRACESTATE_MAX_VENDOR_MEMBERS) {
                    if (vendor_member_count) {
                        *persist++ = ',';
                    }
                    size_t member_len = member_end - member;
                    memcpy(persist, member, member_len);
                    persist += member_len;
                    ++vendor_member_count;
                }

                member = member_end == end ? end : member_end + 1;
            }
            *persist = 0; // and zero-terminate it
            ZSTR_LEN(result.tracestate) = persist - ZSTR_VAL(result.tracestate);
            zend_string_release(tracestate);
        }

        if (span_parent_key) {
            zval zv;
            ZVAL_STRING(&zv, "0000000000000000");
            zend_hash_update(&result.attributes, span_parent_key, &zv);
            zend_string_release(span_parent_key);
        }

        dd_check_tid(&result);
    }

    return result;
}

// Telemetry: count what happened to this style's headers during an extraction. `existing` is the context that was
// already extracted from a previous style, if any; a different trace id from it means this style's context is dropped.
static void dd_count_extraction_outcome(int style, ddtrace_distributed_tracing_result *res, ddtrace_distributed_tracing_result *existing) {
    if (res->trace_id.low || res->trace_id.high) {
        // A mismatching style still yielded a context, so it counts as extracted too (same as the other tracers).
        DDTRACE_G(context_extract_counts)[style][DDTRACE_CONTEXT_EXTRACTED] += 1;
        if (existing && (res->trace_id.low != existing->trace_id.low || res->trace_id.high != existing->trace_id.high)) {
            DDTRACE_G(context_extract_counts)[style][DDTRACE_CONTEXT_MISMATCH] += 1;
        }
    } else {
        DDTRACE_G(context_extract_counts)[style][res->header_present ? DDTRACE_CONTEXT_MALFORMED : DDTRACE_CONTEXT_MISSING] += 1;
    }
}

static void dd_destroy_unused_result(ddtrace_distributed_tracing_result *res) {
    if (res->tracestate) {
        zend_string_release(res->tracestate);
    }
    if (res->origin) {
        zend_string_release(res->origin);
    }
    zend_hash_destroy(&res->attributes);
    zend_hash_destroy(&res->propagated_tags);
    zend_hash_destroy(&res->tracestate_unknown_dd_keys);
    zend_hash_destroy(&res->baggage);
    ddtrace_otel_sampling_clear(&res->otel_sampling);
}

ddtrace_distributed_tracing_result ddtrace_read_distributed_tracing_ids(ddtrace_read_header *read_header, void *data) {
    ddtrace_distributed_tracing_result result = {.otel_sampling = DDTRACE_OTEL_SAMPLING_STATE_INIT};

    zend_array *extract = zai_config_is_modified(DATADOG_CONFIG_DD_TRACE_PROPAGATION_STYLE)
                          && !zai_config_is_modified(DATADOG_CONFIG_DD_TRACE_PROPAGATION_STYLE_EXTRACT)
                          ? get_DD_TRACE_PROPAGATION_STYLE() : get_DD_TRACE_PROPAGATION_STYLE_EXTRACT();

    zend_string *extraction_style;
    ddtrace_distributed_tracing_result (*func)(ddtrace_read_header *read_header, void *data) = NULL;

    ZEND_HASH_FOREACH_STR_KEY(extract, extraction_style) {
        bool has_trace = result.trace_id.low || result.trace_id.high;
        int telemetry_style = -1;

        if (zend_string_equals_literal(extraction_style, "datadog")) {
            telemetry_style = DDTRACE_CONTEXT_STYLE_DATADOG;
        } else if (zend_string_equals_literal(extraction_style, "tracecontext")) {
            telemetry_style = DDTRACE_CONTEXT_STYLE_TRACECONTEXT;
        }

        if (has_trace && telemetry_style == DDTRACE_CONTEXT_STYLE_DATADOG) {
            // A context was already extracted; the datadog headers are not merged, but still read them for telemetry.
            ddtrace_distributed_tracing_result other = ddtrace_read_distributed_tracing_ids_datadog(read_header, data);
            dd_count_extraction_outcome(telemetry_style, &other, &result);
            dd_destroy_unused_result(&other);
            continue;
        }

        if (!has_trace && zend_string_equals_literal(extraction_style, "datadog")) {
            func = ddtrace_read_distributed_tracing_ids_datadog;
        } else if (zend_string_equals_literal(extraction_style, "tracecontext")) {
            func = ddtrace_read_distributed_tracing_ids_tracecontext;
        } else if (!has_trace && (zend_string_equals_literal(extraction_style, "b3") || zend_string_equals_literal(extraction_style, "b3multi"))) {
            func = ddtrace_read_distributed_tracing_ids_b3;
        } else if (!has_trace && zend_string_equals_literal(extraction_style, "b3 single header")) {
            func = ddtrace_read_distributed_tracing_ids_b3_single_header;
        } else {
            continue;
        }

        if (!has_trace) {
            zend_string *existing_origin = result.origin;

            if (result.attributes.arData) {
                zend_hash_destroy(&result.attributes);
            }
            if (result.propagated_tags.arData) {
                zend_hash_destroy(&result.propagated_tags);
            }
            if (result.tracestate_unknown_dd_keys.arData) {
                zend_hash_destroy(&result.tracestate_unknown_dd_keys);
            }

            ddtrace_otel_sampling_clear(&result.otel_sampling);
            result = func(read_header, data);
            if (telemetry_style >= 0) {
                dd_count_extraction_outcome(telemetry_style, &result, NULL);
            }
            if (result.trace_id.low || result.trace_id.high) {
                result.context_headers = zend_string_copy(extraction_style);
            }

            // As an exception, the x-datadog-origin can be submitted standalone, without valid trace id
            if (existing_origin) {
                if (result.trace_id.low || result.trace_id.high) {
                    zend_string_release(existing_origin);
                } else {
                    if (result.origin) {
                        zend_string_release(result.origin);
                    }
                    result.origin = existing_origin;
                }
            }
        } else {
            ddtrace_distributed_tracing_result new_result = func(read_header, data);
            dd_count_extraction_outcome(telemetry_style, &new_result, &result);

            if (result.trace_id.low == new_result.trace_id.low && result.trace_id.high == new_result.trace_id.high) {
                result.trace_flags |= new_result.trace_flags & DDTRACE_TRACE_FLAG_RANDOM;
                if (!result.tracestate && new_result.tracestate) {
                    result.tracestate = new_result.tracestate;
                    new_result.tracestate = NULL;
                    ddtrace_otel_sampling_copy(&result.otel_sampling, &new_result.otel_sampling);

                    zend_hash_destroy(&result.tracestate_unknown_dd_keys);
                    result.tracestate_unknown_dd_keys = new_result.tracestate_unknown_dd_keys;
                    zend_hash_init(&new_result.tracestate_unknown_dd_keys, 0, NULL, NULL, 0);
                }
                if (result.parent_id != new_result.parent_id) {
                    // set last datadog span_id tag
                    zval *lp_id = zend_hash_str_find(&new_result.attributes, ZEND_STRL("_dd.parent_id"));
                    if (lp_id && !zend_string_equals_literal(Z_STR_P(lp_id), "0000000000000000")) {
                        Z_TRY_ADDREF_P(lp_id);
                        zend_hash_str_update(&result.attributes, ZEND_STRL("_dd.parent_id"), lp_id);
                    } else if (result.parent_id != 0) {
                        zval parent_id_zval;
                        ZVAL_STR(&parent_id_zval, zend_string_alloc(16, 0));
                        sprintf(Z_STRVAL_P(&parent_id_zval), "%016" PRIx64, result.parent_id);
                        zend_hash_str_update(&result.attributes, ZEND_STRL("_dd.parent_id"), &parent_id_zval);
                    }
                    result.parent_id = new_result.parent_id;
                }
            }

            if (new_result.tracestate) {
                zend_string_release(new_result.tracestate);
            }
            if (new_result.origin) {
                zend_string_release(new_result.origin);
            }

            zend_hash_destroy(&new_result.attributes);
            zend_hash_destroy(&new_result.propagated_tags);
            zend_hash_destroy(&new_result.tracestate_unknown_dd_keys);
            ddtrace_otel_sampling_clear(&new_result.otel_sampling);
        }
    } ZEND_HASH_FOREACH_END();

    if (zend_hash_str_exists(extract, ZEND_STRL("baggage"))) {
        zend_string *baggage_header;
        if (read_header((zai_str)ZAI_STRL("BAGGAGE"), "baggage", &baggage_header, data)) {
            char *baggage_ptr = ZSTR_VAL(baggage_header);
            char *baggage_end = baggage_ptr + ZSTR_LEN(baggage_header);

            if (!func) {
                result = dd_init_empty_result();
            }

            ddtrace_deserialize_baggage(baggage_ptr, baggage_end, &result.baggage);
            zend_string_release(baggage_header);

            return result;
        }
    }

    if (!func) {
        return dd_init_empty_result();
    }

    return result;
}

void apply_baggage_span_tags(zend_string *key, zval *val, zend_array *attributes) {
    if (!zend_hash_exists(get_DD_TRACE_BAGGAGE_TAG_KEYS(), key)) {
        if (zend_hash_num_elements(get_DD_TRACE_BAGGAGE_TAG_KEYS()) != 1) {
            return;
        }
        zend_string *only_key;
        zend_ulong num_key;
        if (zend_hash_get_current_key(get_DD_TRACE_BAGGAGE_TAG_KEYS(), &only_key, &num_key) != HASH_KEY_IS_STRING || !zend_string_equals_literal(only_key, "*")) {
            return;
        }
    }

    key = zend_strpprintf(0, "baggage.%s", ZSTR_VAL(key));
    zend_hash_update(attributes, key, val);
    zend_string_release(key);
    Z_TRY_ADDREF_P(val);
}

void ddtrace_apply_distributed_tracing_result(ddtrace_distributed_tracing_result *result, ddtrace_root_span_data *span) {
    zval zv;

    switch (get_DD_TRACE_PROPAGATION_BEHAVIOR_EXTRACT()) {
    // behavior=ignore: drop all extracted context including baggage
    case DD_TRACE_PROPAGATION_BEHAVIOR_EXTRACT_IGNORE:
        zend_hash_destroy(&result->propagated_tags);
        zend_hash_destroy(&result->attributes);
        zend_hash_destroy(&result->tracestate_unknown_dd_keys);
        zend_hash_destroy(&result->baggage);
        if (result->origin) { zend_string_release(result->origin); }
        if (result->tracestate) { zend_string_release(result->tracestate); }
        if (result->context_headers) { zend_string_release(result->context_headers); }
        ddtrace_otel_sampling_clear(&result->otel_sampling);
        return;
    // behavior=restart: start fresh trace; upstream captured as span link, baggage preserved
    case DD_TRACE_PROPAGATION_BEHAVIOR_EXTRACT_RESTART:
        if (result->trace_id.low || result->trace_id.high) {
            zval link_zv;
            object_init_ex(&link_zv, ddtrace_ce_span_link);
            ddtrace_span_link *link = (ddtrace_span_link *)Z_OBJ(link_zv);
            ddtrace_build_span_link_from_result(result, link);
            zend_hash_clean(Z_ARR(link->property_attributes));

            result->trace_id = (datadog_trace_id){0};
            result->parent_id = 0;
            result->priority_sampling = DDTRACE_PRIORITY_SAMPLING_UNKNOWN;
            ddtrace_otel_sampling_clear(&result->otel_sampling);

            zval reason_str;
            ZVAL_STR(&reason_str, zend_string_init(ZEND_STRL("propagation_behavior_extract"), 0));
            zend_hash_str_update(Z_ARR(link->property_attributes), ZEND_STRL("reason"), &reason_str);

            if (result->context_headers) {
                zval context_headers_zv;
                ZVAL_STR(&context_headers_zv, zend_string_copy(result->context_headers));
                zend_hash_str_update(Z_ARR(link->property_attributes), ZEND_STRL("context_headers"), &context_headers_zv);
            }

            if (span) {
                zend_array *links = ddtrace_property_array(&span->property_links);
                zend_hash_next_index_insert(links, &link_zv);
            } else {
                zval_ptr_dtor(&DDTRACE_G(pending_upstream_span_link));
                ZVAL_COPY_VALUE(&DDTRACE_G(pending_upstream_span_link), &link_zv);
            }

            zend_hash_clean(&result->attributes);
            zend_hash_clean(&result->propagated_tags);
            zend_hash_clean(&result->tracestate_unknown_dd_keys);
            if (result->origin) {
                zend_string_release(result->origin);
                result->origin = NULL;
            }
            if (result->tracestate) {
                zend_string_release(result->tracestate);
                result->tracestate = NULL;
            }
            if (result->context_headers) {
                zend_string_release(result->context_headers);
                result->context_headers = NULL;
            }
        }
        break;
    // behavior=continue: inherit upstream context normally
    case DD_TRACE_PROPAGATION_BEHAVIOR_EXTRACT_CONTINUE:
        break;
    }

    zend_array *root_attributes = span ? ddtrace_property_array(&span->property_attributes) : &DDTRACE_G(root_span_tags_preset);
    if (span) {
        ddtrace_drop_propagated_tags(root_attributes, ddtrace_property_array(&span->property_propagated_tags));

        ZVAL_ARR(&zv, emalloc(sizeof(HashTable)));
        *Z_ARR(zv) = result->propagated_tags;
        datadog_assign_variable(&span->property_propagated_tags, &zv);

        zend_hash_copy(root_attributes, &result->attributes, NULL);
        ddtrace_span_data *inferred_span = ddtrace_get_inferred_span(span);
        if (inferred_span) {
            zend_array *inferred_attributes = ddtrace_property_array(&inferred_span->property_attributes);
            zend_hash_copy(inferred_attributes, &result->attributes, (copy_ctor_func_t)zval_add_ref);
        }

        if (result->origin) {
            ZVAL_STR(&zv, result->origin);
            datadog_assign_variable(&span->property_origin, &zv);
        }

        if (result->tracestate) {
            ZVAL_STR(&zv, result->tracestate);
            datadog_assign_variable(&span->property_tracestate, &zv);
        }
        ddtrace_otel_sampling_copy(&span->otel_sampling, &result->otel_sampling);

        ZVAL_ARR(&zv, emalloc(sizeof(HashTable)));
        *Z_ARR(zv) = result->tracestate_unknown_dd_keys;
        datadog_assign_variable(&span->property_tracestate_tags, &zv);

        zend_array *existing_baggage = ddtrace_property_array(&span->property_baggage);
        zend_string *key;
        zend_ulong key_i;
        zval *val;
        ZEND_HASH_FOREACH_KEY_VAL(&result->baggage, key_i, key, val) {
            if (key) {
                zend_hash_update(existing_baggage, key, val);
                apply_baggage_span_tags(key, val, root_attributes);
            } else {
                zend_hash_index_update(existing_baggage, key_i, val);
            }
            Z_TRY_ADDREF_P(val);
        } ZEND_HASH_FOREACH_END();
        zend_hash_destroy(&result->baggage);

        if (result->trace_id.low || result->trace_id.high) {
            span->trace_id = result->trace_id;
            span->parent_id = result->parent_id;
            span->trace_flags = result->trace_flags & DDTRACE_TRACE_FLAG_RANDOM;
            ddtrace_update_root_id_properties(span);
#ifdef __linux__
            ddtrace_otel_update_trace_id(span);
#endif
        }
    } else {
        zend_hash_destroy(&DDTRACE_G(propagated_root_span_tags));
        DDTRACE_G(propagated_root_span_tags) = result->propagated_tags;
        zend_hash_destroy(&DDTRACE_G(tracestate_unknown_dd_keys));
        DDTRACE_G(tracestate_unknown_dd_keys) = result->tracestate_unknown_dd_keys;
        zend_hash_copy(&DDTRACE_G(root_span_tags_preset), &result->attributes, NULL);
        if (DDTRACE_G(dd_origin)) {
            zend_string_release(DDTRACE_G(dd_origin));
        }
        DDTRACE_G(dd_origin) = result->origin;
        if (DDTRACE_G(tracestate)) {
            zend_string_release(DDTRACE_G(tracestate));
        }
        DDTRACE_G(tracestate) = result->tracestate;
        ddtrace_otel_sampling_copy(&DDTRACE_G(otel_sampling), &result->otel_sampling);
        zend_hash_destroy(&DDTRACE_G(baggage));
        DDTRACE_G(baggage) = result->baggage;
        zend_string *key;
        zval *val;
        ZEND_HASH_FOREACH_STR_KEY_VAL(&result->baggage, key, val) {
            if (key) {
                apply_baggage_span_tags(key, val, &DDTRACE_G(root_span_tags_preset));
            }
        } ZEND_HASH_FOREACH_END();

        if (result->trace_id.low || result->trace_id.high) {
            DDTRACE_G(distributed_trace_id) = result->trace_id;
            DDTRACE_G(distributed_parent_trace_id) = result->parent_id;
            DDTRACE_G(distributed_trace_flags) = result->trace_flags & DDTRACE_TRACE_FLAG_RANDOM;
        }
    }

    ddtrace_otel_sampling_clear(&result->otel_sampling);
    result->attributes.pDestructor = NULL; // we moved values directly
    zend_hash_destroy(&result->attributes);

    if (result->trace_id.low || result->trace_id.high || result->priority_sampling != DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
        if (span) {
            ZVAL_LONG(&zv, result->priority_sampling);
            datadog_assign_variable(&span->property_propagated_sampling_priority, &zv);
        } else {
            DDTRACE_G(propagated_priority_sampling) = result->priority_sampling;
        }
    }

    if (result->priority_sampling != DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
        bool reset_decision_maker = result->conflicting_sampling_priority || !zend_hash_str_exists(root_attributes, ZEND_STRL("_dd.p.dm"));
        if (reset_decision_maker) {
            if (result->priority_sampling > 0) {
                ZVAL_STRINGL(&zv, "-0", 2);
                zend_hash_str_update(root_attributes, ZEND_STRL("_dd.p.dm"), &zv);
                zend_hash_str_add_empty_element(span ? ddtrace_property_array(&span->property_propagated_tags) : &DDTRACE_G(propagated_root_span_tags), ZEND_STRL("_dd.p.dm"));
            } else {
                zend_hash_str_del(root_attributes, ZEND_STRL("_dd.p.dm"));
            }
        }
        if (!span) {
            DDTRACE_G(default_priority_sampling) = result->priority_sampling;
        } else {
            ddtrace_set_priority_sampling_on_span(span, result->priority_sampling, DD_MECHANISM_DEFAULT);
        }
    }

    if (result->context_headers) { zend_string_release(result->context_headers); }
}

bool ddtrace_read_zai_header(zai_str zai_header, const char *lowercase_header, zend_string **header_value, void *data) {
    UNUSED(lowercase_header, data);
    if (zai_read_header(zai_header, header_value) != ZAI_HEADER_SUCCESS) {
        return false;
    }
    *header_value = zend_string_copy(*header_value);
    return true;
}

bool ddtrace_read_array_header(zai_str zai_header, const char *lowercase_header, zend_string **header_value, void *data) {
    UNUSED(zai_header);
    zend_array *array = (zend_array *) data;
    zval *value = zend_hash_str_find(array, lowercase_header, strlen(lowercase_header));
    if (!value) {
        return false;
    }

    *header_value = zval_get_string(value);
    return true;
}
