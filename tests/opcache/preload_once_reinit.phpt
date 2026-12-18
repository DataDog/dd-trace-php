--TEST--
The once-only init runs again after the preload request without installing anything twice
--DESCRIPTION--
The preload request runs the once-only init, and its teardown re-arms it for the first request. The second run must
not wrap zend_compile_file again (the wrapper would call itself) nor initialize the crashtracker again.
--SKIPIF--
<?php
if (!extension_loaded('Zend OPcache')) die('skip: Zend OPcache is required');
if (PHP_VERSION_ID < 70400) die('skip: opcache.preload needs PHP 7.4+');
if (PHP_OS_FAMILY !== 'Linux') die('skip: the crashtracker is set up on Linux');
if (getenv('PHP_PEAR_RUNTESTS') === '1') die('skip: pecl run-tests does not support {PWD}');
?>
--ENV--
DD_CRASHTRACKING_ENABLED=1
DD_INSTRUMENTATION_TELEMETRY_ENABLED=1
DD_TRACE_GENERATE_ROOT_SPAN=0
--INI--
opcache.enable=1
opcache.enable_cli=1
opcache.preload={PWD}/preload_once_reinit.inc
datadog.trace.log_file={PWD}/preload_once_reinit.log
datadog.trace.log_level=debug
--FILE--
<?php
echo include __DIR__ . '/preload_once_reinit_included.inc', "\n";

\DDTrace\hook_function('preload_once_reinit_preloaded', function () {
    echo "hooked\n";
});
echo preload_once_reinit_preloaded(), "\n";

// The sidecar may append the logs of other processes: read only what is there.
$log_file = __DIR__ . '/preload_once_reinit.log';
$log = file_get_contents($log_file, false, null, 0, filesize($log_file));
echo 'teardowns: ', substr_count($log, 'Preload teardown: closing the error_log fd and re-arming'), "\n";
echo 'crashtracker disabled: ', substr_count($log, 'Preload teardown: disabled the crashtracker'), "\n";
foreach (['Cannot initialize CrashTracker', 'double register'] as $error) {
    echo $error, ': ', substr_count($log, $error), "\n";
}
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/preload_once_reinit.log');
?>
--EXPECT--
included
hooked
1
teardowns: 1
crashtracker disabled: 1
Cannot initialize CrashTracker: 0
double register: 0
