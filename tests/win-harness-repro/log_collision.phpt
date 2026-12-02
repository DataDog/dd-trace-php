--TEST--
TEMP repro: failing test whose ddtrace log is named like run-tests' own log
--INI--
datadog.trace.log_file={PWD}/log_collision.log
datadog.trace.log_level=debug
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
--FILE--
<?php
\DDTrace\start_span();
\DDTrace\close_span();
echo "ran\n";
?>
--CLEAN--
<?php @unlink(__DIR__ . '/log_collision.log'); ?>
--EXPECT--
deliberately wrong
