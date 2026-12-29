<?php

declare(strict_types=1);

/**
 * Stage 1 (Gate G1) Cost-Floor Benchmark Harness.
 *
 * Measures per-request cost across fresh PHP requests (so per-request OTel SDK
 * setup cost from opentelemetry-php#2153 is honestly captured, never amortized):
 *
 *   A         : Baseline (no ddtrace, no OTel SDK)
 *   B_NATIVE  : Native C engine (pure DDTrace API, no OTel SDK loaded)
 *   B_OTEL    : Native engine via OTel bridge (DD_TRACE_OTEL_ENABLED=1)
 *   B_OTEL_AA : A/A noise check on B_OTEL
 *   D0        : OTel-SDK engine (DD_TRACE_ENGINE=otel, SdkAutoloader, NoopSpanExporter)
 *   D0_LAZY   : OTel-SDK engine (DD_TRACE_ENGINE=otel, lazy Globals, NoopSpanExporter)
 *   F         : Stock OTel SDK only (no ddtrace.so, OTEL_PHP_AUTOLOAD_ENABLED=true)
 *
 * Workloads:
 *   light  (1 span   — welcome-page proxy, tests SDK setup cost floor)
 *   medium (10 spans — HTTP server + DB/cache/client child spans)
 *   heavy  (100 spans — 100-model Laravel / Symfony / WordPress proxy)
 *
 * Usage:
 *   php benchmark/otel-engine-stage1/run_cost_floor.php [--runs=10] [--requests=10]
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
    fwrite(STDERR, "Missing $otelAutoload — run Composer install for tests/OpenTelemetry first.\n");
    exit(1);
}

$workerScript = __DIR__ . '/worker_request.php';
$sourcesPath = $repoRoot . '/src';

$commonDdEnv = [
    'DD_TRACE_ENABLED' => '1',
    'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
    'DD_TRACE_CLI_ENABLED' => '1',
    'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
    'DD_TRACE_SIDECAR_TRACE_SENDER' => '0',
    'DD_TRACE_BGS_CONNECT_TIMEOUT' => '1',
    'DD_TRACE_BGS_TIMEOUT' => '1',
    'DD_TRACE_AGENT_URL' => 'http://127.0.0.1:1',
    'DD_TRACE_GIT_METADATA_ENABLED' => '0',
    'DD_PROFILING_ENABLED' => '0',
    'DD_APPSEC_ENABLED' => '0',
    'DD_REMOTE_CONFIG_ENABLED' => '0',
    'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '0',
];

$setups = [
    'A' => [
        'desc' => 'Baseline (no tracer, no OTel)',
        'no_ddtrace' => true,
        'env' => [],
        'mode' => 'baseline',
    ],
    'B_NATIVE' => [
        'desc' => 'Native C engine (DDTrace API, no OTel SDK)',
        'no_ddtrace' => false,
        'env' => array_merge($commonDdEnv, [
            'DD_TRACE_ENGINE' => 'native',
            'DD_TRACE_OTEL_ENABLED' => '0',
        ]),
        'mode' => 'dd_native',
    ],
    'B_OTEL' => [
        'desc' => 'Native engine + OTel bridge (DD_TRACE_OTEL_ENABLED=1)',
        'no_ddtrace' => false,
        'env' => array_merge($commonDdEnv, [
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
        'env' => array_merge($commonDdEnv, [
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
        'desc' => 'OTel engine D0 (SdkAutoloader + NoopExporter)',
        'no_ddtrace' => false,
        'env' => array_merge($commonDdEnv, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]),
        'mode' => 'otel_api_d0',
    ],
    'D0_LAZY' => [
        'desc' => 'OTel engine D0 (lazy Globals, no SdkAutoloader)',
        'no_ddtrace' => false,
        'env' => array_merge($commonDdEnv, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'false',
        ]),
        'mode' => 'otel_api_d0',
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
 * @return array{wall_ms: float, wall_p99_ms: float, cpu_ms: float, rss_kb: int, spans: int}
 */
function measureBatch(string $workerScript, string $otelAutoload, string $sourcesPath, array $setup, int $spanCount, int $requests): array
{
    $phpBin = PHP_BINARY;
    $cmd = [$phpBin, '-d', 'display_errors=stderr'];
    if ($setup['no_ddtrace']) {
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
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $out)), static fn ($l) => $l !== ''));
        $jsonLine = $lines !== [] ? $lines[count($lines) - 1] : '';
        $data = json_decode($jsonLine, true);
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
fflush(STDOUT);

$setupKeys = array_keys($setups);

foreach ($workloads as $wKey => $w) {
    echo "--- Workload: {$w['label']} (Gate G1 CPU budget: <= +{$w['budget_pct']}% vs B) ---\n";
    fflush(STDOUT);
    $results = [];
    foreach ($setupKeys as $sk) {
        $results[$sk] = ['cpu' => [], 'wall' => [], 'p99' => [], 'rss' => [], 'spans' => 0];
    }

    // Warmup 1 iteration
    foreach ($setupKeys as $sk) {
        measureBatch($workerScript, $otelAutoload, $sourcesPath, $setups[$sk], $w['spans'], 2);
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

    $bOtelCpu = summarizeRuns($results['B_OTEL']['cpu'])['median'];
    $bNativeCpu = summarizeRuns($results['B_NATIVE']['cpu'])['median'];
    $bOtelRss = summarizeRuns($results['B_OTEL']['rss'])['median'];

    printf(
        "%-10s | %10s | %17s | %10s | %11s | %9s | %8s | %5s\n",
        'Setup', 'CPU med ms', 'CPU 95% CI', 'vs B_OTEL', 'vs B_NATIVE', 'p99 ms', 'RSS KB', 'Spans'
    );
    echo str_repeat('-', 104) . "\n";

    foreach ($setupKeys as $sk) {
        $cpu = summarizeRuns($results[$sk]['cpu']);
        $p99 = summarizeRuns($results[$sk]['p99']);
        $rss = summarizeRuns($results[$sk]['rss']);
        $vsBOtel = $bOtelCpu > 0 ? (($cpu['median'] - $bOtelCpu) / $bOtelCpu) * 100.0 : 0.0;
        $vsBNative = $bNativeCpu > 0 ? (($cpu['median'] - $bNativeCpu) / $bNativeCpu) * 100.0 : 0.0;

        printf(
            "%-10s | %10.3f | [%6.3f, %6.3f] | %+9.2f%% | %+10.2f%% | %9.3f | %8.0f | %5d\n",
            $sk,
            $cpu['median'],
            $cpu['ci95_low'],
            $cpu['ci95_high'],
            $vsBOtel,
            $vsBNative,
            $p99['median'],
            $rss['median'],
            $results[$sk]['spans']
        );
    }

    $aaDelta = $bOtelCpu > 0 ? ((summarizeRuns($results['B_OTEL_AA']['cpu'])['median'] - $bOtelCpu) / $bOtelCpu) * 100.0 : 0.0;
    $d0VsBOtel = $bOtelCpu > 0 ? ((summarizeRuns($results['D0']['cpu'])['median'] - $bOtelCpu) / $bOtelCpu) * 100.0 : 0.0;
    $d0LazyVsBOtel = $bOtelCpu > 0 ? ((summarizeRuns($results['D0_LAZY']['cpu'])['median'] - $bOtelCpu) / $bOtelCpu) * 100.0 : 0.0;
    echo sprintf(
        "A/A noise (B_OTEL_AA vs B_OTEL): %+.2f%% | D0 vs B_OTEL: %+.2f%% (%s) | D0_LAZY vs B_OTEL: %+.2f%% (%s)\n\n",
        $aaDelta,
        $d0VsBOtel,
        $d0VsBOtel <= $w['budget_pct'] ? 'WITHIN BUDGET' : 'OVER BUDGET',
        $d0LazyVsBOtel,
        $d0LazyVsBOtel <= $w['budget_pct'] ? 'WITHIN BUDGET' : 'OVER BUDGET'
    );
    fflush(STDOUT);
}
