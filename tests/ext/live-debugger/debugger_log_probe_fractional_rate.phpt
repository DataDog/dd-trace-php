--TEST--
Live debugger log probe with a fractional snapshotsPerSecond installs and emits a snapshot
--SKIPIF--
<?php include __DIR__ . '/../includes/skipif_no_dev_env.inc'; ?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_DYNAMIC_INSTRUMENTATION_ENABLED=1
DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS=0.1
DD_DYNAMIC_INSTRUMENTATION_CAPTURE_TIMEOUT_MS=5000
DD_TRACE_AGENT_TEST_SESSION_TOKEN=live-debugger/log_probe_fractional_rate
--FILE--
<?php

require __DIR__ . "/live_debugger.inc";

reset_request_replayer();

function foo($arg) {
    return $arg;
}

await_probe_installation(function() {
    build_log_probe([
        "where" => ["methodName" => "foo"],
        "captureSnapshot" => true,
        "sampling" => ["snapshotsPerSecond" => 0.5],
        "segments" => [["str" => "arg="], ["json" => ["ref" => "arg"]]],
    ]);

    \DDTrace\start_span(); // submit span data
});

var_dump(foo(42));

$data = await_debugger_data(1);
var_dump($data["snapshots"][1][0]["message"]);

?>
--CLEAN--
<?php
require __DIR__ . "/live_debugger.inc";
reset_request_replayer();
?>
--EXPECT--
int(42)
string(6) "arg=42"
