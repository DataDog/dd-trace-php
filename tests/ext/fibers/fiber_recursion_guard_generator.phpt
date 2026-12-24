--TEST--
The recursion guard of a generator moves with the generator to another fiber
--SKIPIF--
<?php if (PHP_VERSION_ID < 80100) die("skip: Fibers are a PHP 8.1+ feature"); ?>
--ENV--
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_CODE_ORIGIN_FOR_SPANS_ENABLED=0
--FILE--
<?php

include __DIR__ . '/../sandbox/dd_dumper.inc';

function legacy($depth) {
    yield $depth;
    if ($depth > 0) {
        foreach (legacy($depth - 1) as $_) {}
    }
}

#[DDTrace\Trace(recurse: false)]
function attribute($depth) {
    yield $depth;
    if ($depth > 0) {
        foreach (attribute($depth - 1) as $_) {}
    }
}

DDTrace\trace_function("legacy", function () {});

$primarySpan = DDTrace\start_span();
$primarySpan->name = "primary";

// The generator starts in one fiber and resumes in another fiber. The recursive call is in the second fiber and must not get a span.
foreach (["legacy", "attribute"] as $function) {
    $generator = $function(1);
    (new Fiber(function () use ($generator) { $generator->current(); }))->start();
    (new Fiber(function () use ($generator) { $generator->next(); }))->start();
}

DDTrace\close_span();
dd_dump_spans();

?>
--EXPECTF--
spans(\DDTrace\SpanData) (1) {
  primary (fiber_recursion_guard_generator.php, primary, cli)
    _dd.top_level => 1
    legacy (fiber_recursion_guard_generator.php, legacy, cli)
    legacy (fiber_recursion_guard_generator.php, legacy, cli)
    attribute (fiber_recursion_guard_generator.php, attribute, cli)
    attribute (fiber_recursion_guard_generator.php, attribute, cli)
}
