--TEST--
A non-static closure hooking functions with and without $this works under the tracing JIT
--SKIPIF--
<?php if (!file_exists(ini_get("extension_dir") . "/opcache.so")) die('skip: opcache.so does not exist in extension_dir'); ?>
<?php if (PHP_VERSION_ID < 80100) die('skip: JIT is only on PHP 8, and not stable enough on PHP 8.0'); ?>
--INI--
opcache.enable=1
opcache.enable_cli = 1
opcache.jit_buffer_size=128M
opcache.jit=tracing
zend_extension=opcache.so
--FILE--
<?php

function target($x) { return $x * 2; }
class A { public $p = 1; public function m($x) { return $x + $this->p; } }
class B extends A { public $p = 2; public function m($x) { return $x + $this->p * 3; } }

class Instrumentation {
    public $tag = 7;
    public function callback() {
        // A non-static closure: install_hook() runs it with $this bound to the hooked object.
        return function (\DDTrace\HookData $hook) {
            $GLOBALS['entered']++;
            $tag = $this->tag; // the hook on target() runs without $this, so this must throw there
            $GLOBALS['with_this']++;
        };
    }
}

$callback = (new Instrumentation)->callback();
\DDTrace\install_hook('A::m', $callback);
\DDTrace\install_hook('B::m', $callback);
\DDTrace\install_hook('target', $callback);

$a = new A();
$b = new B();
$GLOBALS['entered'] = 0;
$GLOBALS['with_this'] = 0;
for ($i = 0; $i < 2000; $i++) {
    $a->m($i);
    $b->m($i);
    target($i);
}

// One callback invocation per hooked call, with $this for the two method hooks only. The JIT'd
// callback must keep its "$this is an object" check: the target() hook runs the same opcodes
// without $this, and without that check $this->tag reads a class entry as an object (ET-28121).
echo "entered=", $GLOBALS['entered'] / 2000, " with_this=", $GLOBALS['with_this'] / 2000, "\n";

?>
--EXPECT--
entered=3 with_this=2
