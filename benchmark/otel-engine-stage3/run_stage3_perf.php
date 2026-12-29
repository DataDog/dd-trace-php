<?php

declare(strict_types=1);

/**
 * Stage 3 (Gate G3) Performance Parity Harness.
 *
 * Compares full OTel-SDK engine setups D (APM-only with real DatadogExporter +
 * single-call C V1 encoding) and E (defaults) against native B_OTEL and B_NATIVE
 * across light (1 span), medium (10 spans), and heavy (100 spans) workloads,
 * using fresh PHP requests per sample so per-request SDK setup cost is measured
 * honestly.
 *
 * Usage:
 *   php benchmark/otel-engine-stage3/run_stage3_perf.php [--runs=10] [--requests=10]
 */

$runs = 10;
$requestsPerRun = 10;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--runs=')) {
        $runs = max(3, (int) substr($arg, 7));
    } elseif (str_starts_with($arg, '--requests=')) {
        $requestsPerRun = max(3, (int) substr($arg, 11));
    }
}

$repoRoot = realpath(__DIR__ . '/../..');
$otelAutoload = $repoRoot . '/tests/OpenTelemetry/vendor/autoload.php';
if (!is_file($otelAutoload)) {
    fwrite(STDERR, "Missing $otelAutoload\n");
    exit(1);
}

$workerScript = $repoRoot . '/benchmark/otel-engine-stage1/worker_request.php';
$sourcesPath = $repoRoot . '/src';

$apmOnlyEnv = [
    'DD_TRACE_ENABLED' => '1',
    'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
    'DD_TRACE_CLI_ENABLED' => '1',
    'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
    'DD_TRACE_SIDECAR_TRACE_SENDER' => '0',
    'DD_TRACE_BGS_CONNECT_TIMEOUT' => '1',
    'DD_TRACE_BGS_TIMEOUT' => '1',
    'DD_TRACE_AGENT_URL' => 'http://127.0.0.1:1',
    'DD_TRACE_GIT_METADATA_ENABLED' => '0',
    'DD_CODE_ORIGIN_FOR_SPANS_ENABLED' => '0',
    'DD_PROFILING_ENABLED' => '0',
    'DD_APPSEC_ENABLED' => '0',
    'DD_REMOTE_CONFIG_ENABLED' => '0',
    'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '0',
];

$defaultsEnv = array_merge($apmOnlyEnv, [
    'DD_CODE_ORIGIN_FOR_SPANS_ENABLED' => '1',
    'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '1',
]);

$setups = [
    'A' => [
        'desc' => 'Baseline (no ddtrace, no OTel)',
        'no_ddtrace' => true,
        'env' => [],
        'mode' => 'baseline',
    ],
    'B_NATIVE' => [
        'desc' => 'Native C engine (DDTrace API, APM only)',
        'no_ddtrace' => false,
        'env' => array_merge($apmOnlyEnv, ['DD_TRACE_ENGINE' => 'native', 'DD_TRACE_OTEL_ENABLED' => '0']),
        'mode' => 'dd_native',
    ],
    'B_OTEL' => [
        'desc' => 'Native engine + OTel bridge (APM only)',
        'no_ddtrace' => false,
        'env' => array_merge($apmOnlyEnv, [
            'DD_TRACE_ENGINE' => 'native',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]),
        'mode' => 'otel_api',
    ],
    'B_OTEL_AA' => [
        'desc' => 'A/A noise check on B_OTEL',
        'no_ddtrace' => false,
        'env' => array_merge($apmOnlyEnv, [
            'DD_TRACE_ENGINE' => 'native',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]),
        'mode' => 'otel_api',
    ],
    'C_OTEL' => [
        'desc' => 'Native engine + OTel bridge (defaults)',
        'no_ddtrace' => false,
        'env' => array_merge($defaultsEnv, [
            'DD_TRACE_ENGINE' => 'native',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]),
        'mode' => 'otel_api',
    ],
    'D0' => [
        'desc' => 'OTel engine D0 (NoopSpanExporter floor)',
        'no_ddtrace' => false,
        'env' => array_merge($apmOnlyEnv, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]),
        'mode' => 'otel_api_d0',
    ],
    'D' => [
        'desc' => 'OTel engine D (DatadogExporter + C V1, APM only)',
        'no_ddtrace' => false,
        'env' => array_merge($apmOnlyEnv, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]),
        'mode' => 'otel_api',
    ],
    'E' => [
        'desc' => 'OTel engine E (DatadogExporter + C V1, defaults)',
        'no_ddtrace' => false,
        'env' => array_merge($defaultsEnv, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]),
        'mode' => 'otel_api',
    ],
    'F' => [
        'desc' => 'Stock OTel SDK only (no ddtrace.so)',
        'no_ddtrace' => true,
        'env' => [
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ],
        'mode' => 'otel_api',
    ],
];

$workloads = [
    'light'  => ['spans' => 1,   'budget_pct' => 15.0, 'label' => 'Light (1 span, welcome-page proxy)'],
    'medium' => ['spans' => 10,  'budget_pct' => 10.0, 'label' => 'Medium (10 spans)'],
    'heavy'  => ['spans' => 100, 'budget_pct' => 10.0, 'label' => 'Heavy (100 spans, 100-model proxy)'],
];

function runSample(array $setup, int $spans, int $requests, string $workerScript, string $otelAutoload, string $sourcesPath): array
{
    $walls = [];
    $cpus = [];
    $rssMax = 0;
    $spansReported = 0;

    $cmd = [PHP_BINARY];
    if ($setup['no_ddtrace']) {
        $cmd[] = '-n';
    } else {
        $cmd[] = '-d';
        $cmd[] = 'datadog.trace.sources_path=' . $sourcesPath;
    }
    $cmd[] = $workerScript;
    $cmd[] = $otelAutoload;
    $cmd[] = $setup['mode'];
    $cmd[] = (string) $spans;

    $env = array_merge($_ENV, getenv(), $setup['env']);

    for ($r = 0; $r < $requests; $r++) {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('proc_open failed');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new RuntimeException("Worker exited $code: $stderr");
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $stdout)), static fn (string $l): bool => $l !== ''));
        $data = json_decode($lines[count($lines) - 1] ?? '', true);
        if (!is_array($data)) {
            throw new RuntimeException("Invalid JSON from worker: $stdout");
        }
        $walls[] = (float) $data['wall_ms'];
        $cpus[] = (float) $data['cpu_ms'];
        $rssMax = max($rssMax, (int) $data['rss_kb']);
        $spansReported = (int) $data['spans'];
    }

    sort($walls);
    $p99Idx = (int) min(count($walls) - 1, floor(0.99 * count($walls)));

    return [
        'wall_ms' => median($walls),
        'wall_p99_ms' => $walls[$p99Idx],
        'cpu_ms' => median($cpus),
        'rss_kb' => $rssMax,
        'spans' => $spansReported,
    ];
}

function median(array $vals): float
{
    sort($vals);
    $n = count($vals);
    $mid = intdiv($n, 2);
    return ($n % 2 === 1) ? (float) $vals[$mid] : ($vals[$mid - 1] + $vals[$mid]) / 2.0;
}

function pctDiff(float $cand, float $ref): float
{
    return $ref > 0.0 ? (($cand - $ref) / $ref) * 100.0 : 0.0;
}

echo sprintf(
    "Stage 3 (Gate G3) Performance Parity Benchmark — PHP %s (%s), runs=%d, req/run=%d\n\n",
    PHP_VERSION,
    php_uname('m'),
    $runs,
    $requestsPerRun,
);

$setupNames = array_keys($setups);
$allPassed = true;

foreach ($workloads as $wKey => $w) {
    echo "=== Workload: {$w['label']} (budget: CPU <= +{$w['budget_pct']}%, p99 <= +10%, RSS <= +20% vs B_OTEL) ===\n";
    $samples = array_fill_keys($setupNames, []);

    for ($run = 0; $run < $runs; $run++) {
        $order = $setupNames;
        // Interleave deterministically by rotating each run to eliminate thermal/drift bias
        $shift = $run % count($order);
        $order = array_merge(array_slice($order, $shift), array_slice($order, 0, $shift));
        foreach ($order as $name) {
            $samples[$name][] = runSample($setups[$name], $w['spans'], $requestsPerRun, $workerScript, $otelAutoload, $sourcesPath);
        }
    }

    $summary = [];
    foreach ($setupNames as $name) {
        $summary[$name] = [
            'cpu_ms' => median(array_column($samples[$name], 'cpu_ms')),
            'wall_ms' => median(array_column($samples[$name], 'wall_ms')),
            'wall_p99_ms' => median(array_column($samples[$name], 'wall_p99_ms')),
            'rss_kb' => (int) round(median(array_column($samples[$name], 'rss_kb'))),
            'spans' => $samples[$name][0]['spans'],
        ];
    }

    $bOtel = $summary['B_OTEL'];
    echo sprintf(
        "%-10s | %8s | %9s | %8s | %9s | %8s | %8s | %5s\n",
        'Setup',
        'CPU(ms)',
        'vs B_OTEL',
        'p50(ms)',
        'p99(ms)',
        'RSS(MB)',
        'vs B_OTEL',
        'Spans'
    );
    echo str_repeat('-', 84) . "\n";

    foreach ($setupNames as $name) {
        $s = $summary[$name];
        $cpuDelta = pctDiff($s['cpu_ms'], $bOtel['cpu_ms']);
        $rssDelta = pctDiff((float) $s['rss_kb'], (float) $bOtel['rss_kb']);
        echo sprintf(
            "%-10s | %8.3f | %+8.1f%% | %8.3f | %9.3f | %8.1f | %+7.1f%% | %5d\n",
            $name,
            $s['cpu_ms'],
            $cpuDelta,
            $s['wall_ms'],
            $s['wall_p99_ms'],
            $s['rss_kb'] / 1024.0,
            $rssDelta,
            $s['spans']
        );
    }

    $aaNoise = abs(pctDiff($summary['B_OTEL_AA']['cpu_ms'], $bOtel['cpu_ms']));
    $dCpu = pctDiff($summary['D']['cpu_ms'], $bOtel['cpu_ms']);
    $dP99 = pctDiff($summary['D']['wall_p99_ms'], $bOtel['wall_p99_ms']);
    $dRss = pctDiff((float) $summary['D']['rss_kb'], (float) $bOtel['rss_kb']);
    $eCpu = pctDiff($summary['E']['cpu_ms'], $summary['C_OTEL']['cpu_ms']);

    $pass = ($dCpu <= $w['budget_pct'] && $dP99 <= 10.0 && $dRss <= 20.0);
    if (!$pass) {
        $allPassed = false;
    }

    echo sprintf(
        "\nGate G3 [%s]: A/A noise=%.1f%% | D vs B_OTEL: CPU %+.1f%%, p99 %+.1f%%, RSS %+.1f%% | E vs C_OTEL: CPU %+.1f%% => %s\n\n",
        $wKey,
        $aaNoise,
        $dCpu,
        $dP99,
        $dRss,
        $eCpu,
        $pass ? 'PASS' : 'OVER BUDGET'
    );
}

exit($allPassed ? 0 : 1);
