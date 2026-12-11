--TEST--
install_hook() accepts a closure wrapping an internal function
--ENV--
DD_TRACE_LOG_LEVEL=warn,startup=off
--FILE--
<?php

class A { public function m($x) { return $x + 1; } }
class B { public function m($x) { return $x + 1; } }

$storage = new SplObjectStorage();
$storage->attach(new stdClass());

DDTrace\install_hook("A::m", Closure::fromCallable('get_class'));
DDTrace\install_hook("B::m", Closure::fromCallable([$storage, 'detach']));

var_dump((new A)->m(1));
var_dump((new B)->m(2));
var_dump(count($storage));

?>
--EXPECT--
int(2)
int(3)
int(1)
