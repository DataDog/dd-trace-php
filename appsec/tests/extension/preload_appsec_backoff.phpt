--TEST--
The helper connection backoff of the preload request does not reach the first request
--DESCRIPTION--
The backoff is shared with the forked workers. A failed connection in the preload request must not delay theirs.
Needs OPcache, so it only runs where OPcache is built in (PHP 8.5+): the appsec test runner loads no opcache.so.
--SKIPIF--
<?php
if (!extension_loaded('Zend OPcache')) die('skip: Zend OPcache is required');
if (PHP_VERSION_ID < 70400) die('skip: opcache.preload needs PHP 7.4+');
?>
--INI--
opcache.enable=1
opcache.enable_cli=1
opcache.preload={PWD}/inc/preload_appsec_backoff.php
datadog.appsec.enabled=1
--FILE--
<?php
use function datadog\appsec\testing\{backoff_status,is_connected_to_helper};

var_dump(function_exists('preload_appsec_backoff_preloaded'));
echo 'preload failed_count: ', file_get_contents(__DIR__ . '/inc/preload_appsec_backoff.state'), "\n";
echo 'failed_count: ', backoff_status()['failed_count'], "\n";
var_dump(is_connected_to_helper());
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/inc/preload_appsec_backoff.state');
?>
--EXPECTF--
Warning: PHP Startup: [ddappsec] Error in message exchange for command client_init: dd_helper_fatal in %s on line %d

Warning: PHP Startup: [ddappsec] Initial exchange with helper failed; abandoning the connection in %s on line %d
bool(true)
preload failed_count: 1
failed_count: 0
bool(false)
