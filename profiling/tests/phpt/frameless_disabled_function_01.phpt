--TEST--
[profiling] disabling frameless functions via disable_functions does not crash
--DESCRIPTION--
On PHP 8.4+, zend_disable_functions() removes disabled functions from
CG(function_table) and frees their zend_internal_function without updating
zend_flf_functions[]. Neither trampoline installation in post_startup nor
validate_flf_table() on first RINIT may dereference those freed pointers.
--SKIPIF--
<?php
if (!(extension_loaded('datadog-profiling') || ini_get('datadog.profiling.enabled') !== false))
    echo "skip: test requires Datadog Continuous Profiler\n";
if (PHP_VERSION_ID < 80400)
    echo "skip: frameless functions require PHP 8.4+\n";
?>
--ENV--
DD_PROFILING_ALLOCATION_SAMPLING_DISTANCE=1
--INI--
datadog.profiling.enabled=1
datadog.profiling.allocation_enabled=1
disable_functions=strpos,substr
--FILE--
<?php
try {
    strpos('foo', 'o');
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}

// Exercise a remaining non-disabled frameless function under allocation profiling.
echo str_replace('a', 'b', str_repeat('a', 16)), "\n";
?>
--EXPECT--
Call to undefined function strpos()
bbbbbbbbbbbbbbbb
