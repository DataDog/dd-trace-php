--TEST--
The recursion guard of hooks applies per fiber
--SKIPIF--
<?php if (PHP_VERSION_ID < 80100) die("skip: Fibers are a PHP 8.1+ feature"); ?>
--FILE--
<?php

DDTrace\hook_function('f', [
    'prehook' => function ($args) { echo "prehook f({$args[0]})\n"; },
    'posthook' => function ($args) { echo "posthook f({$args[0]})\n"; },
]);

function f($name, $nested = false) {
    if (Fiber::getCurrent()) {
        Fiber::suspend();
    }
    if ($nested) {
        f("$name-nested");
    }
}

function startFiber($name, $nested = false) {
    $fiber = new Fiber('f');
    $fiber->start($name, $nested);
    return $fiber;
}

$a = startFiber('A', true);
$b = startFiber('B');
f('main');
$b->resume();
echo "A resumes and recurses:\n";
$a->resume();
$a->resume();

$c = startFiber('C');
echo "C is destroyed while suspended:\n";
unset($c);
startFiber('D')->resume();

echo "A fiber started from inside a hooked call:\n";
DDTrace\hook_function('g', [
    'prehook' => function ($args) { echo "prehook g({$args[0]})\n"; },
    'posthook' => function ($args) { echo "posthook g({$args[0]})\n"; },
]);
function g($name) {
    if ($name == 'outer') {
        (new Fiber('g'))->start('inner');
    }
}
g('outer');

?>
--EXPECT--
prehook f(A)
prehook f(B)
prehook f(main)
posthook f(main)
posthook f(B)
A resumes and recurses:
posthook f(A)
prehook f(C)
C is destroyed while suspended:
posthook f(C)
prehook f(D)
posthook f(D)
A fiber started from inside a hooked call:
prehook g(outer)
prehook g(inner)
posthook g(inner)
posthook g(outer)
