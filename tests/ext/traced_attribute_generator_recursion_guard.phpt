--TEST--
A #[Trace] generator that is destroyed at a yield releases its recursion guard
--SKIPIF--
<?php if (PHP_VERSION_ID < 80000) die('skip: attributes are a PHP 8 feature'); ?>
--ENV--
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_CODE_ORIGIN_FOR_SPANS_ENABLED=0
--FILE--
<?php

include __DIR__ . '/sandbox/dd_dumper.inc';

#[DDTrace\Trace(recurse: false)]
function gen() {
    yield 1;
    yield 2;
}

#[DDTrace\Trace(recurse: false)]
function plain() {
    $g = gen();
    $g->current();
}

$primarySpan = DDTrace\start_span();
$primarySpan->name = "primary";

// PHP destroys the generator at its first yield. The next calls must still get spans.
plain();
plain();

DDTrace\close_span();
dd_dump_spans();

?>
--EXPECTF--
spans(\DDTrace\SpanData) (1) {
  primary (traced_attribute_generator_recursion_guard.php, primary, cli)
    _dd.top_level => 1
    plain (traced_attribute_generator_recursion_guard.php, plain, cli)
      gen (traced_attribute_generator_recursion_guard.php, gen, cli)
    plain (traced_attribute_generator_recursion_guard.php, plain, cli)
      gen (traced_attribute_generator_recursion_guard.php, gen, cli)
}
