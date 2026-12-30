--TEST--
Composer auto-disable still applies with opcache preloading
--DESCRIPTION--
With opcache.preload in the CLI, the first activation runs in the preload
request, before the CLI exposes the script name. The script name must still be
checked on the actual request.
--SKIPIF--
<?php
if (PHP_VERSION_ID < 70400) die('skip: opcache.preload needs PHP 7.4+');
if (PHP_OS_FAMILY === 'Windows') die('skip: opcache.preload is not supported on Windows');
if (!extension_loaded('Zend OPcache')) die('skip: Zend OPcache is required');
if (!function_exists('exec')) die('skip: exec required');
if (!getenv('TEST_PHP_EXECUTABLE') || !getenv('TEST_PHP_EXTRA_ARGS'))
    die('skip: requires the PHPT runner executable and arguments');
?>
--ENV--
DD_TRACE_LOG_LEVEL=off
DD_INSTRUMENTATION_TELEMETRY_ENABLED=0
DD_REMOTE_CONFIG_ENABLED=0
--FILE--
<?php
// Keep CLI_ENABLED at its default in the children, otherwise auto-disable is bypassed.
putenv('DD_TRACE_CLI_ENABLED');
$dir = sys_get_temp_dir() . '/' . uniqid('dd-cli-autodisable-preload-');
mkdir($dir);
file_put_contents("$dir/preload.php", '<?php');
$output = [];
foreach (['composer', 'script.php'] as $name) {
    $script = "$dir/$name";
    file_put_contents($script, '<?php var_dump(ini_get("datadog.trace.cli_enabled"), DDTrace\root_span() !== null);');
    exec(escapeshellarg(getenv('TEST_PHP_EXECUTABLE')) . ' -n ' . getenv('TEST_PHP_EXTRA_ARGS')
        . ' -d opcache.enable_cli=1 -d ' . escapeshellarg("opcache.preload=$dir/preload.php")
        . ' ' . escapeshellarg($script) . ' 2>&1', $output);
    unlink($script);
}
unlink("$dir/preload.php");
rmdir($dir);
echo implode("\n", $output), "\n";
?>
--EXPECT--
string(1) "0"
bool(false)
string(4) "true"
bool(true)
