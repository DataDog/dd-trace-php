--TEST--
Downstream curl requests: the metric counts evaluated transfers, not analysed bodies
--DESCRIPTION--
With the default limit of 1 body per request and a rate of 1, the first of two
JSON POSTs is sampled and has its request body analysed, the limit refuses the
sampling of the second, a GET with a gzip response sends no body at all, and a
transfer to a file:// URL is skipped. The metric
_dd.appsec.downstream_request is 3: the three evaluated transfers, each once
at its first WAF call, whatever happened to their bodies; the skipped one is not
counted (G6.1, G8.13).
--SKIPIF--
<?php
include __DIR__ . '/inc/curl_skipif.php';
?>
--INI--
datadog.appsec.enabled=1
--ENV--
DD_API_SECURITY_DOWNSTREAM_BODY_ANALYSIS_SAMPLE_RATE=1
--FILE--
<?php
use function datadog\appsec\testing\{rinit,rshutdown,root_span_get_attributes};
require __DIR__ . '/inc/curl_eval.php';
$base = cd_server_start();
$helper = ce_helper(array_fill(0, 8, 'ok'));
var_dump(rinit());
foreach (['{"a":1}', '{"b":2}'] as $body) {
    $ch = curl_init("$base/echo");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    var_dump(curl_exec($ch));
}
$ch = curl_init("$base/gzip");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
var_dump(strlen(curl_exec($ch)));
$ch = curl_init('file://' . __FILE__);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_exec($ch);
var_dump(rshutdown());
var_dump(root_span_get_attributes()['_dd.appsec.downstream_request'] ?? null);
$execs = ce_execs($helper);
$with_body = 0;
foreach ($execs as list($id, $last, $data)) {
    if (isset($data['server.io.net.request.body'])) {
        $with_body++;
    }
}
echo "calls with a request body: $with_body\n";
ce_check_closed($execs);
?>
--EXPECT--
bool(true)
string(7) "{"a":1}"
string(7) "{"b":2}"
int(37)
bool(true)
float(3)
calls with a request body: 1
3 subcontext(s), all closed
