--TEST--
install_hook() accepts a closure wrapping an internal function
--ENV--
DD_TRACE_LOG_LEVEL=warn,startup=off
--FILE--
<?php

class A { public function m($x) { return $x + 1; } }
class B { public function m($x) { return $x + 1; } }

// Closure::fromCallable() is PHP 7.1+; Reflection yields the same internal-function closures on 7.0.
function internal_closure($callable) {
    if (PHP_VERSION_ID >= 70100) {
        return Closure::fromCallable($callable);
    }
    if (is_array($callable)) {
        $method = new ReflectionMethod($callable[0], $callable[1]);
        return $method->getClosure($callable[0]);
    }
    return (new ReflectionFunction($callable))->getClosure();
}

$storage = new SplObjectStorage();
$storage[new stdClass()] = null; // SplObjectStorage::attach() is deprecated since 8.5

DDTrace\install_hook("A::m", internal_closure('get_class'));
// offsetUnset() on an object the storage does not hold is a no-op (detach() is deprecated since 8.5)
DDTrace\install_hook("B::m", internal_closure([$storage, 'offsetUnset']));

var_dump((new A)->m(1));
var_dump((new B)->m(2));
var_dump(count($storage));

?>
--EXPECT--
int(2)
int(3)
int(1)
