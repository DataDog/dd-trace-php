--TEST--
[profiling] Warn when disable_functions is set on PHP 8.4+
--DESCRIPTION--
On PHP 8.4+, disabling a frameless function via disable_functions leaves
dangling pointers in zend_flf_functions[] and will crash during FLF trampoline
installation. Emit a warning whenever disable_functions is non-empty.
--SKIPIF--
<?php
if (!(extension_loaded('datadog-profiling') || ini_get('datadog.profiling.enabled') !== false))
    echo "skip: test requires datadog-profiling", PHP_EOL;
if (PHP_VERSION_ID < 80400)
    echo "skip: frameless functions require PHP 8.4+", PHP_EOL;
if (!in_array(php_uname('m'), ['x86_64', 'amd64', 'aarch64', 'arm64'], true))
    echo "skip: FLF trampolines are only installed on x86_64 and aarch64", PHP_EOL;
?>
--INI--
datadog.profiling.enabled=1
datadog.profiling.log_level=warn
disable_functions=phpinfo
--FILE--
<?php
echo "Done.", PHP_EOL;
?>
--EXPECTF--
%a`disable_functions` is set. Disabling a PHP frameless function will crash due to an upstream PHP bug. If you experience a crash, please open an issue at https://github.com/DataDog/dd-trace-php/issues
%ADone.%a
