--TEST--
[profiling] profiler helper threads are not started when profiling is disabled
--SKIPIF--
<?php
if (!(extension_loaded('datadog-profiling') || ini_get('datadog.profiling.enabled') !== false))
    echo "skip: test requires Datadog profiling support\n";
if (PHP_OS_FAMILY !== 'Linux')
    echo "skip: Linux only\n";
?>
--ENV--
DD_PROFILING_ENABLED=0
--FILE--
<?php
$threads = [];
foreach (glob('/proc/self/task/*/comm') as $path) {
    $name = trim((string) file_get_contents($path));
    if ($name === 'ddprof_time' || $name === 'ddprof_upload') {
        $threads[] = $name;
    }
}
sort($threads);
var_dump($threads);
?>
--EXPECT--
array(0) {
}
