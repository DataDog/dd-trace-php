<?php

declare(strict_types=1);

/**
 * Release PHP-FPM + OPcache Benchmark Harness (Gate G1 & Gate G3 vs B_NATIVE).
 *
 * Starts a real single-worker PHP-FPM pool (pm=static, pm.max_children=1) with
 * OPcache enabled per setup, warms OPcache, then sends N FastCGI requests over a
 * Unix domain socket while measuring:
 *   - True FPM worker CPU time via /proc/<worker_pid>/stat (utime + stime,
 *     capturing RINIT + app + SDK + RSHUTDOWN serialization/flush!)
 *   - End-to-end p50 & p99 FastCGI request latency
 *   - Worker VmRSS from /proc/<worker_pid>/status
 *
 * Compares A, B_NATIVE, B_NATIVE_AA, B_OTEL, D0, D, and F against B_NATIVE
 * (the protocol's real reference B!) and B_OTEL.
 *
 * Usage:
 *   php benchmark/otel-engine-stage3/run_fpm_opcache_perf.php \
 *       [--fpm=/opt/php/nts/sbin/php-fpm] [--ddtrace=/tmp/ddtrace-nts.so] \
 *       [--runs=5] [--requests=200]
 */

$fpmBin = '/opt/php/nts/sbin/php-fpm';
$ddtraceSo = '';
$runs = 5;
$requestsPerRun = 200;

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--fpm=')) {
        $fpmBin = substr($arg, 6);
    } elseif (str_starts_with($arg, '--ddtrace=')) {
        $ddtraceSo = substr($arg, 10);
    } elseif (str_starts_with($arg, '--runs=')) {
        $runs = max(3, (int) substr($arg, 7));
    } elseif (str_starts_with($arg, '--requests=')) {
        $requestsPerRun = max(20, (int) substr($arg, 11));
    }
}

$benchRoot = realpath(__DIR__ . '/../..');
$endpoint = __DIR__ . '/fpm_endpoint.php';
$otelAutoload = $benchRoot . '/tests/OpenTelemetry/vendor/autoload.php';
$sourcesPath = $benchRoot . '/src';

if (!is_executable($fpmBin)) {
    fwrite(STDERR, "Missing php-fpm binary: $fpmBin\n");
    exit(1);
}
if (!is_file($otelAutoload)) {
    fwrite(STDERR, "Missing $otelAutoload\n");
    exit(1);
}

$clkTck = (int) trim((string) shell_exec('getconf CLK_TCK')) ?: 100;

// FastCGI v1 minimal client over Unix socket
function fcgiRecord(int $type, int $reqId, string $content): string
{
    $len = strlen($content);
    $pad = (8 - ($len % 8)) % 8;
    return pack('CCnnCC', 1, $type, $reqId, $len, $pad, 0) . $content . str_repeat("\0", $pad);
}

function fcgiParam(string $name, string $value): string
{
    $nl = strlen($name);
    $vl = strlen($value);
    $out = ($nl < 128 ? chr($nl) : pack('N', $nl | 0x80000000));
    $out .= ($vl < 128 ? chr($vl) : pack('N', $vl | 0x80000000));
    return $out . $name . $value;
}

function fcgiRequest(string $sockPath, array $params): array
{
    $t0 = hrtime(true);
    $fp = @stream_socket_client('unix://' . $sockPath, $errno, $errstr, 5.0);
    if (!$fp) {
        throw new RuntimeException("FastCGI connect failed ($sockPath): $errstr ($errno)");
    }
    stream_set_timeout($fp, 15);

    $reqId = 1;
    $paramBuf = '';
    foreach ($params as $k => $v) {
        $paramBuf .= fcgiParam((string) $k, (string) $v);
    }

    $packet = fcgiRecord(1, $reqId, pack('nC6', 1, 0, 0, 0, 0, 0, 0)) // FCGI_BEGIN_REQUEST (RESPONDER)
        . fcgiRecord(4, $reqId, $paramBuf)                         // FCGI_PARAMS
        . fcgiRecord(4, $reqId, '')                                // end params
        . fcgiRecord(5, $reqId, '');                               // empty stdin

    fwrite($fp, $packet);

    $stdout = '';
    $stderr = '';
    while (!feof($fp)) {
        $hdr = '';
        while (strlen($hdr) < 8) {
            $chunk = fread($fp, 8 - strlen($hdr));
            if ($chunk === '' || $chunk === false) {
                break 2;
            }
            $hdr .= $chunk;
        }
        $u = unpack('Cver/Ctype/nreqId/nlen/Cpad/Cres', $hdr);
        $body = '';
        $rem = $u['len'] + $u['pad'];
        while ($rem > 0) {
            $chunk = fread($fp, $rem);
            if ($chunk === '' || $chunk === false) {
                break;
            }
            $body .= $chunk;
            $rem -= strlen($chunk);
        }
        $payload = substr($body, 0, $u['len']);
        if ($u['type'] === 6) { // FCGI_STDOUT
            $stdout .= $payload;
        } elseif ($u['type'] === 7) { // FCGI_STDERR
            $stderr .= $payload;
        } elseif ($u['type'] === 3) { // FCGI_END_REQUEST
            break;
        }
    }
    fclose($fp);
    $wallMs = (hrtime(true) - $t0) / 1e6;

    $sep = strpos($stdout, "\r\n\r\n");
    $json = $sep !== false ? substr($stdout, $sep + 4) : $stdout;
    $data = json_decode($json, true);
    if (!is_array($data)) {
        throw new RuntimeException("Bad FCGI JSON response: stdout=" . substr($stdout, 0, 300) . " stderr=" . substr($stderr, 0, 300));
    }
    $data['wall_ms'] = $wallMs;
    return $data;
}

function readProcCpuTicks(int $pid): int
{
    $stat = @file_get_contents("/proc/$pid/stat");
    if ($stat === false) {
        return 0;
    }
    $rparen = strrpos($stat, ')');
    if ($rparen === false) {
        return 0;
    }
    $fields = preg_split('/\s+/', trim(substr($stat, $rparen + 2)));
    // After ')': index 0 is state (field 3), so utime (field 14) is index 11, stime (field 15) is index 12
    return ((int) ($fields[11] ?? 0)) + ((int) ($fields[12] ?? 0));
}

function readProcRssKb(int $pid): int
{
    $status = @file_get_contents("/proc/$pid/status");
    if ($status !== false && preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $m)) {
        return (int) $m[1];
    }
    return 0;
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

// Start a lightweight localhost HTTP sink so B_NATIVE, B_OTEL, and D all perform
// real non-failing trace export (200 OK) without artificial TCP connect failures.
$sinkServer = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$sinkAddr = stream_socket_get_name($sinkServer, false);
[, $sinkPort] = explode(':', $sinkAddr);
fclose($sinkServer);

$sinkScript = <<<'PHP'
<?php
$port = (int) $argv[1];
$srv = stream_socket_server("tcp://127.0.0.1:$port", $e, $s);
if (!$srv) exit(1);
while ($conn = @stream_socket_accept($srv, 60)) {
    stream_set_timeout($conn, 1);
    $hdr = '';
    while (!feof($conn) && !str_contains($hdr, "\r\n\r\n")) {
        $c = fread($conn, 4096);
        if ($c === '' || $c === false) break;
        $hdr .= $c;
    }
    $cl = 0;
    if (preg_match('/Content-Length:\s*(\d+)/i', $hdr, $m)) {
        $cl = (int) $m[1];
    }
    $sep = strpos($hdr, "\r\n\r\n");
    $have = $sep !== false ? strlen($hdr) - ($sep + 4) : 0;
    while ($have < $cl && !feof($conn)) {
        $c = fread($conn, min(65536, $cl - $have));
        if ($c === '' || $c === false) break;
        $have += strlen($c);
    }
    $resp = '{"rate_by_service":{"service:,env:":1.0}}';
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($resp) . "\r\nConnection: close\r\n\r\n" . $resp);
    fclose($conn);
}
PHP;
$sinkFile = sys_get_temp_dir() . '/fpm_bench_sink_' . getmypid() . '.php';
file_put_contents($sinkFile, $sinkScript);
$sinkProc = proc_open([PHP_BINARY, $sinkFile, $sinkPort], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $sinkPipes);
usleep(150000);

$apmOnlyEnv = [
    'DD_TRACE_ENABLED' => '1',
    'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
    'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
    'DD_TRACE_SIDECAR_TRACE_SENDER' => '0',
    'DD_TRACE_AGENT_URL' => "http://127.0.0.1:$sinkPort",
    'DD_TRACE_GIT_METADATA_ENABLED' => '0',
    'DD_CODE_ORIGIN_FOR_SPANS_ENABLED' => '0',
    'DD_PROFILING_ENABLED' => '0',
    'DD_APPSEC_ENABLED' => '0',
    'DD_REMOTE_CONFIG_ENABLED' => '0',
    'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '0',
];

$setups = [
    'A' => [
        'desc' => 'Baseline (no ddtrace, no OTel)',
        'load_ddtrace' => false,
        'env' => [],
        'mode' => 'baseline',
    ],
    'B_NATIVE' => [
        'desc' => 'Native C engine (DDTrace API, APM only)',
        'load_ddtrace' => true,
        'env' => array_merge($apmOnlyEnv, ['DD_TRACE_ENGINE' => 'native', 'DD_TRACE_OTEL_ENABLED' => '0']),
        'mode' => 'dd_native',
    ],
    'B_NATIVE_AA' => [
        'desc' => 'A/A noise check on B_NATIVE',
        'load_ddtrace' => true,
        'env' => array_merge($apmOnlyEnv, ['DD_TRACE_ENGINE' => 'native', 'DD_TRACE_OTEL_ENABLED' => '0']),
        'mode' => 'dd_native',
    ],
    'B_OTEL' => [
        'desc' => 'Native engine + OTel bridge (APM only)',
        'load_ddtrace' => true,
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
    'D0' => [
        'desc' => 'OTel engine D0 (NoopSpanExporter floor)',
        'load_ddtrace' => true,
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
        'desc' => 'OTel engine D (DatadogExporter + C V1)',
        'load_ddtrace' => true,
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
    'D_FACADE' => [
        'desc' => 'Stage 4 SpanDataBridge (DDTrace API -> OTel SDK)',
        'load_ddtrace' => true,
        'env' => array_merge($apmOnlyEnv, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]),
        'mode' => 'dd_facade',
    ],
    'F' => [
        'desc' => 'Stock OTel SDK only (no ddtrace.so)',
        'load_ddtrace' => false,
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
    'empty_1' => [
        'label' => 'Pure Overhead — 1 span (0 app work)',
        'spans' => 1,
        'app_work' => 0,
        'budget_pct' => 15.0,
    ],
    'empty_100' => [
        'label' => 'Pure Overhead — 100 spans (0 app work)',
        'spans' => 100,
        'app_work' => 0,
        'budget_pct' => 10.0,
    ],
    'light_app' => [
        'label' => 'Light App Proxy (~3ms PHP work, 1 span — Laravel welcome)',
        'spans' => 1,
        'app_work' => 1200,
        'budget_pct' => 15.0,
    ],
    'heavy_app' => [
        'label' => 'Heavy App Proxy (~20ms PHP work, 100 spans — Laravel 100 models)',
        'spans' => 100,
        'app_work' => 8000,
        'budget_pct' => 10.0,
    ],
];

function startFpmPool(string $fpmBin, array $setup, string $ddtraceSo, string $sourcesPath, string $tag): array
{
    $tmp = sys_get_temp_dir() . "/fpm_bench_{$tag}_" . getmypid();
    @mkdir($tmp, 0777, true);
    $sock = "$tmp/fpm.sock";
    $conf = "$tmp/fpm.conf";
    $ini = "$tmp/php.ini";
    $errLog = "$tmp/fpm.err.log";
    @unlink($sock);

    $iniLines = [
        'zend_extension=opcache.so',
        'opcache.enable=1',
        'opcache.memory_consumption=128',
        'opcache.interned_strings_buffer=16',
        'opcache.max_accelerated_files=10000',
        'opcache.validate_timestamps=0',
        'display_errors=0',
        'log_errors=0',
        'memory_limit=256M',
    ];
    if ($setup['load_ddtrace']) {
        $iniLines[] = 'extension=' . ($ddtraceSo !== '' ? $ddtraceSo : 'ddtrace.so');
        $iniLines[] = 'datadog.trace.sources_path=' . $sourcesPath;
    }
    file_put_contents($ini, implode("\n", $iniLines) . "\n");

    $confLines = [
        '[global]',
        "error_log = $errLog",
        'daemonize = no',
        '[www]',
        'user = root',
        'group = root',
        "listen = $sock",
        'listen.mode = 0666',
        'pm = static',
        'pm.max_children = 1',
        'clear_env = no',
    ];
    file_put_contents($conf, implode("\n", $confLines) . "\n");

    $env = array_merge($_ENV, getenv(), $setup['env']);
    $cmd = [$fpmBin, '-n', '-c', $ini, '-y', $conf, '-R'];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', "$tmp/out.log", 'w'], 2 => ['file', "$tmp/err.log", 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException("Failed to start php-fpm for $tag");
    }

    $deadline = microtime(true) + 5.0;
    while (!file_exists($sock) && microtime(true) < $deadline) {
        usleep(20000);
    }
    if (!file_exists($sock)) {
        $err = @file_get_contents($errLog) . "\n" . @file_get_contents("$tmp/err.log");
        proc_terminate($proc);
        proc_close($proc);
        throw new RuntimeException("php-fpm socket never appeared for $tag: $err");
    }

    return ['proc' => $proc, 'pipes' => $pipes, 'sock' => $sock, 'tmp' => $tmp];
}

function stopFpmPool(array $pool): void
{
    if (isset($pool['pipes'][0]) && is_resource($pool['pipes'][0])) {
        fclose($pool['pipes'][0]);
    }
    proc_terminate($pool['proc'], 15);
    proc_close($pool['proc']);
    foreach (glob($pool['tmp'] . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($pool['tmp']);
}

$fpmVer = trim((string) shell_exec(escapeshellarg($fpmBin) . ' -v | head -n 1'));
echo "PHP-FPM + OPcache Benchmark — $fpmVer (" . php_uname('m') . "), runs=$runs, req/run=$requestsPerRun\n";
echo "Comparing D0 / D / F / B_OTEL directly against B_NATIVE (Protocol B) with OPcache warmed.\n\n";

try {
    foreach ($workloads as $wName => $w) {
        echo "=== Workload: {$w['label']} (Gate budget vs B_NATIVE: CPU <= +{$w['budget_pct']}%, p99 <= +10%, RSS <= +20%) ===\n";

        // Start one persistent FPM pool per setup so OPcache stays hot across interleaved runs
        $pools = [];
        $workerPids = [];
        foreach ($setups as $name => $setup) {
            $pools[$name] = startFpmPool($fpmBin, $setup, $ddtraceSo, $sourcesPath, "{$wName}_{$name}");
            $params = [
                'SCRIPT_FILENAME' => $endpoint,
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/items',
                'BENCH_MODE' => $setup['mode'],
                'BENCH_SPANS' => (string) $w['spans'],
                'BENCH_APP_WORK' => (string) $w['app_work'],
                'BENCH_OTEL_AUTOLOAD' => $otelAutoload,
            ];
            // Warm OPcache + worker process (15 warmup requests)
            $pid = 0;
            $opcacheOn = false;
            for ($i = 0; $i < 15; $i++) {
                $r = fcgiRequest($pools[$name]['sock'], $params);
                $pid = (int) $r['pid'];
                $opcacheOn = (bool) $r['opcache'];
            }
            if (!$opcacheOn) {
                throw new RuntimeException("OPcache was NOT enabled in FPM worker for $name!");
            }
            $workerPids[$name] = $pid;
        }

        $samples = [];
        foreach (array_keys($setups) as $name) {
            $samples[$name] = ['cpu_ms' => [], 'wall_p50' => [], 'wall_p99' => [], 'rss_kb' => [], 'spans' => 0];
        }

        // Interleaved runs
        for ($run = 0; $run < $runs; $run++) {
            foreach ($setups as $name => $setup) {
                $params = [
                    'SCRIPT_FILENAME' => $endpoint,
                    'REQUEST_METHOD' => 'GET',
                    'REQUEST_URI' => '/items',
                    'BENCH_MODE' => $setup['mode'],
                    'BENCH_SPANS' => (string) $w['spans'],
                    'BENCH_APP_WORK' => (string) $w['app_work'],
                    'BENCH_OTEL_AUTOLOAD' => $otelAutoload,
                ];
                $pid = $workerPids[$name];
                $ticks0 = readProcCpuTicks($pid);
                $walls = [];
                $spans = 0;
                for ($i = 0; $i < $requestsPerRun; $i++) {
                    $r = fcgiRequest($pools[$name]['sock'], $params);
                    $walls[] = (float) $r['wall_ms'];
                    $spans = (int) $r['spans'];
                }
                // Brief settle for any final tick accounting
                $ticks1 = readProcCpuTicks($pid);
                $cpuMsPerReq = (($ticks1 - $ticks0) / $clkTck) * 1000.0 / $requestsPerRun;

                sort($walls);
                $p99Idx = (int) min(count($walls) - 1, floor(0.99 * count($walls)));

                $samples[$name]['cpu_ms'][] = $cpuMsPerReq;
                $samples[$name]['wall_p50'][] = median($walls);
                $samples[$name]['wall_p99'][] = $walls[$p99Idx];
                $samples[$name]['rss_kb'][] = readProcRssKb($pid);
                $samples[$name]['spans'] = $spans;
            }
        }

        foreach ($pools as $pool) {
            stopFpmPool($pool);
        }

        $summary = [];
        foreach (array_keys($setups) as $name) {
            $summary[$name] = [
                'cpu_ms' => median($samples[$name]['cpu_ms']),
                'wall_p50' => median($samples[$name]['wall_p50']),
                'wall_p99' => median($samples[$name]['wall_p99']),
                'rss_mb' => median($samples[$name]['rss_kb']) / 1024.0,
                'spans' => $samples[$name]['spans'],
            ];
        }

        $refNat = $summary['B_NATIVE'];
        $refOtel = $summary['B_OTEL'];

        printf(
            "%-11s | %8s | %11s | %10s | %8s | %8s | %8s | %5s\n",
            'Setup',
            'CPU(ms)',
            'vs B_NATIVE',
            'vs B_OTEL',
            'p50(ms)',
            'p99(ms)',
            'RSS(MB)',
            'Spans'
        );
        echo str_repeat('-', 90) . "\n";

        foreach (array_keys($setups) as $name) {
            $s = $summary[$name];
            printf(
                "%-11s | %8.3f | %+10.1f%% | %+9.1f%% | %8.3f | %8.3f | %8.1f | %5d\n",
                $name,
                $s['cpu_ms'],
                pctDiff($s['cpu_ms'], $refNat['cpu_ms']),
                pctDiff($s['cpu_ms'], $refOtel['cpu_ms']),
                $s['wall_p50'],
                $s['wall_p99'],
                $s['rss_mb'],
                $s['spans']
            );
        }

        $aaNoise = abs(pctDiff($summary['B_NATIVE_AA']['cpu_ms'], $refNat['cpu_ms']));
        $d0VsNat = pctDiff($summary['D0']['cpu_ms'], $refNat['cpu_ms']);
        $dVsNat = pctDiff($summary['D']['cpu_ms'], $refNat['cpu_ms']);
        $dVsOtel = pctDiff($summary['D']['cpu_ms'], $refOtel['cpu_ms']);
        $dP99VsNat = pctDiff($summary['D']['wall_p99'], $refNat['wall_p99']);
        $dRssVsNat = pctDiff($summary['D']['rss_mb'], $refNat['rss_mb']);
        $dfVsNat = pctDiff($summary['D_FACADE']['cpu_ms'], $refNat['cpu_ms']);
        $dfVsD = pctDiff($summary['D_FACADE']['cpu_ms'], $summary['D']['cpu_ms']);

        echo sprintf(
            "\nSummary [%s]: A/A=%.1f%% | D0 vs B_NATIVE: %+.1f%% | D vs B_NATIVE: CPU %+.1f%%, p99 %+.1f%%, RSS %+.1f%% | D vs B_OTEL: CPU %+.1f%% | D_FACADE vs D: %+.1f%% (vs B_NATIVE: %+.1f%%)\n\n",
            $wName,
            $aaNoise,
            $d0VsNat,
            $dVsNat,
            $dP99VsNat,
            $dRssVsNat,
            $dVsOtel,
            $dfVsD,
            $dfVsNat
        );
    }
} finally {
    if (isset($sinkPipes[0]) && is_resource($sinkPipes[0])) {
        fclose($sinkPipes[0]);
    }
    proc_terminate($sinkProc, 15);
    proc_close($sinkProc);
    @unlink($sinkFile);
}
