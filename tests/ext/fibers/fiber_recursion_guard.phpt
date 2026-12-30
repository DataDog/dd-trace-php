--TEST--
The recursion guard of a hook applies per fiber
--SKIPIF--
<?php if (PHP_VERSION_ID < 80100) die("skip: Fibers are a PHP 8.1+ feature"); ?>
--ENV--
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_CODE_ORIGIN_FOR_SPANS_ENABLED=0
--FILE--
<?php

include __DIR__ . '/../sandbox/dd_dumper.inc';

function io() {
    Fiber::suspend();
}

// The guard must still stop real recursion: one "rec" span for each fiber
function rec($n) {
    if ($n > 0) {
        rec($n - 1);
    } else {
        io();
    }
}

function work($id) {
    rec(2);
}

DDTrace\trace_function("work", function ($span, $args) {
    $span->resource = "work-{$args[0]}";
});
DDTrace\trace_function("rec", function () {});
DDTrace\trace_function("io", function () {});

$primarySpan = DDTrace\start_span();
$primarySpan->name = "primary";

// Each fiber suspends while "work", "rec" and "io" are open. The other fibers must still get all their spans.
$fibers = [];
for ($i = 0; $i < 3; ++$i) {
    $fibers[$i] = new Fiber(work(...));
    $fibers[$i]->start($i);
}
foreach ($fibers as $fiber) {
    $fiber->resume();
}

DDTrace\close_span();
dd_dump_spans();

?>
--EXPECTF--
spans(\DDTrace\SpanData) (1) {
  primary (fiber_recursion_guard.php, primary, cli)
    _dd.top_level => 1
    work (fiber_recursion_guard.php, work-0, cli)
      rec (fiber_recursion_guard.php, rec, cli)
        io (fiber_recursion_guard.php, io, cli)
    work (fiber_recursion_guard.php, work-1, cli)
      rec (fiber_recursion_guard.php, rec, cli)
        io (fiber_recursion_guard.php, io, cli)
    work (fiber_recursion_guard.php, work-2, cli)
      rec (fiber_recursion_guard.php, rec, cli)
        io (fiber_recursion_guard.php, io, cli)
}
