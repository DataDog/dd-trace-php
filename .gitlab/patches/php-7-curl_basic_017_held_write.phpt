--TEST--
curl_multi_exec() output while one response's second write is held back
--DESCRIPTION--
Forces the ordering behind curl_basic_017.phpt flakes: the server holds the
second write of one response until the other two responses have been sent.
--SKIPIF--
<?php include 'skipif.inc'; ?>
--FILE--
<?php
include 'server.inc';

$sync = stream_socket_server('tcp://127.0.0.1:0');
$sync_port = substr(strrchr(stream_socket_get_name($sync, false), ':'), 1);

$router = __DIR__ . '/curl_basic_017_held_write_router.php';
$get = var_export(__DIR__ . '/responder/get.php', true);
file_put_contents($router, <<<ROUTER
<?php
\$sync = stream_socket_client('tcp://127.0.0.1:' . \$_GET['sync']);
fwrite(\$sync, \$_GET['id'] . "\\n");
// The held response's second write waits until the client releases it.
if (fgets(\$sync) === "hold\\n") {
    \$writes = 0;
    ob_start(function (\$chunk) use (\$sync, &\$writes) {
        if (\$chunk !== '' && \$writes++ === 1) {
            fgets(\$sync);
        }
        return \$chunk;
    }, 1);
}
include $get;
fwrite(\$sync, "done\\n");
ROUTER
);

$cmd = 'exec ' . getenv('TEST_PHP_EXECUTABLE') . ' -t ' . __DIR__ . ' -n -S ' . PHP_CURL_SERVER_ADDRESS . " $router 2>/dev/null";
$server = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes, __DIR__);
// Same startup wait as server.inc.
for ($i = 0; $i < 60 && !($fp = @fsockopen(PHP_CURL_SERVER_HOSTNAME, PHP_CURL_SERVER_PORT)); $i++) {
    usleep(50000);
}
if (!$fp) {
    die("Unable to connect to server\n");
}
fclose($fp);

function accept_router($sync) {
    $conn = stream_socket_accept($sync, 30);
    return [(int) fgets($conn), $conn];
}

$holder = null;
$released = false;
function progress($ch, $dltotal, $dlnow) {
    global $chs, $sync, $holder, $released;
    if ($released) {
        return 0;
    }
    if (!$holder) {
        // Let the server run a router only once all three requests are sent.
        foreach ($chs as $c) {
            if (curl_getinfo($c, CURLINFO_REQUEST_SIZE) == 0) {
                return 0;
            }
        }
        $holder = accept_router($sync);
        fwrite($holder[1], "hold\n");
    } elseif ($ch === $chs[$holder[0]] && $dlnow > 0) {
        // libcurl is done reading the held response for now: serve the others.
        fwrite($holder[1], "release\n");
        for ($i = 0; $i < 2; $i++) {
            list(, $conn) = accept_router($sync);
            fwrite($conn, "pass\n");
            fgets($conn);
        }
        $released = true;
    }
    return 0;
}

$chs = array(curl_init(), curl_init(), curl_init());
foreach ($chs as $i => $ch) {
    curl_setopt($ch, CURLOPT_URL, PHP_CURL_SERVER_ADDRESS . "/get.php?test=get&sync=$sync_port&id=$i");
    curl_setopt($ch, CURLOPT_NOPROGRESS, false);
    curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, 'progress');
}

ob_start();
$mh = curl_multi_init();
foreach ($chs as $ch) {
    curl_multi_add_handle($mh, $ch);
}
do {
    $state = curl_multi_exec($mh, $running);
} while ($running > 0);
foreach ($chs as $ch) {
    curl_multi_remove_handle($mh, $ch);
}
curl_multi_close($mh);
$curl_content = ob_get_clean();

proc_terminate($server);
proc_close($server);

var_dump($state === CURLM_OK, $released, $curl_content);
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/curl_basic_017_held_write_router.php');
?>
--EXPECT--
bool(true)
bool(true)
string(75) "Hello World!
Hello World!Hello World!
Hello World!Hello World!
Hello World!"
