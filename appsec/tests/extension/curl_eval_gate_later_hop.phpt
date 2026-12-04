--TEST--
Downstream curl requests: the read-function gate covers hop 0 only, a later hop's body goes straight through
--DESCRIPTION--
G6.7 exception, G7.9, G7.15: a sampled PUT whose body comes from the app's
CURLOPT_READFUNCTION, to a route that answers 307, with
CURLOPT_FOLLOWLOCATION.

With "Expect: 100-continue" the route answers 307 at once, without reading
the body: libcurl sends the body only in hop 1. The PREREQ call of hop 1
turns the gate off, so the app's callable sees the gate off, the body goes
to the server whole, and no request-stage call carries it: hop 0 read no
body, and the body of a hop >= 1 is never analysed. Hop 1 gets W2 and the
response calls as usual.

Without Expect the route reads the body first: the gate reads and analyses
it in hop 0, and the 307 resend cannot rewind a read function without a seek
function (ext/curl sets none). What libcurl does with that depends on its
version, with or without AppSec: up to 8.6 and from 8.14.0 the transfer ends
in CURLE_SEND_FAIL_REWIND (65), before hop 1's PREREQ call (8.14.1 and later
do not even connect); from 8.7.0 to 8.13.x the failed rewind is dropped,
libcurl goes on to hop 1 and calls the read function again, which has no more
data: CURLE_READ_ERROR (26). That hop 1 gets W2 and a data-less last call, and
the gate is off in its read (a later hop's body is not analysed, G7.9). So
only hop 0 has a body call. The expectation does not depend on the version:
the errno is compared with the one libcurl gives (a plain ext/curl transfer
gives the same), the calls of hop 1 of the failed transfer are checked apart,
and the server's "(no request bytes)" line (a connection to hop 1 closed
unused, not made at all by 8.14.1 and later) is left out.

Where libcurl fails the rewind. libcurl 7.80.0 to 7.86.0 rewinds the body
while it parses the Location header of the 307, so the transfer fails in the
middle of the response head: the head the app and the layer get is cut after
the status line, hop 0 got no complete response head and is closed by the
call without data (G6.8), and libcurl opens no connection for the resend (so
there is no hop 1). From 7.87.0 on (rewind before the next send) libcurl
delivers the whole head first, so hop 0 gets its response call, and the
regimes above apply. Either way hop 0 is closed by exactly one last call:
the test shows that call as "as expected for this libcurl" when it is the
data-less one (7.80.0-7.86.0) or the response call of the 307 (7.87.0 on).

Below libcurl 7.80 there is no PREREQ and libcurl keeps the gate (G6.11).
--SKIPIF--
<?php
include __DIR__ . '/inc/curl_skipif.php';
curl_skipif_needs_prereq('turning the gate off at a later hop');
?>
--INI--
datadog.appsec.enabled=1
--ENV--
DD_API_SECURITY_DOWNSTREAM_BODY_ANALYSIS_SAMPLE_RATE=1
DD_API_SECURITY_MAX_DOWNSTREAM_REQUEST_BODY_ANALYSIS=100
--FILE--
<?php
use function datadog\appsec\testing\{rinit,rshutdown};
require __DIR__ . '/inc/curl_eval.php';
$log = tempnam(sys_get_temp_dir(), 'cdlog');
$base = cd_server_start($log);
$helper = ce_helper(array_fill(0, 9, 'ok'));
$info = datadog\appsec\testing\curl_linkage_info();
// the libcurl 8.7.0 to 8.13.x range: a failed rewind does not end the transfer
$resend_errno = ($info['libcurl_version_num'] >= 0x080700 && $info['libcurl_version_num'] < 0x080e00) ? 26 : 65;
// libcurl 7.87.0 (0x075700) moved the rewind to before the next send
$early_rewind = $info['libcurl_version_num'] < 0x075700;
var_dump(rinit());

foreach (['Expect: 100-continue', 'Expect:'] as $expect) {
    $pieces = ['{"a":', '"hop n"}'];
    $ch = curl_init("$base/final-to?u=/recv");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', $expect]);
    curl_setopt($ch, CURLOPT_UPLOAD, true);
    curl_setopt($ch, CURLOPT_INFILESIZE, 13);
    $gate = [];
    curl_setopt($ch, CURLOPT_READFUNCTION, function ($h, $fd, $len) use (&$pieces, &$gate) {
        $gate[] = datadog\appsec\testing\curl_downstream_dump($h)['gate'];
        return (string)array_shift($pieces);
    });
    echo "== $expect\n";
    $res = curl_exec($ch);
    $errno = curl_errno($ch);
    var_dump($res, $expect === 'Expect:' ? $errno === $resend_errno : $errno);
    echo 'gate during the first two reads: ', implode(', ', array_slice($gate, 0, 2)), "\n";
    echo 'gate off in any later read: ', array_diff(array_slice($gate, 2), ['off']) ? 'no' : 'yes', "\n";
}

var_dump(rshutdown());
echo "== server log\n", str_replace("(no request bytes)\n", '', file_get_contents($log));
@unlink($log);
$kept = $resend = [];
foreach (ce_execs($helper) as $exec) {
    if ($exec[0] === 'curl-2-1') {
        $resend[] = $exec;   // hop 1 of the transfer that failed at the resend
    } else {
        $kept[] = $exec;
    }
}
$shown = $kept;
foreach ($shown as $k => list($id, $is_last, $data)) {
    if ($id === 'curl-2-0' && $is_last) {
        // the failed rewind: the response call of the 307 when libcurl
        // delivered the whole head first, else the call without data
        $status = isset($data['server.io.net.response.status']) ? $data['server.io.net.response.status'] : null;
        $ok = $early_rewind ? $data === [] : $status === '307';
        $shown[$k] = ["$id last", false, $ok ? 'as expected for this libcurl' : $data];
    }
}
foreach ($shown as list($id, $is_last, $data)) {
    echo $id, $is_last ? ' last' : '', ' ', json_encode($data, JSON_UNESCAPED_SLASHES), "\n";
}
ce_check_closed($kept);
$with_body = 0;
$last = 0;
foreach ($resend as list($id, $is_last, $data)) {
    $with_body += isset($data['server.io.net.request.body']);
    $last += $is_last;
}
echo 'hop 1 of the failed transfer: no body call: ', $with_body ? 'no' : 'yes',
    ', closed once: ', (!$resend || ($last === 1 && end($resend)[1])) ? 'yes' : 'no', "\n";
?>
--EXPECT--
bool(true)
== Expect: 100-continue
string(17) "received 13 bytes"
int(0)
gate during the first two reads: off, off
gate off in any later read: yes
== Expect:
bool(false)
bool(true)
gate during the first two reads: filling, filling
gate off in any later read: yes
bool(true)
== server log
PUT /final-to?u=/recv
body not read
PUT /recv
body 13 bytes
PUT /final-to?u=/recv
body 13 bytes
curl-1-0 {"server.io.net.request.headers":{"content-type":["application/json"],"expect":["100-continue"],"host":["127.0.0.1:PORT"]},"server.io.net.request.method":"PUT","server.io.net.url":"http://127.0.0.1:PORT/final-to?u=/recv"}
curl-1-0 last {"server.io.net.response.headers":{"connection":["close"],"content-length":["11"],"content-type":["text/plain"],"location":["/recv"]},"server.io.net.response.status":"307"}
curl-1-1 {"server.io.net.request.method":"PUT","server.io.net.url":"http://127.0.0.1:PORT/recv"}
curl-1-1 last {"server.io.net.response.headers":{"connection":["close"],"content-length":["17"],"content-type":["text/plain"]},"server.io.net.response.status":"200"}
curl-2-0 {"server.io.net.request.headers":{"content-type":["application/json"],"host":["127.0.0.1:PORT"]},"server.io.net.request.method":"PUT","server.io.net.url":"http://127.0.0.1:PORT/final-to?u=/recv"}
curl-2-0 {"server.io.net.request.body":{"a":"hop n"}}
curl-2-0 last "as expected for this libcurl"
3 subcontext(s), all closed
hop 1 of the failed transfer: no body call: yes, closed once: yes
