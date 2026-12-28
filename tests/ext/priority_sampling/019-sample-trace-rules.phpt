--TEST--
DDTrace\Internal\sample_trace evaluates rules, service mapping, target_span:any, and manual tags
--ENV--
DD_SERVICE_MAPPING=raw-svc:mapped-svc
DD_TRACE_SAMPLING_RULES=[{"service":"mapped-svc","name":"web.req","resource":"GET /ok","tags":{"env.tier":"gold"},"sample_rate":1.0},{"name":"db.query","target_span":"any","sample_rate":1.0},{"sample_rate":0.0}]
DD_TRACE_GENERATE_ROOT_SPAN=0
--FILE--
<?php
// Root rule with service mapping, name, resource, and tag match
$r1 = \DDTrace\Internal\sample_trace(
    '0000000000000000000000000000000a',
    [
        [
            'service' => 'raw-svc',
            'name' => 'web.req',
            'resource' => 'GET /ok',
            'tags' => ['env.tier' => 'gold'],
            'is_root' => true,
        ],
    ]
);
var_dump($r1['priority'], $r1['rule_psr'], $r1['decision_maker']);

// Missing tag falls through to catch-all rule (sample_rate 0.0)
$r2 = \DDTrace\Internal\sample_trace(
    '00000000000000000000000000000001',
    [
        [
            'service' => 'raw-svc',
            'name' => 'web.req',
            'resource' => 'GET /ok',
            'tags' => ['env.tier' => 'silver'],
            'is_root' => true,
        ],
    ]
);
var_dump($r2['priority'], $r2['rule_psr'], $r2['decision_maker']);

// Child span matches target_span:any rule and beats later catch-all rule on root
$r3 = \DDTrace\Internal\sample_trace(
    '0000000000000000000000000000000a',
    [
        [
            'service' => 'other-svc',
            'name' => 'web.req',
            'resource' => 'GET /other',
            'tags' => [],
            'is_root' => true,
        ],
        [
            'service' => 'mysql',
            'name' => 'db.query',
            'resource' => 'SELECT 1',
            'tags' => [],
            'is_root' => false,
        ],
    ]
);
var_dump($r3['priority'], $r3['rule_psr'], $r3['decision_maker']);

// Propagated drop can be overridden by target_span:any rule
$r4 = \DDTrace\Internal\sample_trace(
    '0000000000000000000000000000000a',
    [
        ['name' => 'db.query', 'is_root' => false],
    ],
    true,
    0
);
var_dump($r4['priority'], $r4['rule_psr'], $r4['decision_maker']);

// manual.keep beats manual.drop and all rules, sets mechanism 4 (manual) and clears rule_psr/ksr/otel_th
$r5 = \DDTrace\Internal\sample_trace(
    '0000000000000000000000000000000a',
    [
        ['is_root' => true, 'tags' => ['manual.drop' => true]],
        ['is_root' => false, 'tags' => ['manual.keep' => true]],
    ]
);
var_dump($r5['priority'], $r5['mechanism'], $r5['decision_maker'], $r5['rule_psr'], $r5['ksr'], $r5['otel_th']);

// manual.drop beats all rules
$r6 = \DDTrace\Internal\sample_trace(
    '00000000000000000000000000000001',
    [
        [
            'service' => 'raw-svc',
            'name' => 'web.req',
            'resource' => 'GET /ok',
            'tags' => ['env.tier' => 'gold', 'manual.drop' => true],
            'is_root' => true,
        ],
    ]
);
var_dump($r6['priority'], $r6['mechanism'], $r6['decision_maker'], $r6['rule_psr']);
?>
--EXPECT--
int(2)
float(1)
string(2) "-3"
int(-1)
float(0)
NULL
int(2)
float(1)
string(2) "-3"
int(2)
float(1)
string(2) "-3"
int(2)
int(4)
string(2) "-4"
NULL
NULL
NULL
int(-1)
int(4)
NULL
NULL
