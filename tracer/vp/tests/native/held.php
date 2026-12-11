<?php
// Held reports (run by run.sh): a report made in phase NONE after a request ended belongs to
// the thread's next request. vpmini's post_deactivate (VPMINI_POST_DEACTIVATE_FIRE=1) runs
// the request_startup handlers after each request: CLI (no request follows): the report is
// written to the JSONL file at MSHUTDOWN; `php -S`, 2nd request: it is delivered to that
// request's sink, together with the RINIT (STARTING) one, each with its action record.
namespace DDTrace\VirtualPatches;

$dir = isset($argv[1]) ? $argv[1] : getenv('VP_TESTLIB');
$h = "$dir/vph.so";
$first = native_info('held') === false;
if ($first) { // handlers are process-wide: install once (php -S)
    $ok = native_load('held', file_get_contents($h), hash_file('sha256', $h))
        && native_install('held', 'vp_h_act', ['php_engine' => 'request_startup'], 'pre', 12) === 'installed'
        && native_set_mode('held', true) && native_set_params('held', ['action' => 1]);
    if (!$ok) {
        echo "FAIL install: ", native_last_error(), "\n";
        exit(1);
    }
}
native_set_active('held', true);
$got = [];
native_set_report_sink(function ($id, $level, $kv) use (&$got) {
    $got[] = ['id' => $id, 'level' => $level, 'kv' => $kv];
});
native_drain();
$one = [['id' => 'held', 'level' => 'action', 'kv' => ['type' => 'block', 'applied' => '1', 'terminating' => '1']],
        ['id' => 'held', 'level' => 'attack', 'kv' => ['reason' => 'act']],
        ['id' => 'held', 'level' => 'anomaly', 'kv' => ['reason' => 'act_ret', 'ret' => '1']]];
// 1st request: installed after RINIT, nothing held yet; later: post_deactivate (NONE) + RINIT (STARTING)
$exp = $first ? [] : array_merge($one, $one);
echo $got === $exp ? "held: ok (" . count($got) . " delivered)\n" : "held: FAIL " . json_encode($got) . "\n";
