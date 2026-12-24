--TEST--
AppSec is disabled in preload and enabled in the first real request
--DESCRIPTION--
The preload request runs with tracing disabled. AppSec must not decide its state there: it latches it once per process.
Needs OPcache, so it only runs where OPcache is built in (PHP 8.5+): the appsec test runner loads no opcache.so.
--SKIPIF--
<?php
if (!extension_loaded('Zend OPcache')) die('skip: Zend OPcache is required');
if (PHP_VERSION_ID < 70400) die('skip: opcache.preload needs PHP 7.4+');
?>
--INI--
opcache.enable=1
opcache.enable_cli=1
opcache.preload={PWD}/inc/preload_appsec_enabled.php
datadog.appsec.testing=0
datadog.appsec.enabled=1
datadog.appsec.cli_start_on_rinit=0
--FILE--
<?php
var_dump(function_exists('preload_appsec_enabled_preloaded'));
echo file_get_contents(__DIR__ . '/inc/preload_appsec_enabled.state'), "\n";
var_dump(\datadog\appsec\is_enabled());
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/inc/preload_appsec_enabled.state');
?>
--EXPECT--
bool(true)
false
bool(true)
