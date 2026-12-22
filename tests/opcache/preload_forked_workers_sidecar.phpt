--TEST--
Workers forked after opcache.preload do not share the sidecar connection of their parent
--DESCRIPTION--
SAPIs such as FPM fork their workers without pcntl_fork(). With opcache.preload,
the parent has handled a request before that, and is connected to the sidecar.
Workers sharing its connection consume the acks of each other, and end up
dropping their data. The CLI server forks its workers in the same way.
--SKIPIF--
<?php
if (!extension_loaded('Zend OPcache')) die('skip: Zend OPcache is required');
if (PHP_VERSION_ID < 70400) die('skip: opcache.preload and PHP_CLI_SERVER_WORKERS need PHP 7.4+');
if (PHP_OS !== 'Linux') die('skip: reads /proc');
if (PHP_ZTS) die('skip: the CLI server test needs no thread safety');
if (!getenv('TEST_PHP_EXECUTABLE')) die('skip: TEST_PHP_EXECUTABLE required');
if (getenv('PHP_PEAR_RUNTESTS') === '1') die('skip: pecl run-tests does not support TEST_PHP_EXECUTABLE');
?>
--ENV--
DD_INSTRUMENTATION_TELEMETRY_ENABLED=1
DD_REMOTE_CONFIG_ENABLED=0
DD_TRACE_SIDECAR_CONNECTION_MODE=subprocess
DD_TRACE_LOG_LEVEL=off
DD_TRACE_GIT_METADATA_ENABLED=0
--INI--
opcache.enable=1
--FILE--
<?php

$listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if (!$listener) throw new RuntimeException("Cannot reserve a port: $errorMessage");
$address = stream_socket_get_name($listener, false);
fclose($listener);

$router = tempnam(sys_get_temp_dir(), 'dd_preload_router');
file_put_contents($router, <<<'PHP'
<?php
// Keep this worker busy, so that the others handle the concurrent requests.
usleep(200000);
$inodes = [];
foreach (scandir('/proc/self/fd') as $fd) {
    if (preg_match('/^socket:\[(\d+)\]$/', (string) @readlink("/proc/self/fd/$fd"), $match)) {
        $inodes[$match[1]] = true;
    }
}
$connections = [];
foreach (file('/proc/net/unix') as $line) {
    // Num RefCount Protocol Flags Type St Inode Path; only the sidecar uses SOCK_SEQPACKET (5).
    $columns = preg_split('/\s+/', trim($line));
    if ($columns[4] === '0005' && isset($inodes[$columns[6]])) {
        $connections[] = $columns[6];
    }
}
echo json_encode([
    'pid' => getmypid(),
    'preloaded' => function_exists('Datadog\negative_function'),
    'connections' => $connections,
]);
PHP
);

$command = 'exec ' . escapeshellarg(getenv('TEST_PHP_EXECUTABLE'))
    // run-tests.php already includes TEST_PHP_ARGS in it, apart from its own options.
    . ' ' . getenv('TEST_PHP_EXTRA_ARGS')
    . ' -d opcache.preload=' . escapeshellarg(__DIR__ . '/include.php')
    // Root must name the preload user. PHP preloads in the server process if it is the same user.
    . (fileowner('/proc/self') === 0 ? ' -d opcache.preload_user=root' : '')
    . ' -S ' . $address . ' ' . escapeshellarg($router);
putenv('PHP_CLI_SERVER_WORKERS=3');
$process = proc_open($command, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
if (!is_resource($process)) throw new RuntimeException('Cannot start the CLI server');

$workers = [];
try {
    $deadline = microtime(true) + 30;
    while (count($workers) < 3 && microtime(true) < $deadline) {
        $requests = [];
        for ($i = 0; $i < 6; ++$i) {
            if ($request = @stream_socket_client("tcp://$address", $errorCode, $errorMessage, 1)) {
                stream_set_timeout($request, 10);
                fwrite($request, "GET / HTTP/1.0\r\nHost: localhost\r\n\r\n");
                $requests[] = $request;
            }
        }
        foreach ($requests as $request) {
            $parts = explode("\r\n\r\n", (string) stream_get_contents($request), 2);
            if ($worker = json_decode(isset($parts[1]) ? $parts[1] : '', true)) {
                $workers[$worker['pid']] = $worker;
            }
            fclose($request);
        }
        if (!$requests) usleep(20000);
    }
} finally {
    // The workers do not exit with the server: find all of its processes by the unique router name.
    foreach (glob('/proc/[0-9]*/cmdline') as $file) {
        $pid = (int) basename(dirname($file));
        if ($pid !== getmypid() && strpos((string) @file_get_contents($file), $router) !== false) {
            exec("kill -9 $pid 2>/dev/null");
        }
    }
    proc_close($process);
    unlink($router);
}

echo 'Several workers: ', var_export(count($workers) >= 3, true), "\n";
echo 'Preloaded: ', var_export(array_unique(array_column($workers, 'preloaded')) === [true], true), "\n";
$counts = array_unique(array_map('count', array_column($workers, 'connections')));
echo 'Connections per worker: ', implode(', ', $counts), "\n";
$connections = $workers ? array_merge(...array_column($workers, 'connections')) : [];
echo 'Shared connections: ', count($connections) - count(array_unique($connections)), "\n";
?>
--EXPECT--
Several workers: true
Preloaded: true
Connections per worker: 1
Shared connections: 0
