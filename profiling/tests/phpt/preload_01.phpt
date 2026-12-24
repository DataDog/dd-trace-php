--TEST--
[profiling] The first real request initializes profiling after preloading
--DESCRIPTION--
PHP-FPM can run the preload request in its master process. Workers need to
initialize profiler settings and start profiling after the fork. This CLI test
checks that both steps wait until after preloading.
--ENV--
USE_ZEND_ALLOC=0
--SKIPIF--
<?php
if (PHP_VERSION_ID < 70400)
    echo "skip: need preloading and therefore PHP >= 7.4.0", PHP_EOL;
if (!(extension_loaded('datadog-profiling') || ini_get('datadog.profiling.enabled') !== false))
    echo "skip: test requires datadog-profiling", PHP_EOL;
if (!extension_loaded('Zend OPcache'))
    echo "skip: test requires opcache", PHP_EOL;
?>
--INI--
datadog.profiling.enabled=yes
datadog.profiling.log_level=debug
opcache.enable_cli=1
opcache.preload={PWD}/preload_01_preload.php
opcache.preload_user=root
--FILE--
<?php
/*
 * this `usleep()` makes sure profiling will start and take a sample. This is because
 * we need to make sure that the "Started with an upload period ..." message
 * comes after the "preloading" output from the preloading script.
 */
usleep(11000);
echo "Done.", PHP_EOL;
?>
--EXPECTREGEX--
.*zend_post_startup_cb hasn't happened yet; not enabling profiler.
(.*\n)*preloading
(.*\n)*.*because the first request was received\.
(.*\n)*.*Started with an upload period of [0-9]+ seconds and approximate wall-time period of [0-9]+ milliseconds.
.*Done.*
