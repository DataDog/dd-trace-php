--TEST--
'context_header_style.*' and 'trace_segments_created' internal metrics
--SKIPIF--
<?php
if (getenv('PHP_PEAR_RUNTESTS') === '1') die("skip: pecl run-tests does not support {PWD}");
if (PHP_OS === "WINNT" && PHP_VERSION_ID < 70400) die("skip: Windows on PHP 7.2 and 7.3 have permission issues with synchronous access to telemetry");
if (getenv('USE_ZEND_ALLOC') === '0' && !getenv("SKIP_ASAN")) die('skip timing sensitive test - valgrind is too slow');
require __DIR__ . '/../includes/clear_skipif_telemetry.inc'
?>
--ENV--
DD_INSTRUMENTATION_TELEMETRY_ENABLED=1
DD_TRACE_PROPAGATION_STYLE=datadog,tracecontext
DD_TRACE_AGENT_TIMEOUT=200
DD_TRACE_RETRY_INTERVAL=1
HTTP_X_DATADOG_TRACE_ID=1234
HTTP_X_DATADOG_PARENT_ID=1
HTTP_TRACEPARENT=00-0000000000000000000000000000002b-0000000000000001-01
--INI--
datadog.trace.agent_url="file://{PWD}/metrics-context_extraction-telemetry.out"
zend.assertions=1
--FILE--
<?php

require __DIR__ . '/../includes/telemetry_file.inc';

// The request headers (see --ENV--) carry datadog trace id 1234 and a different tracecontext trace id:
// datadog extracted, tracecontext extracted and mismatch, and the root span continues the extracted trace.

// No headers at all: both styles missing
\DDTrace\consume_distributed_tracing_headers([]);
// Present but invalid: both styles malformed
\DDTrace\consume_distributed_tracing_headers(["x-datadog-trace-id" => "abc", "traceparent" => "garbage"]);
// Same trace id in both styles: both extracted
\DDTrace\consume_distributed_tracing_headers([
    "x-datadog-trace-id" => "42",
    "traceparent" => "00-0000000000000000000000000000002a-000000000000002a-01",
]);
// Different trace ids: datadog extracted, tracecontext extracted and mismatch
\DDTrace\consume_distributed_tracing_headers([
    "x-datadog-trace-id" => "42",
    "traceparent" => "00-0000000000000000000000000000002b-000000000000002a-01",
]);

// A local root without a distributed parent
\DDTrace\start_trace_span();
\DDTrace\close_span();

dd_trace_internal_fn("finalize_telemetry");

for ($i = 0; $i < 300; ++$i) {
    ("us" . "leep")(100000);
    foreach (read_telemetry_file(__DIR__ . '/metrics-context_extraction-telemetry.out') as $json) {
        if (($json["application"]["language_version"] ?? "") == "SIDECAR") {
            continue;
        }
        if ($json["request_type"] == "generate-metrics") {
            $lines = [];
            foreach ($json['payload']['series'] as $serie) {
                if (strpos($serie['metric'], 'context_header_style.') !== 0 && $serie['metric'] !== 'trace_segments_created') {
                    continue;
                }
                $tag = $serie['tags'][0];
                if ($tag === 'header_style:baggage') {
                    continue;
                }
                $lines[] = "{$serie['namespace']} {$serie['type']} {$serie['metric']} $tag = " . (int)$serie['points'][0][1];
            }
            sort($lines);
            echo implode("\n", $lines), "\n";
            break 2;
        }
    }
}
if ($i == 300) {
    var_dump(file(__DIR__ . '/metrics-context_extraction-telemetry.out'));
}

?>
--EXPECT--
tracers count context_header_style.extracted header_style:datadog = 3
tracers count context_header_style.extracted header_style:tracecontext = 3
tracers count context_header_style.malformed header_style:datadog = 1
tracers count context_header_style.malformed header_style:tracecontext = 1
tracers count context_header_style.mismatch header_style:tracecontext = 2
tracers count context_header_style.missing header_style:datadog = 1
tracers count context_header_style.missing header_style:tracecontext = 1
tracers count trace_segments_created new_continued:continued = 1
tracers count trace_segments_created new_continued:new = 1
--CLEAN--
<?php

@unlink(__DIR__ . '/metrics-context_extraction-telemetry.out');
