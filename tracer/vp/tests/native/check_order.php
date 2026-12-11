<?php
// Checks a VP_ORDER_LOG written by order.php (see run.sh): for each request,
//   native:user_request_end (vpmini's RSHUTDOWN) < rshutdown:vpmini
//   every rshutdown:* < native:request_shutdown < post_deactivate:* < sapi_deactivate:*
// and both handlers saw phase=3 (ENDING: still in the request).
// Usage: php check_order.php <log> <expected requests> [tracer]
// (tracer: the full ddtrace.so instead of vpmini, which logs no rshutdown line itself)
$lines = file($argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$want = (int) $argv[2];
$tracer = isset($argv[3]) && $argv[3] === 'tracer';
echo implode("\n", $lines), "\n";
$fail = function ($m) { echo "ORDER FAIL: $m\n"; exit(1); };
// split into requests: a request ends with its last sapi_deactivate line
$reqs = [];
$cur = [];
foreach ($lines as $i => $l) {
    $cur[] = $l;
    $next = isset($lines[$i + 1]) ? $lines[$i + 1] : null;
    if (strpos($l, 'sapi_deactivate:') === 0 && ($next === null || strpos($next, 'sapi_deactivate:') !== 0)) {
        // the CLI SAPI also deactivates once at startup, before any request: skip such groups
        if (preg_grep('/^rshutdown:/', $cur)) {
            $reqs[] = $cur;
        }
        $cur = [];
    }
}
if ($cur) $fail('trailing lines after the last sapi_deactivate: ' . implode(' | ', $cur));
if (count($reqs) !== $want) $fail(count($reqs) . " requests, expected $want");
foreach ($reqs as $n => $r) {
    $pos = function ($prefix, $all = false) use ($r) {
        $p = [];
        foreach ($r as $i => $l) if (strpos($l, $prefix) === 0) $p[] = $i;
        return $all ? $p : (count($p) === 1 ? $p[0] : -1);
    };
    $rs = $pos('native:request_shutdown');
    $ure = $pos('native:user_request_end');
    $rsh = $pos('rshutdown:', true);
    $pd = $pos('post_deactivate:', true);
    $sd = $pos('sapi_deactivate:', true);
    if ($rs < 0 || $ure < 0) $fail("request $n: handlers did not fire exactly once");
    if (count($rsh) !== ($tracer ? 2 : 3) || count($pd) !== 2 || count($sd) !== 2) $fail("request $n: missing probe lines");
    if (!$tracer && $ure > $pos('rshutdown:vpmini')) $fail("request $n: user_request_end after vpmini's RSHUTDOWN");
    if ($rs < max($rsh)) $fail("request $n: request_shutdown before an RSHUTDOWN");
    if ($rs > min($pd) || $rs > min($sd)) $fail("request $n: request_shutdown after post_deactivate/SAPI deactivate");
    if (strpos($r[$rs], 'phase=3') === false || strpos($r[$ure], 'phase=3') === false) $fail("request $n: request_phase() not ENDING in an end-of-request handler");
}
echo "ORDER OK ($want request(s))\n";
