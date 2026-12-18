--TEST--
Downstream curl requests: a Stringable CURLOPT_URL whose __toString() throws skips the transfer
--DESCRIPTION--
When __toString() throws, the exception propagates, the hook leaves the URL as
ext/curl does (it applies the empty string; before PHP 7.4 the engine's fatal
error cannot be caught) and the transfer is skipped as unknown_option. The
method runs once, in the hook. The URL ext/curl keeps afterwards
(CURLINFO_EFFECTIVE_URL of the handle) depends on libcurl: the empty string up
to 8.18, false from 8.23.0. The same steps run before rinit() (not analysed)
as a baseline, which the analysed run must match.
--SKIPIF--
<?php
include __DIR__ . '/inc/curl_skipif.php';
if (PHP_VERSION_ID < 70400) die('skip PHP 7.4+: before, the exception is a fatal error');
?>
--INI--
datadog.appsec.enabled=1
--ENV--
DD_API_SECURITY_DOWNSTREAM_BODY_ANALYSIS_SAMPLE_RATE=0
--FILE--
<?php
use function datadog\appsec\testing\{rinit,rshutdown,curl_downstream_dump};
require __DIR__ . '/inc/curl_eval.php';
$base = cd_server_start();
$helper = ce_helper(array_fill(0, 4, 'ok'));

class Throwing {
    public static $n = 0;
    function __toString() { self::$n++; throw new Exception('boom'); }
}

function run($base, $label) {
    global $urls;
    Throwing::$n = 0;
    $ch = curl_init("$base/json?before_throw=1");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    try {
        curl_setopt($ch, CURLOPT_URL, new Throwing);
        echo "$label: no exception\n";
    } catch (Exception $e) {
        echo "$label: threw: ", $e->getMessage(), "\n";
    }
    echo "$label: __toString() calls: ", Throwing::$n, "\n";
    $urls[$label] = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    echo "$label: exec: ", var_export(curl_exec($ch), true), "\n";
    return $ch;
}

run($base, 'baseline');
var_dump(rinit());
$ch = run($base, 'analysed');
echo "effective URL as without the layer: ", var_export($urls['analysed'] === $urls['baseline'], true), "\n";
$d = curl_downstream_dump($ch);
echo "observed=", var_export($d['observed'], true),
    " reason=", var_export($d['reason'], true), "\n";
var_dump(rshutdown());
var_dump(count(ce_execs($helper)));
?>
--EXPECT--
baseline: threw: boom
baseline: __toString() calls: 1
baseline: exec: false
bool(true)
analysed: threw: boom
analysed: __toString() calls: 1
analysed: exec: false
effective URL as without the layer: true
observed=false reason='unknown_option'
bool(true)
int(0)
