--TEST--
Live debugger evaluation-error snapshots are limited to one per probe per 5 minutes
--SKIPIF--
<?php include __DIR__ . '/../includes/skipif_no_dev_env.inc'; ?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_DYNAMIC_INSTRUMENTATION_ENABLED=1
DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS=0.1
DD_DYNAMIC_INSTRUMENTATION_CAPTURE_TIMEOUT_MS=5000
DD_TRACE_AGENT_TEST_SESSION_TOKEN=live-debugger/evaluation_error_rate_limit
--FILE--
<?php

require __DIR__ . "/live_debugger.inc";

reset_request_replayer();

function failing() {
    return true;
}

function sentinel() {
    return true;
}

// The sidecar keeps a probe's limiter while it stores the probe's config: ids unique to this run start with a fresh budget.
$names = [uniqid("failing-") => "failing", uniqid("sentinel-") => "sentinel"];

await_probe_installation(function () use ($names) {
    foreach ($names as $id => $function) {
        build_log_probe([
            "id" => $id,
            "where" => ["methodName" => $function],
            "when" => ["json" => ["eq" => [["ref" => "definitelyDoesNotExist"], 1]]],
            "segments" => [["str" => $function]],
        ]);
    }

    \DDTrace\start_span(); // submit span data
}, 2);

failing();
failing();
// The sentinel's snapshot follows any snapshot of the second failing hit.
sentinel();

foreach (await_debugger_data(2)["snapshots"] as $id => $logs) {
    foreach ($logs as $log) {
        foreach ($log["debugger"]["snapshot"]["evaluationErrors"] as $error) {
            echo "{$names[$id]}: {$error["expr"]}: {$error["message"]}\n";
        }
    }
}

?>
--CLEAN--
<?php
require __DIR__ . "/live_debugger.inc";
reset_request_replayer();
?>
--EXPECT--
failing: definitelyDoesNotExist == 1: Could not fetch variable definitelyDoesNotExist
sentinel: definitelyDoesNotExist == 1: Could not fetch variable definitelyDoesNotExist
