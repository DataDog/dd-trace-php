--TEST--
Spans open across Fiber::suspend() are kept when several fibers run the same traced functions
--SKIPIF--
<?php if (PHP_VERSION_ID < 80100) die("skip: Fibers are a PHP 8.1+ feature"); ?>
--ENV--
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_CODE_ORIGIN_FOR_SPANS_ENABLED=0
--FILE--
<?php

include __DIR__ . '/../sandbox/dd_dumper.inc';

function io() { Fiber::suspend(); }
function after() { return 1; }
function work($id) { io(); after(); }

DDTrace\trace_function('work', function (DDTrace\SpanData $s, $args) { $s->name = 'work'; $s->resource = "fiber-{$args[0]}"; });
DDTrace\trace_function('io', function (DDTrace\SpanData $s) { $s->name = 'io'; });
DDTrace\trace_function('after', function (DDTrace\SpanData $s) { $s->name = 'after'; });

$fibers = [];
for ($i = 0; $i < 3; $i++) {
    $fibers[$i] = new Fiber('work');
    $fibers[$i]->start($i);
}
foreach (array_reverse($fibers) as $fiber) {
    $fiber->resume();
}

dd_dump_spans();

?>
--EXPECT--
spans(\DDTrace\SpanData) (3) {
  work (fiber_interleaved_traces.php, fiber-0, cli)
    _dd.top_level => 1
    io (fiber_interleaved_traces.php, io, cli)
    after (fiber_interleaved_traces.php, after, cli)
  work (fiber_interleaved_traces.php, fiber-1, cli)
    _dd.top_level => 1
    io (fiber_interleaved_traces.php, io, cli)
    after (fiber_interleaved_traces.php, after, cli)
  work (fiber_interleaved_traces.php, fiber-2, cli)
    _dd.top_level => 1
    io (fiber_interleaved_traces.php, io, cli)
    after (fiber_interleaved_traces.php, after, cli)
}
