--TEST--
DDTrace\Internal\export_otel_chunk builds a V1 payload view matching native serializer semantics
--ENV--
DD_SERVICE=otel-svc
DD_ENV=staging
DD_VERSION=2.3.4
DD_SERVICE_MAPPING=raw-db:mapped-db
DD_TAGS=team:apm,tier:backend
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_TRACE_GIT_METADATA_ENABLED=0
--FILE--
<?php
$chunk = [
    'trace_id' => '0123456789abcdef1122334455667788',
    'priority' => 2,
    'decision_maker' => '-3',
    'origin' => 'rum',
    'rates' => [
        '_dd.rule_psr' => 0.5,
        '_dd.limit_psr' => 1.0,
    ],
    'propagated_tags' => [
        '_dd.p.usr.id' => 'u42',
    ],
    'spans' => [
        [
            'span_id' => '0000000000000001',
            'parent_id' => null,
            'name' => 'http.server.request',
            'resource' => 'GET /orders/{id}',
            'service' => 'otel-svc',
            'type' => 'web',
            'start' => 1700000000000000000,
            'duration' => 5000000,
            'error' => false,
            'span_kind' => 2,
            'component' => 'slim',
            'is_local_root' => true,
            'is_trace_root' => true,
            'is_measured' => false,
            'attributes' => [
                'http.request.method' => 'GET',
                'http.status_code' => '200',
                'custom.int' => 7,
                'custom.bool' => true,
            ],
            'links' => [
                [
                    'trace_id' => 'aaaaaaaaaaaaaaaa1111111111111111',
                    'span_id' => '2222222222222222',
                    'tracestate' => 'dd=s:1',
                    'attributes' => ['link.reason' => 'batch'],
                ],
            ],
            'events' => [
                [
                    'name' => 'cache.miss',
                    'time_unix_nano' => 1700000000001000000,
                    'attributes' => ['key' => 'order:1'],
                ],
            ],
        ],
        [
            'span_id' => '0000000000000002',
            'parent_id' => '0000000000000001',
            'name' => 'mysql.query',
            'resource' => 'SELECT * FROM orders',
            'service' => 'raw-db',
            'type' => 'sql',
            'start' => 1700000000001000000,
            'duration' => 2000000,
            'error' => true,
            'span_kind' => 3,
            'is_local_root' => false,
            'is_trace_root' => false,
            'is_measured' => true,
            'attributes' => [
                'db.system' => 'mysql',
                'error.message' => 'deadlock',
                '_dd.measured' => 1,
            ],
        ],
    ],
];

$payload = \DDTrace\Internal\export_otel_chunk($chunk, false, true);

echo "env=" . ($payload['env'] ?? '') . "\n";
echo "app_version=" . ($payload['app_version'] ?? '') . "\n";
echo "chunks=" . count($payload['chunks']) . "\n";

$c = $payload['chunks'][0];
echo "trace_id=" . $c['trace_id'] . "\n";
echo "priority=" . $c['priority'] . "\n";
echo "mechanism=" . $c['sampling_mechanism'] . "\n";
echo "origin=" . $c['origin'] . "\n";
echo "spans=" . count($c['spans']) . "\n";

$root = $c['spans'][0];
echo "root.name=" . $root['name'] . "\n";
echo "root.resource=" . $root['resource'] . "\n";
echo "root.service=" . $root['service'] . "\n";
echo "root.type=" . $root['type'] . "\n";
echo "root.component=" . $root['component'] . "\n";
echo "root.span_kind=" . $root['span_kind'] . "\n";
echo "root.error=" . (!empty($root['error']) ? '1' : '0') . "\n";
echo "root.team=" . $root['attributes']['team'] . "\n";
echo "root.rule_psr=" . $root['attributes']['_dd.rule_psr'] . "\n";
echo "root.usr_id=" . $root['attributes']['_dd.p.usr.id'] . "\n";
echo "root.has_runtime_id=" . (isset($root['attributes']['runtime-id']) && strlen($root['attributes']['runtime-id']) === 36 ? '1' : '0') . "\n";
echo "root.has_pid=" . (isset($root['attributes']['process_id']) && is_int($root['attributes']['process_id']) ? '1' : '0') . "\n";
echo "root.links=" . count($root['span_links']) . ":" . $root['span_links'][0]['trace_id'] . ":" . $root['span_links'][0]['attributes']['link.reason'] . "\n";
echo "root.events=" . count($root['span_events']) . ":" . $root['span_events'][0]['name'] . ":" . $root['span_events'][0]['attributes']['key'] . "\n";

$child = $c['spans'][1];
echo "child.parent_id=" . $child['parent_id'] . "\n";
echo "child.service=" . $child['service'] . "\n";
echo "child.base_service=" . $child['attributes']['_dd.base_service'] . "\n";
echo "child.error=" . (!empty($child['error']) ? '1' : '0') . "\n";
echo "child.error_msg=" . $child['attributes']['error.message'] . "\n";
echo "child.measured=" . $child['attributes']['_dd.measured'] . "\n";
?>
--EXPECT--
env=staging
app_version=2.3.4
chunks=1
trace_id=0123456789abcdef1122334455667788
priority=2
mechanism=3
origin=rum
spans=2
root.name=http.server.request
root.resource=GET /orders/{id}
root.service=otel-svc
root.type=web
root.component=slim
root.span_kind=2
root.error=0
root.team=apm
root.rule_psr=0.5
root.usr_id=u42
root.has_runtime_id=1
root.has_pid=1
root.links=1:aaaaaaaaaaaaaaaa1111111111111111:batch
root.events=1:cache.miss:order:1
child.parent_id=1
child.service=mapped-db
child.base_service=otel-svc
child.error=1
child.error_msg=deadlock
child.measured=1
