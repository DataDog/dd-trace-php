--TEST--
DDTrace\Internal\sample_trace applies rate limiter and honors cached limiter_state
--SKIPIF--
<?php if (getenv('USE_ZEND_ALLOC') === '0') die('skip timing sensitive test, does not make sense with valgrind'); ?>
--ENV--
DD_TRACE_SAMPLE_RATE=1.0
DD_TRACE_RATE_LIMIT=1
DD_TRACE_GENERATE_ROOT_SPAN=0
--FILE--
<?php
// First trace is allowed by the limiter => unlimited (kept)
$first = \DDTrace\Internal\sample_trace('00000000000000000000000000000001', [['is_root' => true]]);
var_dump($first['priority'], $first['limit_psr'], $first['limiter_state']);

// Subsequent distinct traces saturate the 1-req/s leaky bucket => limited (dropped, limit_psr set, otel_th null)
$limited = null;
for ($i = 2; $i <= 10; $i++) {
    $traceId = sprintf('%032x', $i);
    $res = \DDTrace\Internal\sample_trace($traceId, [['is_root' => true]]);
    if ($res['limiter_state'] === 1) {
        $limited = $res;
        break;
    }
}
var_dump($limited !== null, $limited['priority'], $limited['limit_psr'] !== null, $limited['limiter_state'], $limited['otel_th']);

// Re-evaluating the first trace with its cached limiter_state stays unlimited (kept) even while bucket is full
$firstAgain = \DDTrace\Internal\sample_trace(
    '00000000000000000000000000000001',
    [['is_root' => true]],
    false,
    null,
    '',
    '',
    $first['limiter_state']
);
var_dump($firstAgain['priority'], $firstAgain['limit_psr'], $firstAgain['limiter_state']);
?>
--EXPECT--
int(2)
NULL
int(2)
bool(true)
int(-1)
bool(true)
int(1)
NULL
int(2)
NULL
int(2)
