--TEST--
DD_TRACE_ENGINE defaults to native and rejects invalid values
--ENV--
DD_TRACE_ENGINE=invalid_engine
--FILE--
<?php
// Invalid value falls back to default DD_TRACE_ENGINE_NATIVE = 0
var_dump(dd_trace_env_config('DD_TRACE_ENGINE'));
?>
--EXPECT--
int(0)
