--TEST--
Downstream curl requests: a later hop to a scheme other than http(s) gets no WAF call
--DESCRIPTION--
Hop 0 is evaluated (W1) and its redirect response gets its response call. The
redirect leads to a file:// URL: the hop's PREREQ reports that URL, which is
out of scope (G7.1), so neither W2 nor the response call of that hop is made,
and no subcontext curl-1-1 exists. The hop is logged at debug level. The
transfer itself is not affected: it returns what it returns without the layer
(the same transfer, run before rinit(), is the reference).

file:// is the scheme because every libcurl build has it and, unlike ftp://
(PREREQ comes after the server's greeting) or dict:// (disabled in some
builds, which then reject the redirect before PREREQ), the hop reaches
PREREQ with no server behind it.
--SKIPIF--
<?php
include __DIR__ . '/inc/curl_skipif.php';
curl_skipif_needs_prereq('hops >= 1');
if (!in_array('file', curl_version()['protocols'])) {
    die('skip the libcurl build has no file protocol, which the redirect targets');
}
?>
--INI--
datadog.appsec.enabled=1
datadog.appsec.log_file=/tmp/php_appsec_test_curl_eval_redirect_scheme.log
datadog.appsec.log_level=debug
--ENV--
DD_API_SECURITY_DOWNSTREAM_BODY_ANALYSIS_SAMPLE_RATE=0
--FILE--
<?php
use function datadog\appsec\testing\{rinit,rshutdown};
require __DIR__ . '/inc/curl_eval.php';
include __DIR__ . '/inc/logging.php';
$base = cd_server_start();
$helper = ce_helper(array_fill(0, 10, 'ok'));
$target = 'file://' . __FILE__;
function transfer($url)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 5, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_FILE]);
    return [curl_exec($ch), curl_errno($ch)];
}

// the reference: the same transfer before rinit(), which the layer does not see
$plain = transfer("$base/redirect-to?u=$target");
var_dump($plain === [file_get_contents(__FILE__), 0]);
truncate_log();
var_dump(rinit());

$analysed = transfer("$base/redirect-to?u=$target");
var_dump($analysed === $plain);

var_dump(rshutdown());
$execs = ce_execs($helper);
ob_start(function ($b) { return str_replace(__FILE__, 'FILE', $b); });
ce_print($execs);
ob_end_flush();
ce_check_closed($execs);
echo preg_match_all('/\[debug\] Not evaluating hop 1 of a curl transfer: scheme of ' . preg_quote($target, '/') . '/',
    log_contents()), " skipped hop line(s)\n";
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
curl-1-0 {"server.io.net.request.headers":{"host":["127.0.0.1:PORT"]},"server.io.net.request.method":"GET","server.io.net.url":"http://127.0.0.1:PORT/redirect-to?u=file://FILE"}
curl-1-0 last {"server.io.net.response.headers":{"connection":["close"],"content-length":["11"],"content-type":["text/plain"],"location":["file://FILE"]},"server.io.net.response.status":"302"}
1 subcontext(s), all closed
1 skipped hop line(s)
