--TEST--
OTel-SDK engine native profiling context and AppSec side-channel nested attributes
--ENV--
DD_SERVICE=prod-bridge-svc
DD_ENV=prod
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_TRACE_GIT_METADATA_ENABLED=0
--FILE--
<?php
// 1. Default profiling context is 0/0 when no span is active
$ctx = \DDTrace\Internal\get_otel_profiling_context();
echo "empty=" . $ctx['span_id'] . "/" . $ctx['local_root_span_id'] . "\n";

// 2. Publish OTel-SDK active span + local root span IDs
\DDTrace\Internal\set_otel_profiling_context('000000000000002a', '0000000000000007');
$ctx = \DDTrace\Internal\get_otel_profiling_context();
echo "otel=" . $ctx['span_id'] . "/" . $ctx['local_root_span_id'] . "\n";

// 3. Clear OTel profiling context
\DDTrace\Internal\set_otel_profiling_context(null, null);
$ctx = \DDTrace\Internal\get_otel_profiling_context();
echo "cleared=" . $ctx['span_id'] . "/" . $ctx['local_root_span_id'] . "\n";

// 4. Nested side-channel attributes (e.g. AppSec _dd.stack.exploit) survive V1 serialization
$chunk = [
    'trace_id' => '0123456789abcdef0123456789abcdef',
    'priority' => 2,
    'decision_maker' => '-8',
    'propagated_tags' => [
        '_dd.p.appsec' => '1',
    ],
    'side_channel_attributes' => [
        '_dd.stack.exploit' => [
            ['file' => '/app/LoginController.php', 'line' => 42, 'function' => 'query'],
            ['file' => '/app/index.php', 'line' => 10, 'function' => 'handle'],
        ],
        '_dd.appsec.json' => '{"triggers":[{"rule":{"id":"crs-942-100"}}]}',
    ],
    'spans' => [
        [
            'span_id' => '0000000000000007',
            'parent_id' => null,
            'name' => 'http.server.request',
            'resource' => 'POST /login',
            'service' => 'prod-bridge-svc',
            'type' => 'web',
            'start' => 1700000000000000000,
            'duration' => 1000000,
            'error' => false,
            'span_kind' => 2,
            'is_local_root' => true,
            'is_trace_root' => true,
            'attributes' => [
                'http.request.method' => 'POST',
            ],
        ],
    ],
];

$payload = \DDTrace\Internal\export_otel_chunk($chunk, false, true);
$c = $payload['chunks'][0];
$root = $c['spans'][0];
echo "prio=" . $c['priority'] . " mech=" . $c['sampling_mechanism'] . "\n";
echo "appsec_tag=" . ($root['attributes']['_dd.p.appsec'] ?? 'missing') . "\n";
echo "appsec_json=" . ($root['attributes']['_dd.appsec.json'] ?? 'missing') . "\n";
$stack = $root['attributes']['_dd.stack.exploit'] ?? null;
echo "stack_is_array=" . (is_array($stack) ? '1' : '0') . "\n";
echo "stack_count=" . (is_array($stack) ? count($stack) : 0) . "\n";
echo "frame0=" . ($stack[0]['file'] ?? '') . ":" . ($stack[0]['line'] ?? '') . "\n";
?>
--EXPECT--
empty=0/0
otel=42/7
cleared=0/0
prio=2 mech=8
appsec_tag=1
appsec_json={"triggers":[{"rule":{"id":"crs-942-100"}}]}
stack_is_array=1
stack_count=2
frame0=/app/LoginController.php:42
