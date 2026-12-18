--TEST--
The exec integration is not loaded on PHP versions affected by #4650
--DESCRIPTION--
php/php-src@5da200e (PHP 8.4.29, 8.5.14 and 8.6.1) reads every entry of a
process resource's pipes as a php_stream. The exec integration appends a
resource that is not a stream there, so proc_close() randomly warned "Cannot
close the process, as one of its pipes must not be manually closed" and
returned -1. On these versions the integration is not loaded at all.
--SKIPIF--
<?php if (!in_array(PHP_VERSION_ID, [80429, 80514, 80601], true)) die('skip: only for PHP 8.4.29, 8.5.14 and 8.6.1 (#4650)'); ?>
<?php if (PHP_OS_FAMILY === 'Windows') die('skip: requires a POSIX shell'); ?>
--ENV--
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
--INI--
datadog.trace.sources_path={PWD}/../../../../../../src
datadog.autoload_no_compile=1
--FILE--
<?php
$proc = proc_open('echo foo; exit 33', [1 => ['pipe', 'w']], $pipes);
var_dump(stream_get_contents($pipes[1]));
fclose($pipes[1]);
var_dump(proc_close($proc));

$proc = proc_open(['sh', '-c', 'exit 34'], [], $pipes);
var_dump(proc_close($proc));

$proc = proc_open('exit 35', [], $pipes);
do {
    usleep(1000);
    $status = proc_get_status($proc);
} while ($status['running']);
var_dump($status['exitcode'], proc_close($proc));

// The out-of-bounds read only made proc_close() fail some of the time
$results = [];
for ($i = 0; $i < 100; $i++) {
    $proc = proc_open('exit 36', [], $pipes);
    $results[proc_close($proc)] = true;
}
var_dump(array_keys($results));

exec('exit 5', $output, $code);
var_dump($code);
system('exit 6', $code);
var_dump($code);
passthru('exit 7', $code);
var_dump($code);
var_dump(shell_exec('echo bar'));
var_dump(pclose(popen('exit 4', 'r')));

// The deferred loader ran ExecIntegration::init(), which declined to load
var_dump(class_exists('DDTrace\Integrations\Exec\ExecIntegration', false));

$commandSpans = 0;
foreach (dd_trace_serialize_closed_spans()['chunks'] ?? [] as $chunk) {
    foreach ($chunk['spans'] as $span) {
        if ($span['name'] === 'command_execution') {
            $commandSpans++;
        }
    }
}
var_dump($commandSpans);
?>
--EXPECT--
string(4) "foo
"
int(33)
int(34)
int(35)
int(35)
array(1) {
  [0]=>
  int(36)
}
int(5)
int(6)
int(7)
string(4) "bar
"
int(4)
bool(true)
int(0)
