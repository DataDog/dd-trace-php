--TEST--
[profiling] FPM workers use pool settings after master preloading
--SKIPIF--
<?php
if (PHP_VERSION_ID < 80500 || PHP_ZTS || PHP_OS_FAMILY === 'Windows') {
    die('skip requires NTS PHP 8.5+ with built-in OPcache and Unix sockets');
}
if (ini_get('datadog.profiling.enabled') === false || !getenv('TEST_PHP_EXTRA_ARGS')) {
    die('skip requires profiling support and PHPT runner arguments');
}
if (!is_executable(PHP_BINDIR . '/../sbin/php-fpm') || !function_exists('proc_open')) {
    die('skip requires php-fpm and proc_open');
}
if (!function_exists('posix_getpwuid') || !posix_getpwuid(posix_geteuid())) {
    die('skip requires a named preload user');
}
?>
--ENV--
DD_PROFILING_ENABLED=1
DD_PROFILING_LOG_LEVEL=off
DD_TRACE_ENABLED=0
DD_APPSEC_ENABLED=0
DD_INSTRUMENTATION_TELEMETRY_ENABLED=0
DD_REMOTE_CONFIG_ENABLED=0
--FILE--
<?php
function fastcgiRecord(int $type, string $data): string
{
    return pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0) . $data;
}

$dir = sys_get_temp_dir() . '/dd-fpm-' . bin2hex(random_bytes(6));
mkdir($dir);
$user = posix_getpwuid(posix_geteuid())['name'];
$socket = "$dir/fpm.sock";
$log = "$dir/fpm.log";
file_put_contents("$dir/fpm.conf", <<<CONF
[global]
error_log = "$log"
[test]
listen = "$socket"
user = $user
pm = static
pm.max_children = 1
clear_env = no
env[DD_PROFILING_ENABLED] = 0
CONF);
file_put_contents("$dir/preload.php", <<<'PHP'
<?php
file_put_contents(__DIR__ . '/preload.pid', (string) getmypid());
PHP);
file_put_contents("$dir/request.php", <<<'PHP'
<?php
echo 'Worker INI: ', ini_get('datadog.profiling.enabled'), "\n";
ob_start();
(new ReflectionExtension(extension_loaded('datadog-profiling') ? 'datadog-profiling' : 'ddtrace'))->info();
preg_match('~>Profiling Enabled\s*</td><td[^>]*>\s*(true|false)\s*</td>~', ob_get_clean(), $matches);
echo 'Profiler enabled: ', $matches[1] ?? 'missing', "\n";
PHP);

$command = 'exec ' . escapeshellarg(PHP_BINDIR . '/../sbin/php-fpm')
    . ' -n ' . getenv('TEST_PHP_EXTRA_ARGS')
    . ' -F -R -y ' . escapeshellarg("$dir/fpm.conf")
    . ' -d opcache.enable=1 -d opcache.preload_user=' . escapeshellarg($user)
    . ' -d opcache.preload=' . escapeshellarg("$dir/preload.php");
$fpm = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
try {
    if (!$fpm) {
        throw new RuntimeException('Could not launch FPM');
    }
    $master = proc_get_status($fpm)['pid'];
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $client = @stream_socket_client("unix://$socket", $errno, $error, 0.1);
        if ($client || !proc_get_status($fpm)['running']) {
            break;
        }
        usleep(100000);
    }
    if (!$client) {
        throw new RuntimeException("FPM failed to start: " . file_get_contents($log));
    }
    var_dump((string) $master === file_get_contents("$dir/preload.pid"));

    $params = '';
    foreach (['REQUEST_METHOD' => 'GET', 'SCRIPT_FILENAME' => "$dir/request.php"] as $name => $value) {
        $params .= pack('CC', strlen($name), strlen($value)) . $name . $value;
    }
    // Send BEGIN_REQUEST in responder mode, then PARAMS and empty STDIN.
    stream_set_timeout($client, 10);
    fwrite($client, fastcgiRecord(1, pack('nCx5', 1, 0))
        . fastcgiRecord(4, $params) . fastcgiRecord(4, '') . fastcgiRecord(5, ''));
    $response = stream_get_contents($client);
    fclose($client);

    $output = '';
    for ($offset = 0; $offset + 8 <= strlen($response);) {
        $record = unpack('Cversion/Ctype/nrequest/nlength/Cpadding', $response, $offset);
        if ($record['type'] === 6) { // FCGI_STDOUT
            $output .= substr($response, $offset + 8, $record['length']);
        }
        $offset += 8 + $record['length'] + $record['padding'];
    }
    echo explode("\r\n\r\n", $output, 2)[1] ?? $output;
} finally {
    if (is_resource($fpm)) {
        proc_terminate($fpm);
        proc_close($fpm);
    }
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
?>
--EXPECT--
bool(true)
Worker INI: 0
Profiler enabled: false
