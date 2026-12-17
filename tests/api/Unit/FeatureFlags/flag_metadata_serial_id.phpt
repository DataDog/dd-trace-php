--TEST--
FFE flag metadata carries the selected split serial ID only when span enrichment is enabled
--ENV--
DD_METRICS_OTEL_ENABLED=false
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_EXPERIMENTAL_FLAGGING_PROVIDER_SPAN_ENRICHMENT_ENABLED=true
--FILE--
<?php
require __DIR__ . '/../../../Common/FeatureFlags/ffe_api_bootstrap.inc';

function ffe_serial_split($serialId)
{
    $split = array('variationKey' => 'blue', 'shards' => array());
    if ($serialId !== null) {
        $split['serialId'] = $serialId;
    }

    return $split;
}

function ffe_serial_flag($key, array $allocations)
{
    return array(
        'key' => $key, 'enabled' => true, 'variationType' => 'STRING',
        'variations' => array('blue' => array('key' => 'blue', 'value' => 'blue')),
        'allocations' => $allocations,
    );
}

function ffe_serial_allocation($key, $serialId, array $rules = array())
{
    return array('key' => $key, 'rules' => $rules, 'doLog' => false, 'splits' => array(ffe_serial_split($serialId)));
}

function show($label, $details)
{
    echo $label, ' metadata=', json_encode($details->getFlagMetadata()), "\n";
}

$vipRule = array('conditions' => array(array('attribute' => 'plan', 'operator' => 'ONE_OF', 'value' => array('vip'))));
$config = array(
    'createdAt' => '2026-05-22T00:00:00Z',
    'environment' => array('name' => 'test'),
    'flags' => array(
        'positive' => ffe_serial_flag('positive', array(ffe_serial_allocation('a-positive', 4242))),
        'zero' => ffe_serial_flag('zero', array(ffe_serial_allocation('a-zero', 0))),
        'missing' => ffe_serial_flag('missing', array(ffe_serial_allocation('a-missing', null))),
        'targeted' => ffe_serial_flag('targeted', array(
            ffe_serial_allocation('a-vip', 201, array($vipRule)),
            ffe_serial_allocation('a-standard', 200),
        )),
    ),
);
var_dump(\DDTrace\Testing\ffe_load_config(json_encode($config)));

$client = new \DDTrace\FeatureFlags\Client();
$context = array('targetingKey' => 'subject');

show('on positive', $client->getStringDetails('positive', 'fallback', $context));
show('on zero', $client->getStringDetails('zero', 'fallback', $context));
show('on missing', $client->getStringDetails('missing', 'fallback', $context));
show('on unknown', $client->getStringDetails('unknown', 'fallback', $context));
show('on vip', $client->getStringDetails('targeted', 'fallback', array('targetingKey' => 'subject', 'attributes' => array('plan' => 'vip'))));
show('on standard', $client->getStringDetails('targeted', 'fallback', array('targetingKey' => 'subject', 'attributes' => array('plan' => 'standard'))));

// Gate off: the serial ID stays in exposure data but is not added to flag metadata.
var_dump(ini_set('datadog.experimental_flagging_provider_span_enrichment_enabled', '0') !== false);
$off = $client->getStringDetails('positive', 'fallback', $context);
show('off positive', $off);
$exposure = $off->getExposureData();
echo 'off exposure serialId=', json_encode($exposure['serialId']), "\n";
?>
--EXPECT--
bool(true)
on positive metadata={"__dd_split_serial_id":4242}
on zero metadata={"__dd_split_serial_id":0}
on missing metadata=[]
on unknown metadata=[]
on vip metadata={"__dd_split_serial_id":201}
on standard metadata={"__dd_split_serial_id":200}
bool(true)
off positive metadata=[]
off exposure serialId=4242
