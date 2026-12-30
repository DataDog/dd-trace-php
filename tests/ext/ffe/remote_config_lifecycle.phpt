--TEST--
FFE Remote Config loads and removes UFC config
--SKIPIF--
<?php include __DIR__ . '/../includes/skipif_no_dev_env.inc'; ?>
--INI--
datadog.trace.log_file={PWD}/remote_config_lifecycle.log
datadog.trace.log_level=debug
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS=0.01
DD_EXPERIMENTAL_FLAGGING_PROVIDER_ENABLED=1
DD_TRACE_AGENT_TEST_SESSION_TOKEN=ffe/remote_config_lifecycle
--FILE--
<?php
require __DIR__ . "/../remote_config/remote_config.inc";
include __DIR__ . '/../includes/request_replayer.inc';
require __DIR__ . '/logging.inc';

function show($label, $value) {
    echo $label . '=' . json_encode($value, JSON_UNESCAPED_SLASHES) . "\n";
}

function put_ffe_config_file($json) {
    $path = "datadog/2/FFE_FLAGS/" . sha1($json) . "/config";
    put_rc_file($path, $json);
    return $path;
}

function wait_for_ffe_config($expected) {
    for ($i = 0; $i < 200; $i++) {
        if (\DDTrace\ffe_has_config() === $expected) {
            return true;
        }
        usleep(100000);
    }
    return false;
}

reset_request_replayer();
show('before', \DDTrace\ffe_has_config());

$config = <<<'JSON'
{
  "createdAt": "2024-01-01T00:00:00Z",
  "environment": {"name": "test"},
  "flags": {
    "string.flag": {
      "key": "string.flag",
      "enabled": true,
      "variationType": "STRING",
      "variations": {
        "blue": {"key": "blue", "value": "blue"}
      },
      "allocations": [{
        "key": "alloc-string",
        "rules": [],
        "splits": [{"variationKey": "blue", "serialId": 7, "shards": []}],
        "doLog": true
      }]
    }
  }
}
JSON;

$path = put_ffe_config_file($config);
\DDTrace\start_span();

show('loaded', wait_for_ffe_config(true));
show('has_config_after_add', \DDTrace\ffe_has_config());
const FFE_DEPENDENT_FLAG_VARIANT_KEY_V1 = 50;
$rr = new RequestReplayer();
$request = $rr->waitForRcRequest(function ($request) {
    return strpos($request['uri'], '/v0.7/config') !== false
        && isset(json_decode($request['body'], true)['client']['capabilities']);
});
$capabilities = json_decode($request['body'], true)['client']['capabilities'];
$bytes = is_array($capabilities) ? $capabilities : array_map('ord', str_split(base64_decode($capabilities)));
$bytes = array_reverse($bytes);
$byte = FFE_DEPENDENT_FLAG_VARIANT_KEY_V1 >> 3;
show('dependent_capability', isset($bytes[$byte])
    && (($bytes[$byte] >> (FFE_DEPENDENT_FLAG_VARIANT_KEY_V1 & 7)) & 1) === 1);
show('success', \DDTrace\ffe_evaluate('string.flag', 0, 'user-1', array()));

$version = \DDTrace\ffe_config_version();
del_rc_file($path);

show('removed', wait_for_ffe_config(false));
show('has_config_after_remove', \DDTrace\ffe_has_config());
show('version_increased', \DDTrace\ffe_config_version() > $version);
$path = put_ffe_config_file($config);
show('restored', wait_for_ffe_config(true));
$logs = read_log_snapshot(__DIR__ . '/remote_config_lifecycle.log');
$configId = sha1($config);
show('received_logged', strpos($logs, 'Feature Flags: remote_config configuration received (config_id=' . $configId . ')') !== false);
show('applied_logged', strpos($logs, 'Feature Flags: configuration applied successfully (1 flag(s): 1 usable, 0 disabled, 0 rejected; delivered env="test", requested env="') !== false);
show('removed_logged', strpos($logs, 'Feature Flags: remote_config configuration removed (config_id=' . $configId . ', version=') !== false);
show('unavailable_logged', strpos($logs, 'Feature Flags: readiness=unavailable; configuration removed') !== false);
show('recovered_logged', strpos($logs, 'Feature Flags: readiness=recovered; configuration applied') !== false);
?>
--CLEAN--
<?php
require __DIR__ . "/../remote_config/remote_config.inc";
reset_request_replayer();
@unlink(__DIR__ . '/remote_config_lifecycle.log');
?>
--EXPECT--
before=false
loaded=true
has_config_after_add=true
dependent_capability=true
success={"valueJson":"\"blue\"","variant":"blue","allocationKey":"alloc-string","reason":0,"errorCode":0,"doLog":true,"observeFullEvaluationData":false,"serialId":7,"features":[],"dependencyEvaluations":[],"providerState":[],"exposureCandidates":[],"errorMessage":null,"hasConfig":null,"configVersion":null}
removed=true
has_config_after_remove=false
version_increased=true
restored=true
received_logged=true
applied_logged=true
removed_logged=true
unavailable_logged=true
recovered_logged=true
