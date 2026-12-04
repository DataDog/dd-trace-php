--TEST--
FFE OpenFeature finalizes root metrics and prerequisite exposures after hooks
--SKIPIF--
<?php
if (PHP_VERSION_ID < 80100) die('skip: fibers require PHP 8.1+');
if (!is_file(__DIR__ . '/vendor/autoload.php')) die('skip: OpenFeature test dependencies required');
?>
--INI--
datadog.trace.log_file=./tests/OpenFeature/dependent_exposures_final_outcome.debug.log
error_log=./tests/OpenFeature/dependent_exposures_final_outcome.debug.log
datadog.trace.log_level="debug,ddtrace=trace"
--ENV--
DD_METRICS_OTEL_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_INSTRUMENTATION_TELEMETRY_ENABLED=0
DD_REMOTE_CONFIG_ENABLED=0
DD_TRACE_SIDECAR_TRACE_SENDER=0
--FILE--
<?php
require __DIR__ . '/../Common/FeatureFlags/flag_evaluation_openfeature.inc';
$config = json_decode(file_get_contents(__DIR__ . '/../ext/ffe/dependent_flags.json'), true);
foreach ($config['flags'] as &$flag) {
    $flag['variationType'] = 'STRING';
    foreach ($flag['variations'] as &$variation) $variation['value'] = $variation['key'];
    unset($variation);
}
unset($flag);
$config['flags']['parent']['allocations'][0]['splits'][0]['serialId'] = 7;
$config['flags']['root']['allocations'][0]['splits'][0]['serialId'] = 0;
foreach (['parent', 'root'] as $key) {
    $config['flags'][$key]['allocations'][0]['splits'][0]['features'] = [
        ['key' => $key . '-hook', 'value' => $key, 'destinations' => ['HOOK']],
        ['key' => $key . '-exposure', 'value' => true, 'destinations' => ['EXPOSURE']],
        ['key' => $key . '-evaluation', 'value' => false, 'destinations' => ['EVALUATION']],
    ];
}
DDTrace\Testing\ffe_load_config(json_encode($config));
function queuedExposureCount() {
    return substr_count(file_get_contents(__DIR__ . '/dependent_exposures_final_outcome.debug.log'), 'exposure queued');
}
$committed = [];
DDTrace\install_hook('DDTrace\\Internal\\record_ffe_exposure', function ($hook) use (&$committed) {
    $committed[] = $hook->args;
});
$metrics = [];
$provider = DDTrace\OpenFeature\DataDogProvider::createWithDependencies(null, null,
    function ($metric) use (&$metrics) {
        $metrics[] = [$metric->getFlagKey(), $metric->getVariant(), $metric->getReason(),
            $metric->getErrorCode(), $metric->getAllocationKey()];
        return true;
    });
$hook = new FfeOutcomeHook();
$client = ffeOutcomeClient($provider, $hook);
$customerExposures = [];
OpenFeature\OpenFeatureAPI::getInstance()->addHooks(new DDTrace\OpenFeature\ExposureHook(
    function ($evaluation) use (&$customerExposures) {
        $customerExposures[] = [$evaluation->getFlagKey(), $evaluation->isExposure(), $evaluation->getFeatures()];
    }
));
$context = new OpenFeature\implementation\flags\EvaluationContext('same-subject', new OpenFeature\implementation\flags\Attributes(['plan' => 'pro']));
$hook->onAfter = function () use (&$committed, &$metrics) {
    if ($committed !== []) throw new LogicException('exposures committed before after hooks');
    if ($metrics !== []) throw new LogicException('root metric committed before after hooks');
    throw new RuntimeException('reject result');
};
$details = $client->getStringDetails('root', 'fallback', $context);
echo 'after_error='; var_dump($details->getValue() === 'fallback' && $committed === [] && queuedExposureCount() === 0
    && array_map(function ($r) { return [$r[0], $r[5]]; }, $ffeRecords) === [['parent', null], ['root', 'GENERAL']]
    && $customerExposures === [['root', false, []]]);
echo 'after_error_metric='; var_dump($metrics === [['root', null, 'ERROR', 'GENERAL', null]]);

$ffeRecords = [];
$customerExposures = [];
$metrics = [];
$hook->onAfter = function () use (&$committed, &$metrics) {
    if ($committed !== []) throw new LogicException('exposures committed before after hooks');
    if ($metrics !== []) throw new LogicException('root metric committed before after hooks');
};
$details = $client->getStringDetails('root', 'fallback', $context);
echo 'retry='; var_dump($details->getValue() === 'on' && count($committed) === 2 && queuedExposureCount() === 2
    && $committed[0] === ['parent', 'same-subject', ['plan' => 'pro'], 'parent-allocation', 'on', 7, ['parent-exposure' => true]]
    && $committed[1] === ['root', 'same-subject', ['plan' => 'pro'], 'root-allocation', 'on', 0, ['root-exposure' => true]]);
echo 'root_only_hook='; var_dump($customerExposures === [['root', true, ['root-hook' => 'root']]]);
echo 'success_metric='; var_dump($metrics === [['root', 'on', 'TARGETING_MATCH', null, 'root-allocation']]);

$committed = [];
$ffeRecords = [];
$hook->onAfter = null;
$client->getStringDetails('root', 'fallback', $context);
echo 'features_and_cache='; var_dump(count($committed) === 2 && queuedExposureCount() === 2
    && $committed[0][6] === ['parent-exposure' => true] && $committed[1][6] === ['root-exposure' => true]
    && $ffeRecords[0][10] === ['parent-evaluation' => false] && $ffeRecords[1][10] === ['root-evaluation' => false]);

$committed = [];
$ffeRecords = [];
$hook->onAfter = null;
$metrics = [];
$hook->onBefore = function () { throw new RuntimeException('before failed'); };
$details = $client->getStringDetails('root', 'fallback', $context);
echo 'before_error='; var_dump($details->getValue() === 'fallback' && $committed === []
    && queuedExposureCount() === 2 && count($ffeRecords) === 1 && $ffeRecords[0][0] === 'root' && $ffeRecords[0][5] === 'GENERAL');
echo 'before_error_metric='; var_dump($metrics === [['root', null, 'ERROR', 'GENERAL', null]]);
$hook->onBefore = null;

// Direct-provider calls follow the OpenFeature contract: no exposure without its invocation hook.
$metrics = [];
$hook->onAfter = function ($context) use ($provider) {
    if ($context->getFlagKey() === 'root') {
        $provider->resolveStringValue('parent', 'fallback');
        throw new RuntimeException('outer failed');
    }
};
$client->getStringDetails('root', 'fallback', $context);
echo 'nested='; var_dump($committed === []);
echo 'nested_metrics='; var_dump($metrics === [
    ['parent', 'on', 'STATIC', null, 'parent-allocation'],
    ['root', null, 'ERROR', 'GENERAL', null],
]);

// Suspend after native evaluation, then complete another invocation on the same provider.
$committed = [];
$metrics = [];
$hook->onAfter = function ($context) {
    if ($context->getFlagKey() === 'root') {
        Fiber::suspend();
        throw new RuntimeException('suspended result rejected');
    }
};
$first = new Fiber(function () use ($client, $context) { return $client->getStringValue('root', 'fallback', $context); });
$second = new Fiber(function () use ($client) {
    return $client->getStringValue('parent', 'fallback', new OpenFeature\implementation\flags\EvaluationContext('other-subject'));
});
$first->start();
echo 'suspended='; var_dump($committed === []);
echo 'suspended_metric='; var_dump($metrics === []);
$second->start();
$first->resume();
echo 'fibers='; var_dump($first->getReturn() === 'fallback' && $second->getReturn() === 'on'
    && count($committed) === 1 && $committed[0][0] === 'parent' && $committed[0][1] === 'other-subject');
echo 'fiber_metrics='; var_dump($metrics === [
    ['parent', 'on', 'STATIC', null, 'parent-allocation'],
    ['root', null, 'ERROR', 'GENERAL', null],
]);

// A provider failure keeps its prerequisite observation without an exposure.
$committed = [];
$ffeRecords = [];
$metrics = [];
$hook->onAfter = null;
$details = $client->getStringDetails('missing', 'fallback', $context);
echo 'graph_error='; var_dump($details->getValue() === 'fallback' && $committed === []
    && count($ffeRecords) === 2 && $ffeRecords[0][5] === 'FLAG_NOT_FOUND' && $ffeRecords[1][5] === 'GENERAL');
echo 'graph_error_metric='; var_dump($metrics === [['missing', null, 'ERROR', 'GENERAL', null]]);

// Preserve SDK error codes from hooks, including after a successful resolution.
$metrics = [];
$hook->onAfter = function () {
    throw new class extends RuntimeException implements OpenFeature\interfaces\provider\ThrowableWithResolutionError {
        public function getResolutionError(): OpenFeature\interfaces\provider\ResolutionError {
            return new OpenFeature\implementation\provider\ResolutionError(
                OpenFeature\interfaces\provider\ErrorCode::INVALID_CONTEXT()
            );
        }
    };
};
$details = $client->getStringDetails('root', 'fallback', $context);
echo 'typed_hook_error='; var_dump($details->getValue() === 'fallback'
    && $details->getError()->getResolutionErrorCode()->getValue() === 'INVALID_CONTEXT'
    && $metrics === [['root', null, 'ERROR', 'INVALID_CONTEXT', null]]);
?>
--EXPECT--
after_error=bool(true)
after_error_metric=bool(true)
retry=bool(true)
root_only_hook=bool(true)
success_metric=bool(true)
features_and_cache=bool(true)
before_error=bool(true)
before_error_metric=bool(true)
nested=bool(true)
nested_metrics=bool(true)
suspended=bool(true)
suspended_metric=bool(true)
fibers=bool(true)
fiber_metrics=bool(true)
graph_error=bool(true)
graph_error_metric=bool(true)
typed_hook_error=bool(true)
--CLEAN--
<?php @unlink(__DIR__ . '/dependent_exposures_final_outcome.debug.log'); ?>
