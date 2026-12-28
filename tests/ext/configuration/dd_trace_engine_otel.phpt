--TEST--
DD_TRACE_ENGINE configuration defaults, parsing, and startup-only enforcement
--ENV--
DD_TRACE_ENGINE=otel
--FILE--
<?php
// Startup-parsed enum value (DD_TRACE_ENGINE_OTEL = 1)
var_dump(dd_trace_env_config('DD_TRACE_ENGINE'));

// Startup-only: ini_set must be rejected and must not change the value
$res = ini_set('datadog.trace.engine', 'native');
var_dump($res === false);
var_dump(dd_trace_env_config('DD_TRACE_ENGINE'));
?>
--EXPECT--
int(1)
bool(true)
int(1)
