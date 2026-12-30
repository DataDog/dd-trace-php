--TEST--
Live debugger reports the ERROR diagnostic of an invalid probe received while dynamic instrumentation was disabled once dynamic configuration enables dynamic instrumentation, and installs no hook for the probe
--SKIPIF--
<?php include __DIR__ . '/../includes/skipif_no_dev_env.inc'; ?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS=0.1
DD_TRACE_AGENT_TEST_SESSION_TOKEN=live-debugger/invalid_probe_enable_dynamic_config
--FILE--
<?php

require __DIR__ . "/live_debugger.inc";

reset_request_replayer();

function foo() {
    return "foo";
}

$rc_service = default_rc_service();

$path = build_log_probe([
    "where" => ["methodName" => "foo"],
    "when" => [
        "dsl" => "notARealOperator(foo)",
        "json" => ["notARealOperator" => [["ref" => "foo"]]],
    ],
    "captureSnapshot" => true,
    "segments" => [["str" => "never"]],
]);

\DDTrace\start_span(); // keep request alive for VM interrupt

$config = explode("/", $path)[3];
await_remote_config(function () use ($config) {
    return isset(dd_trace_internal_fn("get_loaded_remote_configs")[$config]);
});
var_dump(dd_trace_internal_fn("get_loaded_remote_configs")[$config]["type"]);
var_dump(dd_trace_env_config("DD_DYNAMIC_INSTRUMENTATION_ENABLED"));

$dummy_hook_id_before_enabling = \DDTrace\install_hook("_dummy", function () {});

put_dynamic_config_file([
    "dynamic_instrumentation_enabled" => true,
], $rc_service);

$data = await_debugger_data(0, ["1" => ["ERROR"]]);
var_dump($data["statuses"]["1"]);
var_dump(ini_get("datadog.dynamic_instrumentation.enabled"));

$dummy_hook_id_after_error = \DDTrace\install_hook("_dummy", function () {});
$hooks_installed_between_dummy_hooks = $dummy_hook_id_after_error - $dummy_hook_id_before_enabling - 1;
var_dump($hooks_installed_between_dummy_hooks);

?>
--CLEAN--
<?php
require __DIR__ . "/live_debugger.inc";
reset_request_replayer();
?>
--EXPECTF--
string(13) "invalid_probe"
bool(false)
array(1) {
  [0]=>
  string(%d) "ERROR: %s"
}
string(1) "1"
int(0)
