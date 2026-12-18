--TEST--
A closure hooking several scopes keeps per-scope static variables and shared by-ref use()
--FILE--
<?php

class A { public function m($x) { return $x; } }
class B extends A {}
class C extends A {}
function target($x) { return $x; }

$shared = 0;
// install_hook() binds the callback to the scope of the hooked method, the same way
// Closure::bind() does: static variables live in the bound closure, by-ref use() variables are
// shared with the closure they were captured in.
$callback = function (\DDTrace\HookData $hook) use (&$shared) {
    static $n = 0;
    $n++;
    $shared++;
    $GLOBALS['log'][] = sprintf("scope=%s static_n=%d byref_shared=%d", isset($this) ? get_class($this) : '-', $n, $shared);
};

\DDTrace\install_hook('A::m', $callback);
\DDTrace\install_hook('target', $callback);

$b = new B();
$c = new C();
$b->m(1);
$b->m(1);
$c->m(1);
$b->m(1);
$c->m(1);
target(1);
target(1);

echo implode("\n", $GLOBALS['log']), "\n";

?>
--EXPECT--
scope=B static_n=1 byref_shared=1
scope=B static_n=2 byref_shared=2
scope=C static_n=1 byref_shared=3
scope=B static_n=3 byref_shared=4
scope=C static_n=2 byref_shared=5
scope=- static_n=1 byref_shared=6
scope=- static_n=2 byref_shared=7
