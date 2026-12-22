--TEST--
proc_close() succeeds for processes traced by the exec integration (#4650)
--DESCRIPTION--
Since PHP 8.4.29, 8.5.14 and 8.6.1 (php/php-src@5da200e), proc_close() reads every
resource in the pipes array of a process handle as a php_stream. The exec
integration adds a resource of its own to that array. When that resource
pointed to data that is not a php_stream, PHP read past the end of it, and
proc_close() failed at random with "Cannot close the process, as one of its
pipes must not be manually closed" and returned -1.
--SKIPIF--
<?php
if (PHP_VERSION_ID < 70400) die('skip: proc_open() with an array command requires PHP 7.4');
if (PHP_OS_FAMILY === 'Windows') die('skip: needs the echo binary');
if (!is_file(__DIR__ . '/../../../../../../src/DDTrace/Integrations/Exec/ExecIntegration.php')) die('skip: needs the src/ tree of the build checkout');
?>
--ENV--
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_CODE_ORIGIN_FOR_SPANS_ENABLED=0
--INI--
datadog.trace.sources_path={PWD}/../../../../../../src
datadog.autoload_no_compile=1
--FILE--
<?php

// Every iteration spawns a process, which is slow under valgrind
$iterations = getenv('USE_ZEND_ALLOC') === '0' && !getenv('SKIP_ASAN') ? 10 : 100;

$warnings = 0;
$failedCloses = 0;
set_error_handler(function ($errno, $errstr) use (&$warnings) {
    if (strpos($errstr, 'must not be manually closed') !== false) {
        $warnings++;
    }
    return false;
});

for ($i = 0; $i < $iterations; $i++) {
    $process = proc_open(['echo', 'hello'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) === -1) {
        $failedCloses++;
    }
}

echo "$failedCloses proc_close() calls returned -1, $warnings warnings\n";

// Make sure that the processes were actually traced
$exitCodes = [];
foreach (dd_trace_serialize_closed_spans()['chunks'] as $chunk) {
    foreach ($chunk['spans'] as $span) {
        if ($span['name'] === 'command_execution') {
            $exitCodes[] = $span['attributes']['cmd.exit_code'] ?? 'none';
        }
    }
}
echo count($exitCodes) === $iterations ? "all" : count($exitCodes) . "/$iterations", " processes traced\n";
echo "exit codes: ", implode(', ', array_unique($exitCodes)), "\n";

?>
--EXPECT--
0 proc_close() calls returned -1, 0 warnings
all processes traced
exit codes: 0
