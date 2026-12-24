--TEST--
Live debugger log probe comparisons that throw do not leak the exception into the application
--SKIPIF--
<?php include __DIR__ . '/../includes/skipif_no_dev_env.inc'; ?>
<?php if (PHP_VERSION_ID < 80300) die('skip: comparing incomplete DateTime objects throws since PHP 8.3'); ?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_DYNAMIC_INSTRUMENTATION_ENABLED=1
DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS=0.1
DD_DYNAMIC_INSTRUMENTATION_CAPTURE_TIMEOUT_MS=5000
DD_TRACE_AGENT_TEST_SESSION_TOKEN=live-debugger/log_probe_compare_exception
--FILE--
<?php

require __DIR__ . "/live_debugger.inc";

reset_request_replayer();

class IncompleteDate extends DateTime {
    function __construct() {}
}

class Repository {
    function load(DateTime $incompleteA, DateTime $incompleteB, DateTime $completeA, DateTime $completeB) {
        return true;
    }
}

await_probe_installation(function () {
    build_log_probe([
        "where" => ["typeName" => "Repository", "methodName" => "load"],
        "segments" => [
            ["str" => "incompleteEq="], ["json" => ["eq" => [["ref" => "incompleteA"], ["ref" => "incompleteB"]]]],
            ["str" => " completeEq="], ["json" => ["eq" => [["ref" => "completeA"], ["ref" => "completeB"]]]],
        ],
    ]);

    \DDTrace\start_span(); // submit span data
});

var_dump((new Repository)->load(new IncompleteDate, new IncompleteDate, new DateTime("@0"), new DateTime("@0")));

$lines = [];
foreach (await_debugger_data(1)["snapshots"] as $logs) {
    foreach ($logs as $log) {
        $lines[] = $log["message"];
        foreach ($log["debugger"]["snapshot"]["evaluationErrors"] ?? [] as $error) {
            $lines[] = "error: {$error["expr"]}: {$error["message"]}";
        }
    }
}
sort($lines);
echo implode("\n", $lines), "\n";

?>
--CLEAN--
<?php
require __DIR__ . "/live_debugger.inc";
reset_request_replayer();
?>
--EXPECT--
bool(true)
incompleteEq=false completeEq=true
