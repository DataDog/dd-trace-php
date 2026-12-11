<?php
// Run: php -d extension=vpmini.so -d allow_url_include=1 -d opcache... test.php   (exit code 0 = all passed)
namespace T;

use function DDTrace\VirtualPatches\engine_hook;
use function DDTrace\VirtualPatches\engine_unhook_all;
use function DDTrace\VirtualPatches\engine_fire;

error_reporting(E_ALL);
$failures = 0;
$checks = 0;
function check(string $name, $actual, $expected = true) {
    global $failures, $checks;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL $name: expected ", var_export($expected, true), " got ", var_export($actual, true), "\n";
    }
}
$warnings = [];
set_error_handler(function ($no, $str) use (&$warnings) { $warnings[] = $str; return true; });

$dir = sys_get_temp_dir() . '/vpmini_' . getmypid();
@mkdir($dir);
register_shutdown_function(function () use ($dir) { array_map('unlink', glob("$dir/*")); @rmdir($dir); });
$f1 = "$dir/a.php"; file_put_contents($f1, '<?php return 42;');
$f2 = "$dir/b.php"; file_put_contents($f2, '<?php return 43;');
$data = "$dir/data.txt"; file_put_contents($data, 'hello');

check('functions exist', function_exists('DDTrace\VirtualPatches\engine_hook') && function_exists('DDTrace\VirtualPatches\engine_unhook_all'));

// ---- bad registrations
check('unknown point', engine_hook('nope', null, function () {}), false);
check('stream_open needs scheme', engine_hook('stream_open', null, function () {}), false);
check('stream_open unknown scheme', engine_hook('stream_open', 'nonexistentscheme', function () {}), false);

// ---- compile_file
check('no hook: include', include $f1, 42);
$seen = [];
check('register compile_file', engine_hook('compile_file', null, function (array $a) use (&$seen, $f2) {
    $seen[] = $a[0];
    return substr($a[0], -5) === 'b.php';
}));
check('passing file still compiles', include $f1, 42);
check('rejected file: include is false', @include $f2, false);
check('cb received paths', array_map('basename', $seen), ['a.php', 'b.php']);
$seen = [];
check('require_once of rejected returns false', @(require_once $f2), false);
engine_unhook_all();
check('after unhook_all: include works', include $f2, 43);

engine_hook('compile_file', null, function ($a) { throw new \RuntimeException('boom ' . basename($a[0])); });
try { include $f1; check('exception propagates', false); }
catch (\RuntimeException $e) { check('exception propagates', $e->getMessage(), 'boom a.php'); }
engine_unhook_all();

// reentrancy: the callback includes a file itself
$n = 0;
engine_hook('compile_file', null, function ($a) use (&$n, $f2) { $n++; $x = include $f2; return false; });
check('reentrant include returns', include $f1, 42);
check('callback not called recursively', $n, 1);
engine_unhook_all();

// several callbacks, first rejecting wins, order
$order = [];
engine_hook('compile_file', null, function () use (&$order) { $order[] = 1; return null; });
engine_hook('compile_file', null, function () use (&$order) { $order[] = 2; return true; });
engine_hook('compile_file', null, function () use (&$order) { $order[] = 3; return null; });
check('multi: rejected', @include $f1, false);
check('multi: stops at rejecting callback', $order, [1, 2]);
engine_unhook_all();

// non-true return values do not reject
foreach ([1, 'true', [], 0, false, null] as $i => $v) {
    engine_hook('compile_file', null, function () use ($v) { return $v; });
    check("non-true return #$i proceeds", include $f1, 42);
    engine_unhook_all();
}

// per request isolation
engine_hook('compile_file', null, function () { return true; });
check('hooked', @include $f1, false);
vpmini_cycle();
check('new request: hook gone', include $f1, 42);

// ---- stream_open
$log = [];
$rec = function (bool $reject, $ex = null) use (&$log) {
    return function (array $a) use (&$log, $reject, $ex) {
        $log[] = $a;
        if ($ex) throw $ex;
        return $reject;
    };
};

// nothing fires with no hook
$log = [];
fopen($data, 'r'); file_get_contents($data);
check('no hook: nothing recorded', $log, []);

check('register file', engine_hook('stream_open', 'file', $rec(false)));
$h = fopen($data, 'rb');
check('file: fopen works when cb passes', is_resource($h));
check('file: args', [$log[0][0], $log[0][1], is_int($log[0][2])], [$data, 'rb', true]);
$log = [];
check('file_get_contents passes through', file_get_contents($data), 'hello');
check('file_get_contents fired', array_column($log, 0), [$data]);
$log = [];
check('copy works', copy($data, "$dir/copy.txt"), true);
check('copy fires for source and dest', array_column($log, 0), [$data, "$dir/copy.txt"]);
$log = [];
check('file:// scheme url fires', is_string(file_get_contents("file://$data")), true);
check('file:// ... fired', count($log), 1);
engine_unhook_all();

engine_hook('stream_open', 'file', function ($a) use ($data) { return $a[0] === $data; });
$warnings = [];
check('file: reject => fopen false', fopen($data, 'r'), false);
check('file: reject => file_get_contents false', file_get_contents($data), false);
check('file: other path unaffected', is_string(file_get_contents($f1)), true);
check('file: reject => copy false', copy($data, "$dir/c2.txt"), false);
check('file: include of other path works', include $f1, 42);
engine_unhook_all();

// include of a rejected file path (opened through stream_open in include)
engine_hook('stream_open', 'file', function ($a) use ($f2) { return $a[0] === $f2; });
// With opcache, a script already in the cache may be included without opening the file at all (8.5+ validates by
// stat), so stream_open is not guaranteed to fire there: compile_file is the point for include.
$opc = function_exists('opcache_get_status') && (@opcache_get_status(false)['opcache_enabled'] ?? false);
$r = @include $f2;
check('file: include rejected by stream_open' . ($opc ? ' (opcache: may be cached)' : ''), $opc ? ($r === false || $r === 43) : $r === false);
engine_unhook_all();

// exception
engine_hook('stream_open', 'file', $rec(false, new \LogicException('nope')));
try { fopen($data, 'r'); check('stream exception', false); }
catch (\LogicException $e) { check('stream exception', $e->getMessage(), 'nope'); }
engine_unhook_all();

// reentrancy: cb opens a stream of the same scheme
$n = 0;
engine_hook('stream_open', 'file', function ($a) use (&$n, $data) { $n++; file_get_contents($data); return false; });
check('reentrant stream: works', file_get_contents($data), 'hello');
check('reentrant stream: cb called once', $n, 1);
engine_unhook_all();

// http / https / ftp / phar: the hook fires before the wrapper tries to connect
foreach (['http' => 'http://127.0.0.1:1/x', 'https' => 'https://127.0.0.1:1/x', 'ftp' => 'ftp://127.0.0.1:1/x',
          'phar' => 'phar:///nonexistent/x.phar/y', 'ftps' => 'ftps://127.0.0.1:1/x'] as $scheme => $url) {
    $registered = engine_hook('stream_open', $scheme, $rec(true));
    if (!$registered) { echo "note: scheme $scheme not available, skipped\n"; engine_unhook_all(); continue; }
    $log = []; $warnings = [];
    $t = microtime(true);
    check("$scheme: rejected fopen false", fopen($url, 'r'), false);
    check("$scheme: fired", count($log) === 1 && $log[0][0] === $url && $log[0][1] === 'r', true);
    $bad = array_filter($warnings, function ($w) { return stripos($w, 'refused') !== false || stripos($w, 'connect') !== false; });
    check("$scheme: no connection attempt", array_values($bad), []);
    // not rejecting: the original opener runs (and fails on its own)
    engine_unhook_all();
    $log = [];
    engine_hook('stream_open', $scheme, $rec(false));
    $warnings = [];
    check("$scheme: pass => original opener runs (fails by itself)", @fopen($url, 'r'), false);
    check("$scheme: fired when passing", count($log), 1);
    check("$scheme: original error shown", count(array_filter($warnings, function ($w) { return preg_match('/connect|refused|Unable|No such|phar/i', $w); })) >= 1, true);
    engine_unhook_all();
}

// a wrapper without stream_opener (glob: directories only) must not get one: fopen used to call a NULL opener
if (in_array('glob', stream_get_wrappers())) {
    $registered = engine_hook('stream_open', 'glob', $rec(false));
    check('glob: no stream_opener => not hookable', $registered, false);
    $warnings = [];
    check('glob: fopen still fails cleanly', @fopen("glob://$dir/*", 'r'), false);
    check('glob: dir iteration unaffected', count(iterator_to_array(new \DirectoryIterator("glob://$dir/*"))) >= 1, true);
    engine_unhook_all();
}

// data: and php://
engine_hook('stream_open', 'data', $rec(true));
$log = [];
check('data: rejected', @fopen('data:text/plain,hi', 'r'), false);
check('data: fired', $log[0][0] ?? null, 'data:text/plain,hi');
engine_unhook_all();
engine_hook('stream_open', 'data', $rec(false));
check('data: passes', stream_get_contents(fopen('data:text/plain,hi', 'r')), 'hi');
engine_unhook_all();

engine_hook('stream_open', 'php', $rec(true));
$log = [];
check('php://memory rejected', @fopen('php://memory', 'r+'), false);
check('php:// fired', $log[0][0] ?? null, 'php://memory');
engine_unhook_all();
engine_hook('stream_open', 'php', $rec(false));
$m = fopen('php://memory', 'r+'); fwrite($m, 'x'); rewind($m);
check('php://memory passes', fread($m, 1), 'x');
engine_unhook_all();

// include of a stream URL (allow_url_include=1 needed for data:)
if (ini_get('allow_url_include')) {
    $url = 'data://text/plain;base64,' . base64_encode('<?php return 7;');
    check('include data: no hook', include $url, 7);
    engine_hook('stream_open', 'data', $rec(true));
    check('include data: rejected', @include $url, false);
    engine_unhook_all();
    $log = [];
    engine_hook('compile_file', null, function ($a) use (&$log) { $log[] = $a[0]; return false; });
    check('include data: compile_file sees it', include $url, 7);
    check('include data: path recorded', count($log) === 1 && strpos($log[0], 'data:') === 0, true);
    engine_unhook_all();
} else {
    echo "note: allow_url_include off, skipped include of data: URL\n";
}

// isolation across requests for streams
engine_hook('stream_open', 'file', function () { return true; });
check('stream hooked', @fopen($data, 'r'), false);
vpmini_cycle();
check('new request: stream hook gone', is_resource(fopen($data, 'r')), true);

// multiple schemes independent
$a = []; 
engine_hook('stream_open', 'file', function ($x) use (&$a) { $a[] = 'file'; });
engine_hook('stream_open', 'data', function ($x) use (&$a) { $a[] = 'data'; });
fopen($data, 'r'); fopen('data:,x', 'r');
check('schemes independent', $a, ['file', 'data']);
engine_unhook_all();

// engine_unhook_all keeps wrappers installed but passthrough
check('after unhook everything passes', file_get_contents($data), 'hello');

// ---- replacement arguments (cb returns an array)
check('caps', \DDTrace\VirtualPatches\engine_hook_caps(), ['set_args' => ['stream_open', 'compile_file'],
    'early_points' => getenv('VPMINI_EARLY_BOOT') ? ['session_upload_progress'] : []]); // armed: upload_test.sh

// file: the opener gets the new path; later callbacks see it
$seen2 = [];
engine_hook('stream_open', 'file', function ($a) use ($data, $f1) { return $a[0] === $data ? [0 => $f1] : null; });
engine_hook('stream_open', 'file', function ($a) use (&$seen2) { $seen2[] = $a[0]; return null; });
check('file rewrite: other file read', file_get_contents($data), '<?php return 42;');
check('file rewrite: next cb sees new path', $seen2, [$f1]);
check('file rewrite: unrelated path unchanged', file_get_contents($f2), '<?php return 43;');
engine_unhook_all();

// file: mode and options
$wfile = "$dir/w.txt"; file_put_contents($wfile, 'old');
engine_hook('stream_open', 'file', function ($a) use ($wfile) { return $a[0] === $wfile ? [1 => 'w'] : null; });
$h = fopen($wfile, 'r');
check('mode rewrite: stream writable', fwrite($h, 'new'), 3);
fclose($h);
engine_unhook_all();
check('mode rewrite: file truncated and written', file_get_contents($wfile), 'new');
$opt = null;
engine_hook('stream_open', 'file', function ($a) { return [2 => $a[2] | 0x40000000]; });
engine_hook('stream_open', 'file', function ($a) use (&$opt) { $opt = $a[2]; return null; });
fclose(fopen($data, 'r'));
check('options rewrite: seen by next cb', is_int($opt) && ($opt & 0x40000000) !== 0, true);
engine_unhook_all();

// array with no changes, bad keys and bad types: ignored, original open proceeds
foreach (['empty' => [], 'string key' => ['path' => $f1], 'out of range' => [3 => $f1, 7 => 'x'],
          'int path' => [0 => 123], 'NUL in path' => [0 => "$f1\0x"], 'string options' => [2 => '1'],
          'null mode' => [1 => null], 'nested' => [0 => [$f1]]] as $what => $ret) {
    $log = [];
    engine_hook('stream_open', 'file', function ($a) use ($ret) { return $ret; });
    engine_hook('stream_open', 'file', $rec(false));
    check("ignored replacement ($what): original opened", file_get_contents($data), 'hello');
    check("ignored replacement ($what): next cb sees original", isset($log[0]) ? [$log[0][0], $log[0][1]] : null, [$data, 'rb']);
    engine_unhook_all();
}
// a reject after a replacement still rejects; a throw still throws
engine_hook('stream_open', 'file', function ($a) use ($f1) { return [0 => $f1]; });
engine_hook('stream_open', 'file', function ($a) use ($f1) { return $a[0] === $f1; });
check('replacement then reject', @fopen($data, 'r'), false);
engine_unhook_all();

// data:
engine_hook('stream_open', 'data', function ($a) { return [0 => 'data:text/plain,bye']; });
check('data rewrite', stream_get_contents(fopen('data:text/plain,hi', 'r')), 'bye');
engine_unhook_all();

// http / https: a local listener receives what the opener sends (the open itself times out)
function vp_first_bytes($url, $rewrite, $scheme) {
    $srv = @stream_socket_server('tcp://127.0.0.1:0', $eno, $estr);
    if (!$srv) return null;
    $port = parse_url(stream_socket_get_name($srv, false), PHP_URL_PORT);
    engine_hook('stream_open', $scheme, function ($a) use ($rewrite, $port) {
        return $rewrite === null ? null : [0 => str_replace('PORT', $port, $rewrite)];
    });
    $ctx = stream_context_create(['http' => ['timeout' => 0.3], 'ssl' => ['verify_peer' => false]]);
    $old = ini_set('default_socket_timeout', '1');
    @fopen(str_replace('PORT', $port, $url), 'r', false, $ctx);
    ini_set('default_socket_timeout', $old);
    engine_unhook_all();
    $c = @stream_socket_accept($srv, 1);
    $got = $c ? (string) fread($c, 64) : '';
    return $got;
}
$got = vp_first_bytes('http://127.0.0.1:1/orig', 'http://127.0.0.1:PORT/rewritten', 'http');
check('http rewrite: request for the new path', $got === null ? 'skipped' : substr($got, 0, 21), $got === null ? 'skipped' : 'GET /rewritten HTTP/1');
if (in_array('https', stream_get_wrappers())) {
    $plain = vp_first_bytes('HTTPS://127.0.0.1:PORT/x', null, 'https');
    $tls = vp_first_bytes('HTTPS://127.0.0.1:PORT/x', 'https://127.0.0.1:PORT/x', 'https');
    echo 'note: HTTPS:// without rewrite sends ', ($plain !== null && $plain !== '' && $plain[0] === "\x16") ? 'TLS' : 'plain text', "\n";
    check('https rewrite of the scheme case: TLS handshake sent', $tls !== null && $tls !== '' && $tls[0] === "\x16", true);
} else {
    echo "note: https wrapper not available, skipped\n";
}

// compile_file: include redirected to another file
$f3 = "$dir/c.php"; file_put_contents($f3, '<?php return 44;');
engine_hook('compile_file', null, function ($a) use ($f1, $f3) { return basename($a[0]) === 'a.php' ? [0 => $f3] : null; });
check('compile rewrite: include redirected', include $f1, 44);
check('compile rewrite: other include unchanged', include $f2, 43);
check('compile rewrite: redirected file recorded as included', in_array(realpath($f3), get_included_files(), true), true);
engine_unhook_all();
// include_once opens the file before compile_file: replacement ignored
$f4 = "$dir/d.php"; file_put_contents($f4, '<?php return 45;');
engine_hook('compile_file', null, function ($a) use ($f3) { return [0 => $f3]; });
check('compile rewrite: include_once not redirected', include_once $f4, 45);
engine_unhook_all();
engine_hook('compile_file', null, function ($a) { return [0 => 42]; });
check('compile rewrite: bad type ignored', include $f1, 42);
engine_unhook_all();
engine_hook('compile_file', null, function ($a) use ($f3) { return [0 => $f3]; });
vpmini_cycle(); // replacement filenames kept for the request are released (leak check on debug builds)
check('compile rewrite: hook gone after cycle', include $f1, 42);

// engine_fire reports the arguments the operation proceeds with
engine_hook('stream_open', 'http', function ($a) { return [0 => strtolower($a[0]), 1 => 'rb']; });
$out = null;
check('fire with replacement: not rejected', engine_fire('stream_open', ['HTTP://h/X', 'r', 0], $out), false);
check('fire with replacement: out', $out, ['http://h/x', 'rb', 0]);
engine_unhook_all();
engine_hook('session_upload_progress', null, function ($a) { return [0 => 'other']; });
engine_fire('session_upload_progress', ['k', ['event' => 1]], $out);
check('upload_progress: replacement not supported', $out, ['k', ['event' => 1]]);
engine_unhook_all();

// ---- engine_fire (test-only)
check('fire compile_file rejects', (function () {
    engine_hook('compile_file', null, function ($a) { return $a[0] === '/x.php'; });
    return [engine_fire('compile_file', ['/x.php']), engine_fire('compile_file', ['/y.php'])];
})(), [true, false]);
engine_unhook_all();
$got = null;
engine_hook('session_upload_progress', null, function ($a) use (&$got) { $got = $a; return $a[1]['event'] === 4; });
check('fire upload_progress passes', engine_fire('session_upload_progress', ['upload_progress_abc', ['event' => 1]]), false);
check('fire upload_progress args', $got, ['upload_progress_abc', ['event' => 1]]);
check('fire upload_progress rejects', engine_fire('session_upload_progress', ['k', ['event' => 4]]), true);
engine_unhook_all();
check('fire with no hook', engine_fire('session_upload_progress', ['k', []]), false);
engine_hook('stream_open', 'http', function ($a) { return $a[1] === 'w'; });
check('fire stream_open', [engine_fire('stream_open', ['http://h/x', 'w', 0]), engine_fire('stream_open', ['http://h/x', 'r', 0]),
                           engine_fire('stream_open', ['https://h/x', 'w', 0])], [true, false, false]);
engine_unhook_all();
engine_hook('compile_file', null, function () { throw new \Exception('fx'); });
try { engine_fire('compile_file', ['/x']); check('fire exception', false); } catch (\Exception $e) { check('fire exception', $e->getMessage(), 'fx'); }
engine_unhook_all();

echo $failures ? "FAILED $failures of $checks\n" : "OK $checks checks\n";
exit($failures ? 1 : 0);
