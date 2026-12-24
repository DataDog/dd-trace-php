--TEST--
dd_trace_synchronous_flush() returns at its deadline when the agent does not respond
--SKIPIF--
<?php if (strncasecmp(PHP_OS, "WIN", 3) == 0) die('skip: There are no unix sockets on Windows'); ?>
--ENV--
DD_TRACE_AGENT_URL=unix:///tmp/ddtrace-synchronous-flush-deadline.socket
DD_TRACE_AGENT_FLUSH_INTERVAL=1000000
DD_TRACE_BGS_TIMEOUT=3000
DD_TRACE_SHUTDOWN_TIMEOUT=100
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_INSTRUMENTATION_TELEMETRY_ENABLED=0
DD_REMOTE_CONFIG_ENABLED=0
DD_TRACE_SIDECAR_TRACE_SENDER=0
--FILE--
<?php
$path = str_replace("unix://", "", getenv("DD_TRACE_AGENT_URL"));
@unlink($path);
// Never accepted, so the background sender's request stalls until DD_TRACE_BGS_TIMEOUT.
$server = stream_socket_server("unix://$path");

\DDTrace\start_span();
\DDTrace\close_span();

$start = microtime(true);
dd_trace_synchronous_flush(200);
$elapsed = microtime(true) - $start;
echo $elapsed >= 0.15 && $elapsed < 2 ? "returned at the deadline\n" : "returned after {$elapsed}s\n";
?>
--CLEAN--
<?php
@unlink("/tmp/ddtrace-synchronous-flush-deadline.socket");
?>
--EXPECT--
returned at the deadline
