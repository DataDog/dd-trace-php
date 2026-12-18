--TEST--
Preloading runs the once-only init, and its teardown lets the first request redo it
--DESCRIPTION--
The preload request runs in the process that later serves requests or forks the workers (e.g. the FPM master).
Process tags are collected by the once-only init: from the preload request, they describe a script-less executable,
so the first request collects them again.
--SKIPIF--
<?php
if (!extension_loaded('Zend OPcache')) die('skip: Zend OPcache is required');
if (PHP_VERSION_ID < 70400) die('skip: opcache.preload needs PHP 7.4+');
if (PHP_OS_FAMILY === 'Windows') die('skip: opcache.preload is not supported on Windows');
if (!is_file(__DIR__ . '/../../../../src/api/Tag.php')) die('skip: needs the src/ tree of the build checkout');
?>
--ENV--
DD_EXPERIMENTAL_PROPAGATE_PROCESS_TAGS_ENABLED=1
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_LOG_LEVEL=warn,startup=off
--INI--
opcache.enable=1
opcache.enable_cli=1
opcache.preload={PWD}/preload_first_request_init.inc
datadog.trace.sources_path={PWD}/../../../../src
datadog.autoload_no_compile=1
--FILE--
<?php
// include, unlike file_get_contents, loads no integration
echo json_encode(include __DIR__ . '/preload_first_request_init.state.php'), "\n";
echo 'ffe config: ', json_encode(\DDTrace\ffe_has_config()), ' version ', \DDTrace\ffe_config_version(), "\n";

\DDTrace\trace_function('preload_first_request_hooked', function (\DDTrace\SpanData $span) {
    $span->name = 'main.hooked';
});
preload_first_request_hooked();
\DDTrace\start_span()->name = 'main.manual';
\DDTrace\close_span();

$payload = dd_trace_serialize_closed_spans();
$names = [];
foreach ($payload['chunks'] as $chunk) {
    foreach ($chunk['spans'] as $span) {
        $names[] = $span['name'];
    }
}
sort($names);
echo implode("\n", $names), "\n";
echo $payload['attributes']['_dd.tags.process'] ?? 'no process tags', "\n";
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/preload_first_request_init.state.php');
?>
--EXPECTF--
{"trace_enabled":true,"active_span":false,"traced":"preloaded.traced","last_error":"preloaded warning","api_class":true,"ffe_loaded":true}
ffe config: false version 0
main.hooked
main.manual
entrypoint.basedir:opcache,entrypoint.name:preload_first_request_init,entrypoint.type:script,entrypoint.workdir:%s,runtime.sapi:cli%S
