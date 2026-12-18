--TEST--
Downstream curl requests are evaluated natively: multi handle freed after its transfer completed, easy handle reused
--DESCRIPTION--
A transfer completes in a multi handle (curl_multi_exec until nothing
runs, curl_multi_info_read), which is then freed without curl_multi_close().
The completed transfer was flushed at completion (G4.18): its response call is
the last call of its subcontext, made before the free. Freeing the multi
handle makes no WAF call (G4.5, G4.17: it has nothing left to flush), and our
options are removed from the easy handle. The same easy handle is then used
by curl_exec(), first unchanged and then after curl_setopt(CURLOPT_URL): each
is a new transfer, analysed normally with its own subcontext id (W1 and a
response call), and every subcontext is closed.
The steps run before rinit() (not analysed) as a baseline, which the analysed
run must match.
The libcurl range is skipped because 8.1.0 to 8.9.x crash (SIGFPE, without the
analysis too) on exactly this sequence: the freed multi's
unlink_all_msgsent_handles() leaves the completed easy handle pointing into
the freed multi's DNS cache (rewritten in 8.10.0).
--SKIPIF--
<?php
include __DIR__ . '/inc/curl_skipif.php';
curl_skipif_needs_prereq('the response call');
$v = \datadog\appsec\testing\curl_linkage_info()['libcurl_version_num'];
if ($v >= 0x080100 && $v < 0x080a00) {
    die('skip libcurl 8.1.0-8.9.x crashes there without the analysis too (a completed handle reused after its multi was freed)');
}
?>
--INI--
datadog.appsec.enabled=1
--ENV--
DD_API_SECURITY_DOWNSTREAM_BODY_ANALYSIS_SAMPLE_RATE=1
DD_API_SECURITY_MAX_DOWNSTREAM_REQUEST_BODY_ANALYSIS=10
--FILE--
<?php
use function datadog\appsec\testing\{rinit,rshutdown,curl_downstream_installed_count};
require __DIR__ . '/inc/curl_eval.php';
$base = cd_server_start();
$helper = ce_helper(array_fill(0, 12, 'ok'));

function show($label, $ch, $r)
{
    return "$label: " . json_encode($r) . ' code=' . curl_getinfo($ch, CURLINFO_RESPONSE_CODE)
        . ' errno=' . curl_errno($ch);
}

// the observable results of the steps, to compare with the baseline
function run($base, $label, $helper)
{
    $res = [];
    $mh = curl_multi_init();
    $ch = curl_init("$base/json");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_multi_add_handle($mh, $ch);
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $status == CURLM_OK);
    $msg = curl_multi_info_read($mh);
    $res[] = "multi: status=$status running=$running done="
        . ($msg && $msg['handle'] === $ch && $msg['result'] === CURLE_OK ? 'yes' : 'no')
        . ' content=' . curl_multi_getcontent($ch);
    $execs = [];
    if ($helper) {
        $execs = ce_execs($helper);
        echo "$label: calls when the transfer completed:\n";
        ce_print($execs);
        echo "$label: installed: ", curl_downstream_installed_count(), "\n";
    }
    unset($mh); // freed without curl_multi_close(), and without removing $ch
    if ($helper) {
        echo "$label: installed after the multi is freed: ", curl_downstream_installed_count(), "\n";
        ob_start(); // get_commands() prints "timeout" when there is nothing
        $more = ce_execs($helper);
        ob_end_clean();
        echo "$label: calls at the free of the multi: ", count($more), "\n";
        $execs = array_merge($execs, $more);
    }

    $r = curl_exec($ch); // same handle, same URL
    $res[] = show('exec', $ch, $r);
    curl_setopt($ch, CURLOPT_URL, "$base/xml");
    $r = curl_exec($ch);
    $res[] = show('exec after setopt', $ch, $r);
    if ($helper) {
        echo "$label: installed after the execs: ", curl_downstream_installed_count(), "\n";
    }
    return [$res, $execs];
}

list($baseline) = run($base, 'baseline', null);
var_dump(rinit());
list($analysed, $execs) = run($base, 'analysed', $helper);
echo implode("\n", $analysed), "\n";
echo "results as without the layer: ", var_export($analysed === $baseline, true), "\n";

var_dump(rshutdown());
$execs = array_merge($execs, ce_execs($helper));
echo "all calls:\n";
ce_print($execs);
ce_check_closed($execs);
?>
--EXPECT--
bool(true)
analysed: calls when the transfer completed:
curl-1-0 {"server.io.net.request.headers":{"host":["127.0.0.1:PORT"]},"server.io.net.request.method":"GET","server.io.net.url":"http://127.0.0.1:PORT/json"}
curl-1-0 last {"server.io.net.response.body":{"n":42,"status":"ok"},"server.io.net.response.headers":{"connection":["close"],"content-length":["22"],"content-type":["application/json"]},"server.io.net.response.status":"200"}
analysed: installed: 0
analysed: installed after the multi is freed: 0
analysed: calls at the free of the multi: 0
analysed: installed after the execs: 0
multi: status=0 running=0 done=yes content={"status":"ok","n":42}
exec: "{\"status\":\"ok\",\"n\":42}" code=200 errno=0
exec after setopt: "<doc><item attr=\"v\">text<\/item><\/doc>" code=200 errno=0
results as without the layer: true
bool(true)
all calls:
curl-1-0 {"server.io.net.request.headers":{"host":["127.0.0.1:PORT"]},"server.io.net.request.method":"GET","server.io.net.url":"http://127.0.0.1:PORT/json"}
curl-1-0 last {"server.io.net.response.body":{"n":42,"status":"ok"},"server.io.net.response.headers":{"connection":["close"],"content-length":["22"],"content-type":["application/json"]},"server.io.net.response.status":"200"}
curl-2-0 {"server.io.net.request.headers":{"host":["127.0.0.1:PORT"]},"server.io.net.request.method":"GET","server.io.net.url":"http://127.0.0.1:PORT/json"}
curl-2-0 last {"server.io.net.response.body":{"n":42,"status":"ok"},"server.io.net.response.headers":{"connection":["close"],"content-length":["22"],"content-type":["application/json"]},"server.io.net.response.status":"200"}
curl-3-0 {"server.io.net.request.headers":{"host":["127.0.0.1:PORT"]},"server.io.net.request.method":"GET","server.io.net.url":"http://127.0.0.1:PORT/xml"}
curl-3-0 last {"server.io.net.response.body":{"doc":[{"item":[{"@attr":"v"},"text"]}]},"server.io.net.response.headers":{"connection":["close"],"content-length":["37"],"content-type":["application/xml"]},"server.io.net.response.status":"200"}
3 subcontext(s), all closed