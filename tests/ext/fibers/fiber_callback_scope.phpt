--TEST--
A suspended trace_method() callback keeps its scope when another fiber calls the hook on a different class
--SKIPIF--
<?php if (PHP_VERSION_ID < 80100) die("skip: Fibers are a PHP 8.1+ feature"); ?>
--ENV--
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_CODE_ORIGIN_FOR_SPANS_ENABLED=0
--FILE--
<?php

include __DIR__ . '/../sandbox/dd_dumper.inc';

abstract class Base {
    public function run() {}
}

class First extends Base {
    private $secret = "first";
}

class Second extends Base {
    private $secret = "second";
}

DDTrace\trace_method("Base", "run", function (DDTrace\SpanData $span) {
    Fiber::suspend();
    $span->resource = $this->secret;
});

$primarySpan = DDTrace\start_span();
$primarySpan->name = "primary";

$first = new Fiber(function () { (new First)->run(); });
$second = new Fiber(function () { (new Second)->run(); });
$first->start();
$second->start();
$first->resume();
$second->resume();

DDTrace\close_span();
dd_dump_spans();

?>
--EXPECTF--
spans(\DDTrace\SpanData) (1) {
  primary (fiber_callback_scope.php, primary, cli)
    _dd.top_level => 1
    First.run (fiber_callback_scope.php, first, cli)
    Second.run (fiber_callback_scope.php, second, cli)
}
