<?php
// $callOriginal runs the original handler as if called by the frame that called the wrapped function: callable
// resolution (private/protected/self::/static::), scope-dependent functions, warnings' file/line and exception traces
// see the caller, not the wrapper (notes/engine_issues_B3.md). Namespaced code: a literal global call_user_func() is
// compiled to ZEND_INIT_USER_CALL and never reaches the internal function. Exit code 0 = all passed.
namespace VpScope;

use function DDTrace\VirtualPatches\wrap_internal;
use function DDTrace\VirtualPatches\unwrap_internal;

error_reporting(E_ALL & ~E_DEPRECATED);
function t($c, $m) { global $fail; if (!$c) { echo "FAIL: $m\n"; $fail++; } else echo "ok: $m\n"; }
$fail = 0;

$pass = function ($a, $t, $orig) { return $orig($a); };
$targets = ['call_user_func', 'call_user_func_array', 'array_map', 'usort', 'is_callable', 'iterator_apply',
            'preg_replace_callback', 'func_get_args', 'get_called_class', 'compact', 'file_get_contents'];
foreach ($targets as $fn) {
    t(wrap_internal($fn, $pass) === true, "wrap $fn");
}

class Base {
    protected function pm() { return 'parent'; }
    public static function who() { return 'Base'; }
}

class A extends Base {
    private $v = 7;
    private function p($x = 1) { return $x * $this->v; }
    protected function q($x) { return $x + 1; }
    private static function sp() { return 'sp:' . static::class; }
    private function cmp($a, $b) { return $b <=> $a; }
    private function it(\Iterator $i) { return true; }
    private function pr($m) { return strtoupper($m[0]); }
    public static function who() { return static::class; }
    protected function pm() { return 'child'; }

    function run() {
        t(call_user_func([$this, 'p']) === 7, 'call_user_func private method');
        t(call_user_func([$this, 'q'], 1) === 2, 'call_user_func protected method');
        t(call_user_func_array([$this, 'p'], [2]) === 14, 'call_user_func_array private method');
        t(call_user_func_array([$this, 'q'], ['x' => 3]) === 4,
          'call_user_func_array named args to protected method');
        t(array_map([$this, 'p'], [1, 2]) === [7, 14], 'array_map private method');
        $arr = [1, 3, 2];
        t(usort($arr, [$this, 'cmp']) === true && $arr === [3, 2, 1], 'usort private method (by-ref array)');
        t(is_callable([$this, 'p']) === true, 'is_callable private method from inside');
        $it = new \ArrayIterator([1, 2]);
        t(iterator_apply($it, [$this, 'it'], [$it]) === 2, 'iterator_apply private method');
        t(preg_replace_callback('/a/', [$this, 'pr'], 'bab') === 'bAb', 'preg_replace_callback private method');
        t(call_user_func('self::sp') === 'sp:VpScope\C', 'self:: string callable (called scope kept)');
        t(call_user_func('static::who') === 'VpScope\C', 'static:: string callable');
        t(call_user_func('parent::pm') === 'parent', 'parent:: string callable');
        t(call_user_func([static::class, 'who']) === 'VpScope\C', '[static::class, ...] callable');
        t(call_user_func_array([$this, 'parent::pm'], []) === 'child',
          '[$this, parent::pm] callable (parent of the object class)');
        t(func_get_args() === [10, 'b'], 'func_get_args sees the caller frame');
        $local = 5;
        t(compact('local') === ['local' => 5], 'compact sees the caller variables');
        return true;
    }

    static function stat() {
        return get_called_class();
    }
}
class C extends A {}

$o = new C();
t($o->run(10, 'b') === true, 'run');
t(C::stat() === 'VpScope\C', 'get_called_class sees the caller called scope');
t(is_callable([$o, 'p']) === false, 'is_callable private method from outside');
try {
    @call_user_func([$o, 'p']);
    t(PHP_VERSION_ID < 80000, 'private method from outside rejected');
} catch (\TypeError $e) {
    t(strpos($e->getMessage(), 'private') !== false, 'private method from outside rejected');
}

// warnings emitted by the original report the caller's file/line
$err = null;
set_error_handler(function ($no, $str, $file, $line) use (&$err) { $err = [$file, $line, $str]; return true; });
$line = __LINE__; $r = file_get_contents('/nonexistent/vp');
t($r === false && $err && $err[0] === __FILE__ && $err[1] === $line,
  'warning file/line is the caller (' . json_encode($err) . ')');
$err = null;
// call_user_func with a non-callable: warning on 7.x, TypeError on 8.x
try {
    $line = __LINE__; call_user_func('vp_no_such_function');
    t($err && $err[0] === __FILE__ && $err[1] === $line, 'invalid callback warning file/line is the caller');
} catch (\TypeError $e) {
    $tr = $e->getTrace();
    t($e->getFile() === __FILE__ && $e->getLine() === $line, 'invalid callback TypeError file/line is the caller');
    t(isset($tr[0]) && $tr[0]['function'] === 'call_user_func' && $tr[0]['line'] === $line && !isset($tr[0]['class']),
      'invalid callback TypeError trace starts at call_user_func in the caller');
}
restore_error_handler();

// an exception from the callback called by the original propagates, its trace has no wrapper frames
function thrower() { throw new \RuntimeException('boom'); }
function callsite() { return call_user_func('VpScope\thrower'); }
try {
    $line = __LINE__; callsite();
    t(false, 'exception propagates');
} catch (\RuntimeException $e) {
    $tr = $e->getTrace();
    $fns = array_map(function ($f) { return (isset($f['class']) ? $f['class'] . '::' : '') . $f['function']; }, $tr);
    t($e->getMessage() === 'boom', 'exception propagates');
    t(array_slice($fns, 0, 3) === ['VpScope\thrower', 'call_user_func', 'VpScope\callsite'],
      'exception trace: thrower <- call_user_func <- callsite (' . implode(',', $fns) . ')');
    t($tr[2]['line'] === $line, 'exception trace line of callsite()');
}

// debug_backtrace from a callback skips the wrapper as the engine would
function bt() { return array_map(function ($f) { return $f['function']; }, debug_backtrace()); }
$bt = call_user_func('VpScope\bt');
t(array_slice($bt, 0, 2) === ['VpScope\bt', 'call_user_func'], 'debug_backtrace in callback (' . implode(',', $bt) . ')');

// a dynamic call of a function that forbids it is still rejected (the call flags of the original call are kept)
if (PHP_VERSION_ID >= 70100) {
    $f = 'compact';
    $x = 1;
    $ok = false;
    try {
        set_error_handler(function ($no, $str) use (&$ok) { $ok = strpos($str, 'dynamically') !== false; return true; });
        $f('x');
    } catch (\Error $e) {
        $ok = strpos($e->getMessage(), 'dynamically') !== false;
    }
    restore_error_handler();
    t($ok, 'dynamic call of compact() still rejected');
}

// $callOriginal kept beyond the wrapper call falls back to the current frame (no dangling caller)
$kept = null;
wrap_internal('call_user_func', function ($a, $t, $orig) use (&$kept) { $kept = $orig; return $orig($a); });
call_user_func('strlen', 'x');
t($kept(['strlen', 'abc']) === 3, 'stashed $callOriginal still works after the wrapper returned');

// the wrapper itself still runs in its own scope (sanity)
wrap_internal('call_user_func', function ($a, $t, $orig) { return 'W'; });
t(call_user_func('strlen', 'x') === 'W', 'wrapper still active');

foreach ($targets as $fn) {
    unwrap_internal($fn);
}
echo $fail ? "FAILURES: $fail\n" : "ALL OK\n";
exit($fail ? 1 : 0);
