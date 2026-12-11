<?php

// Preloaded by preload_first_request_init.phpt. It drives the tracer's entry
// points in the preload request, before its teardown.

function preload_first_request_traced()
{
    return \DDTrace\active_span() ? \DDTrace\active_span()->name : 'none';
}

// Not empty: OPcache optimizes calls to empty preloaded functions away
function preload_first_request_hooked()
{
    static $calls = 0;
    return ++$calls;
}

\DDTrace\trace_function('preload_first_request_hooked', function (\DDTrace\SpanData $span) {
    $span->name = 'preloaded.hooked';
});
// Not #[\DDTrace\Trace]: attributes of preloaded functions are hooked from the first request after preloading
\DDTrace\trace_function('preload_first_request_traced', ['prehook' => function (\DDTrace\SpanData $span) {
    $span->name = 'preloaded.traced';
}]);
preload_first_request_hooked();
$traced = preload_first_request_traced();
// A bundled API class: PHP 7 installs ddtrace's autoloader per request
$apiClass = class_exists('DDTrace\Tag');

\DDTrace\root_span();
\DDTrace\add_global_tag('preloaded', 'yes');
\DDTrace\logs_correlation_trace_id();
\DDTrace\generate_distributed_tracing_headers();

try {
    throw new \Exception('preloaded exception');
} catch (\Exception $e) {
}
@trigger_error('preloaded warning', E_USER_WARNING);
\DDTrace\flush();
// Feature flag configurations are per process: the workers get their own
$ffeLoaded = \DDTrace\Testing\ffe_load_config('{"createdAt":"2024-01-01T00:00:00Z","environment":{"name":"test"},"flags":{}}');

file_put_contents(__DIR__ . '/preload_first_request_init.state.php', '<?php return ' . var_export([
    'trace_enabled' => \dd_trace_env_config('DD_TRACE_ENABLED'),
    'active_span' => \DDTrace\active_span() !== null,
    'traced' => $traced,
    'last_error' => error_get_last()['message'] ?? null,
    'api_class' => $apiClass,
    'ffe_loaded' => $ffeLoaded,
], true) . ';');
