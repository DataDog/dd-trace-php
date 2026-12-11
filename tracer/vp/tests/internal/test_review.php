<?php
// Regression tests for the review fixes (notes/review_internal_engine_hooks.md). Run plain, with opcache, and with
// opcache + JIT (see run.sh). Exit code 0 = all passed.
use function DDTrace\VirtualPatches\wrap_internal;
use function DDTrace\VirtualPatches\unwrap_internal;
error_reporting(E_ALL & ~E_DEPRECATED);
function t($c, $m) { global $fail; if (!$c) { echo "FAIL: $m\n"; $fail++; } else echo "ok: $m\n"; }
$fail = 0;
// call sites compiled (and, with function JIT, JIT-compiled) before any wrap; non-constant args avoid SCCP folding
function rev($x) { return strrev($x); }
function ia($n, $h) { return in_array($n, $h); }
function av($x) { $r = array_values($x); $r[0] = 'X'; return $r; }

// R1: JIT bakes func->internal_function.handler into the machine code unless zend_execute_internal is set
t(rev('ab') === 'ba', 'rev before wrap');
for ($i = 0; $i < 200; $i++) { rev('ab'); ia(1, [1]); } // make them hot for the tracing JIT
wrap_internal('strrev', function ($a, $t, $orig) { return 'W'; });
t(rev('ab') === 'W', 'R1 call site compiled/JITed before the wrap is wrapped');
unwrap_internal('strrev');

// R2: frameless calls (8.4+) bypass internal_function.handler
wrap_internal('in_array', function ($a, $t, $orig) { return true; });
t(ia(5, [1]) === true, 'R2 frameless-capable direct call (in_array) is wrapped');
unwrap_internal('in_array');

// R3: SCCP evaluates compile-time-evaluable functions by calling the handler; the wrapper must not run (and its result
// must not be baked into the cached script)
$calls = 0;
wrap_internal('str_repeat', function ($a, $t, $orig) use (&$calls) { $calls++; return 'W'; });
$tmp = sys_get_temp_dir() . '/vp_sccp_' . getmypid() . '.php';
file_put_contents($tmp, '<?php return str_repeat("a", 3);');
$r1 = include $tmp;
unwrap_internal('str_repeat');
$r2 = include $tmp;
@unlink($tmp);
t($r2 === 'aaa', "R3 unwrapped call not poisoned by compile-time evaluation (first=$r1 second=$r2 calls=$calls)");

// R4: return type of the wrapper result is enforced (8.0+: arginfo return types; debug builds assert otherwise)
if (PHP_VERSION_ID >= 80000) {
    $f = 'strrev';
    wrap_internal('strrev', function ($a, $t, $orig) { return 42; });
    try { $f('ab'); t(false, 'R4 wrong return type throws'); } catch (TypeError $e) { t(true, 'R4 wrong return type throws TypeError'); }
    wrap_internal('strrev', function ($a, $t, $orig) { return null; });
    try { $f('ab'); t(false, 'R4 null for non-nullable throws'); } catch (TypeError $e) { t(true, 'R4 null for non-nullable throws TypeError'); }
    wrap_internal('file_get_contents', function ($a, $t, $orig) { return false; });
    t(@file_get_contents('/nonexistent') === false, 'R4 false allowed for string|false');
    unwrap_internal('file_get_contents');
    wrap_internal('DateTime::modify', function ($a, $t, $orig) { return new DateTime('2000-01-01'); });
    t((new DateTime())->modify('+1 day')->format('Y') === '2000', 'R4 object allowed for class-typed return');
    unwrap_internal('DateTime::modify');
}
// by-ref returning closure: the reference must be unwrapped
$f = 'strrev';
wrap_internal('strrev', function &($a, $t, $orig) { static $s = 'zz'; return $s; });
t($f('ab') === 'zz', 'R4b by-ref returning wrapper');
unwrap_internal('strrev');

// R5: a shared array/string returned by the wrapper must not be modified in place by the caller
$shared = [1, 2, 3];
$shared[] = 4; // refcounted (not immutable)
wrap_internal('array_values', function ($a, $t, $orig) use (&$shared) { return $shared; });
for ($i = 0; $i < 200; $i++) av([1]);
$r = av([1]);
t($shared === [1, 2, 3, 4] && $r[0] === 'X', 'R5 shared array returned by wrapper is separated');
unwrap_internal('array_values');

// R6: internal subclasses that inherited a copy of the method before the swap, and wrapping through a copy
wrap_internal('ArrayIterator::count', function ($a, $t, $orig) { return $orig($a) * 10; });
t((new ArrayIterator([1, 2]))->count() === 20, 'R6 ArrayIterator::count wrapped');
t((new RecursiveArrayIterator([1, 2]))->count() === 20, 'R6 internal subclass copy (RecursiveArrayIterator) wrapped');
t(wrap_internal('RecursiveArrayIterator::count', function ($a, $t, $orig) { return $orig($a) * 100; }) === true,
  'R6 wrap through an inherited copy succeeds');
t((new RecursiveArrayIterator([1, 2]))->count() === 200, 'R6 inherited copy uses the new closure');
unwrap_internal('ArrayIterator::count');

// R7: a cycle through $callOriginal is collectable
wrap_internal('ArrayObject::count', function ($a, $t, $orig) { $t->keep = $orig; return 1; });
eval('class VpH2 extends ArrayObject { public $keep; }');
gc_collect_cycles();
$h = new VpH2([1]);
$h->count();
unset($h);
t(gc_collect_cycles() > 0, 'R7 cycle object -> $callOriginal -> object collected');
unwrap_internal('ArrayObject::count');

echo $fail ? "FAILURES: $fail\n" : "ALL OK\n";
exit($fail ? 1 : 0);
