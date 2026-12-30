<?php

// Preloaded by preload_first_request_init.phpt. It drives entry points that
// stay live while the preload request runs disabled.

#[\DDTrace\Trace(name: "preloaded.traced")]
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

file_put_contents(__DIR__ . '/preload_first_request_init.state.php', '<?php return ' . var_export([
    'trace_enabled' => ini_get('datadog.trace.enabled'),
    'active_span' => \DDTrace\active_span() !== null,
    'traced' => $traced,
    'last_error' => error_get_last()['message'] ?? null,
    'api_class' => $apiClass,
], true) . ';');
