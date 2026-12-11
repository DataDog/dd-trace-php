<?php
// tracer/vp/vp_ini.c through the vpmini extension (run.sh). One CLI request; srv.php covers the
// request end (deactivate hook) across requests of one process.
namespace DDTrace\VirtualPatches;

$fail = 0;
function t($c, $m, $extra = null) {
    global $fail;
    if ($c) { echo "ok: $m\n"; } else { $fail++; echo "FAIL: $m" . ($extra !== null ? ' ' . var_export($extra, true) : '') . "\n"; }
}

$prec = ini_get('precision');
$inc = get_include_path();

// INI_ALL entry, no pin
t(ini_set_internal('precision', '5', false) === true, 'set precision');
t(ini_get('precision') === '5', 'ini_get sees it');
t(ini_set('precision', '6') === '5', 'not pinned: application ini_set works');
ini_restore_all();
t(ini_get('precision') === $prec, 'ini_restore_all restores', ini_get('precision'));

// pin
t(ini_set_internal('precision', '6', true) === true, 'set precision pinned');
t(ini_set('precision', '9') === false, 'pin: ini_set false');
t(ini_alter('precision', '9') === false, 'pin: ini_alter false');
ini_restore('precision');
t(ini_get('precision') === '6', 'pin: ini_restore no effect');
t(ini_set_internal('precision', '7', false) === true && ini_get('precision') === '7', 'our own set of a pinned entry works');
t(ini_set('precision', '9') === false, 'still pinned after our second set');
ini_restore_all();
t(ini_get('precision') === $prec, 'ini_restore_all: value back');
t(ini_set('precision', '8') === $prec, 'ini_restore_all: pin lifted');
ini_restore('precision');
t(ini_get('precision') === $prec, 'application ini_restore works again');

// wrappers that change entries at runtime
t(ini_set_internal('include_path', '/vp-pinned', true), 'set include_path pinned');
t(set_include_path('/elsewhere') === false && get_include_path() === '/vp-pinned', 'pin: set_include_path refused', get_include_path());
ini_restore_all();
t(get_include_path() === $inc, 'include_path restored');

// SYSTEM entry: the engine reads the new value
$fopen = ini_get('allow_url_fopen');
t(ini_set('allow_url_fopen', '0') === false, 'SYSTEM entry: application cannot change it');
t(ini_set_internal('allow_url_fopen', '0', false) && ini_get('allow_url_fopen') === '0', 'SYSTEM entry set');
$msgs = [];
set_error_handler(function ($n, $s) use (&$msgs) { $msgs[] = $s; return true; });
$r = file_get_contents('http://127.0.0.1:9/');
restore_error_handler();
t($r === false && $msgs && stripos($msgs[0], 'allow_url_fopen=0') !== false, 'SYSTEM entry in effect (http wrapper disabled)', $msgs);
ini_restore_all();
t(ini_get('allow_url_fopen') === $fopen, 'SYSTEM entry restored');

// PERDIR entry
if (extension_loaded('session')) {
    $up = ini_get('session.upload_progress.enabled');
    t(ini_set('session.upload_progress.enabled', '0') === false, 'PERDIR entry: application cannot change it');
    t(ini_set_internal('session.upload_progress.enabled', '0', true) && ini_get('session.upload_progress.enabled') === '0', 'PERDIR entry set');
    ini_restore_all();
    t(ini_get('session.upload_progress.enabled') === $up, 'PERDIR entry restored');
    // value refused by the entry's own validation: false, unchanged, diagnostics suppressed
    $freq = ini_get('session.upload_progress.freq');
    $called = 0;
    set_error_handler(function () use (&$called) { $called++; return true; });
    ob_start();
    $ok = ini_set_internal('session.upload_progress.freq', '-1', true);
    $out = ob_get_clean();
    t($ok === false && ini_get('session.upload_progress.freq') === $freq, 'on_modify refusal: false, unchanged');
    t($called === 0 && $out === '', 'on_modify refusal: no diagnostic reaches the application', [$called, $out]);
    trigger_error('x', E_USER_NOTICE);
    t($called === 1, 'application error handler kept');
    restore_error_handler();
}

// zend.assertions cannot switch from/to -1 at runtime: refused by its on_modify, no pin left behind
$za = ini_get('zend.assertions');
t(ini_set_internal('zend.assertions', '-1', true) === false && ini_get('zend.assertions') === $za, 'zend.assertions -1 refused');
t(ini_set('zend.assertions', '0') === $za, 'refused set leaves no pin');
ini_restore('zend.assertions');

// zend.exception_ignore_args (7.4+, INI_ALL): the engine reads it when building traces
if (PHP_VERSION_ID >= 70400) {
    $f = function ($secret) { return new \Exception('x'); };
    t(ini_set_internal('zend.exception_ignore_args', '1', true), 'set zend.exception_ignore_args pinned');
    $tr = $f('s3cr3t')->getTrace();
    t(!isset($tr[0]['args']), 'exception_ignore_args in effect', $tr[0]);
    t(ini_set('zend.exception_ignore_args', '0') === false, 'exception_ignore_args pinned');
    ini_restore_all();
}

// unknown entry
t(ini_set_internal('no.such.entry', '1', true) === false, 'unknown entry: false');

// restored to the application's earlier value
ini_set('precision', '10');
ini_set_internal('precision', '5', true);
ini_restore_all();
t(ini_get('precision') === '10', 'restore_all: back to the application value', ini_get('precision'));
ini_restore('precision');
t(ini_get('precision') === $prec, 'application ini_restore after our restore');

// the native entry point (vp_native.c's set_ini calls ddtrace_vp_ini_set)
t(ini_test_native_set('precision', '4', true) && ini_get('precision') === '4' && ini_set('precision', '9') === false, 'native C entry: set and pinned');
ini_restore_all();

// left set and pinned at the end of the request: lifted by the deactivate hook (checked in srv.php
// and by the leak checker / ASAN)
ini_set_internal('precision', '3', true);
ini_set_internal('allow_url_fopen', '0', true);
ini_set('include_path', '/app');
ini_set_internal('include_path', '/vp', true);

echo $fail ? "FAILED: $fail\n" : "ALL OK\n";
