<?php
use function DDTrace\VirtualPatches\wrap_internal;
use function DDTrace\VirtualPatches\unwrap_internal;
function t($c, $m) { if (!$c) { echo "FAIL: $m\n"; global $fail; $fail++; } else echo "ok: $m\n"; }
$fail = 0;
function sl($x) { $f = 'strlen'; return $f($x); } // strlen('x') is compiled to an opcode, a dynamic call is not


// skip original
t(wrap_internal('strlen', function ($a, $t, $orig) { return 42; }), 'wrap strlen');
t(sl("abc") === 42, 'strlen skipped');
// modify args and call original
wrap_internal('strlen', function ($a, $t, $orig) { return $orig([$a[0] . "xxxx"]); });
t(sl("abc") === 7, 'strlen replaced closure + modified args');
// call original then change result
wrap_internal('strlen', function ($a, $t, $orig) { return $orig($a) + 100; });
t(sl("abc") === 103, 'post-process result');
// recursion: direct nested call passes through, original path wrapped again
wrap_internal('strlen', function ($a, $t, $orig) { return sl($a[0]) + 1; });
t(sl("abc") === 4, 'nested direct call passes through');
// callOriginal(inner) re-enters wrapper
$depth = 0;
wrap_internal('str_repeat', function ($a, $t, $orig) use (&$depth) { $depth++; return $orig($a); });
t(str_repeat("a", 3) === "aaa" && $depth === 1, 'str_repeat passthrough via orig');
t(unwrap_internal('strlen') === true, 'unwrap');
t(sl("abc") === 3, 'strlen restored passthrough');
t(unwrap_internal('strlen') === false, 'unwrap twice false');
t(wrap_internal('no_such_function', function () {}) === false, 'unknown function false');
t(wrap_internal('NoSuchClass::foo', function () {}) === false, 'unknown class false');
t(wrap_internal('DateTime::nosuch', function () {}) === false, 'unknown method false');
t(wrap_internal('foo', function () {}) === false, 'user fn / nonexistent false');

// file_get_contents
wrap_internal('file_get_contents', function ($a, $t, $orig) {
    if (strpos($a[0], 'evil') !== false) return false;
    return $orig($a);
});
t(file_get_contents('evil.txt') === false, 'fgc blocked');
t(file_get_contents(__FILE__) !== false, 'fgc passes');

// unserialize throw
class Boom extends Exception {}
wrap_internal('unserialize', function ($a, $t, $orig) {
    if (strpos($a[0], 'O:') === 0) throw new Boom("blocked");
    return $orig($a);
});
try { unserialize('O:8:"stdClass":0:{}'); t(false, 'unserialize throw'); } catch (Boom $e) { t($e->getMessage() === 'blocked', 'unserialize throws from wrapper'); }
t(unserialize('i:5;') === 5, 'unserialize passes');
// exception from original propagates (error from inside original) 
wrap_internal('intdiv', function ($a, $t, $orig) { return $orig($a); });
try { intdiv(1, 0); t(false, 'intdiv'); } catch (DivisionByZeroError $e) { t(true, 'original exception propagates through callOriginal'); }

// method with $this
wrap_internal('DateTime::format', function ($a, $t, $orig) {
    return get_class($t) . ':' . $orig($a);
});
$d = new DateTime('2020-01-02 00:00:00 UTC');
t($d->format('Y') === 'DateTime:2020', 'DateTime::format with $this');
eval('class MyDT extends DateTime {}'); // declared after the swap
$m = new MyDT('2021-01-02 00:00:00 UTC');
t($m->format('Y') === 'MyDT:2021', 'subclass declared after the swap goes through (parent lookup)');
t((new DateTimeImmutable('2020-01-02'))->format('Y') === '2020', 'sibling class untouched');
// static-style / method with different $this
wrap_internal('ArrayObject::count', function ($a, $t, $orig) { return $orig($a) * 10; });
t((new ArrayObject([1,2]))->count() === 20, 'ArrayObject::count');

// by-ref preg_match
wrap_internal('preg_match', function ($a, $t, $orig) {
    $r = $orig($a);
    $a[2] = ['patched' => 1] + $a[2];
    return $r;
});
$s = 'abc123';
$r = preg_match('/\d+/', $s, $mm);
t($r === 1 && $mm[0] === '123', 'preg_match matches written back through ref ($mm=' . json_encode($mm) . ')');
// wrapper receives ref in args and writes
wrap_internal('preg_match', function ($a, $t, $orig) { $a[2] = null; return $orig($a); });
$r = preg_match('/b/', 'abc', $m2);
t($r === 1 && $m2 === ['b'], 'by-ref results via arg refs');
// by-ref with non-ref array element
wrap_internal('preg_match', function ($a, $t, $orig) { $x = [ '/c/', 'abc' ]; $r = $orig($x); return $r; });
t(preg_match('/b/', 'abc') === 1, 'by-ref param omitted in caller and in args');
// sort by ref
wrap_internal('sort', function ($a, $t, $orig) { return $orig($a); });
$arr = [3, 1, 2]; sort($arr);
t($arr === [1, 2, 3], 'sort by ref through wrapper');
// more args than declared / named ignored
wrap_internal('max', function ($a, $t, $orig) { return $orig($a); });
t(max(1, 5, 3, 9, 2) === 9, 'variadic');
// stashed callOriginal
$stash = null;
wrap_internal('strrev', function ($a, $t, $orig) use (&$stash) { $stash = $orig; return $orig($a); });
strrev('ab');
t($stash(['xy']) === 'yx', 'stashed callOriginal still works (bypasses wrapper)');
// fromCallable copy
if (method_exists('Closure', 'fromCallable')) { $f = Closure::fromCallable('strrev');
t($f('ab') === 'ba', 'fromCallable copy resolves'); }
// unwrap inside wrapper
wrap_internal('ucfirst', function ($a, $t, $orig) { unwrap_internal('ucfirst'); return $orig($a); });
t(ucfirst('abc') === 'Abc' && ucfirst('abc') === 'Abc', 'unwrap inside wrapper');
// rewrap inside wrapper
wrap_internal('lcfirst', function ($a, $t, $orig) { wrap_internal('lcfirst', function () { return 'new'; }); return 'old'; });
t(lcfirst('A') === 'old' && lcfirst('A') === 'new', 'rewrap inside wrapper');
// wrapper arg type
try { wrap_internal('strlen', 'strlen'); } catch (TypeError $e) { t(true, 'closure type enforced'); }

// request isolation: marker set; second phase checked from shell
wrap_internal('php_uname', function () { return 'WRAPPED'; });
register_shutdown_function(function () { echo php_uname() === 'WRAPPED' ? "shutdown still wrapped\n" : "shutdown not wrapped\n"; });
echo $fail ? "FAILURES: $fail\n" : "ALL OK\n";
