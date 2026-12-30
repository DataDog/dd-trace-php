--TEST--
Live debugger rejects a log probe whose condition uses an unknown DSL operator: it installs no hook for the probe and reports an ERROR diagnostic
--SKIPIF--
<?php include __DIR__ . '/../includes/skipif_no_dev_env.inc'; ?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_DYNAMIC_INSTRUMENTATION_ENABLED=1
DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS=0.1
DD_TRACE_AGENT_TEST_SESSION_TOKEN=live-debugger/invalid_probe
--FILE--
<?php

require __DIR__ . "/live_debugger.inc";

reset_request_replayer();

function foo() {
    return "foo";
}

// Method probes take ascending hook ids: a gap between these dummy hooks would be an installed probe.
$last_hook_id = \DDTrace\install_hook("_dummy", function () {});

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
$entry = dd_trace_internal_fn("get_loaded_remote_configs")[$config];
var_dump($entry["type"], $entry["id"]);

$hook_id = \DDTrace\install_hook("_dummy", function () {});
var_dump($hook_id - $last_hook_id - 1);

$data = await_debugger_data(0, ["1" => ["ERROR"]]);
var_dump($data["statuses"]["1"]);

?>
--CLEAN--
<?php
require __DIR__ . "/live_debugger.inc";
reset_request_replayer();
?>
--EXPECTF--
string(13) "invalid_probe"
string(1) "1"
int(0)
array(1) {
  [0]=>
  string(%d) "ERROR: %s"
}
