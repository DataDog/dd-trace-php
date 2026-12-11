--TEST--
A non-static closure hooking methods, a static method and a function keeps a real $this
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
class S { public static function sm($x) { return $x * 3; } }

class Instrumentation {
    public $tag = 7;
    public function callback() {
        // A non-static closure: install_hook() binds it to the hooked object, and where the hooked
        // frame has none (a function or a static method) it stays bound to the object it closed over.
        return function (\DDTrace\HookData $hook) {
            $tag = $this->tag; // ET-28121: $this must be an object here, never a class entry
            $GLOBALS['seen'][get_class($this)] = ($GLOBALS['seen'][get_class($this)] ?? 0) + 1;
            $GLOBALS['with_this']++;
        };
    }
}

$callback = (new Instrumentation)->callback();
\DDTrace\install_hook('A::m', $callback);
\DDTrace\install_hook('B::m', $callback);
\DDTrace\install_hook('S::sm', $callback);
\DDTrace\install_hook('target', $callback);

$a = new A();
$b = new B();
$GLOBALS['seen'] = [];
$GLOBALS['with_this'] = 0;
for ($i = 0; $i < 2000; $i++) {
    $a->m($i);
    $b->m($i);
    S::sm($i);
    target($i);
}

// $this is the hooked object for the two instance-method hooks, and the closure's own object for
// the static-method and function hooks. A $this-using closure that PHP compiled inside a method is
// never callable without an object: PHP 8.4+ compiles $this->tag as FETCH_OBJ_R THIS with no
// runtime check, so handing the engine such a frame makes the VM, and the JIT'd code, read the
// called scope's class entry as the object (ET-28121).
ksort($GLOBALS['seen']);
foreach ($GLOBALS['seen'] as $class => $count) {
    echo $class, "=", $count / 2000, " ";
}
echo "with_this=", $GLOBALS['with_this'] / 2000, "\n";

?>
--EXPECT--
A=1 B=1 Instrumentation=2 with_this=4
