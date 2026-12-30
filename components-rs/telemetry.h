// Copyright 2021-Present Datadog, Inc. https://www.datadoghq.com/
// SPDX-License-Identifier: Apache-2.0


#ifndef DDOG_TELEMETRY_H
#define DDOG_TELEMETRY_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <stdio.h>
#include "common.h"

/**
 * # Safety
 * * builder should be a non null pointer to a null pointer to a builder
 */
ddog_MaybeError ddog_telemetry_builder_instantiate(struct ddog_TelemetryWorkerBuilder **out_builder,
                                                   ddog_CharSlice service_name,
                                                   ddog_CharSlice language_name,
                                                   ddog_CharSlice language_version,
                                                   ddog_CharSlice tracer_version);

/**
 * # Safety
 * * builder should be a non null pointer to a null pointer to a builder
 */
ddog_MaybeError ddog_telemetry_builder_instantiate_with_hostname(struct ddog_TelemetryWorkerBuilder **out_builder,
                                                                 ddog_CharSlice hostname,
                                                                 ddog_CharSlice service_name,
                                                                 ddog_CharSlice language_name,
                                                                 ddog_CharSlice language_version,
                                                                 ddog_CharSlice tracer_version);

ddog_MaybeError ddog_telemetry_builder_with_native_deps(struct ddog_TelemetryWorkerBuilder *builder,
                                                        bool include_native_deps);

ddog_MaybeError ddog_telemetry_builder_with_rust_shared_lib_deps(struct ddog_TelemetryWorkerBuilder *builder,
                                                                 bool include_rust_shared_lib_deps);

/**
 * Sets the interval between heartbeats, in milliseconds. 0 restores the default (60 seconds).
 */
ddog_MaybeError ddog_telemetry_builder_with_heartbeat_interval_ms(struct ddog_TelemetryWorkerBuilder *builder,
                                                                  uint64_t interval_ms);

/**
 * Sets the interval between extended heartbeats, in milliseconds. 0 restores the default
 * (24 hours).
 */
ddog_MaybeError ddog_telemetry_builder_with_extended_heartbeat_interval_ms(struct ddog_TelemetryWorkerBuilder *builder,
                                                                           uint64_t interval_ms);

/**
 * Sets the maximum number of endpoints serialized into one payload. 0 restores the default
 * (300).
 */
ddog_MaybeError ddog_telemetry_builder_with_endpoints_message_limit(struct ddog_TelemetryWorkerBuilder *builder,
                                                                    uint32_t limit);

/**
 * Enables or disables direct submission to the intake. This rewrites the path of the
 * endpoint, if one is set; an endpoint set afterwards also takes the setting into account.
 */
ddog_MaybeError ddog_telemetry_builder_with_direct_submission_enabled(struct ddog_TelemetryWorkerBuilder *builder,
                                                                      bool enabled);

ddog_MaybeError ddog_telemetry_builder_with_config(struct ddog_TelemetryWorkerBuilder *builder,
                                                   ddog_CharSlice name,
                                                   ddog_CharSlice value,
                                                   enum ddog_ConfigurationOrigin origin,
                                                   ddog_CharSlice config_id,
                                                   struct ddog_Option_U64 seq_id);

/**
 * Sets the install signature reported in the `app-started` event (and the extended heartbeat).
 *
 * Any empty slice leaves the corresponding field unset. If all three are empty, no install
 * signature is sent at all.
 */
ddog_MaybeError ddog_telemetry_builder_with_install_signature(struct ddog_TelemetryWorkerBuilder *builder,
                                                              ddog_CharSlice install_id,
                                                              ddog_CharSlice install_type,
                                                              ddog_CharSlice install_time);

/**
 * Sets the state of a product reported in the `app-started` event (and the extended heartbeat).
 *
 * Call it once per product; a repeated `name` replaces the earlier entry. Unlike
 * `ddog_telemetry_handle_add_product_change`, the product is guaranteed to be part of
 * `app-started` instead of racing with the worker start.
 *
 * * `version`: an empty slice means no version.
 * * `error_message`: an empty slice means the product has no error, and `error_code` is ignored.
 *
 * # Safety
 *
 * * `builder` must be a valid, exclusive reference to a live `TelemetryWorkerBuilder`.
 * * Every `CharSlice` must point to `len` readable bytes (the pointer may be null only when `len`
 *   is 0) and must not be mutated during the call. Strings that are not valid UTF-8 return an
 *   error.
 */
ddog_MaybeError ddog_telemetry_builder_with_product(struct ddog_TelemetryWorkerBuilder *builder,
                                                    ddog_CharSlice name,
                                                    bool enabled,
                                                    ddog_CharSlice version,
                                                    int64_t error_code,
                                                    ddog_CharSlice error_message);

/**
 * Shares a mutable metadata handle with the worker.
 *
 * The worker reads its identity (runtime id, sessions) from the handle. The builder-level
 * `ddog_telemetry_builder_with_str_runtime_id` is ignored while a handle is set. All clones
 * of the handle share one state: the worker reads the current values when it builds each
 * payload, so later changes made through the `ddog_mutable_metadata_*` functions are
 * visible to it.
 *
 * The handle is cloned: the caller keeps ownership and must still free its own handle with
 * `ddog_mutable_metadata_free`.
 *
 * # Safety
 * * `telemetry_builder` must be a valid, non-null pointer to a live builder, not dropped during
 *   the call. `metadata` is null or a handle that stays alive for the duration of the call.
 */
ddog_MaybeError ddog_telemetry_builder_set_mutable_metadata(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                            const ddog_MutableMetadataHandle *metadata);

/**
 * Builds the telemetry worker and return a handle to it
 *
 * # Safety
 * * handle should be a non null pointer to a null pointer
 */
ddog_MaybeError ddog_telemetry_builder_run(struct ddog_TelemetryWorkerBuilder *builder,
                                           ddog_TelemetryWorkerHandle **out_handle);

/**
 * Builds the telemetry worker and return a handle to it. The worker will only process and send
 * telemetry metrics and telemetry logs. Any lifecyle/dependency/configuration event will be
 * ignored
 *
 * # Safety
 * * handle should be a non null pointer to a null pointer
 */
ddog_MaybeError ddog_telemetry_builder_run_metric_logs(struct ddog_TelemetryWorkerBuilder *builder,
                                                       ddog_TelemetryWorkerHandle **out_handle);

/**
 * Builds the telemetry worker and its handle, without starting a thread or a runtime.
 *
 * Returns the worker as a `ddog_DynWorker`, meant to be spawned on a shared runtime with
 * `ddog_shared_runtime_spawn_worker` from the shared-runtime FFI. Until the worker runs,
 * the handle only queues messages. If the worker is never spawned, free it with
 * `ddog_shared_runtime_worker_free` instead.
 *
 * Stop the worker through the shared runtime: flush with `ddog_shared_runtime_worker_flush`,
 * stop it with `ddog_shared_runtime_worker_stop` (which runs the final flush), or tear the
 * whole runtime down with `ddog_shared_runtime_shutdown`.
 * `ddog_telemetry_handle_wait_for_shutdown` and `ddog_telemetry_handle_wait_for_shutdown_ms`
 * log an error and return without blocking in this mode.
 *
 * # Safety
 * * `out_handle` and `out_worker` must be non-null pointers to uninitialized (or disposable)
 *   slots.
 */
ddog_MaybeError ddog_telemetry_builder_build_worker(struct ddog_TelemetryWorkerBuilder *builder,
                                                    ddog_TelemetryWorkerHandle **out_handle,
                                                    struct ddog_DynWorker **out_worker);

/**
 * Sets the telemetry endpoint from its component parts.
 *
 * * `api_key` / `test_token`: ignored when empty.
 * * `timeout_ms`: pass 0 to keep the existing/default timeout.
 */
ddog_MaybeError ddog_telemetry_builder_with_endpoint_config_endpoint(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                     ddog_CharSlice url,
                                                                     ddog_CharSlice api_key,
                                                                     uint64_t timeout_ms,
                                                                     ddog_CharSlice test_token,
                                                                     bool use_system_resolver);

/**
 * Sets the endpoint property from its component parts.
 *
 * Available properties:
 *
 * * config.endpoint
 */
ddog_MaybeError ddog_telemetry_builder_with_property_endpoint(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                              enum ddog_TelemetryWorkerBuilderEndpointProperty _property,
                                                              ddog_CharSlice url,
                                                              ddog_CharSlice api_key,
                                                              uint64_t timeout_ms,
                                                              ddog_CharSlice test_token,
                                                              bool use_system_resolver);

/**
 * Sets a named endpoint property from its component parts.
 *
 * Available properties:
 *
 * * config.endpoint
 */
ddog_MaybeError ddog_telemetry_builder_with_endpoint_named_property(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                    ddog_CharSlice property,
                                                                    ddog_CharSlice url,
                                                                    ddog_CharSlice api_key,
                                                                    uint64_t timeout_ms,
                                                                    ddog_CharSlice test_token,
                                                                    bool use_system_resolver);

ddog_MaybeError ddog_telemetry_builder_with_str_application_service_version(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                            ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_application_env(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_application_runtime_name(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                         ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_application_runtime_version(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                            ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_application_runtime_patches(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                            ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_host_container_id(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                  ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_host_os(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                        ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_host_kernel_name(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                 ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_host_kernel_release(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                    ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_host_kernel_version(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                    ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_runtime_id(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                           ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_session_id(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                           ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_parent_session_id(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                  ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_str_root_session_id(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                ddog_CharSlice param);

/**
 *      Sets a property from it's string value.
 *
 *     Available properties:
 *
 *     * application.service_version
 *
 *     * application.env
 *
 *     * application.runtime_name
 *
 *     * application.runtime_version
 *
 *     * application.runtime_patches
 *
 *     * host.container_id
 *
 *     * host.os
 *
 *     * host.kernel_name
 *
 *     * host.kernel_release
 *
 *     * host.kernel_version
 *
 *     * runtime_id
 *
 *     * session_id
 *
 *     * parent_session_id
 *
 *     * root_session_id
 *
 *
 */
ddog_MaybeError ddog_telemetry_builder_with_property_str(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                         enum ddog_TelemetryWorkerBuilderStrProperty property,
                                                         ddog_CharSlice param);

/**
 *      Sets a property from it's string value.
 *
 *     Available properties:
 *
 *     * application.service_version
 *
 *     * application.env
 *
 *     * application.runtime_name
 *
 *     * application.runtime_version
 *
 *     * application.runtime_patches
 *
 *     * host.container_id
 *
 *     * host.os
 *
 *     * host.kernel_name
 *
 *     * host.kernel_release
 *
 *     * host.kernel_version
 *
 *     * runtime_id
 *
 *     * session_id
 *
 *     * parent_session_id
 *
 *     * root_session_id
 *
 *
 */
ddog_MaybeError ddog_telemetry_builder_with_str_named_property(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                               ddog_CharSlice property,
                                                               ddog_CharSlice param);

ddog_MaybeError ddog_telemetry_builder_with_bool_config_telemetry_debug_logging_enabled(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                                        bool param);

/**
 *      Sets a property from it's string value.
 *
 *     Available properties:
 *
 *     * config.telemetry_debug_logging_enabled
 *
 *
 */
ddog_MaybeError ddog_telemetry_builder_with_property_bool(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                          enum ddog_TelemetryWorkerBuilderBoolProperty property,
                                                          bool param);

/**
 *      Sets a property from it's string value.
 *
 *     Available properties:
 *
 *     * config.telemetry_debug_logging_enabled
 *
 *
 */
ddog_MaybeError ddog_telemetry_builder_with_bool_named_property(struct ddog_TelemetryWorkerBuilder *telemetry_builder,
                                                                ddog_CharSlice property,
                                                                bool param);

ddog_MaybeError ddog_telemetry_handle_add_dependency(const ddog_TelemetryWorkerHandle *handle,
                                                     ddog_CharSlice dependency_name,
                                                     ddog_CharSlice dependency_version);

/**
 * Reports an integration to the telemetry worker. An integration is a component the tracer
 * instruments, for example a library or framework.
 *
 * * handle: telemetry worker that receives the integration
 * * dependency_name: name of the integration
 * * dependency_version: version of the integration. An empty slice means no version.
 * * enabled: whether the integration is enabled
 * * compatible: whether the integration is compatible with the runtime. `None` means the tracer
 *   does not know.
 * * auto_enabled: whether the tracer enabled the integration automatically. `None` means the
 *   tracer does not know.
 * * error_message: error message describing why the integration failed to load. An empty slice
 *   means no error message.
 *
 * # Safety
 *
 * * `handle` must be a valid, non-null pointer to a live `TelemetryWorkerHandle`, not dropped
 *   during the call.
 * * Every `CharSlice` must point to `len` readable bytes (the pointer may be null only when `len`
 *   is 0) and must not be mutated during the call. Strings that are not valid UTF-8 return an
 *   error.
 */
ddog_MaybeError ddog_telemetry_handle_add_integration(const ddog_TelemetryWorkerHandle *handle,
                                                      ddog_CharSlice dependency_name,
                                                      ddog_CharSlice dependency_version,
                                                      bool enabled,
                                                      struct ddog_Option_Bool compatible,
                                                      struct ddog_Option_Bool auto_enabled,
                                                      ddog_CharSlice error_message);

/**
 * * indentifier: identifies a logging location uniquely. This can for instance be the template
 *   using for the log message or the concatenated file + line of the origin of the log
 * * stack_trace: stack trace associated with the log. If no stack trace is available, an empty
 *   string should be passed
 */
ddog_MaybeError ddog_telemetry_handle_add_log(const ddog_TelemetryWorkerHandle *handle,
                                              ddog_CharSlice indentifier,
                                              ddog_CharSlice message,
                                              enum ddog_LogLevel level,
                                              ddog_CharSlice stack_trace);

/**
 * * value: `None` is reported as a `null` value; `Some("")` as an empty string
 * * config_id: an empty slice means no config id
 * * seq_id: optional sequence id of the configuration entry
 *
 * # Safety
 *
 * * `handle` must be a valid, non-null pointer to a live `TelemetryWorkerHandle`, not dropped
 *   during the call.
 * * Every `CharSlice` must point to `len` readable bytes (the pointer may be null only when `len`
 *   is 0) and must not be mutated during the call. Strings that are not valid UTF-8 return an
 *   error.
 * * `value`, when `Some`, follows the same `CharSlice` rules.
 */
ddog_MaybeError ddog_telemetry_handle_add_config(const ddog_TelemetryWorkerHandle *handle,
                                                 ddog_CharSlice name,
                                                 struct ddog_Option_CharSlice value,
                                                 enum ddog_ConfigurationOrigin origin,
                                                 ddog_CharSlice config_id,
                                                 struct ddog_Option_U64 seq_id);

/**
 * * version: an empty slice means no version
 *
 * # Safety
 *
 * * `handle` must be a valid, non-null pointer to a live `TelemetryWorkerHandle`, not dropped
 *   during the call.
 * * Every `CharSlice` must point to `len` readable bytes (the pointer may be null only when `len`
 *   is 0) and must not be mutated during the call. Strings that are not valid UTF-8 return an
 *   error.
 */
ddog_MaybeError ddog_telemetry_handle_add_product_change(const ddog_TelemetryWorkerHandle *handle,
                                                         ddog_CharSlice product,
                                                         bool enabled,
                                                         ddog_CharSlice version);

/**
 * * path: an empty slice means no path
 * * request_body_type, response_body_type, response_code: an empty slice means not set
 * * type: an empty slice means the endpoint has no type
 *
 * # Safety
 *
 * * `handle` must be a valid, non-null pointer to a live `TelemetryWorkerHandle`, not dropped
 *   during the call.
 * * Every `CharSlice` must point to `len` readable bytes (the pointer may be null only when `len`
 *   is 0) and must not be mutated during the call. Strings that are not valid UTF-8 return an
 *   error.
 * * `request_body_type`, `response_body_type` and `response_code` must each point to `len` valid,
 *   initialized elements (null only when `len` is 0), and each `CharSlice` element follows the
 *   rules above. None of them may be mutated during the call.
 * * `type` must point to `len` readable bytes. An empty slice means the endpoint has no type.
 */
ddog_MaybeError ddog_telemetry_handle_add_endpoint(const ddog_TelemetryWorkerHandle *handle,
                                                   struct ddog_Option_Method method,
                                                   ddog_CharSlice path,
                                                   ddog_CharSlice operation_name,
                                                   ddog_CharSlice resource_name,
                                                   struct ddog_Slice_CharSlice request_body_type,
                                                   struct ddog_Slice_CharSlice response_body_type,
                                                   struct ddog_Slice_U32 response_code,
                                                   ddog_CharSlice type);

/**
 * Flushes aggregated metrics into the pending payload queue
 *
 * # Safety
 *
 * * `handle` must be a valid, non-null pointer to a live `TelemetryWorkerHandle`, not dropped
 *   during the call.
 */
ddog_MaybeError ddog_telemetry_handle_flush_metrics(const ddog_TelemetryWorkerHandle *handle);

/**
 * Sends all pending telemetry data
 *
 * # Safety
 *
 * * `handle` must be a valid, non-null pointer to a live `TelemetryWorkerHandle`, not dropped
 *   during the call.
 */
ddog_MaybeError ddog_telemetry_handle_flush_data(const ddog_TelemetryWorkerHandle *handle);

/**
 * Sends an app-extended-heartbeat message
 *
 * # Safety
 *
 * * `handle` must be a valid, non-null pointer to a live `TelemetryWorkerHandle`, not dropped
 *   during the call.
 */
ddog_MaybeError ddog_telemetry_handle_send_extended_heartbeat(const ddog_TelemetryWorkerHandle *handle);

ddog_MaybeError ddog_telemetry_handle_start(const ddog_TelemetryWorkerHandle *handle);

ddog_TelemetryWorkerHandle *ddog_telemetry_handle_clone(const ddog_TelemetryWorkerHandle *handle);

ddog_MaybeError ddog_telemetry_handle_stop(const ddog_TelemetryWorkerHandle *handle);

/**
 * * compatible: should be false if the metric is language specific, true otherwise
 */
struct ddog_ContextKey ddog_telemetry_handle_register_metric_context(const ddog_TelemetryWorkerHandle *handle,
                                                                     ddog_CharSlice name,
                                                                     enum ddog_MetricType metric_type,
                                                                     struct ddog_Vec_Tag tags,
                                                                     bool common,
                                                                     enum ddog_MetricNamespace namespace_);

/**
 * Submit a metric point without waiting for buffer space. If the buffer is full,
 * this call drops the point and returns success.
 */
ddog_MaybeError ddog_telemetry_handle_add_point(const ddog_TelemetryWorkerHandle *handle,
                                                const struct ddog_ContextKey *context_key,
                                                double value);

/**
 * Submit a tagged metric point without waiting for buffer space. If the buffer is full,
 * this call drops the point and returns success. It always takes ownership of `extra_tags`.
 */
ddog_MaybeError ddog_telemetry_handle_add_point_with_tags(const ddog_TelemetryWorkerHandle *handle,
                                                          const struct ddog_ContextKey *context_key,
                                                          double value,
                                                          struct ddog_Vec_Tag extra_tags);

/**
 * This function takes ownership of the handle. It should not be used after calling it.
 *
 * Logs an error and returns without blocking if the worker was built with
 * `ddog_telemetry_builder_build_worker`: stop it with `ddog_shared_runtime_worker_stop`
 * instead.
 */
void ddog_telemetry_handle_wait_for_shutdown(ddog_TelemetryWorkerHandle *handle);

/**
 * This function takes ownership of the handle. It should not be used after calling it.
 *
 * Logs an error and returns without blocking if the worker was built with
 * `ddog_telemetry_builder_build_worker`: stop it with `ddog_shared_runtime_worker_stop`
 * instead.
 */
void ddog_telemetry_handle_wait_for_shutdown_ms(ddog_TelemetryWorkerHandle *handle,
                                                uint64_t wait_for_ms);

/**
 * Drops the handle without waiting for shutdown. The worker will continue running in the
 * background until it exits by itself
 */
void ddog_telemetry_handle_drop(ddog_TelemetryWorkerHandle *handle);

#endif  /* DDOG_TELEMETRY_H */
