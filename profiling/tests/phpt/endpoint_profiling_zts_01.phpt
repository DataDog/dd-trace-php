--TEST--
[profiling] endpoint profiling notification survives parallel Runtime shutdown on ZTS
--DESCRIPTION--
Verifies that a parallel worker thread completing RSHUTDOWN does not disable
endpoint profiling notifications for the still-running main thread.
--SKIPIF--
<?php
if (!extension_loaded('ddtrace') || extension_loaded('datadog-profiling'))
    die('skip: combined ddtrace build only');
if (ini_get('datadog.profiling.enabled') === false)
    die('skip: ddtrace was built without profiling support');
if (!PHP_ZTS || !extension_loaded('parallel'))
    die('skip: test requires ZTS and ext-parallel');
?>
--ENV--
DD_TRACE_CLI_ENABLED=1
DD_PROFILING_ENABLED=1
DD_PROFILING_ENDPOINT_COLLECTION_ENABLED=1
DD_PROFILING_EXPERIMENTAL_CPU_TIME_ENABLED=0
DD_PROFILING_EXPERIMENTAL_TIMELINE_ENABLED=0
DD_PROFILING_ALLOCATION_ENABLED=0
DD_PROFILING_EXPERIMENTAL_EXCEPTION_ENABLED=0
DD_PROFILING_LOG_LEVEL=trace
--FILE--
<?php
$root = \DDTrace\root_span();
$root->type = 'web';
$root->resource = 'GET /endpoint-zts-test';

$runtime = new \parallel\Runtime();
$future = $runtime->run(static function (): string {
    return 'worker-done';
});
echo $future->value(), "\n";
$runtime->close();
unset($runtime);

echo "main-done\n";
?>
--EXPECTREGEX--
(?s).*worker-done.*main-done.*Enqueued endpoint profiling information for span id: [0-9]+\..*
