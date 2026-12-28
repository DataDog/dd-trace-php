<?php

declare(strict_types=1);

/**
 * Stage 1 (Gate G1) Cost-Floor Benchmark Harness.
 *
 * Measures per-request cost across fresh PHP requests (so per-request OTel SDK
 * setup cost from opentelemetry-php#2153 is honestly captured, never amortized):
 *
 *   A        : Baseline (no ddtrace, no OTel SDK)
 *   B        : Native APM engine (DD_TRACE_OTEL_ENABLED=1, DD_TRACE_ENGINE=native)
 *   B_AA     : Native APM A/A noise check (B vs B)
 *   D0       : OTel-SDK engine (DD_TRACE_ENGINE=otel, NoopSpanExporter, SdkAutoloader)
 *   D0_LAZY  : OTel-SDK engine (DD_TRACE_ENGINE=otel, NoopSpanExporter, Globals lazy)
 *   F        : Stock OTel SDK (no ddtrace.so, OTEL_PHP_AUTOLOAD_ENABLED=true, OTEL_TRACES_EXPORTER=none)
 *
 * Workloads:
 *   light  (1 span  — simulates unsampled/minimal Laravel welcome page)
 *   medium (10 spans — HTTP server + DB/cache/client child spans)
 *   heavy  (100 spans — simulates Laravel 100-model page / WordPress / Symfony)
 *
 * Usage:
 *   php benchmark/otel-engine-stage1/run_cost_floor.php [--runs=10] [--requests=50]
 */

$runs = 10;
$requestsPerRun = 50;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--runs=')) {
        $runs = max(3, (int) substr($arg, 7));
    } elseif (str_starts_with($arg, '--requests=')) {
        $requestsPerRun = max(5, (int) substr($arg, 11));
    }
}

$repoRoot = realpath(__DIR__ . '/../..');
$otelAutoload = $repoRoot . '/tests/OpenTelemetry/vendor/autoload.php';
if (!is_file($otelAutoload)) {
    fwrite(STDERR, "Missing $otelAutoload — run Composer install for tests/OpenTelemetry first.\n");
    exit(1);
}

$workerScript = __DIR__ . '/worker_request.php';
$sourcesPath = $repoRoot . '/src';

$setups = [
    'A' => [
        'desc' => 'Baseline (no tracer, no OTel)',
        'no_ddtrace' => true,
        'env' => [],
        'mode' => 'baseline',
    ],
    'B' => [
        'desc' => 'Native APM (DD_TRACE_OTEL_ENABLED=1)',
        'no_ddtrace' => false,
        'env' => [
            'DD_TRACE_ENGINE' => 'native',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_PROFILING_ENABLED' => '0',
            'DD_APPSEC_ENABLED' => '0',
            'DD_REMOTE_CONFIG_ENABLED' => '0',
            'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '0',
            'DD_TRACE_CLI_ENABLED' => '1',
            'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
            'DD_TRACE_SEND_TRACES' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ],
        'mode' => 'otel_api',
    ],
    'B_AA' => [
        'desc' => 'Native APM A/A reference',
        'no_ddtrace' => false,
        'env' => [
            'DD_TRACE_ENGINE' => 'native',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_PROFILING_ENABLED' => '0',
            'DD_APPSEC_ENABLED' => '0',
            'DD_REMOTE_CONFIG_ENABLED' => '0',
            'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '0',
            'DD_TRACE_CLI_ENABLED' => '1',
            'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
            'DD_TRACE_SEND_TRACES' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ],
        'mode' => 'otel_api',
    ],
    'D0' => [
        'desc' => 'OTel engine D0 (SdkAutoloader + NoopExporter)',
        'no_ddtrace' => false,
        'env' => [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '0',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_PROFILING_ENABLED' => '0',
            'DD_APPSEC_ENABLED' => '0',
            'DD_REMOTE_CONFIG_ENABLED' => '0',
            'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '0',
            'DD_TRACE_CLI_ENABLED' => '1',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ],
        'mode' => 'otel_api',
    ],
    'D0_LAZY' => [
        'desc' => 'OTel engine D0 (no SdkAutoloader, lazy Globals)',
        'no_ddtrace' => false,
        'env' => [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '0',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_PROFILING_ENABLED' => '0',
            'DD_APPSEC_ENABLED' => '0',
            'DD_REMOTE_CONFIG_ENABLED' => '0',
            'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '0',
            'DD_TRACE_CLI_ENABLED' => '1',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'false',
        ],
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

/**
 * @param array<string, mixed> $setup
 * @return array{wall_ms: float, cpu_ms: float, rss_kb: int, spans: int}
 */
function measureBatch(string $workerScript, string $otelAutoload, string $sourcesPath, array $setup, int $spanCount, int $requests): array
{
    $phpBin = PHP_BINARY;
    $cmd = [$phpBin];
    if ($setup['no_ddtrace']) {
        // Run without ddtrace.so by scanning no extra INI dirs
        $cmd[] = '-n';
    } else {
        $cmd[] = '-d';
        $cmd[] = 'datadog.trace.sources_path=' . $sourcesPath;
    }
    $cmd[] = $workerScript;
    $cmd[] = $otelAutoload;
    $cmd[] = $setup['mode'];
    $cmd[] = (string) $spanCount;

    $baseEnv = array_merge($_ENV, getenv());
    // Strip inherited DD_/OTEL_ vars so every setup is clean
    foreach (array_keys($baseEnv) as $k) {
        if (str_starts_with($k, 'DD_') || str_starts_with($k, 'OTEL_')) {
            unset($baseEnv[$k]);
        }
    }
    $env = array_merge($baseEnv, $setup['env']);

    $wallSamples = [];
    $cpuSamples = [];
    $rssMax = 0;
    $spansTotal = 0;

    for ($i = 0; $i < $requests; $i++) {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('Failed to spawn PHP worker');
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new RuntimeException("Worker exited $code: $err (stdout: $out)");
        }
        $data = json_decode(trim((string) $out), true);
        if (!is_array($data)) {
            throw new RuntimeException("Invalid JSON from worker: $out (stderr: $err)");
        }
        $wallSamples[] = (float) $data['wall_ms'];
        $cpuSamples[] = (float) $data['cpu_ms'];
        $rssMax = max($rssMax, (int) $data['rss_kb']);
        $spansTotal += (int) $data['spans'];
    }

    sort($wallSamples);
    sort($cpuSamples);

    return [
        'wall_ms' => median($wallSamples),
        'wall_p99_ms' => percentile($wallSamples, 99),
        'cpu_ms' => median($cpuSamples),
        'rss_kb' => $rssMax,
        'spans' => (int) round($spansTotal / $requests),
    ];
}

/** @param list<float> $sorted */
function median(array $sorted): float
{
    $n = count($sorted);
    if ($n === 0) {
        return 0.0;
    }
    $mid = intdiv($n, 2);
    return ($n % 2 === 1) ? $sorted[$mid] : ($sorted[$mid - 1] + $sorted[$mid]) / 2.0;
}

/** @param list<float> $sorted */
function percentile(array $sorted, float $p): float
{
    $n = count($sorted);
    if ($n === 0) {
        return 0.0;
    }
    $idx = (int) min($n - 1, max(0, ceil(($p / 100.0) * $n) - 1));
    return $sorted[$idx];
}

/**
 * @param list<float> $values
 * @return array{median: float, ci95_low: float, ci95_high: float}
 */
function summarizeRuns(array $values): array
{
    sort($values);
    $n = count($values);
    $med = median($values);
    $mean = array_sum($values) / $n;
    $var = 0.0;
    foreach ($values as $v) {
        $var += ($v - $mean) ** 2;
    }
    $sd = $n > 1 ? sqrt($var / ($n - 1)) : 0.0;
    $half = 1.96 * ($sd / sqrt($n));
    return [
        'median' => $med,
        'ci95_low' => $mean - $half,
        'ci95_high' => $mean + $half,
    ];
}

echo "=== Stage 1 (Gate G1) Cost-Floor Benchmark ===\n";
echo sprintf("PHP %s | runs=%d (interleaved) | requests/run=%d\n\n", PHP_VERSION, $runs, $requestsPerRun);

$setupKeys = array_keys($setups);

foreach ($workloads as $wKey => $w) {
    echo "--- Workload: {$w['label']} (Gate G1 CPU budget: <= +{$w['budget_pct']}% vs B) ---\n";
    $results = [];
    foreach ($setupKeys as $sk) {
        $results[$sk] = ['cpu' => [], 'wall' => [], 'p99' => [], 'rss' => [], 'spans' => 0];
    }

    // Warmup 1 iteration
    foreach ($setupKeys as $sk) {
        measureBatch($workerScript, $otelAutoload, $sourcesPath, $setups[$sk], $w['spans'], 3);
    }

    // Interleaved runs
    for ($r = 0; $r < $runs; $r++) {
        $order = $setupKeys;
        if ($r % 2 === 1) {
            $order = array_reverse($order);
        }
        foreach ($order as $sk) {
            $m = measureBatch($workerScript, $otelAutoload, $sourcesPath, $setups[$sk], $w['spans'], $requestsPerRun);
            $results[$sk]['cpu'][] = $m['cpu_ms'];
            $results[$sk]['wall'][] = $m['wall_ms'];
            $results[$sk]['p99'][] = $m['wall_p99_ms'];
            $results[$sk]['rss'][] = (float) $m['rss_kb'];
            $results[$sk]['spans'] = $m['spans'];
        }
    }

    $bCpu = summarizeRuns($results['B']['cpu'])['median'];
    $bP99 = summarizeRuns($results['B']['p99'])['median'];
    $bRss = summarizeRuns($results['B']['rss'])['median'];

    printf(
        "%-9s | %10s | %17s | %8s | %9s | %8s | %8s | %5s\n",
        'Setup', 'CPU med ms', 'CPU 95% CI', 'vs B %', 'p99 ms', 'RSS KB', 'RSS vs B', 'Spans'
    );
    echo str_repeat('-', 96) . "\n";

    foreach ($setupKeys as $sk) {
        $cpu = summarizeRuns($results[$sk]['cpu']);
        $p99 = summarizeRuns($results[$sk]['p99']);
        $rss = summarizeRuns($results[$sk]['rss']);
        $cpuDelta = $bCpu > 0 ? (($cpu['median'] - $bCpu) / $bCpu) * 100.0 : 0.0;
        $rssDelta = $bRss > 0 ? (($rss['median'] - $bRss) / $bRss) * 100.0 : 0.0;

        printf(
            "%-9s | %10.3f | [%6.3f, %6.3f] | %+7.2f%% | %9.3f | %8.0f | %+7.1f%% | %5d\n",
            $sk,
            $cpu['median'],
            $cpu['ci95_low'],
            $cpu['ci95_high'],
            $cpuDelta,
            $p99['median'],
            $rss['median'],
            $rssDelta,
            $results[$sk]['spans']
        );
    }

    $d0Delta = $bCpu > 0 ? ((summarizeRuns($results['D0']['cpu'])['median'] - $bCpu) / $bCpu) * 100.0 : 0.0;
    $d0LazyDelta = $bCpu > 0 ? ((summarizeRuns($results['D0_LAZY']['cpu'])['median'] - $bCpu) / $bCpu) * 100.0 : 0.0;
    $aaDelta = $bCpu > 0 ? ((summarizeRuns($results['B_AA']['cpu'])['median'] - $bCpu) / $bCpu) * 100.0 : 0.0;
    echo sprintf(
        "A/A noise (B_AA vs B): %+.2f%% | D0 vs B: %+.2f%% (%s) | D0_LAZY vs B: %+.2f%% (%s)\n\n",
        $aaDelta,
        $d0Delta,
        $d0Delta <= $w['budget_pct'] ? 'WITHIN BUDGET' : 'OVER BUDGET',
        $d0LazyDelta,
        $d0LazyDelta <= $w['budget_pct'] ? 'WITHIN BUDGET' : 'OVER BUDGET'
    );
}
