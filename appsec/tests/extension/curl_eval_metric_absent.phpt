--TEST--
Downstream curl requests: no metric when no transfer was evaluated
--DESCRIPTION--
Transfers that are skipped (a URL that is not http or https: G6.12) make no
WAF call and are not evaluated, so they do not count: the service-entry span
gets no _dd.appsec.downstream_request (G8.13). A transfer that is evaluated
sets it, even if no body was analysed: see curl_eval_metric_count.phpt and
curl_eval_metric_transfers.phpt.
--SKIPIF--
<?php
include __DIR__ . '/inc/curl_skipif.php';
?>
--INI--
datadog.appsec.enabled=1
--ENV--
DD_API_SECURITY_DOWNSTREAM_BODY_ANALYSIS_SAMPLE_RATE=1
DD_API_SECURITY_MAX_DOWNSTREAM_REQUEST_BODY_ANALYSIS=3
--FILE--
<?php
use function datadog\appsec\testing\{rinit,rshutdown,root_span_get_attributes};
require __DIR__ . '/inc/curl_eval.php';
$base = cd_server_start();
$helper = ce_helper([]);
var_dump(rinit());
foreach (['file://' . __FILE__, 'ftp://127.0.0.1:1/x'] as $u) {
    $ch = curl_init($u);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_exec($ch);
}
var_dump(rshutdown());
var_dump(root_span_get_attributes()['_dd.appsec.downstream_request'] ?? null);
echo 'WAF calls: ', count(ce_execs($helper)), "\n";
?>
--EXPECT--
bool(true)
bool(true)
NULL
WAF calls: 0
