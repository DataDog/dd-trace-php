--TEST--
Unsetting the mock helper reaps it before the script goes on
--INI--
datadog.appsec.log_file=/tmp/php_appsec_test.log
--FILE--
<?php
include __DIR__ . '/inc/mock_helper.php';

use function datadog\appsec\testing\{rinit, close_helper_connection};

// Tests that start one helper per scenario rely on unset() running kill(), so
// the next helper never starts while the previous one still holds port 18126.
class ReapTrackingHelper extends Helper {
    function __destruct() {
        parent::__destruct();
        echo "helper reaped\n";
    }
}

$helper = ReapTrackingHelper::createInitedRun([
    response_list(response_config_features(true)),
    response_list(response_request_init([[['ok', []]]])),
]);
rinit();
close_helper_connection();
$helper->finished_with_commands();
unset($helper);
echo "helper unset\n";
?>
--EXPECT--
helper reaped
helper unset
