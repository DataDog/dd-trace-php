<?php
// Test of tracer/vp/vp_native.c through the vpmini extension.
// Run: DD_VIRTUAL_PATCHES_NATIVE_TEST=1 DD_VIRTUAL_PATCHES_REPORT_FILE=/tmp/r.jsonl \
//      php -d extension=modules/vpmini.so test.php <testlib dir>
// (run.sh does this and then checks the report file written at RSHUTDOWN)
// Covers: loading (sha, memfd, init refusal), got targets (lazy / BIND_NOW+RELRO / -fno-plt
// GLOB_DAT / mixed modules, DEEPBIND, pending, symbol_not_in_got incl. one of several listed
// modules, originals_differ, symbol { any_of: [...] } aliases, module lists in_any_of / in_all_of
// with their states and the patched / skipped modules), original(probe), patch state
// (native_set_active), request phases, reports (sink, drain, JSONL), engine points, stream_open.
namespace DDTrace\VirtualPatches;

$dir = isset($argv[1]) ? $argv[1] : __DIR__ . '/testlib';
$fails = 0;
function check($name, $cond, $extra = null) {
    global $fails;
    if ($cond) {
        echo "ok   $name\n";
    } else {
        $fails++;
        echo "FAIL $name" . ($extra !== null ? ': ' . var_export($extra, true) : '') . " (last_error: " . native_last_error() . ")\n";
    }
}
function page_perms($addr) {
    foreach (file('/proc/self/maps') as $l) {
        if (!preg_match('/^([0-9a-f]+)-([0-9a-f]+) (\S+)/', $l, $m)) continue;
        if ($addr >= hexdec($m[1]) && $addr < hexdec($m[2])) return $m[3];
    }
    return null;
}

$reports = [];
native_set_report_sink(function ($id, $level, $kv) use (&$reports) {
    $reports[] = ['id' => $id, 'level' => $level, 'kv' => $kv];
});
function last_report() {
    global $reports;
    return $reports ? $reports[count($reports) - 1] : null;
}
// native_install with the probe indices handler.c uses for original(probe) (see its header);
// the patch is made active first (as the PHP engine does for an active patch), unless $GLOBALS['keep_inactive']
function inst($id, $sym, $target, $phase = 'pre', $probe = null) {
    if (empty($GLOBALS['keep_inactive'])) {
        native_set_active($id, true);
    }
    if ($probe === null) {
        $map = ['vp_h_add' => 0, 'vp_h_add_quiet' => 2, 'vp_h_shutdown' => 3, 'vp_h_startup' => 4, 'vp_h_error' => 5,
                'vp_h_stream_post' => 8, 'vp_h_order_ure' => 9, 'vp_h_order_shutdown' => 10];
        if ($sym === 'vp_h_stream_pre') {
            $probe = isset($target['php_engine']['stream_open']) && $target['php_engine']['stream_open'] === 'file' ? 7 : 6;
        } else {
            $probe = isset($map[$sym]) ? $map[$sym] : 11;
        }
    }
    return native_install($id, $sym, $target, $phase, $probe);
}
// reports written straight to DD_VIRTUAL_PATCHES_REPORT_FILE (handlers that may end the
// process: request_shutdown, user_request_end, error)
function file_reports($id = null) {
    $f = getenv('DD_VIRTUAL_PATCHES_REPORT_FILE');
    $out = [];
    foreach ($f && is_file($f) ? file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $l) {
        $r = json_decode($l, true);
        if ($r && ($id === null || $r['patch_id'] === $id)) {
            $out[] = ['id' => $r['patch_id'], 'level' => $r['level'], 'kv' => $r['details']];
        }
    }
    return $out;
}
function file_phase_of_last($id) {
    $f = getenv('DD_VIRTUAL_PATCHES_REPORT_FILE');
    $phase = null;
    foreach ($f && is_file($f) ? file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $l) {
        $r = json_decode($l, true);
        if ($r && $r['patch_id'] === $id) $phase = isset($r['phase']) ? $r['phase'] : null;
    }
    return $phase;
}
function last_file_report($id = null) {
    $r = file_reports($id);
    return $r ? $r[count($r) - 1] : null;
}

$h = "$dir/vph.so";
$bytes = file_get_contents($h);
$sha = hash_file('sha256', $h);

// --- loading
check('sha mismatch rejected', native_load('p1', $bytes, str_repeat('0', 64)) === false);
check('tampered bytes rejected', native_load('p1', $bytes . "\0", $sha) === false);
check('bad hex rejected', native_load('p1', $bytes, 'xyz') === false);
check('load via memfd', native_load('p1', $bytes, strtoupper($sha)) === true);
check('reload same sha idempotent', native_load('p1', $bytes, $sha) === true);
check('version 2 library accepted (dd_vp_native_api_version 2)', native_info('p1')['init_ok'] === true && native_info('p1')['api_version'] === 2, native_info('p1'));
$maps = file_get_contents('/proc/self/maps');
check('loaded from memfd', strpos($maps, '/memfd:dd_vp_p1') !== false);
check('unknown library', inst('nope', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['x.so']]]) === 'failed:unknown_library');
check('no symbol', inst('p1', 'vp_h_missing', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['x.so']]]) === 'failed:no_symbol');
check('bad target', inst('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add']]) === 'failed:bad_target');
check('unsupported point', inst('p1', 'vp_h_startup', ['php_engine' => 'compile_file']) === 'failed:unsupported_point');

// --- got: pending until the module is loaded
check('got without probe index refused', native_install('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvptest.so']]]) === 'failed:bad_probe_index');
check('probe index out of range', native_install('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['x.so']]], 'pre', 64) === 'failed:bad_probe_index');
// one handler, two probes: vp_h_add is probe 1 here (RELRO consumer) and probe 0 below
$r = inst('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer_now.so']]], 'pre', 1);
check('pending when module not loaded', $r === 'pending', $r);
check('original(probe) NULL while not installed', native_info('p1')['originals'] === []);
check('retry with nothing new', native_retry_pending() === 0);

// --- got: lazy-bound module, slot not yet resolved
check('dlopen consumer (lazy)', native_test_dlopen("$dir/libvpconsumer.so", true));
$c = "$dir/libvpconsumer.so";
$r = inst('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so']]]);
check('got installed (lazy slot)', $r === 'installed', $r);
$info = native_info('p1');
$t = $info['targets'][1];
check('one slot patched', count($t['slots']) === 1, $t);
check('original(0) resolved past PLT stub', isset($info['originals'][0]) && $info['originals'][0] !== $t['slots'][0]['prev'], $info);
check('init ran without original()', $info['init_ok'] === true);
echo "     barrier: {$info['barrier']}\n";
// the PHP engine re-installs every probe on every request: the same target again is a no-op
$r = inst('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so']]]);
check('same target again: installed', $r === 'installed', $r);
$info2 = native_info('p1');
check('same target again: entry reused', count($info2['targets']) === count($info['targets']) && $info2['targets'][1]['slots'] === $t['slots'], $info2);

$reports = [];
check('monitor: original result', native_test_call($c, 'vp_consumer_call', 1, 2) === 3);
$lr = last_report();
check('monitor: report via sink', $lr && $lr['id'] === 'p1' && $lr['level'] === 'attack' && $lr['kv']['x'] === '1' && $lr['kv']['y'] === '2', $reports);
// a report from a GOT handler reached from plain PHP code waits in the queue until drained
$reports = [];
check('call without drain', native_test_call($c, 'vp_consumer_call', 1, 2, false) === 3 && $reports === []);
check('native_drain delivers it', native_drain() === 1 && last_report()['kv']['reason'] === 'vp_h_add', $reports);
check('native_drain: nothing left', native_drain() === 0);
check('handler saw request_phase() ACTIVE', last_report()['kv']['phase'] === '2');
// phase ENDING (telemetry): straight to the JSONL file with the phase, never queued
$reports = [];
check("native_set_phase(3)", native_set_phase(3) === true);
$r = native_test_call($c, 'vp_consumer_call', 1, 2, false);
$q = native_drain();
native_set_phase(2);
$lr = last_file_report('p1');
check("phase ending: handler runs, report written to the file", $r === 3 && $q === 0 && $reports === [] && $lr && $lr['kv']['phase'] === '3', [$r, $q, $reports, $lr]);
check("phase ending: JSONL line records the phase", file_phase_of_last('p1') === 'ending', file_phase_of_last('p1'));
// phases NONE / STARTING on this (request) thread: held for the next ACTIVE phase, then
// delivered to the sink as if made in it; nothing written to the file
foreach ([0 => 'none', 1 => 'starting'] as $ph => $name) {
    $reports = [];
    $nf = count(file_reports('p1'));
    check("native_set_phase($ph)", native_set_phase($ph) === true);
    $r = native_test_call($c, 'vp_consumer_call', 1, 2);
    $q = native_drain();
    $before = $reports;
    native_set_phase(2);
    $lr = last_report();
    check("phase $name: handler runs, report held (not delivered, not written)", $r === 3 && $q === 0 && $before === []
        && count(file_reports('p1')) === $nf, [$r, $q, $before, count(file_reports('p1')), $nf]);
    check("phase $name: delivered to the sink when ACTIVE begins", count($reports) === 1 && $lr['id'] === 'p1'
        && $lr['kv']['reason'] === 'vp_h_add' && $lr['kv']['phase'] === (string) $ph, $reports);
}
// a foreign (non-PHP) thread never runs a request: its report is written to the file at once
$reports = [];
$nf = count(file_reports('p1'));
$r = native_test_call($c, 'vp_consumer_call_thread', 1, 2);
$lr = last_file_report('p1');
check('foreign thread: report written to the file at once (phase none), not queued', $r === 3 && $reports === []
    && count(file_reports('p1')) === $nf + 1 && $lr['kv']['phase'] === '0' && file_phase_of_last('p1') === 'none', [$r, $reports, $lr]);
check('native_set_phase rejects other values', native_set_phase(4) === false && native_set_phase(-1) === false);

native_set_mode('p1', true);
check('enforce: 42', native_test_call($c, 'vp_consumer_call', 1, 2) === 42);
native_set_params('p1', ['answer' => 7]);
check('enforce: param_int', native_test_call($c, 'vp_consumer_call', 1, 2) === 7);
$nb = native_info('p1')['params_blocks'];
native_set_params('p1', ['answer' => 7]);
native_set_params('p1', ['answer' => 7.0]);
check('unchanged params: no new block', native_info('p1')['params_blocks'] === $nb, native_info('p1')['params_blocks']);
native_set_params('p1', ['answer' => 1e300, 'nan' => NAN]); // no UB on out-of-range doubles
check('changed params: new block', native_info('p1')['params_blocks'] === $nb + 1);
native_set_params('p1', ['answer' => 7]);
check('param seen in report', last_report()['kv']['param_answer'] === '7');
native_set_params('p1', []);

// --- got: no slot for static/defined symbols
check('static fn: symbol_not_in_got', inst('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_consumer_static_helper', 'in_any_of' => ['libvpconsumer.so']]]) === 'failed:symbol_not_in_got');
check('own defined fn: symbol_not_in_got', inst('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_consumer_call', 'in_any_of' => ['libvpconsumer.so']]]) === 'failed:symbol_not_in_got');
check('static fn untouched', native_test_call($c, 'vp_consumer_local', 5, 1) === 11);

// --- pending target becomes installed after load (full RELRO module: mprotect path)
$cn = "$dir/libvpconsumer_now.so";
check('dlopen consumer_now (BIND_NOW, RELRO)', native_test_dlopen($cn, false));
check('retry_pending installs 1', native_retry_pending() === 1);
check('consumer_now enforce: 42', native_test_call($cn, 'vp_consumer_call', 2, 2) === 42);
$info = native_info('p1');
$t0 = $info['targets'][0];
check('pending target now installed', $t0['state'] === 'installed', $t0);
check('two probes of one handler: original(1) == original(0) (same function)', $info['originals'][1] === $info['originals'][0] && last_report()['kv']['orig_same'] === '1', $info['originals']);
$perm = page_perms($t0['slots'][0]['slot']);
check('RELRO page protection restored (read-only)', $perm !== null && $perm[1] === '-', $perm);
native_set_mode('p1', false);
check('consumer_now monitor: original', native_test_call($cn, 'vp_consumer_call', 2, 2) === 4);

// --- remove restores
check('remove', native_remove('p1') === true);
check('restored: lazy consumer', native_test_call($c, 'vp_consumer_call', 1, 2) === 3);
check('restored: now consumer', native_test_call($cn, 'vp_consumer_call', 2, 2) === 4);
$info = native_info('p1');
$ok = true;
// a lazily bound slot gets its PLT-stub value back; the call above then let ld.so bind it
foreach ($info['targets'] as $t) foreach ($t['slots'] as $s) $ok = $ok && ($s['current'] === $s['prev'] || $s['current'] === $info['originals'][0]);
check('original(probe) kept after removal', isset($info['originals'][0], $info['originals'][1]));
check('slots hold previous values', $ok, $info['targets']);
check('failed targets stay failed', $info['targets'][2]['state'] === 'failed');
check('RELRO protection after remove', page_perms($t0['slots'][0]['slot'])[1] === '-');
$reports = [];
native_set_mode('p1', true);
check('removed: no handler call even in enforce', native_test_call($c, 'vp_consumer_call', 1, 2) === 3 && !$reports);
check('reinstall after remove', inst('p1', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so']]]) === 'installed');
check('reinstalled enforce: 42', native_test_call($c, 'vp_consumer_call', 1, 2) === 42);
native_remove('p1');

// --- a library requiring a newer api_version (3), and a library without
// dd_vp_native_api_version: refused by the tracer, without calling dd_vp_native_init
$hs = "$dir/vph_v3.so";
check('newer-version lib loads (sha ok)', native_load('v2', file_get_contents($hs), hash_file('sha256', $hs)) === true);
check('newer-version lib refused (requires a newer tracer)', native_info('v2')['init_ok'] === false && native_info('v2')['api_version'] === 3
    && strpos(native_last_error(), 'version 3 not supported') !== false, [native_info('v2'), native_last_error()]);
check('newer-version lib probes fail with failed:init', inst('v2', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so']]]) === 'failed:init'
    && inst('v2', 'vp_h_shutdown', ['php_engine' => 'request_shutdown']) === 'failed:init');
check('newer-version lib: slot untouched', native_test_call($c, 'vp_consumer_call', 3, 4) === 7);
$h1 = "$dir/vph_v1.so"; // its dd_vp_native_init abort()s: reaching it fails the whole test
check('unversioned lib loads (sha ok), init not called', native_load('v1', file_get_contents($h1), hash_file('sha256', $h1)) === true);
check('unversioned lib refused', native_info('v1')['init_ok'] === false && native_info('v1')['api_version'] === 0
    && strpos(native_last_error(), 'version 1 not supported') !== false, [native_info('v1'), native_last_error()]);
check('unversioned lib probes fail with failed:init', inst('v1', 'vp_h_startup', ['php_engine' => 'request_startup']) === 'failed:init');
native_remove('v1');

// --- a new delivery of the same id replaces the old one as a whole
check('rep loads', native_load('rep', $bytes, $sha) === true);
check('rep installed', inst('rep', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so']]]) === 'installed');
native_set_mode('rep', true);
check('rep enforce: 42', native_test_call($c, 'vp_consumer_call', 1, 2) === 42);
$r = inst('rep', 'vp_h_add_quiet', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so']]]);
check('no stacking on a slot owned by another probe', $r === 'failed:slot_in_use', $r);
check('refused stacking left the owner in place', native_test_call($c, 'vp_consumer_call', 1, 2) === 42);
check('rep replaced by new bytes', native_load('rep', file_get_contents($hs), hash_file('sha256', $hs)) === true);
check('old delivery removed', native_test_call($c, 'vp_consumer_call', 1, 2) === 3);
check('new delivery starts clean', native_info('rep')['targets'] === [] && native_info('rep')['enforce'] === false);

// --- concurrency: a foreign thread calls through the slots while they are swapped
check('spinner started (lazy consumer)', native_test_call($c, 'vp_consumer_spin', 1, 0) === 1);
check('spinner started (RELRO consumer)', native_test_call($cn, 'vp_consumer_spin', 1, 0) === 1);
check('quiet lib loads', native_load('quiet', $bytes, $sha) === true);
native_set_mode('quiet', true); // enforce, but the handler only acts in phase ACTIVE: the foreign thread (NONE) passes through
$okc = true;
for ($i = 0; $i < 300; $i++) {
    $okc = $okc && inst('quiet', 'vp_h_add_quiet', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so', 'libvpconsumer_now.so']]]) === 'installed';
    $okc = $okc && native_test_call($c, 'vp_consumer_call', 1, 2) === 42; // this thread is in a request
    $okc = $okc && native_remove('quiet');
}
check('300 install/remove cycles', $okc);
$n1 = native_test_call($c, 'vp_consumer_spin', 0, 0);
$n2 = native_test_call($cn, 'vp_consumer_spin', 0, 0);
check('foreign thread always saw a valid pointer (lazy)', $n1 > 0, $n1);
check('foreign thread always saw a valid pointer (RELRO)', $n2 > 0, $n2);
echo "     spinner iterations: $n1 / $n2\n";

// --- engine points (same bytes under another id: separate instance and mode)
check('second instance loads', native_load('eng', $bytes, $sha) === true);
check('install request_shutdown', inst('eng', 'vp_h_shutdown', ['php_engine' => 'request_shutdown']) === 'installed');
check('install request_startup', inst('eng', 'vp_h_startup', ['php_engine' => 'request_startup']) === 'installed');
check('install error', inst('eng', 'vp_h_error', ['php_engine' => 'error']) === 'installed');
native_set_mode('eng', true);
native_set_params('eng', ['flag' => true, 'name' => 'zed']);
$reports = [];
check('fire request_shutdown: 1 handler', native_fire('request_shutdown') === 1);
$lr = last_file_report('eng');
check('shutdown report written straight to the file, not queued', $reports === [] && $lr && $lr['kv']['reason'] === 'shutdown', [$reports, $lr]);
check('shutdown report (mode 2, param_bool, param_string, phase, original)', $lr['kv']['mode'] === 'enforce' && $lr['kv']['flag'] === '1'
    && $lr['kv']['name'] === 'zed' && $lr['kv']['int_of_string'] === 'dflt' && $lr['kv']['phase'] === '2' && $lr['kv']['orig'] === '1' && $lr['level'] === 'anomaly', $lr);
native_set_params('eng', ['flag' => true]);
native_fire('request_shutdown');
check('param_string default when absent', last_file_report('eng')['kv']['name'] === 'dflt');
check('fire request_startup: 1 handler (queued, delivered to the sink)', native_fire('request_startup') === 1 && last_report()['kv']['reason'] === 'startup');
check('install user_request_end', inst('eng', 'vp_h_order_ure', ['php_engine' => 'user_request_end']) === 'installed');
check('fire user_request_end: 1 handler', native_fire('user_request_end') === 1 && last_file_report('eng')['kv']['reason'] === 'user_request_end', last_file_report('eng'));
check('fire error: 1 handler', native_fire('error', [E_USER_NOTICE, 'synthetic', 'f.php', 7]) === 1);
$lr = last_file_report('eng');
check('error report args (original(5) = previous zend_error_cb)', $lr && $lr['kv']['message'] === 'synthetic' && $lr['kv']['line'] === '7' && $lr['kv']['type'] === (string) E_USER_NOTICE && $lr['kv']['orig'] === '1', $lr);
$reports = [];
@trigger_error('vp-real-warning', E_USER_WARNING);
$lr = last_file_report('eng'); // written by the handler itself, before PHP's error callback
check('real zend_error_cb reached error handler (report already in the file)', $lr && $lr['kv']['message'] === 'vp-real-warning' && $lr['kv']['type'] === (string) E_USER_WARNING && $reports === [], $lr);
native_set_mode('eng', false);
check('p1 handlers not fired', native_fire('request_shutdown') === 1);

// --- got symbol { any_of: [...] } (aliases of one function, e.g. pwrite/pwrite64)
$a2 = "$dir/libvpconsumer_a2.so";
$a3 = "$dir/libvpconsumer_a3.so";
check('dlopen alias consumers', native_test_dlopen($a2, true) && native_test_dlopen($a3, true));
check('alias lib loads', native_load('al', $bytes, $sha) === true);
$anyof = ['any_of' => ['vp_testlib_add', 'vp_testlib_add2']];
$r = inst('al', 'vp_h_add', ['got' => ['symbol' => $anyof, 'in_any_of' => ['libvpconsumer_a2.so']]]);
$t = native_info('al')['targets'][0];
check('any_of: module importing only the alias: installed', $r === 'installed' && $t['symbol'] === 'vp_testlib_add|vp_testlib_add2' && count($t['slots']) === 1, [$r, $t]);
check('any_of: monitor original', native_test_call($a2, 'vp_consumer_call_a2', 1, 2) === 3);
native_set_mode('al', true);
check('any_of: enforce 42', native_test_call($a2, 'vp_consumer_call_a2', 1, 2) === 42);
native_remove('al');
check('any_of: removed', native_test_call($a2, 'vp_consumer_call_a2', 1, 2) === 3);
$r = inst('al', 'vp_h_add', ['got' => ['symbol' => $anyof, 'in_any_of' => ['libvpconsumer.so', 'libvpconsumer_a2.so']]]);
$t = native_info('al')['targets'];
$t = $t[count($t) - 1];
check('any_of: one module per alias, same original: both patched', $r === 'installed' && count(array_unique(array_column($t['slots'], 'module'))) === 2
    && native_test_call($c, 'vp_consumer_call', 1, 2) === 42 && native_test_call($a2, 'vp_consumer_call_a2', 1, 2) === 42, [$r, $t]);
native_remove('al');
$r = inst('al', 'vp_h_add', ['got' => ['symbol' => $anyof, 'in_all_of' => ['libvpconsumer_a2.so', 'libvptest.so']]]);
check('any_of, in_all_of: a loaded listed module importing neither: failed:symbol_not_in_got, nothing patched',
    $r === 'failed:symbol_not_in_got' && native_test_call($a2, 'vp_consumer_call_a2', 1, 2) === 3, $r);
$r = inst('al', 'vp_h_add', ['got' => ['symbol' => ['any_of' => ['vp_testlib_add', 'vp_testlib_add3']], 'in_any_of' => ['libvpconsumer_a3.so']]]);
check('any_of: aliases resolving to different functions: failed:originals_differ, nothing patched',
    $r === 'failed:originals_differ' && native_test_call($a3, 'vp_consumer_call', 1, 2) === 3 && native_test_call($a3, 'vp_consumer_call_a3', 1, 2) === 3, $r);
check('any_of: bad shapes rejected', inst('al', 'vp_h_add', ['got' => ['symbol' => ['any_of' => []], 'in_any_of' => ['x.so']]]) === 'failed:bad_target'
    && inst('al', 'vp_h_add', ['got' => ['symbol' => ['all_of' => ['a']], 'in_any_of' => ['x.so']]]) === 'failed:bad_target');
native_remove('al');

// --- got module lists: in_any_of (alternatives) / in_all_of (every listed module); `in` refused.
// libvptest.so is loaded (consumers' dependency) and defines vp_testlib_add: no slot there.
// libvpconsumer_late_{a,b,c}.so are loaded only after the target is installed (before libvptest_alt.so
// is loaded RTLD_GLOBAL below, so they bind libvptest.so as libvpconsumer.so does: one original).
// the library's live (not removed) target installed last (removed entries are recycled)
function last_target($id) {
    $live = array_values(array_filter(native_info($id)['targets'], function ($t) { return $t['state'] !== 'removed'; }));
    return $live ? $live[count($live) - 1] : null;
}
$late = function ($x) use ($dir) { return "$dir/libvpconsumer_late_$x.so"; };
check('lists lib loads', native_load('ls', $bytes, $sha) === true);
native_set_mode('ls', true);
$g = function ($form, array $mods) { return ['got' => ['symbol' => 'vp_testlib_add', $form => $mods]]; };
check('`in` refused (failed:bad_target)', inst('ls', 'vp_h_add', $g('in', ['libvpconsumer.so'])) === 'failed:bad_target');
check('both lists refused', inst('ls', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so'],
    'in_all_of' => ['libvpconsumer.so']]]) === 'failed:bad_target');
check('unknown key refused', inst('ls', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so'], 'x' => 1]]) === 'failed:bad_target');
check('empty list refused', inst('ls', 'vp_h_add', $g('in_any_of', [])) === 'failed:bad_target');

// in_any_of, no listed module loaded: pending
$mods = 'unset';
$r = native_install('ls', 'vp_h_add', $g('in_any_of', ['libnot_loaded_here.so', 'libnot_loaded_either.so']), 'pre', 0, $mods);
check('any: none loaded: pending, nothing patched or skipped (by-ref $modules)', $r === 'pending' && $mods === ['patched' => [], 'skipped' => []], [$r, $mods]);
native_remove('ls');

// in_any_of, one loaded listed module with a slot, one without, one not loaded yet: active with a skip
check('lists lib reloads', native_load('ls', $bytes, $sha) === true && native_set_mode('ls', true));
$r = native_install('ls', 'vp_h_add', $g('in_any_of', ['libvpconsumer.so', 'libvptest.so', 'libvpconsumer_late_a.so']), 'pre', 0, $mods);
$t = last_target('ls');
check('any: active with skip: installed, consumer patched, libvptest skipped', $r === 'installed' && $t['state'] === 'installed'
    && $mods === ['patched' => ['libvpconsumer.so'], 'skipped' => ['libvptest.so (no_slot)']] && $t['modules'] === $mods
    && $t['in'] === 'in_any_of' && count($t['slots']) === 1, [$r, $mods, $t]);
check('any: active with skip: handler in effect', native_test_call($c, 'vp_consumer_call', 1, 2) === 42);
// a listed module loading later, with a slot: patched by the next install of the same target
// (the PHP engine re-installs every probe on every request)
check('any: late module dlopen', native_test_dlopen($late('a'), true));
check('any: late module not patched before the re-check', native_test_call($late('a'), 'vp_consumer_call', 1, 2) === 3);
$r = native_install('ls', 'vp_h_add', $g('in_any_of', ['libvpconsumer.so', 'libvptest.so', 'libvpconsumer_late_a.so']), 'pre', 0, $mods);
$t = last_target('ls');
check('any: late module with a slot patched then', $r === 'installed' && count($t['slots']) === 2
    && $mods['patched'] === ['libvpconsumer.so', 'libvpconsumer_late_a.so'] && $mods['skipped'] === ['libvptest.so (no_slot)']
    && native_test_call($late('a'), 'vp_consumer_call', 1, 2) === 42, [$r, $mods, $t]);
native_remove('ls');
check('any: removed: both restored', native_test_call($c, 'vp_consumer_call', 1, 2) === 3 && native_test_call($late('a'), 'vp_consumer_call', 1, 2) === 3);

// in_any_of, loaded listed modules without a slot only, another not loaded yet: pending with skips;
// the module loading later with a slot is patched by the RINIT retry of pending targets
check('lists lib reloads (2)', native_load('ls', $bytes, $sha) === true && native_set_mode('ls', true));
$r = native_install('ls', 'vp_h_add', $g('in_any_of', ['libvptest.so', 'libvpconsumer_late_b.so']), 'pre', 0, $mods);
$t = last_target('ls');
check('any: pending with skips', $r === 'pending' && $t['state'] === 'pending' && $t['failure'] === ''
    && $mods === ['patched' => [], 'skipped' => ['libvptest.so (no_slot)']], [$r, $mods, $t]);
check('any: pending, late module dlopen', native_test_dlopen($late('b'), true));
check('any: retry_pending installs it', native_retry_pending() >= 1);
$t = last_target('ls');
check('any: pending -> installed in the late module', $t['state'] === 'installed'
    && $t['modules'] === ['patched' => ['libvpconsumer_late_b.so'], 'skipped' => ['libvptest.so (no_slot)']]
    && native_test_call($late('b'), 'vp_consumer_call', 1, 2) === 42, $t);
native_remove('ls');

// in_any_of, every listed module loaded, none with a slot: failed (definite)
check('lists lib reloads (3)', native_load('ls', $bytes, $sha) === true && native_set_mode('ls', true));
$r = native_install('ls', 'vp_h_add', $g('in_any_of', ['libvptest.so', 'libc.so.6']), 'pre', 0, $mods);
$t = last_target('ls');
check('any: all loaded, none with a slot: failed:symbol_not_in_got', $r === 'failed:symbol_not_in_got' && $t['state'] === 'failed'
    && $mods['patched'] === [] && count($mods['skipped']) === 2 && in_array('libvptest.so (no_slot)', $mods['skipped'], true), [$r, $mods, $t]);
native_remove('ls');

// in_all_of, no listed module loaded: pending
check('lists lib reloads (4)', native_load('ls', $bytes, $sha) === true && native_set_mode('ls', true));
$r = native_install('ls', 'vp_h_add', $g('in_all_of', ['libnot_loaded_here.so']), 'pre', 0, $mods);
check('all: none loaded: pending', $r === 'pending' && last_target('ls')['in'] === 'in_all_of', [$r, last_target('ls')]);
// in_all_of, every loaded listed module has a slot, one not loaded yet: active; the late one patched when it loads
$r = native_install('ls', 'vp_h_add', $g('in_all_of', ['libvpconsumer.so', 'libvpconsumer_late_c.so']), 'pre', 0, $mods);
check('all: loaded ones with a slot: installed', $r === 'installed' && $mods === ['patched' => ['libvpconsumer.so'], 'skipped' => []]
    && native_test_call($c, 'vp_consumer_call', 1, 2) === 42, [$r, $mods]);
check('all: late module dlopen', native_test_dlopen($late('c'), true));
$r = native_install('ls', 'vp_h_add', $g('in_all_of', ['libvpconsumer.so', 'libvpconsumer_late_c.so']), 'pre', 0, $mods);
check('all: late module patched then', $r === 'installed' && $mods['patched'] === ['libvpconsumer.so', 'libvpconsumer_late_c.so']
    && native_test_call($late('c'), 'vp_consumer_call', 1, 2) === 42, [$r, $mods]);
native_remove('ls');
// in_all_of, a loaded listed module without a slot: failed, nothing patched (even where a slot exists)
check('lists lib reloads (5)', native_load('ls', $bytes, $sha) === true && native_set_mode('ls', true));
$r = native_install('ls', 'vp_h_add', $g('in_all_of', ['libvpconsumer.so', 'libvptest.so', 'libnot_loaded_here.so']), 'pre', 0, $mods);
$t = last_target('ls');
check('all: loaded module without a slot: failed, nothing patched', $r === 'failed:symbol_not_in_got' && $t['slots'] === []
    && $mods === ['patched' => [], 'skipped' => ['libvptest.so (no_slot)']] && native_test_call($c, 'vp_consumer_call', 1, 2) === 3, [$r, $mods, $t]);
// the same modules as in_any_of: active with the skip
$r = native_install('ls', 'vp_h_add', $g('in_any_of', ['libvpconsumer.so', 'libvptest.so', 'libnot_loaded_here.so']), 'pre', 0, $mods);
check('any: same modules: installed with the skip', $r === 'installed' && $mods['skipped'] === ['libvptest.so (no_slot)']
    && native_test_call($c, 'vp_consumer_call', 1, 2) === 42, [$r, $mods]);
native_remove('ls');

// --- lazy slot of a DEEPBIND module, with a different global definition of the symbol:
// ld.so binds the module's own dependency; global and local lookups disagree -> refuse
// (chaining to the global one would call the wrong function). ASAN rejects RTLD_DEEPBIND.
if (!getenv('VP_ASAN')) {
    $cd = "$dir/libvpconsumer_deep.so";
    check('dlopen alt definition (RTLD_GLOBAL)', native_test_dlopen("$dir/libvptest_alt.so", true, 0x100));
    check('dlopen consumer (lazy, RTLD_DEEPBIND)', native_test_dlopen($cd, true, 0x8));
    check('deep lib loads', native_load('deep', $bytes, $sha) === true);
    $r = inst('deep', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer_deep.so']]]);
    check('ambiguous original refused (global and local scope differ)', $r === 'failed:originals_differ', $r);
    check('ld.so binds the DEEPBIND dependency (2+3)', native_test_call($cd, 'vp_consumer_call', 2, 3) === 5);
    native_remove('deep');
}

// --- -fno-plt call sites: GLOB_DAT slots (bound at load), alone or next to a lazy JUMP_SLOT
function relocs($path) { // relocation types for vp_testlib_add (readelf, when installed)
    $o = shell_exec('readelf -rW ' . escapeshellarg($path) . ' 2>/dev/null');
    if (!$o) return null;
    $t = [];
    foreach (explode("\n", $o) as $l) if (strpos($l, 'vp_testlib_add') !== false && preg_match('/R_\w+_(JUMP_SLOT|GLOB_DAT)/', $l, $m)) $t[] = $m[1];
    sort($t);
    return implode(',', $t);
}
check('np lib loads', native_load('np', $bytes, $sha) === true);
native_set_mode('np', false);
foreach (['libvpconsumer_noplt.so' => true, 'libvpconsumer_noplt_now.so' => false] as $so => $lazy) {
    $p = "$dir/$so";
    $rt = relocs($p);
    check("$so: GLOB_DAT only", $rt === null || $rt === 'GLOB_DAT', $rt);
    check("$so: dlopen", native_test_dlopen($p, $lazy));
    // unhooked result: what the module binds (libvptest_alt's a*b when the DEEPBIND test above
    // loaded it RTLD_GLOBAL, else libvptest's a+b)
    $base = native_test_call($p, 'vp_consumer_call_noplt', 1, 2);
    $r = inst('np', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => [$so]]]);
    $t = native_info('np')['targets'];
    $t = $t[count($t) - 1];
    check("$so: installed on the GLOB_DAT slot", $r === 'installed' && count($t['slots']) === 1, [$r, $t]);
    if (!$lazy) check("$so: RELRO protection restored", page_perms($t['slots'][0]['slot'])[1] === '-');
    check("$so: monitor: original", native_test_call($p, 'vp_consumer_call_noplt', 1, 2) === $base && native_test_call($p, 'vp_consumer_call', 1, 2) === $base, $base);
    native_set_mode('np', true);
    check("$so: enforce: 42", native_test_call($p, 'vp_consumer_call_noplt', 1, 2) === 42);
    native_set_mode('np', false);
    native_remove('np');
    native_set_mode('np', true);
    check("$so: removed", native_test_call($p, 'vp_consumer_call_noplt', 1, 2) === $base);
    native_set_mode('np', false);
}
$pm = "$dir/libvpconsumer_mixed.so";
$rt = relocs($pm);
check('mixed: JUMP_SLOT and GLOB_DAT', $rt === null || $rt === 'GLOB_DAT,JUMP_SLOT', $rt);
check('mixed: dlopen (lazy, PLT slot unbound)', native_test_dlopen($pm, true));
$base = native_test_call($pm, 'vp_consumer_call_noplt', 1, 2); // through the GLOB_DAT only
check('mixed lib loads', native_load('mx', $bytes, $sha) === true);
$r = inst('mx', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer_mixed.so']]]);
$info = native_info('mx');
check('mixed: both slots patched', $r === 'installed' && count($info['targets'][0]['slots']) === 2, [$r, $info]);
$prevs = array_column($info['targets'][0]['slots'], 'prev');
check('mixed: the lazy JUMP_SLOT was unbound (two different previous values)', count(array_unique($prevs)) === 2, $prevs);
check('mixed: original(0) is the bound function (the GLOB_DAT value), not the PLT stub', isset($info['originals'][0]) && in_array($info['originals'][0], $prevs, true), [$info['originals'], $prevs]);
check('mixed: monitor: original through both', native_test_call($pm, 'vp_consumer_call', 1, 2) === $base && native_test_call($pm, 'vp_consumer_call_noplt', 1, 2) === $base, $base);
native_set_mode('mx', true);
check('mixed: enforce: 42 through both', native_test_call($pm, 'vp_consumer_call', 1, 2) === 42 && native_test_call($pm, 'vp_consumer_call_noplt', 1, 2) === 42);
native_remove('mx');
check('mixed: removed', native_test_call($pm, 'vp_consumer_call', 1, 2) === $base && native_test_call($pm, 'vp_consumer_call_noplt', 1, 2) === $base);
if (!getenv('VP_ASAN')) {
    // DEEPBIND module with a different global definition (libvptest_alt, loaded RTLD_GLOBAL
    // above): its GLOB_DAT tells which definition it binds, so its lazy JUMP_SLOT is no
    // longer ambiguous
    $pd = "$dir/libvpconsumer_deep_mixed.so";
    check('deep mixed: dlopen (lazy, RTLD_DEEPBIND)', native_test_dlopen($pd, true, 0x8));
    check('deep mixed lib loads', native_load('dm', $bytes, $sha) === true);
    $r = inst('dm', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer_deep_mixed.so']]]);
    check('deep mixed: installed (original from the bound GLOB_DAT)', $r === 'installed', $r);
    check('deep mixed: monitor chains to its own dependency (2+3, not 2*3)', native_test_call($pd, 'vp_consumer_call', 2, 3) === 5 && native_test_call($pd, 'vp_consumer_call_noplt', 2, 3) === 5);
    native_remove('dm');
    // one probe over two modules that bind the symbol to different providers (the mixed
    // module to libvptest_alt through the global scope, the DEEPBIND one to its own
    // libvptest): the target fails and nothing stays patched in either module
    check('differ lib loads', native_load('df', $bytes, $sha) === true);
    native_set_mode('df', true);
    $r = inst('df', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_all_of' => ['libvpconsumer_mixed.so', 'libvpconsumer_deep_mixed.so']]]);
    $t = native_info('df')['targets'][0];
    check('in_all_of: two modules, different originals: failed:originals_differ', $r === 'failed:originals_differ' && $t['state'] === 'failed' && $t['slots'] === [], [$r, $t]);
    check('originals_differ: neither module patched', native_test_call($pm, 'vp_consumer_call_noplt', 2, 3) === 6 && native_test_call($pm, 'vp_consumer_call', 2, 3) === 6
        && native_test_call($pd, 'vp_consumer_call_noplt', 2, 3) === 5 && native_test_call($pd, 'vp_consumer_call', 2, 3) === 5);
    $r = inst('df', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer_mixed.so', 'libvpconsumer_deep_mixed.so']]]);
    $t = native_info('df')['targets'];
    $t = $t[count($t) - 1];
    check('in_any_of too: different originals: failed:originals_differ, nothing patched', $r === 'failed:originals_differ' && $t['slots'] === []
        && native_test_call($pm, 'vp_consumer_call', 2, 3) === 6 && native_test_call($pd, 'vp_consumer_call', 2, 3) === 5, [$r, $t]);
    // the same symbol in two modules binding the same provider: one target, both patched
    $r = inst('df', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer_mixed.so', 'libvpconsumer_noplt.so']]]);
    $t = native_info('df')['targets'];
    $t = $t[count($t) - 1];
    check('two modules, same original: installed in both', $r === 'installed' && count(array_unique(array_column($t['slots'], 'module'))) === 2, [$r, $t]);
    native_remove('df');
}

// --- patch state: only an active patch's probes are in effect
check('state lib loads', native_load('st', $bytes, $sha) === true);
native_set_mode('st', true);
$GLOBALS['keep_inactive'] = true;
$r = inst('st', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_any_of' => ['libvpconsumer.so']]]);
$t = native_info('st')['targets'][0];
check('inactive at load: target resolved, slots not swapped (suspended)', $r === 'installed' && $t['state'] === 'suspended' && $t['slots'] === [], [$r, $t]);
check('inactive engine point installs', inst('st', 'vp_h_shutdown', ['php_engine' => 'request_shutdown']) === 'installed');
$GLOBALS['keep_inactive'] = false;
$reports = [];
$before = count(file_reports('st'));
check('inactive: GOT call passes straight through, nothing reported', native_test_call($c, 'vp_consumer_call', 1, 2) === 3 && $reports === []);
check('inactive: request-point handler not called', native_fire('request_shutdown') === 1 /* 'eng' only */ && count(file_reports('st')) === $before);
check('activate', native_set_active('st', true) === true && native_info('st')['targets'][0]['state'] === 'installed');
check('active: handler in effect (enforce 42), reported', native_test_call($c, 'vp_consumer_call', 1, 2) === 42 && last_report()['id'] === 'st');
check('active: request-point handler called', native_fire('request_shutdown') === 2 && count(file_reports('st')) === $before + 1);
check('deactivate: slots restored', native_set_active('st', false) === true && native_info('st')['targets'][0]['state'] === 'suspended'
    && native_test_call($c, 'vp_consumer_call', 1, 2) === 3);
check('reactivate', native_set_active('st', true) && native_test_call($c, 'vp_consumer_call', 1, 2) === 42);
check('unchanged state: no swap (same slot entry)', native_set_active('st', true) && count(native_info('st')['targets'][0]['slots']) === 1);
native_remove('st');
check('set_active unknown library', native_set_active('nope', true) === false);

// --- got target over several listed modules (in_all_of): a loaded one without a slot fails the target
check('multi lib loads', native_load('mm', $bytes, $sha) === true);
$r = inst('mm', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_all_of' => ['libvpconsumer.so', 'libvptest.so']]]);
check('loaded listed module without slot: failed:symbol_not_in_got', $r === 'failed:symbol_not_in_got' && native_info('mm')['targets'][0]['slots'] === [], $r);
native_set_mode('mm', true);
check('failed target patched nothing', native_test_call($c, 'vp_consumer_call', 1, 2) === 3);
$r = inst('mm', 'vp_h_add', ['got' => ['symbol' => 'vp_testlib_add', 'in_all_of' => ['libvpconsumer.so', 'libnot_loaded_here.so']]]);
check('unloaded listed module ignored: installed', $r === 'installed' && native_test_call($c, 'vp_consumer_call', 1, 2) === 42, $r);
native_remove('mm');

// --- native stream_open handlers (pre/post around the scheme's opener)
check('stream lib loads', native_load('strm', $bytes, $sha) === true);
check('stream_open pre installed', inst('strm', 'vp_h_stream_pre', ['php_engine' => ['stream_open' => 'http']], 'pre') === 'installed');
check('stream_open post installed', inst('strm', 'vp_h_stream_post', ['php_engine' => ['stream_open' => 'http']], 'post') === 'installed');
check('stream_open file (in place) installed', inst('strm', 'vp_h_stream_pre', ['php_engine' => ['stream_open' => 'file']], 'pre') === 'installed');
check('stream_open unknown scheme', inst('strm', 'vp_h_stream_pre', ['php_engine' => ['stream_open' => 'nosuchscheme']]) === 'failed:no_stream_wrapper');
check('bad phase', inst('strm', 'vp_h_stream_pre', ['php_engine' => ['stream_open' => 'http']], 'around') === 'failed:unsupported_phase');
$reports = [];
$fh = @fopen('http://127.0.0.1:9/vp-path', 'r'); // refused: the opener fails, post still runs
check('http open failed as without the hook', $fh === false);
native_retry_pending(); // drain
$mine = array_values(array_filter($reports, function ($r) { return $r['id'] === 'strm'; }));
check('pre then post around the http opener', count($mine) === 2
    && $mine[0]['kv']['reason'] === 'stream_pre' && $mine[0]['kv']['path'] === 'http://127.0.0.1:9/vp-path' && $mine[0]['kv']['scheme'] === 'http'
    && $mine[1]['kv']['reason'] === 'stream_post' && $mine[1]['kv']['stream'] === 'null', $mine);
$reports = [];
$fh = fopen(__FILE__, 'r');
native_retry_pending();
$mine = array_values(array_filter($reports, function ($r) { return $r['id'] === 'strm'; }));
check('file opener hooked in place, stream still opens', $fh !== false && count($mine) === 1 && $mine[0]['kv']['path'] === __FILE__ && $mine[0]['kv']['scheme'] === 'file', $mine);
check('one handler, two engine probes: original(6) and original(7) are the two openers', $mine && $mine[0]['kv']['orig6'] === '1' && $mine[0]['kv']['orig7'] === '1' && $mine[0]['kv']['orig_distinct'] === '1', $mine);
fclose($fh);
check('native_fire stream_open post', native_fire('stream_open', ['http', 'http://x/', 'post']) === 1);
native_remove('strm');
$reports = [];
@fopen('http://127.0.0.1:9/vp-path', 'r');
fclose(fopen(__FILE__, 'r'));
native_retry_pending();
check('removed: wrappers pass through', !array_filter($reports, function ($r) { return $r['id'] === 'strm'; }));

// --- report() actions: return value and the action records handed to the sink
function by_id($id) {
    global $reports;
    return array_values(array_filter($reports, function ($r) use ($id) { return $r['id'] === $id; }));
}
function jsonl($id) { // the JSONL lines of $id (reports written outside phase ACTIVE)
    $f = getenv('DD_VIRTUAL_PATCHES_REPORT_FILE');
    $out = [];
    foreach ($f && is_file($f) ? file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $l) {
        $r = json_decode($l, true);
        if ($r && $r['patch_id'] === $id) $out[] = $r;
    }
    return $out;
}
$act = ['a_m1' => [false, 1], 'a_e1' => [true, 1], 'a_e2' => [true, 2], 'a_e0' => [true, 0], 'a_m2' => [false, 2]];
foreach ($act as $id => list($enf, $action)) {
    native_load($id, $bytes, $sha);
    check("$id: vp_h_act installed", inst($id, 'vp_h_act', ['php_engine' => 'request_startup'], 'pre', 12) === 'installed');
    native_set_mode($id, $enf);
    native_set_params($id, ['action' => $action]);
}
$reports = [];
native_fire('request_startup'); // phase ACTIVE: queued, delivered to the sink
native_drain();
$want = [ // id => [report() returned, action record or null]
    'a_m1' => ['0', ['type' => 'block', 'applied' => '0', 'terminating' => '1']],
    'a_e1' => ['1', ['type' => 'block', 'applied' => '1', 'terminating' => '1']],
    'a_e2' => ['1', ['type' => 'modify', 'applied' => '1', 'terminating' => '0']],
    'a_e0' => ['0', null],
    'a_m2' => ['0', ['type' => 'modify', 'applied' => '0', 'terminating' => '0']],
];
foreach ($want as $id => list($ret, $rec)) {
    $mine = by_id($id);
    $exp = [];
    if ($rec) $exp[] = ['id' => $id, 'level' => 'action', 'kv' => $rec];
    $exp[] = ['id' => $id, 'level' => 'attack', 'kv' => ['reason' => 'act']];
    $exp[] = ['id' => $id, 'level' => 'anomaly', 'kv' => ['reason' => 'act_ret', 'ret' => $ret]];
    check("active $id: report() returned $ret, action record then the report", $mine === $exp, $mine);
}
foreach (array_keys($act) as $id) native_remove($id);
// outside phase ACTIVE (JSONL): BLOCK and MODIFY are acted on in enforce, as in ACTIVE; outcomes
$act = ['b_e1' => [true, 1, '1', 'blocked'], 'b_e2' => [true, 2, '1', 'modified'],
        'b_m1' => [false, 1, '0', 'would_block'], 'b_m2' => [false, 2, '0', 'would_modify'], 'b_e0' => [true, 0, '0', 'detected']];
foreach ($act as $id => list($enf, $action)) {
    native_load($id, $bytes, $sha);
    inst($id, 'vp_h_act', ['php_engine' => 'request_startup'], 'pre', 12);
    native_set_mode($id, $enf);
    native_set_params($id, ['action' => $action]);
}
$reports = [];
native_set_phase(3);
native_fire('request_startup');
native_set_phase(2);
foreach ($act as $id => list($enf, $action, $ret, $outcome)) {
    $l = jsonl($id);
    check("ending $id: report() returned $ret, JSONL outcome $outcome", count($l) === 2 && $l[0]['details'] === ['reason' => 'act']
        && $l[0]['outcome'] === $outcome && $l[0]['phase'] === 'ending' && $l[1]['details']['ret'] === $ret, $l);
}
check('ending: nothing handed to the sink', !array_filter($reports, function ($r) { return $r['id'][0] === 'b'; }), $reports);
// phases NONE / STARTING: report and action record held, delivered (in order) when ACTIVE
// begins; the PHP engine's outcome comes from the action record (applied = report() result)
$want = [
    'b_e1' => ['1', ['type' => 'block', 'applied' => '1', 'terminating' => '1']],
    'b_e2' => ['1', ['type' => 'modify', 'applied' => '1', 'terminating' => '0']],
    'b_m1' => ['0', ['type' => 'block', 'applied' => '0', 'terminating' => '1']],
    'b_m2' => ['0', ['type' => 'modify', 'applied' => '0', 'terminating' => '0']],
    'b_e0' => ['0', null],
];
foreach ([0 => 'none', 1 => 'starting'] as $ph => $name) {
    $reports = [];
    $nl = count(jsonl('b_e1'));
    native_set_phase($ph);
    native_fire('request_startup');
    $held = $reports;
    native_set_phase(2);
    check("$name: nothing delivered or written before ACTIVE", $held === [] && count(jsonl('b_e1')) === $nl, [$held, count(jsonl('b_e1'))]);
    foreach ($want as $id => list($ret, $rec)) {
        $exp = [];
        if ($rec) $exp[] = ['id' => $id, 'level' => 'action', 'kv' => $rec];
        $exp[] = ['id' => $id, 'level' => 'attack', 'kv' => ['reason' => 'act']];
        $exp[] = ['id' => $id, 'level' => 'anomaly', 'kv' => ['reason' => 'act_ret', 'ret' => $ret]];
        check("$name $id: held, delivered at ACTIVE: report() returned $ret, action record then the report", by_id($id) === $exp, by_id($id));
    }
}
// handlers that may end the process (error, request_shutdown): still written at once in NONE
native_load('b_err', $bytes, $sha);
inst('b_err', 'vp_h_error', ['php_engine' => 'error'], 'pre', 5);
inst('b_err', 'vp_h_shutdown', ['php_engine' => 'request_shutdown'], 'pre', 3);
$reports = [];
native_set_phase(0);
native_fire('error', [E_USER_NOTICE, 'held?', 'f.php', 9]);
$l1 = jsonl('b_err');
native_fire('request_shutdown');
$l2 = jsonl('b_err');
native_set_phase(2);
check('none: error handler report written at once (sync), not held', count($l1) === 1 && $l1[0]['phase'] === 'none'
    && $l1[0]['details']['message'] === 'held?' && count($l2) === 2 && $l2[1]['details']['reason'] === 'shutdown'
    && !by_id('b_err'), [$l2, by_id('b_err')]);
native_remove('b_err');
// bound: DD_VP_MAX_QUEUE (128) held entries; beyond that dropped and counted per patch
foreach (['b_e2', 'b_m1', 'b_m2', 'b_e0', 'eng'] as $id) native_set_active($id, false);
$reports = [];
native_set_phase(0);
for ($i = 0; $i < 50; $i++) native_fire('request_startup'); // b_e1: 3 entries each
native_set_phase(2);
$i0 = native_info('b_e1');
check('bound: 128 held entries delivered, 22 dropped and counted', count($reports) === 128 && $i0['held_dropped'] === 22,
    [count($reports), $i0['held_dropped']]);
native_set_active('eng', true);
foreach (array_keys($act) as $id) native_remove($id);

// --- discard_stream() (stream_open post): the wrapper closes the stream, the open fails
$tf = sys_get_temp_dir() . '/vp-discard-' . getmypid() . '.txt';
file_put_contents($tf, 'secret');
check('discard lib loads', native_load('dsc', $bytes, $sha) === true);
native_set_params('dsc', ['discard' => 'vp-discard-']);
check('discard handler installed (file, post)', inst('dsc', 'vp_h_stream_discard', ['php_engine' => ['stream_open' => 'file']], 'post', 13) === 'installed');
check('discard handler installed (file, pre)', inst('dsc', 'vp_h_stream_discard', ['php_engine' => ['stream_open' => 'file']], 'pre', 13) === 'installed');
$reports = [];
$got = file_get_contents($tf);
native_drain();
check('monitor: file_get_contents unaffected', $got === 'secret', $got);
check('monitor: block recorded not applied, attack reported, no discard_stream record', by_id('dsc') === [
    ['id' => 'dsc', 'level' => 'action', 'kv' => ['type' => 'block', 'applied' => '0', 'terminating' => '1']],
    ['id' => 'dsc', 'level' => 'attack', 'kv' => ['reason' => 'stream_discard', 'path' => $tf]]], by_id('dsc'));
native_set_params('dsc', ['discard' => 'vp-discard-', 'discard_always' => true]);
$reports = [];
$fh = fopen($tf, 'r');
native_drain();
check('monitor: discard_stream() is a no-op (fopen works)', $fh !== false && fread($fh, 10) === 'secret'
    && count(by_id('dsc')) === 2, by_id('dsc'));
fclose($fh);
native_set_params('dsc', ['discard' => 'vp-discard-']);
native_set_mode('dsc', true);
$reports = [];
error_clear_last();
$got = @file_get_contents($tf);
$err = error_get_last();
native_drain();
check('enforce: file_get_contents returns false', $got === false, $got);
check('enforce: "Failed to open stream"', $err && stripos($err['message'], 'failed to open stream') !== false, $err);
check('enforce: block applied, discard_stream recorded, attack reported', by_id('dsc') === [
    ['id' => 'dsc', 'level' => 'action', 'kv' => ['type' => 'block', 'applied' => '1', 'terminating' => '1']],
    ['id' => 'dsc', 'level' => 'attack', 'kv' => ['reason' => 'stream_discard', 'path' => $tf]],
    ['id' => 'dsc', 'level' => 'action', 'kv' => ['type' => 'discard_stream', 'applied' => '1', 'terminating' => '1']]], by_id('dsc'));
check('enforce: fopen returns false', @fopen($tf, 'r') === false);
$fh = fopen(__FILE__, 'r');
check('enforce: other paths open', $fh !== false);
fclose($fh);
native_set_params('dsc', ['discard' => 'vp-discard-nonexistent-']);
check('enforce: a failed open stays failed (discard_stream not reached)', @fopen($tf . '.vp-discard-nonexistent-', 'r') === false);
// outside phase ACTIVE: report(BLOCK) returns true in enforce, the handler discards
check('discard2 lib loads', native_load('dsc2', $bytes, $sha) === true);
native_set_params('dsc2', ['discard' => 'vp-discard-']);
inst('dsc2', 'vp_h_stream_discard', ['php_engine' => ['stream_open' => 'file']], 'post', 13);
native_set_mode('dsc2', true);
native_remove('dsc');
native_set_phase(3);
$got = @file_get_contents($tf);
native_set_phase(2);
$l = jsonl('dsc2');
check('enforce, phase ending: BLOCK acted on, the open fails, outcome blocked', $got === false && count($l) === 1
    && $l[0]['outcome'] === 'blocked' && $l[0]['phase'] === 'ending', [$got, $l]);
native_remove('dsc2');
@unlink($tf);

// --- set_ini(): setIni for native handlers (vp_native.c applies the mode, vp_ini.c sets)
function ini_reports() {
    global $reports;
    return array_values(array_filter($reports, function ($r) { return $r['id'] === 'ini'; }));
}
check('ini lib loads', native_load('ini', $bytes, $sha) === true);
check('install set_ini handler', inst('ini', 'vp_h_set_ini', ['php_engine' => 'request_startup'], 'pre', 11) === 'installed');
native_set_params('ini', ['ini_name' => 'precision', 'ini_value' => '5', 'ini_pin' => true]);
$prec = ini_get('precision');
$reports = [];
native_fire('request_startup');
native_drain();
$mine = ini_reports();
check('monitor: set_ini false, value unchanged, not pinned', count($mine) === 2 && $mine[1]['kv']['set'] === '0'
    && ini_get('precision') === $prec && ini_set('precision', '7') === $prec, $mine);
ini_restore('precision');
check('monitor: action record (applied 0) handed to the sink before the report', $mine && $mine[0]['level'] === 'action'
    && $mine[0]['kv'] === ['type' => 'setIni', 'name' => 'precision', 'applied' => '0', 'terminating' => '0'], $mine);
native_set_mode('ini', true);
$reports = [];
native_fire('request_startup');
native_drain();
$mine = ini_reports();
check('enforce: set_ini true, value set, pinned', count($mine) === 2 && $mine[1]['kv']['set'] === '1'
    && ini_get('precision') === '5' && ini_set('precision', '7') === false, [$mine, ini_get('precision')]);
check('enforce: action record applied 1', $mine && $mine[0]['level'] === 'action' && $mine[0]['kv']['applied'] === '1', $mine);
native_set_params('ini', ['ini_name' => 'allow_url_fopen', 'ini_value' => '0', 'ini_pin' => false]);
native_fire('request_startup');
check('enforce: SYSTEM entry set', ini_get('allow_url_fopen') === '0');
native_set_params('ini', ['ini_name' => 'no.such.entry', 'ini_value' => '0']);
$reports = [];
native_fire('request_startup');
native_drain();
$mine = ini_reports();
check('enforce: unknown entry false', $mine && $mine[count($mine) - 1]['kv']['set'] === '0', $mine);
// outside phase ACTIVE: reports go to the JSONL file with the outcome of this request's set_ini() calls
native_set_params('ini', ['ini_name' => 'precision', 'ini_value' => '6']);
native_set_phase(3);
native_fire('request_startup');
native_set_phase(2);
$f = getenv('DD_VIRTUAL_PATCHES_REPORT_FILE');
$last = null;
foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
    $r = json_decode($l, true);
    if ($r['patch_id'] === 'ini') $last = $r;
}
check('ending: set_ini allowed, JSONL outcome modified', $last && $last['phase'] === 'ending' && $last['details']['set'] === '1'
    && $last['outcome'] === 'modified' && ini_get('precision') === '6', $last);
native_set_phase(0); // no request on this thread: refused
native_set_params('ini', ['ini_name' => 'precision', 'ini_value' => '4']);
native_fire('request_startup');
native_set_phase(2);
check('phase none: set_ini refused', ini_get('precision') === '6');
native_set_active('ini', false);
native_fire('request_startup');
check('inactive patch: handler not run, nothing set', ini_get('precision') === '6');
ini_restore_all();
check('ini_restore_all: values back, pin lifted', ini_get('precision') === $prec && ini_get('allow_url_fopen') === '1'
    && ini_set('precision', '7') === $prec);
ini_restore('precision');
native_remove('ini');

// leave 'eng' installed and the sink registered: the reports of the user_request_end
// (RSHUTDOWN) and request_shutdown (zend_extension deactivate) handlers, after the PHP
// engine's shutdown function flushed its reports, must reach the JSONL file, not the sink
echo $fails ? "FAILURES: $fails\n" : "ALL OK\n";
exit($fails ? 1 : 0);
