--TEST--
Disabling CLI tracing does not start the background writer
--DESCRIPTION--
CLI tracing is disabled before communications initialization, as for excluded
modules. Verify that no root span is created and no background writer starts.
--SKIPIF--
<?php if (strncasecmp(PHP_OS, "WIN", 3) == 0) die('skip: There is no background sender on Windows'); ?>
--INI--
datadog.trace.cli_enabled=0
datadog.trace.sidecar_trace_sender=0
datadog.instrumentation_telemetry_enabled=0
datadog.remote_config_enabled=0
--FILE--
<?php
var_dump(DDTrace\root_span());
var_dump(dd_trace_internal_fn('set_writer_send_on_flush', false));
?>
--EXPECT--
NULL
bool(false)
