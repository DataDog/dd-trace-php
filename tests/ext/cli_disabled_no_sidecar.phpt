--TEST--
Disabled CLI tracing does not start the sidecar
--DESCRIPTION--
CLI tracing is disabled, explicitly or by the Composer auto-disable, before the
sidecar is set up, so no sidecar connection exists. A script with another name
connects, which shows that the check can fail.
--SKIPIF--
<?php
if (PHP_VERSION_ID < 70200) die('skip: TEST_PHP_EXTRA_ARGS requires PHP 7.2+');
if (!function_exists('exec')) die('skip: exec required');
if (!getenv('TEST_PHP_EXECUTABLE') || !getenv('TEST_PHP_EXTRA_ARGS'))
    die('skip: requires the PHPT runner executable and arguments');
?>
--ENV--
DD_TRACE_CLI_ENABLED=0
DD_INSTRUMENTATION_TELEMETRY_ENABLED=1
DD_TRACE_LOG_LEVEL=off
--FILE--
<?php
var_dump(is_string(dd_trace_internal_fn('stats_sidecar')));

// Keep CLI_ENABLED at its default in the children, otherwise auto-disable is bypassed.
putenv('DD_TRACE_CLI_ENABLED');
$dir = sys_get_temp_dir() . '/' . uniqid('dd-cli-disabled-no-sidecar-');
mkdir($dir);
$output = [];
foreach (['composer', 'script.php'] as $name) {
    $script = "$dir/$name";
    file_put_contents($script, '<?php var_dump(is_string(dd_trace_internal_fn("stats_sidecar")));');
    exec(escapeshellarg(getenv('TEST_PHP_EXECUTABLE')) . ' -n ' . getenv('TEST_PHP_EXTRA_ARGS')
        . ' ' . escapeshellarg($script) . ' 2>&1', $output);
    unlink($script);
}
rmdir($dir);
echo implode("\n", $output), "\n";
?>
--EXPECT--
bool(false)
bool(false)
bool(true)
