--TEST--
OTel-SDK engine Stage 4 C SpanData bridge lifecycle, ID sync, drop, and zero double-export
--ENV--
DD_TRACE_ENGINE=otel
DD_SERVICE=bridge-phpt-svc
DD_ENV=test
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_TRACE_AUTO_FLUSH_ENABLED=0
--FILE--
<?php
$events = [];

\DDTrace\Internal\register_otel_span_bridge(
    static function (\DDTrace\SpanData $span, bool $isRoot) use (&$events): void {
        $events[] = ['start', $isRoot ? 'root' : 'child'];
        if ($isRoot) {
            \DDTrace\Internal\sync_span_data_ids(
                $span,
                '0123456789abcdef0000000000000064',
                '0000000000000064',
                null
            );
        } else {
            \DDTrace\Internal\sync_span_data_ids(
                $span,
                '0123456789abcdef0000000000000064',
                '00000000000000c8',
                '0000000000000064'
            );
        }
    },
    static function (\DDTrace\SpanData $span, bool $dropped) use (&$events): bool {
        $events[] = [$dropped ? 'drop' : 'close', $span->name, $span->hexId()];
        return true;
    }
);

$root = \DDTrace\start_trace_span();
$root->name = 'http.request';
echo "root_id=" . $root->id . " hex=" . $root->hexId() . " trace=" . $root->traceId . "\n";

$child = \DDTrace\start_span();
$child->name = 'PDO.query';
echo "child_id=" . $child->id . " hex=" . $child->hexId() . "\n";
\DDTrace\close_span();

$dropped = \DDTrace\start_span();
$dropped->name = 'dropped.child';
\DDTrace\try_drop_span($dropped);

\DDTrace\close_span();

// Native serializer must have 0 chunks because the bridge handled all spans (zero double-export)
$nativePayload = \dd_trace_serialize_closed_spans();
echo "native_chunks=" . count($nativePayload['chunks'] ?? []) . "\n";

foreach ($events as $ev) {
    echo implode(':', $ev) . "\n";
}

// Unregistering returns control to native engine
\DDTrace\Internal\unregister_otel_span_bridge();
$nativeSpan = \DDTrace\start_trace_span();
$nativeSpan->name = 'native.fallback';
\DDTrace\close_span();
$afterPayload = \dd_trace_serialize_closed_spans();
echo "after_unregister_chunks=" . count($afterPayload['chunks'] ?? []) . "\n";
?>
--EXPECT--
root_id=100 hex=0000000000000064 trace=0123456789abcdef0000000000000064
child_id=200 hex=00000000000000c8
native_chunks=0
start:root
start:child
close:PDO.query:00000000000000c8
start:child
drop:dropped.child:00000000000000c8
close:http.request:0000000000000064
after_unregister_chunks=1
