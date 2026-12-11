<?php
// Client of upload_test.sh (run with php -n): real multipart/form-data POSTs (PHP stream client) against the php -S
// server with vpmini armed, and follow-up requests reading the session. Usage: php -n upload_check.php <base url>
$base = $argv[1];
$failures = 0;
$checks = 0;
function check($name, $actual, $expected = true)
{
    global $failures, $checks;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL $name: expected ", json_encode($expected), ' got ', json_encode($actual), "\n";
    }
}
function req($url, $parts = null, $cookie = null)
{
    $headers = [];
    $opts = ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 10];
    if ($cookie !== null) {
        $headers[] = "Cookie: PHPSESSID=$cookie";
    }
    if ($parts !== null) {
        $b = 'vpr9' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($parts as $p) {
            $disp = 'form-data; name="' . addcslashes($p[0], '"\\') . '"';
            if (isset($p[2])) {
                $disp .= '; filename="' . addcslashes($p[2], '"\\') . '"';
            }
            $body .= "--$b\r\nContent-Disposition: $disp\r\n" . (isset($p[2]) ? "Content-Type: text/plain\r\n" : '')
                . "\r\n" . $p[1] . "\r\n";
        }
        $body .= "--$b--\r\n";
        $opts['method'] = 'POST';
        $opts['content'] = $body;
        $headers[] = "Content-Type: multipart/form-data; boundary=$b";
    }
    $opts['header'] = implode("\r\n", $headers);
    $r = @file_get_contents($url, false, stream_context_create(['http' => $opts]));
    $j = is_string($r) ? json_decode($r, true) : null;
    if (!is_array($j)) {
        echo "bad response from $url: ", var_export($r, true), "\n";
        return [];
    }
    return $j;
}
function events($r, $types = null)
{
    return array_map(function ($e) { return $e[0]; }, isset($r['events']) ? $r['events'] : []);
}
function progressKeys($s)
{
    return array_values(array_filter(array_keys(isset($s['session']) ? $s['session'] : []), function ($k) {
        return strpos($k, 'upload_progress_') === 0;
    }));
}
function fileNames($s, $key)
{
    $rec = isset($s['session'][$key]['files']) ? $s['session'][$key]['files'] : null;
    return $rec === null ? null : array_map(function ($f) { return $f['name']; }, $rec);
}
$K = 'PHP_SESSION_UPLOAD_PROGRESS';
$obj = 'O:8:"VpMarker":';

// no request body: no early boot
$r = req("$base/");
check('GET: no early boot', $r['early_class'] ?? null, false);

// benign upload: the closures registered by the early boot see every event of the body parsed before RINIT
$r = req("$base/", [[$K, 'r9a'], ['f1', 'hello', 'a.txt']], 'r9sessa');
check('benign: early boot ran', $r['early_class'] ?? null, true);
check('benign: early boot once', $r['boots'] ?? null, 1);
check('benign: engine_early_boot() true during it', $r['early'] ?? null, true);
check('benign: engine_early_boot() false in the request', $r['early_now'] ?? null, false);
// START, FORMDATA (progress field), FILE_START, FILE_DATA, FILE_END, END
check('benign: events', events($r), [0, 1, 2, 3, 4, 5]);
check('benign: key seen from the progress field on', array_column($r['events'] ?? [], 1),
    ['', 'upload_progress_r9a', 'upload_progress_r9a', 'upload_progress_r9a', 'upload_progress_r9a', 'upload_progress_r9a']);
check('benign: file uploaded', $r['files'] ?? null, ['f1' => 'a.txt']);
$s = req("$base/?sess=r9sessa");
check('benign: progress record kept', fileNames($s, 'upload_progress_r9a'), ['a.txt']);
check('benign: record done', $s['session']['upload_progress_r9a']['done'] ?? null, true);

// monitor: object header in the key, not rejected: record kept
$r = req("$base/", [[$K, $obj . 'monitor'], ['f1', 'hello', 'a.txt']], 'r9sessb');
check('monitor key: seen', $r['events'][1][1] ?? null, 'upload_progress_' . $obj . 'monitor');
$s = req("$base/?sess=r9sessb");
check('monitor key: record kept', progressKeys($s), ['upload_progress_' . $obj . 'monitor']);

// enforce: object header in the key, rejected at its FORMDATA event: the session never learns the key
$r = req("$base/", [[$K, $obj . 'enforce'], ['f1', 'hello', 'a.txt']], 'r9sessc');
check('enforce key: all events seen', events($r), [0, 1, 2, 3, 4, 5]);
check('enforce key: upload itself unaffected', $r['files'] ?? null, ['f1' => 'a.txt']);
$s = req("$base/?sess=r9sessc");
check('enforce key: no progress record', progressKeys($s), []);

// enforce: object header in the first file's name: that file is dropped from the record (FILE_START, FILE_DATA and
// FILE_END not passed on: passing FILE_DATA without FILE_START crashes session), the next file is recorded
$r = req("$base/", [[$K, 'r9d'], ['f1', 'evil', $obj . 'enforce.txt'], ['f2', 'hello', 'b.txt']], 'r9sessd');
check('enforce first file: request served', $r['files'] ?? null, ['f1' => $obj . 'enforce.txt', 'f2' => 'b.txt']);
$s = req("$base/?sess=r9sessd");
check('enforce first file: only the other file recorded', fileNames($s, 'upload_progress_r9d'), ['b.txt']);

// enforce: a later file
$r = req("$base/", [[$K, 'r9e'], ['f1', 'a', 'a.txt'], ['f2', 'evil', $obj . 'enforce.txt'], ['f3', 'c', 'c.txt']], 'r9sesse');
check('enforce later file: request served', count($r['files'] ?? []), 3);
$s = req("$base/?sess=r9sesse");
check('enforce later file: dropped from the record', fileNames($s, 'upload_progress_r9e'), ['a.txt', 'c.txt']);

// monitor file name: kept
$r = req("$base/", [[$K, 'r9f'], ['f1', 'evil', $obj . 'monitor.txt']], 'r9sessf');
$s = req("$base/?sess=r9sessf");
check('monitor file: recorded', fileNames($s, 'upload_progress_r9f'), [$obj . 'monitor.txt']);

// an exception thrown by the closure before RINIT is cleared (no PHP frame to receive it): the request runs
$r = req("$base/", [[$K, 'throw'], ['f1', 'hello', 'a.txt']], 'r9sessg');
check('throw: request served', $r['files'] ?? null, ['f1' => 'a.txt']);
check('throw: early boot ran', $r['boots'] ?? null, 1);

// per request state: a second upload starts from scratch
$r = req("$base/", [['x', 'y']]);
check('form only: early boot ran again, once', $r['boots'] ?? null, 1);
check('form only: events of this request only', events($r), [0, 1, 5]);
$r = req("$base/");
check('GET after uploads: no early boot', $r['early_class'] ?? null, false);

echo $failures ? "FAILED $failures of $checks checks\n" : "OK $checks checks\n";
exit($failures ? 1 : 0);
