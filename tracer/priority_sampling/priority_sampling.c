#include <ext/string_utils.h>
#include "priority_sampling.h"

#include <math.h>

#include <uri_normalization/uri_normalization.h>
#include <json/json.h>

#include "../configuration.h"

#include "../limiter/limiter.h"
#include "../rule_matching.h"
#include "../ddtrace.h"
#include "../random.h"
#include "../span.h"
#include "../span_tags_view.h"
#ifdef __linux__
#include "../otel_context.h"
#endif
#include "components/log/log.h"
#include <ext/agent_info.h>

/* Sampling constants */
static const uint64_t KNUTH_FACTOR = 1111111111111111111ULL;
static const uint64_t MAX_TRACE_ID = ~0ULL;  // 2^64-1 - This represents the maximum value of a Trace ID

ZEND_EXTERN_MODULE_GLOBALS(datadog);

void ddtrace_try_read_agent_rate(void) {
    ddog_CharSlice data;
    if (DDTRACE_G(agent_config_reader) && ddog_agent_remote_config_read(DDTRACE_G(agent_config_reader), &data)) {
        zval json;
        if ((int)data.len > 0 && zai_json_decode_assoc_safe(&json, data.ptr, (int)data.len, 3, true) == SUCCESS) {
            if (Z_TYPE(json) == IS_ARRAY) {
                zval *rules = zend_hash_str_find(Z_ARR(json), ZEND_STRL("rate_by_service"));
                if (rules && Z_TYPE_P(rules) == IS_ARRAY) {
                    if (DDTRACE_G(agent_rate_by_service)) {
                        zai_json_release_persistent_array(DDTRACE_G(agent_rate_by_service));
                    }

                    Z_TRY_ADDREF_P(rules);
                    DDTRACE_G(agent_rate_by_service) = Z_ARR_P(rules);
                }
            }
            zai_json_dtor_pzval(&json);
        }
    }
}

static void dd_update_decision_maker_attribute(ddtrace_root_span_data *root_span, zend_array *attributes,
    enum dd_sampling_mechanism mechanism) {
    zend_long sampling_priority = zval_get_long(&root_span->property_sampling_priority);
    if (Z_TYPE(root_span->property_propagated_sampling_priority) != IS_UNDEF &&
    zval_get_long(&root_span->property_propagated_sampling_priority) == sampling_priority) {
        return;
    }

    if (sampling_priority > 0 && sampling_priority != DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
        zval dm;
        ZVAL_STR(&dm, zend_strpprintf(0, "-%d", mechanism));
        zend_hash_str_update(attributes, ZEND_STRL("_dd.p.dm"), &dm);
        zend_hash_str_add_empty_element(ddtrace_property_array(&root_span->property_propagated_tags), ZEND_STRL("_dd.p.dm"));
    } else {
        zend_hash_str_del(attributes, ZEND_STRL("_dd.p.dm"));
    }
}

static void dd_format_knuth_sampling_rate(double sample_rate, char buf[32], size_t *len) {
#if PHP_VERSION_ID < 80100
    int is_negative;
#else
    bool is_negative;
#endif
    php_conv_fp('F', sample_rate, false, 6, '.', &is_negative, buf, len); // F for fixed point vs scientific notation

    while (*len > 1 && buf[*len - 1] == '0') {
        --(*len);
    }
    if (*len > 1 && buf[*len - 1] == '.') {
        --(*len);
    }
}

static void dd_update_knuth_sampling_rate_attribute(ddtrace_root_span_data *root_span, zend_array *attributes, double sample_rate) {
    char buf[32];
    size_t len;
    dd_format_knuth_sampling_rate(sample_rate, buf, &len);

    // Skip update if already set to the same value
    zval *existing = zend_hash_str_find_deref(attributes, ZEND_STRL("_dd.p.ksr"));
    if (existing && Z_TYPE_P(existing) == IS_STRING && zend_string_equals_cstr(Z_STR_P(existing), buf, len) == 0) {
        return;
    }

    zval ksr;
    ZVAL_STRINGL(&ksr, buf, len);
    zend_hash_str_update(attributes, ZEND_STRL("_dd.p.ksr"), &ksr);
    zend_hash_str_add_empty_element(ddtrace_property_array(&root_span->property_propagated_tags), ZEND_STRL("_dd.p.ksr"));
}

typedef struct {
    zval *service;
    zval *name;
    zval *resource;
    zend_array *attributes;
    ddtrace_span_data *native_span;
} ddtrace_sampling_span_view;

static ddtrace_sampling_span_view dd_span_view_from_native(ddtrace_span_data *span) {
    zval *service = &span->property_service;
    zval *resource = &span->property_resource;
    if (span->std.ce == ddtrace_ce_root_span_data) {
        ddtrace_span_data *inferred_span = ddtrace_get_inferred_span(ROOTSPANDATA(&span->std));
        if (inferred_span) {
            service = &inferred_span->property_service;
            resource = &inferred_span->property_resource;
        }
    }
    return (ddtrace_sampling_span_view){
        .service = service,
        .name = &span->property_name,
        .resource = resource,
        .attributes = ddtrace_property_array(&span->property_attributes),
        .native_span = span,
    };
}

static bool dd_check_sampling_rule_view(zend_array *rule, const ddtrace_sampling_span_view *view) {
    zval *rule_pattern;
    if ((rule_pattern = zend_hash_str_find(rule, ZEND_STRL("service")))) {
        if (view->service && Z_TYPE_P(view->service) == IS_STRING) {
            zval *mapped_service = zend_hash_find(get_DD_SERVICE_MAPPING(), Z_STR_P(view->service));
            if (!mapped_service) {
                mapped_service = view->service;
            }
            if (!dd_rule_matches(rule_pattern, mapped_service, get_DD_TRACE_SAMPLING_RULES_FORMAT())) {
                return false;
            }
        }
    }
    if ((rule_pattern = zend_hash_str_find(rule, ZEND_STRL("name")))) {
        if (!dd_rule_matches(rule_pattern, view->name, get_DD_TRACE_SAMPLING_RULES_FORMAT())) {
            return false;
        }
    }
    if ((rule_pattern = zend_hash_str_find(rule, ZEND_STRL("resource")))) {
        if (!dd_rule_matches(rule_pattern, view->resource, get_DD_TRACE_SAMPLING_RULES_FORMAT())) {
            return false;
        }
    }
    if ((rule_pattern = zend_hash_str_find(rule, ZEND_STRL("tags"))) && Z_TYPE_P(rule_pattern) == IS_ARRAY) {
        zend_array *tag_rules = Z_ARR_P(rule_pattern);
        zend_string *tag_name;
        ZEND_HASH_FOREACH_STR_KEY_VAL(tag_rules, tag_name, rule_pattern) {
            if (tag_name) {
                if (view->native_span) {
                    // Keys aliasing span properties (component, span.kind, ...) match like the $meta view reads them.
                    zval value;
                    if (!ddtrace_span_read_tag(view->native_span, tag_name, &value)) {
                        return false;
                    }
                    bool matches = dd_rule_matches(rule_pattern, &value, get_DD_TRACE_SAMPLING_RULES_FORMAT());
                    zval_ptr_dtor(&value);
                    if (!matches) {
                        return false;
                    }
                } else {
                    zval *tag_val = view->attributes ? zend_hash_find_deref(view->attributes, tag_name) : NULL;
                    if (!tag_val || !dd_rule_matches(rule_pattern, tag_val, get_DD_TRACE_SAMPLING_RULES_FORMAT())) {
                        return false;
                    }
                }
            }
        } ZEND_HASH_FOREACH_END();
    }

    return true;
}

// If there is one rule matching in *ANY* span, then all further rules are ignored.
// Thus we check only rules until a specific index then.
static ddtrace_rule_result dd_match_rules_view(const ddtrace_sampling_span_view *view, bool eval_root, int skip_at) {
    int index = -3;

    if (++index >= skip_at) {
        return (ddtrace_rule_result){ .sampling_rate = 0, .rule = INT32_MAX, .mechanism = DD_MECHANISM_RULE };
    }

    if (view->attributes && zend_hash_str_find(view->attributes, ZEND_STRL("manual.keep"))) {
        // manual.keep and manual.drop count as manual
        return (ddtrace_rule_result){ .sampling_rate = 1, .rule = -2, .mechanism = DD_MECHANISM_MANUAL };
    }

    if (++index >= skip_at) {
        return (ddtrace_rule_result){ .sampling_rate = 0, .rule = INT32_MAX, .mechanism = DD_MECHANISM_RULE };
    }
    if (view->attributes && zend_hash_str_find(view->attributes, ZEND_STRL("manual.drop"))) {
        return (ddtrace_rule_result){ .sampling_rate = 0, .rule = -1, .mechanism = DD_MECHANISM_MANUAL };
    }

    zval *rule;
    if (get_global_DD_APM_TRACING_ENABLED()) {
        ZEND_HASH_FOREACH_VAL(get_DD_TRACE_SAMPLING_RULES(), rule) {
            if (++index >= skip_at) {
                break;
            }

            if (Z_TYPE_P(rule) != IS_ARRAY) {
                continue;
            }

            if (!eval_root) {
                zval *applies = zend_hash_str_find(Z_ARR_P(rule), ZEND_STRL("target_span"));
                if (!applies || Z_TYPE_P(applies) != IS_STRING || !zend_string_equals_literal(Z_STR_P(applies), "any")) {
                    continue;
                }
            }

            if (dd_check_sampling_rule_view(Z_ARR_P(rule), view)) {
                zval *sample_rate_zv = zend_hash_str_find(Z_ARR_P(rule), ZEND_STRL("sample_rate"));
                zval *provenance_zv = zend_hash_str_find(Z_ARR_P(rule), ZEND_STRL("_provenance"));
                enum dd_sampling_mechanism mechanism = DD_MECHANISM_RULE;
                if (provenance_zv && Z_TYPE_P(provenance_zv) == IS_STRING) {
                    if (zend_string_equals_literal(Z_STR_P(provenance_zv), "customer")) {
                        mechanism = DD_MECHANISM_REMOTE_USER_RULE;
                    } else if (zend_string_equals_literal(Z_STR_P(provenance_zv), "dynamic")) {
                        mechanism = DD_MECHANISM_REMOTE_DYNAMIC_RULE;
                    }
                }
                return (ddtrace_rule_result){ .sampling_rate = sample_rate_zv ? zval_get_double(sample_rate_zv) : 1, .rule = index, .mechanism = mechanism };
            }
        } ZEND_HASH_FOREACH_END();
    }

    return (ddtrace_rule_result){ .sampling_rate = 0, .rule = INT32_MAX, .mechanism = DD_MECHANISM_RULE };
}

static ddtrace_rule_result dd_match_rules(ddtrace_span_data *span, bool eval_root, int skip_at) {
    ddtrace_sampling_span_view view = dd_span_view_from_native(span);
    return dd_match_rules_view(&view, eval_root, skip_at);
}

void ddtrace_decide_on_closed_span_sampling(ddtrace_span_data *span) {
    ddtrace_root_span_data *root = span->root;

    if (zval_get_long(&root->property_propagated_sampling_priority) > 0) {
        return;
    }

    ddtrace_rule_result result = dd_match_rules(span, &root->span == span && !root->parent_id, root->sampling_rule.rule);
    if (result.rule != INT32_MAX) {
        LOGEV(DEBUG, {
            smart_str buf = {0};
            const char *rule_str = "<unknown>";
            if (result.rule == -2) {
                rule_str = "manual.keep";
            } else if (result.rule == -1) {
                rule_str = "manual.drop";
            } else {
                zval *rule = ZEND_HASH_ELEMENT(get_DD_TRACE_SAMPLING_RULES(), result.rule);
                zai_json_encode(&buf, rule, 0);
                if (buf.s) {
                    smart_str_0(&buf);
                    rule_str = ZSTR_VAL(buf.s);
                }
            }
            log("Evaluated sampling rules for span %" PRIu64 " on trace %s. Matched rule %s.", span->span_id, Z_STRVAL(span->root->property_trace_id), rule_str);
            smart_str_free(&buf);
        });
        root->sampling_rule = result;
    }
}

static ddtrace_rule_result dd_decide_on_open_span_sampling(ddtrace_root_span_data *root) {
    ddtrace_span_properties *span_props = root->stack->active;

    if (!span_props) {
        return root->sampling_rule;
    }

    ddtrace_rule_result result = root->sampling_rule;
    do {
        ddtrace_span_data *span = SPANDATA(span_props);
        bool is_root = &root->span == span && (!root->parent_id || zval_get_long(&root->property_propagated_sampling_priority) == DDTRACE_PRIORITY_SAMPLING_UNKNOWN);
        ddtrace_rule_result new_result = dd_match_rules(span, is_root, result.rule);
        if (new_result.rule != INT32_MAX) {
            result = new_result;
        }
    } while ((span_props = span_props->parent));

    return result;
}

typedef struct {
    bool decided;
    int priority;
    enum dd_sampling_mechanism mechanism;
    bool explicit_rule;
    bool limited;
    double sample_rate;
    double limit_psr;
    enum ddtrace_trace_limited trace_is_limited;
    bool has_rule_psr;
    bool has_agent_psr;
    bool has_ksr;
    bool has_otel_probability;
} ddtrace_sampling_decision;

static ddtrace_sampling_decision dd_evaluate_sampling_core(
    uint64_t trace_id_low,
    const char *trace_id_str,
    bool is_trace_root,
    zend_long propagated_priority,
    ddtrace_rule_result result,
    zval *service,
    zval *env,
    enum ddtrace_trace_limited trace_is_limited
) {
    ddtrace_sampling_decision out = {
        .decided = false,
        .priority = PRIORITY_SAMPLING_AUTO_REJECT,
        .mechanism = DD_MECHANISM_DEFAULT,
        .explicit_rule = true,
        .limited = false,
        .sample_rate = 0,
        .limit_psr = 0,
        .trace_is_limited = trace_is_limited,
        .has_rule_psr = false,
        .has_agent_psr = false,
        .has_ksr = false,
        .has_otel_probability = false,
    };

    if (is_trace_root || propagated_priority == DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
        // when we sample, we need to fetch the env first
        datadog_apply_agent_info();

        double default_sample_rate = get_DD_TRACE_SAMPLE_RATE();
        out.sample_rate = default_sample_rate >= 0 ? default_sample_rate : 1;

        if (result.rule != INT32_MAX) {
            out.sample_rate = result.sampling_rate;
        } else if (default_sample_rate >= 0) {
            result.mechanism = DD_MECHANISM_RULE;
        } else {
            out.explicit_rule = false;

            ddtrace_try_read_agent_rate();
            // if we have an empty env... we can default to the cluster env.
            if (ZSTR_LEN(get_DD_ENV()) && Z_TYPE_P(env) == IS_STRING && Z_STRLEN_P(env) == 0) {
                zval_ptr_dtor(env);
                ZVAL_STR_COPY(env, get_DD_ENV());
            }

            if (DDTRACE_G(agent_rate_by_service)) {
                zval *sample_rate_zv = NULL;
                if (Z_TYPE_P(service) == IS_STRING && Z_TYPE_P(env) == IS_STRING) {
                    zend_string *sample_key = zend_strpprintf(0, "service:%.*s,env:%.*s", (int) Z_STRLEN_P(service), Z_STRVAL_P(service),
                                                              (int) Z_STRLEN_P(env), Z_STRVAL_P(env));
                    sample_rate_zv = zend_hash_find(DDTRACE_G(agent_rate_by_service), sample_key);
                    zend_string_release(sample_key);
                }
                if (!sample_rate_zv) {
                    // Default rate if no service+env pair matches
                    sample_rate_zv = zend_hash_str_find(DDTRACE_G(agent_rate_by_service), ZEND_STRL("service:,env:"));
                    if (sample_rate_zv) {
                        LOG(DEBUG, "Evaluated agent sampling rules for root span for trace %s and applied a default sample_rate of %f",
                            trace_id_str, zval_get_double(sample_rate_zv));
                    }
                } else {
                    LOG(DEBUG, "Evaluated agent sampling rules for root span for trace %s (service: %s, env: %s) and found a sample_rate of %f",
                        trace_id_str, Z_STRVAL_P(service), Z_STRVAL_P(env), zval_get_double(sample_rate_zv));
                }
                if (sample_rate_zv) {
                    out.sample_rate = zval_get_double(sample_rate_zv);
                }
            }
        }
    } else if (result.rule == INT32_MAX) {
        return out;
    } else {
        out.sample_rate = result.sampling_rate;
    }

    if (out.sample_rate > 1) {
        out.sample_rate = 1;
    } else if (out.sample_rate < 0) {
        out.sample_rate = 0;
    }

    // this must be stable on re-evaluation
    bool sampling = (trace_id_low * KNUTH_FACTOR) <= (out.sample_rate * MAX_TRACE_ID);
    if (result.mechanism != DD_MECHANISM_MANUAL && ddtrace_limiter_active() && sampling) {
        if (out.trace_is_limited == DD_TRACE_LIMIT_UNCHECKED) {
            out.trace_is_limited = ddtrace_limiter_allow() ? DD_TRACE_UNLIMITED : DD_TRACE_LIMITED;
        }
        out.limited = out.trace_is_limited == DD_TRACE_LIMITED;
    }

    if (out.explicit_rule) {
        out.mechanism = result.mechanism;
        out.priority = sampling && !out.limited ? PRIORITY_SAMPLING_USER_KEEP : PRIORITY_SAMPLING_USER_REJECT;
        if (out.mechanism != DD_MECHANISM_MANUAL) {
            out.has_rule_psr = true;
            out.has_ksr = true;
        }
    } else {
        // manual if it's not just inherited, otherwise this value is irrelevant (as sampling priority will be default)
        out.mechanism = DDTRACE_G(agent_rate_by_service) ? DD_MECHANISM_AGENT_RATE : DD_MECHANISM_DEFAULT;
        out.priority = sampling && !out.limited ? PRIORITY_SAMPLING_AUTO_KEEP : PRIORITY_SAMPLING_AUTO_REJECT;
        out.has_agent_psr = true;
        out.has_ksr = out.mechanism == DD_MECHANISM_AGENT_RATE;
    }

    if (out.limited) {
        out.limit_psr = ddtrace_limiter_rate();
    }

    out.has_otel_probability = !(out.mechanism == DD_MECHANISM_MANUAL || out.mechanism == DD_MECHANISM_ASM || out.limited || out.sample_rate <= 0);
    out.decided = true;
    return out;
}

// When the priority is inherited from distributed tracing, and then only when drop, *only* target_span: any rule sampling (with limiter) is applied (no agent sampling)
static void dd_decide_on_sampling(ddtrace_root_span_data *span) {
    bool is_trace_root = !span->parent_id;
    zend_array *attributes = ddtrace_property_array(&span->property_attributes);
    zend_long propagated_priority = zval_get_long(&span->property_propagated_sampling_priority);

    ddtrace_rule_result result = dd_decide_on_open_span_sampling(span);
    ddtrace_sampling_decision decision = dd_evaluate_sampling_core(
        span->trace_id.low,
        Z_STRVAL(span->property_trace_id),
        is_trace_root,
        propagated_priority,
        result,
        &span->property_service,
        &span->property_env,
        span->trace_is_limited
    );

    if (!decision.decided) {
        // If we are in propagated mode, we only consider rules applying to all spans, hence default handling is not active
        // But let's restore the sampling priority to reject in case it was reset to avoid invalid values
        if (zval_get_long(&span->property_sampling_priority) == DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
            zval priority_zv;
            ZVAL_LONG(&priority_zv, PRIORITY_SAMPLING_AUTO_REJECT);
            datadog_assign_variable(&span->property_sampling_priority, &priority_zv);
#ifdef __linux__
            ddtrace_otel_update_trace_flags(span);
#endif
        }
        zend_hash_str_del(attributes, ZEND_STRL("_dd.p.ksr"));
        return;
    }

    span->trace_is_limited = decision.trace_is_limited;

    zval sample_rate_zv;
    ZVAL_DOUBLE(&sample_rate_zv, decision.sample_rate);

    if (decision.explicit_rule) {
        if (decision.has_rule_psr) {
            zend_hash_str_update(attributes, ZEND_STRL("_dd.rule_psr"), &sample_rate_zv);
        } else {
            zend_hash_str_del(attributes, ZEND_STRL("_dd.rule_psr"));
        }
        if (decision.has_ksr) {
            dd_update_knuth_sampling_rate_attribute(span, attributes, decision.sample_rate);
        } else {
            zend_hash_str_del(attributes, ZEND_STRL("_dd.p.ksr"));
        }
        zend_hash_str_del(attributes, ZEND_STRL("_dd.agent_psr"));
    } else {
        zend_hash_str_update(attributes, ZEND_STRL("_dd.agent_psr"), &sample_rate_zv);
        if (decision.has_ksr) {
            dd_update_knuth_sampling_rate_attribute(span, attributes, decision.sample_rate);
        } else {
            zend_hash_str_del(attributes, ZEND_STRL("_dd.p.ksr"));
        }
    }

    if (decision.limited) {
        zval limit_zv;
        ZVAL_DOUBLE(&limit_zv, decision.limit_psr);
        zend_hash_str_update(attributes, ZEND_STRL("_dd.limit_psr"), &limit_zv);
    }

    if (decision.has_otel_probability) {
        ddtrace_otel_sampling_decide_probability(&span->otel_sampling, span->trace_id.low, decision.priority, decision.sample_rate);
    } else {
        ddtrace_otel_sampling_decide_non_probability(&span->otel_sampling);
    }

    zval priority_zv;
    ZVAL_LONG(&priority_zv, decision.priority);
    datadog_assign_variable(&span->property_sampling_priority, &priority_zv);
#ifdef __linux__
    ddtrace_otel_update_trace_flags(span);
#endif
    dd_update_decision_maker_attribute(span, attributes, decision.mechanism);
}

void ddtrace_sample_trace_from_php(
    zval *return_value,
    zend_string *trace_id_hex,
    zend_array *spans,
    bool has_parent,
    bool has_propagated_priority,
    zend_long propagated_priority,
    zend_string *root_service,
    zend_string *root_env,
    bool has_limiter_state,
    zend_long limiter_state
) {
    array_init(return_value);

    enum ddtrace_trace_limited trace_is_limited = DD_TRACE_LIMIT_UNCHECKED;
    if (has_limiter_state && (limiter_state == DD_TRACE_LIMITED || limiter_state == DD_TRACE_UNLIMITED)) {
        trace_is_limited = (enum ddtrace_trace_limited)limiter_state;
    }

    zend_long effective_propagated_priority = has_propagated_priority ? propagated_priority : DDTRACE_PRIORITY_SAMPLING_UNKNOWN;

    // Inherited keep decision stays unchanged regardless of rules, matching ddtrace_fetch_priority_sampling_from_span.
    if (has_propagated_priority && propagated_priority > 0 && propagated_priority != DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
        add_assoc_long(return_value, "priority", propagated_priority);
        add_assoc_long(return_value, "mechanism", DD_MECHANISM_DEFAULT);
        add_assoc_null(return_value, "sample_rate");
        add_assoc_null(return_value, "decision_maker");
        add_assoc_null(return_value, "rule_psr");
        add_assoc_null(return_value, "agent_psr");
        add_assoc_null(return_value, "limit_psr");
        add_assoc_null(return_value, "ksr");
        add_assoc_long(return_value, "limiter_state", (zend_long)trace_is_limited);
        add_assoc_null(return_value, "otel_rv");
        add_assoc_null(return_value, "otel_th");
        return;
    }

    datadog_trace_id trace_id = ddtrace_parse_hex_trace_id(ZSTR_VAL(trace_id_hex), ZSTR_LEN(trace_id_hex));

    ddtrace_rule_result result = { .sampling_rate = 0, .rule = INT32_MAX, .mechanism = DD_MECHANISM_RULE };
    zval null_zv;
    ZVAL_NULL(&null_zv);

    zval *span_zv;
    ZEND_HASH_FOREACH_VAL(spans, span_zv) {
        ZVAL_DEREF(span_zv);
        if (Z_TYPE_P(span_zv) != IS_ARRAY) {
            continue;
        }
        zend_array *span_arr = Z_ARR_P(span_zv);

        zval *service_zv = zend_hash_str_find_deref(span_arr, ZEND_STRL("service"));
        zval *name_zv = zend_hash_str_find_deref(span_arr, ZEND_STRL("name"));
        zval *resource_zv = zend_hash_str_find_deref(span_arr, ZEND_STRL("resource"));
        zval *tags_zv = zend_hash_str_find_deref(span_arr, ZEND_STRL("tags"));
        zval *is_root_zv = zend_hash_str_find_deref(span_arr, ZEND_STRL("is_root"));

        bool span_is_root = is_root_zv ? zend_is_true(is_root_zv) : false;
        bool eval_root = span_is_root && (!has_parent || effective_propagated_priority == DDTRACE_PRIORITY_SAMPLING_UNKNOWN);

        ddtrace_sampling_span_view view = {
            .service = service_zv ? service_zv : &null_zv,
            .name = name_zv ? name_zv : &null_zv,
            .resource = resource_zv ? resource_zv : &null_zv,
            .attributes = (tags_zv && Z_TYPE_P(tags_zv) == IS_ARRAY) ? Z_ARR_P(tags_zv) : NULL,
            .native_span = NULL,
        };

        ddtrace_rule_result new_result = dd_match_rules_view(&view, eval_root, result.rule);
        if (new_result.rule != INT32_MAX) {
            result = new_result;
        }
    } ZEND_HASH_FOREACH_END();

    zval service_zv, env_zv;
    if (root_service) {
        ZVAL_STR_COPY(&service_zv, root_service);
    } else {
        ZVAL_EMPTY_STRING(&service_zv);
    }
    if (root_env) {
        ZVAL_STR_COPY(&env_zv, root_env);
    } else {
        ZVAL_EMPTY_STRING(&env_zv);
    }

    ddtrace_sampling_decision decision = dd_evaluate_sampling_core(
        trace_id.low,
        ZSTR_VAL(trace_id_hex),
        !has_parent,
        effective_propagated_priority,
        result,
        &service_zv,
        &env_zv,
        trace_is_limited
    );

    zval_ptr_dtor(&service_zv);
    zval_ptr_dtor(&env_zv);

    if (!decision.decided) {
        zend_long fallback_priority = effective_propagated_priority == DDTRACE_PRIORITY_SAMPLING_UNKNOWN
            ? PRIORITY_SAMPLING_AUTO_REJECT
            : effective_propagated_priority;
        add_assoc_long(return_value, "priority", fallback_priority);
        add_assoc_long(return_value, "mechanism", DD_MECHANISM_DEFAULT);
        add_assoc_null(return_value, "sample_rate");
        add_assoc_null(return_value, "decision_maker");
        add_assoc_null(return_value, "rule_psr");
        add_assoc_null(return_value, "agent_psr");
        add_assoc_null(return_value, "limit_psr");
        add_assoc_null(return_value, "ksr");
        add_assoc_long(return_value, "limiter_state", (zend_long)decision.trace_is_limited);
        add_assoc_null(return_value, "otel_rv");
        add_assoc_null(return_value, "otel_th");
        return;
    }

    add_assoc_long(return_value, "priority", decision.priority);
    add_assoc_long(return_value, "mechanism", decision.mechanism);
    add_assoc_double(return_value, "sample_rate", decision.sample_rate);

    if ((!has_propagated_priority || propagated_priority != decision.priority) &&
        decision.priority > 0 && decision.priority != DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
        zend_string *dm = zend_strpprintf(0, "-%d", decision.mechanism);
        add_assoc_str(return_value, "decision_maker", dm);
    } else {
        add_assoc_null(return_value, "decision_maker");
    }

    if (decision.has_rule_psr) {
        add_assoc_double(return_value, "rule_psr", decision.sample_rate);
    } else {
        add_assoc_null(return_value, "rule_psr");
    }

    if (decision.has_agent_psr) {
        add_assoc_double(return_value, "agent_psr", decision.sample_rate);
    } else {
        add_assoc_null(return_value, "agent_psr");
    }

    if (decision.limited) {
        add_assoc_double(return_value, "limit_psr", decision.limit_psr);
    } else {
        add_assoc_null(return_value, "limit_psr");
    }

    if (decision.has_ksr) {
        char ksr_buf[32];
        size_t ksr_len;
        dd_format_knuth_sampling_rate(decision.sample_rate, ksr_buf, &ksr_len);
        add_assoc_stringl(return_value, "ksr", ksr_buf, ksr_len);
    } else {
        add_assoc_null(return_value, "ksr");
    }

    add_assoc_long(return_value, "limiter_state", (zend_long)decision.trace_is_limited);

    ddtrace_otel_sampling_state otel_sampling = DDTRACE_OTEL_SAMPLING_STATE_INIT;
    if (decision.has_otel_probability) {
        ddtrace_otel_sampling_decide_probability(&otel_sampling, trace_id.low, decision.priority, decision.sample_rate);
    } else {
        ddtrace_otel_sampling_decide_non_probability(&otel_sampling);
    }

    if (otel_sampling.random_value != DDTRACE_OTEL_SAMPLING_UNSET) {
        char rv_buf[16];
        snprintf(rv_buf, sizeof(rv_buf), "%014" PRIx64, otel_sampling.random_value);
        add_assoc_stringl(return_value, "otel_rv", rv_buf, 14);
    } else {
        add_assoc_null(return_value, "otel_rv");
    }

    if (otel_sampling.threshold != DDTRACE_OTEL_SAMPLING_UNSET) {
        if (otel_sampling.threshold) {
            char th_buf[16];
            size_t th_len = (size_t)snprintf(th_buf, sizeof(th_buf), "%014" PRIx64, otel_sampling.threshold);
            while (th_len > 1 && th_buf[th_len - 1] == '0') {
                --th_len;
            }
            add_assoc_stringl(return_value, "otel_th", th_buf, th_len);
        } else {
            add_assoc_stringl(return_value, "otel_th", "0", 1);
        }
    } else {
        add_assoc_null(return_value, "otel_th");
    }

    ddtrace_otel_sampling_clear(&otel_sampling);
}

zend_long ddtrace_fetch_priority_sampling_from_root(void) {
    if (!DDTRACE_G(active_stack)->root_span) {
        return DDTRACE_G(default_priority_sampling);
    }

    return ddtrace_fetch_priority_sampling_from_span(DDTRACE_G(active_stack)->root_span);
}

zend_long ddtrace_fetch_priority_sampling_from_span(ddtrace_root_span_data *root_span) {
    if (Z_TYPE(root_span->property_sampling_priority) == IS_UNDEF || Z_LVAL(root_span->property_sampling_priority) == DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
        root_span->explicit_sampling_priority = false;
    }

    bool decide = !root_span->explicit_sampling_priority;

    if (decide) {
        // If a decision of keep was inherited the sampling decision stays unchanged, regardless of the rules
        int sampling_priority = zval_get_long(&root_span->property_sampling_priority);
        if (zval_get_long(&root_span->property_propagated_sampling_priority) > 0 &&
            (sampling_priority == PRIORITY_SAMPLING_USER_KEEP || sampling_priority == PRIORITY_SAMPLING_AUTO_KEEP)) {
            decide = false;
        }
    }

    if (decide) {
        dd_decide_on_sampling(root_span);
    }

    return zval_get_long(&root_span->property_sampling_priority);
}

void ddtrace_set_priority_sampling_on_root(zend_long priority, enum dd_sampling_mechanism mechanism) {
    ddtrace_root_span_data *root_span = DDTRACE_G(active_stack)->root_span;

    if (!root_span) {
        return;
    }

    ddtrace_set_priority_sampling_on_span(root_span, priority, mechanism);
}

void ddtrace_set_priority_sampling_on_span(ddtrace_root_span_data *root_span, zend_long priority, enum dd_sampling_mechanism mechanism) {
    zval zv;
    ZVAL_LONG(&zv, priority);
    datadog_assign_variable(&root_span->property_sampling_priority, &zv);
#ifdef __linux__
    ddtrace_otel_update_trace_flags(root_span);
#endif

    if (priority != DDTRACE_PRIORITY_SAMPLING_UNKNOWN) {
        dd_update_decision_maker_attribute(root_span, ddtrace_property_array(&root_span->property_attributes), mechanism);
        // Default is never explicit - e.g. distributed tracing.
        root_span->explicit_sampling_priority = mechanism != DD_MECHANISM_DEFAULT;
        if (mechanism != DD_MECHANISM_DEFAULT) {
            ddtrace_otel_sampling_decide_non_probability(&root_span->otel_sampling);
        }
    }
}
