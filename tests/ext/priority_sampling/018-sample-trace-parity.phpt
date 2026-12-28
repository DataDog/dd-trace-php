--TEST--
DDTrace\Internal\sample_trace matches native priority sampling and deterministic trace IDs
--ENV--
DD_TRACE_SAMPLE_RATE=0.5
DD_TRACE_GENERATE_ROOT_SPAN=1
--FILE--
<?php
$root = \DDTrace\root_span();
$root->service = 'svc-a';
$root->name = 'web.request';
$root->resource = 'GET /items';

$nativePriority = \DDTrace\get_priority_sampling();
$nativeDm = $root->meta['_dd.p.dm'] ?? null;
$nativeRulePsr = $root->metrics['_dd.rule_psr'] ?? null;
$nativeKsr = $root->meta['_dd.p.ksr'] ?? null;

$headers = \DDTrace\generate_distributed_tracing_headers(['tracecontext']);
$tracestate = $headers['tracestate'] ?? '';
$nativeRv = null;
$nativeTh = null;
if (preg_match('/(?:^|,)ot=([^,]+)/', $tracestate, $m)) {
    foreach (explode(';', $m[1]) as $part) {
        if (strpos($part, 'rv:') === 0) {
            $nativeRv = substr($part, 3);
        } elseif (strpos($part, 'th:') === 0) {
            $nativeTh = substr($part, 3);
        }
    }
}

$res = \DDTrace\Internal\sample_trace(
    $root->traceId,
    [
        [
            'service' => $root->service,
            'name' => $root->name,
            'resource' => $root->resource,
            'tags' => [],
            'is_root' => true,
        ],
    ],
    false,
    null,
    $root->service,
    ''
);

var_dump(
    $res['priority'] === $nativePriority,
    $res['decision_maker'] === $nativeDm,
    $res['rule_psr'] === $nativeRulePsr,
    $res['ksr'] === $nativeKsr,
    $res['otel_rv'] === $nativeRv,
    $res['otel_th'] === $nativeTh
);

// Deterministic Knuth sampling with fixed trace IDs:
// 00000000000000000000000000000001 * 1111111111111111111 <= 0.5 * (2^64-1) => keep (priority 2)
$keep = \DDTrace\Internal\sample_trace('00000000000000000000000000000001', [['is_root' => true]]);
// 0000000000000000000000000000000a * 1111111111111111111 > 0.5 * (2^64-1) => drop (priority -1)
$drop = \DDTrace\Internal\sample_trace('0000000000000000000000000000000a', [['is_root' => true]]);
var_dump(
    $keep['priority'],
    $keep['decision_maker'],
    $keep['ksr'],
    $drop['priority'],
    $drop['decision_maker'],
    $drop['ksr']
);

// Propagated keep stays inherited without overriding decision_maker
$inheritedKeep = \DDTrace\Internal\sample_trace('0000000000000000000000000000000a', [['is_root' => true]], true, 1);
var_dump($inheritedKeep['priority'], $inheritedKeep['decision_maker'], $inheritedKeep['rule_psr']);

// Propagated drop with no target_span:any rule stays dropped
$inheritedDrop = \DDTrace\Internal\sample_trace('00000000000000000000000000000001', [['is_root' => true]], true, 0);
var_dump($inheritedDrop['priority'], $inheritedDrop['decision_maker'], $inheritedDrop['rule_psr']);
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
int(2)
string(2) "-3"
string(3) "0.5"
int(-1)
NULL
string(3) "0.5"
int(1)
NULL
NULL
int(0)
NULL
NULL
