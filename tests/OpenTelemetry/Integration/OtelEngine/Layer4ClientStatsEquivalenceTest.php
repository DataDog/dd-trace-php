<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Integration\OtelEngine;

use PHPUnit\Framework\TestCase;

/**
 * Stage 2 / Layer 4: Client-side stats equivalence.
 *
 * Spawns an ephemeral local HTTP mock agent on 127.0.0.1 serving /info
 * (client_drop_p0s=true, peer_tags=[db.hostname, peer.service]) and capturing
 * /v0.6/stats msgpack payloads from the real native sidecar concentrator.
 *
 * Runs the exact same multi-span workload (sampled HTTP server + client MySQL
 * with peer tags + error span + P0 dropped trace) under both native
 * (DD_TRACE_ENGINE=native) and OTel-SDK (DD_TRACE_ENGINE=otel) engines, then
 * asserts exact equality of aggregated stats buckets (Service, Name, Resource,
 * Type, SpanKind, HTTPStatusCode, PeerTags, Hits, TopLevelHits, Errors).
 *
 * @requires PHP >= 8.2
 */
final class Layer4ClientStatsEquivalenceTest extends TestCase
{
    private function findVendorAutoload(): string
    {
        $candidates = [
            __DIR__ . '/../../vendor/autoload.php',
        ];
        foreach (glob(__DIR__ . '/../../vendor-sdk-*/autoload.php') ?: [] as $candidate) {
            $candidates[] = $candidate;
        }
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return realpath($path) ?: $path;
            }
        }
        $this->markTestSkipped('No OpenTelemetry SDK Composer autoloader found');
    }

    public function test_client_side_stats_buckets_match_native_engine(): void
    {
        $autoload = $this->findVendorAutoload();

        $nativeStats = $this->runWorkloadAgainstMockAgent('native', $autoload);
        $otelStats = $this->runWorkloadAgainstMockAgent('otel', $autoload);

        $this->assertNotEmpty($nativeStats, 'Native engine produced no /v0.6/stats groups');
        $this->assertNotEmpty($otelStats, 'OTel-SDK engine produced no /v0.6/stats groups');

        $this->assertSame($nativeStats, $otelStats, 'Client-side stats groups must match native engine exactly');

        // Spot-check that all expected groups (including client span kinds, peer tags, error count, and P0 dropped trace) are present
        $keys = array_keys($otelStats);
        $joined = implode("\n", $keys);
        $this->assertStringContainsString('stats-api|http.server.request|GET /items', $joined);
        $this->assertStringContainsString('stats-api|mysql.query|SELECT items', $joined);
        $this->assertStringContainsString('db.hostname:mysql.local', $joined);
        $this->assertStringContainsString('stats-api|http.client.request|POST /charge', $joined);
        $this->assertStringContainsString('peer.service:payments', $joined);
        $this->assertStringContainsString('stats-api|http.server.request|GET /dropped', $joined);
        $this->assertSame(1, $otelStats['stats-api|http.client.request|POST /charge|cli|client|0|peer.service:payments']['errors']);
    }

    public function test_service_override_child_top_level_stats_match_native_single_chunk(): void
    {
        $autoload = $this->findVendorAutoload();

        $nativeStats = $this->runSingleChunkServiceOverrideWorkload('native', $autoload);
        $otelStats = $this->runSingleChunkServiceOverrideWorkload('otel', $autoload);

        $this->assertNotEmpty($nativeStats);
        $this->assertSame($nativeStats, $otelStats, 'Service-override top-level child stats must match native single-chunk concentrator');
        $this->assertSame(1, $otelStats['stats-db|mysql.query|SELECT items|cli|client|0|db.hostname:mysql.local']['top_level_hits']);
    }

    /**
     * @return array<string, array{hits: int, top_level_hits: int, errors: int, has_ok_summary: bool, has_err_summary: bool}>
     */
    private function runSingleChunkServiceOverrideWorkload(string $engine, string $autoload): array
    {
        if ($engine === 'native') {
            $workload = <<<'PHP'
                \dd_trace_internal_fn('await_agent_info', 5000);
                $root = \DDTrace\start_trace_span();
                $root->service = 'stats-api';
                $root->name = 'http.server.request';
                $root->resource = 'GET /items';
                $root->type = 'cli';
                $root->spanKind = \DDTrace\SpanKind::SERVER;
                $root->attributes['http.status_code'] = '200';

                $db = \DDTrace\start_span();
                $db->service = 'stats-db';
                $db->name = 'mysql.query';
                $db->resource = 'SELECT items';
                $db->type = 'cli';
                $db->spanKind = \DDTrace\SpanKind::CLIENT;
                $db->attributes['db.system'] = 'mysql';
                $db->attributes['db.hostname'] = 'mysql.local';
                \DDTrace\close_span();

                \DDTrace\close_span();
                \DDTrace\flush();
                \dd_trace_internal_fn('synchronous_flush', 3000);
                PHP;
        } else {
            $workload = sprintf(
                <<<'PHP'
                require %s;
                \dd_trace_internal_fn('await_agent_info', 5000);
                $tp = \OpenTelemetry\API\Globals::tracerProvider();
                $tracer = $tp->getTracer('stats-equiv');

                $root = $tracer->spanBuilder('GET /items')
                    ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
                    ->setAttribute('http.request.method', 'GET')
                    ->setAttribute('http.response.status_code', 200)
                    ->startSpan();
                $scope = $root->activate();

                $db = $tracer->spanBuilder('SELECT items')
                    ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                    ->setAttribute('db.system', 'mysql')
                    ->setAttribute('service.name', 'stats-db')
                    ->setAttribute('db.hostname', 'mysql.local')
                    ->startSpan();
                $db->end();

                $scope->detach();
                $root->end();
                $tp->forceFlush();
                \dd_trace_internal_fn('synchronous_flush', 3000);
                PHP,
                var_export($autoload, true),
            );
        }

        return $this->runCustomWorkloadAgainstMockAgent($engine, $workload);
    }

    /**
     * @return array<string, array{hits: int, top_level_hits: int, errors: int, has_ok_summary: bool, has_err_summary: bool}>
     */
    private function runWorkloadAgainstMockAgent(string $engine, string $autoload): array
    {
        $workload = sprintf(
            <<<'PHP'
            require %s;
            \dd_trace_internal_fn('await_agent_info', 5000);

            $tp = \OpenTelemetry\API\Globals::tracerProvider();
            $tracer = $tp->getTracer('stats-equiv');

            // Trace 1: sampled HTTP server + client MySQL span with peer tag + failing child
            $root = $tracer->spanBuilder('GET /items')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
                ->setAttribute('http.request.method', 'GET')
                ->setAttribute('http.response.status_code', 200)
                ->startSpan();
            $scope = $root->activate();

            $db = $tracer->spanBuilder('SELECT items')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->setAttribute('db.system', 'mysql')
                ->setAttribute('db.hostname', 'mysql.local')
                ->startSpan();
            $db->end();

            $errSpan = $tracer->spanBuilder('POST /charge')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->setAttribute('http.request.method', 'POST')
                ->setAttribute('peer.service', 'payments')
                ->startSpan();
            $errSpan->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, 'timeout');
            $errSpan->end();

            $scope->detach();
            $root->end();

            // Trace 2: P0 trace (manual.drop) -> dropped from trace sending, MUST still appear in stats!
            $p0 = $tracer->spanBuilder('GET /dropped')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
                ->setAttribute('http.request.method', 'GET')
                ->setAttribute('http.response.status_code', 204)
                ->setAttribute('manual.drop', true)
                ->startSpan();
            $p0->end();

            $tp->forceFlush();
            // Native engine buffers closed spans until flush; flush both engines before synchronous_flush
            if (%s === 'native' && function_exists('DDTrace\\flush')) {
                \DDTrace\flush();
            }
            \dd_trace_internal_fn('synchronous_flush', 3000);
            PHP,
            var_export($autoload, true),
            var_export($engine, true),
        );

        return $this->runCustomWorkloadAgainstMockAgent($engine, $workload);
    }

    /**
     * @return array<string, array{hits: int, top_level_hits: int, errors: int, has_ok_summary: bool, has_err_summary: bool}>
     */
    private function runCustomWorkloadAgainstMockAgent(string $engine, string $workload): array
    {
        $tmpDir = sys_get_temp_dir() . '/dd_otel_stats_' . $engine . '_' . getmypid() . '_' . bin2hex(random_bytes(4));
        @mkdir($tmpDir, 0777, true);
        $portFile = $tmpDir . '/port';
        $statsFile = $tmpDir . '/stats.ndjson';
        $serverScript = $tmpDir . '/mock_agent.php';

        file_put_contents($serverScript, self::mockAgentSource());

        $serverProc = proc_open(
            [PHP_BINARY, $serverScript, $portFile, $statsFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $serverPipes,
        );
        $this->assertIsResource($serverProc);
        fclose($serverPipes[0]);
        stream_set_blocking($serverPipes[1], false);
        stream_set_blocking($serverPipes[2], false);

        try {
            $port = 0;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                if (is_file($portFile)) {
                    $raw = trim((string) file_get_contents($portFile));
                    if ($raw !== '' && ctype_digit($raw)) {
                        $port = (int) $raw;
                        break;
                    }
                }
                usleep(10000);
            }
            $this->assertGreaterThan(0, $port, 'Mock agent failed to bind: ' . stream_get_contents($serverPipes[2]));

            $sourcesPath = ini_get('datadog.trace.sources_path');
            if (!is_string($sourcesPath) || $sourcesPath === '') {
                $sourcesPath = realpath(__DIR__ . '/../../../../src') ?: '';
            }

            $env = array_merge($_ENV, getenv(), [
                'DD_TRACE_ENGINE' => $engine,
                'DD_TRACE_OTEL_ENABLED' => '1',
                'DD_TRACE_ENABLED' => '1',
                'DD_TRACE_CLI_ENABLED' => '1',
                'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
                'DD_SERVICE' => 'stats-api',
                'DD_ENV' => 'stats-test',
                'DD_VERSION' => '3.1.0',
                'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
                'DD_TRACE_GIT_METADATA_ENABLED' => '0',
                'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => '0',
                'DD_TRACE_SIDECAR_TRACE_SENDER' => '1',
                'DD_TRACE_STATS_COMPUTATION_ENABLED' => '1',
                'DD_AGENT_HOST' => '127.0.0.1',
                'DD_TRACE_AGENT_PORT' => (string) $port,
                'DD_TRACE_AGENT_URL' => 'http://127.0.0.1:' . $port,
                'DD_TRACE_AGENT_FLUSH_INTERVAL' => '200',
                'DD_TRACE_LOG_LEVEL' => 'off',
                'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
                'OTEL_TRACES_EXPORTER' => 'none',
                'OTEL_METRICS_EXPORTER' => 'none',
                'OTEL_LOGS_EXPORTER' => 'none',
                // Dedicated sidecar socket per engine so stats buckets never mix across engines
                'DD_TRACE_SIDECAR_SOCKET_PATH' => $tmpDir . '/sidecar.sock',
            ]);

            $proc = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'datadog.trace.sources_path=' . $sourcesPath, '-r', $workload],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env,
            );
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            $this->assertSame(0, $exitCode, "Stats worker failed (engine=$engine): stdout=$stdout stderr=$stderr");

            // Give the mock server up to 2s to finish flushing any in-flight /v0.6/stats request
            $waitUntil = microtime(true) + 2.0;
            while (microtime(true) < $waitUntil) {
                if (is_file($statsFile) && filesize($statsFile) > 0) {
                    usleep(100000);
                    break;
                }
                usleep(20000);
            }

            $lines = is_file($statsFile)
                ? array_values(array_filter(array_map('trim', file($statsFile) ?: []), static fn (string $l): bool => $l !== ''))
                : [];

            $aggregated = [];
            foreach ($lines as $b64) {
                $raw = base64_decode($b64, true);
                if (!is_string($raw) || $raw === '') {
                    continue;
                }
                $payload = self::decodeMsgpack($raw);
                if (!is_array($payload)) {
                    continue;
                }
                foreach ($payload['Stats'] ?? [] as $bucket) {
                    foreach ($bucket['Stats'] ?? [] as $group) {
                        $svc = (string) ($group['Service'] ?? '');
                        if ($svc !== 'stats-api' && $svc !== 'stats-db') {
                            continue;
                        }
                        $peerTags = $group['PeerTags'] ?? [];
                        sort($peerTags);
                        $key = implode('|', [
                            $svc,
                            (string) ($group['Name'] ?? ''),
                            (string) ($group['Resource'] ?? ''),
                            (string) ($group['Type'] ?? ''),
                            (string) ($group['SpanKind'] ?? ''),
                            (string) ($group['HTTPStatusCode'] ?? 0),
                            implode(',', $peerTags),
                        ]);
                        if (!isset($aggregated[$key])) {
                            $aggregated[$key] = [
                                'hits' => 0,
                                'top_level_hits' => 0,
                                'errors' => 0,
                                'has_ok_summary' => false,
                                'has_err_summary' => false,
                            ];
                        }
                        $aggregated[$key]['hits'] += (int) ($group['Hits'] ?? 0);
                        $aggregated[$key]['top_level_hits'] += (int) ($group['TopLevelHits'] ?? 0);
                        $aggregated[$key]['errors'] += (int) ($group['Errors'] ?? 0);
                        if (!empty($group['OkSummary'])) {
                            $aggregated[$key]['has_ok_summary'] = true;
                        }
                        if (!empty($group['ErrorSummary'])) {
                            $aggregated[$key]['has_err_summary'] = true;
                        }
                    }
                }
            }
            ksort($aggregated);
            return $aggregated;
        } finally {
            @proc_terminate($serverProc);
            fclose($serverPipes[1]);
            fclose($serverPipes[2]);
            @proc_close($serverProc);
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    private static function mockAgentSource(): string
    {
        return <<<'PHP'
<?php
$portFile = $argv[1];
$statsFile = $argv[2];

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "bind failed: $errstr ($errno)\n");
    exit(1);
}
stream_set_blocking($server, false);
$name = stream_socket_get_name($server, false);
$parts = explode(':', (string) $name);
file_put_contents($portFile, end($parts));

$infoBody = json_encode([
    'version' => '7.65.0',
    'client_drop_p0s' => true,
    'peer_tags' => ['db.hostname', 'peer.service'],
    'span_kinds_stats_computed' => ['client', 'producer', 'consumer', 'server'],
    'endpoints' => ['/v0.4/traces', '/v0.6/stats', '/v1.0/traces'],
]);

$clients = [];
$buffers = [];

while (true) {
    $read = [$server];
    foreach ($clients as $c) {
        $read[] = $c;
    }
    $write = null;
    $except = null;
    $n = @stream_select($read, $write, $except, 0, 50000);
    if ($n === false || $n === 0) {
        continue;
    }

    foreach ($read as $sock) {
        if ($sock === $server) {
            $conn = @stream_socket_accept($server, 0);
            if ($conn) {
                stream_set_blocking($conn, false);
                $id = (int) $conn;
                $clients[$id] = $conn;
                $buffers[$id] = '';
            }
            continue;
        }

        $id = (int) $sock;
        $chunk = @fread($sock, 65536);
        if ($chunk === '' || $chunk === false) {
            if (feof($sock)) {
                fclose($sock);
                unset($clients[$id], $buffers[$id]);
            }
            continue;
        }

        $buffers[$id] .= $chunk;

        while (true) {
            $hdrEnd = strpos($buffers[$id], "\r\n\r\n");
            if ($hdrEnd === false) {
                break;
            }
            $hdrRaw = substr($buffers[$id], 0, $hdrEnd);
            $hdrLines = explode("\r\n", $hdrRaw);
            $reqLine = explode(' ', $hdrLines[0] ?? '');
            $path = $reqLine[1] ?? '/';

            $headers = [];
            for ($i = 1; $i < count($hdrLines); $i++) {
                $colon = strpos($hdrLines[$i], ':');
                if ($colon !== false) {
                    $headers[strtolower(trim(substr($hdrLines[$i], 0, $colon)))] = trim(substr($hdrLines[$i], $colon + 1));
                }
            }

            $bodyStart = $hdrEnd + 4;
            $body = '';
            $consumed = 0;

            if (isset($headers['transfer-encoding']) && stripos($headers['transfer-encoding'], 'chunked') !== false) {
                $pos = $bodyStart;
                $decoded = '';
                $complete = false;
                while (true) {
                    $crlf = strpos($buffers[$id], "\r\n", $pos);
                    if ($crlf === false) {
                        break;
                    }
                    $lenHex = trim(substr($buffers[$id], $pos, $crlf - $pos));
                    $semi = strpos($lenHex, ';');
                    if ($semi !== false) {
                        $lenHex = substr($lenHex, 0, $semi);
                    }
                    $len = hexdec($lenHex);
                    $pos = $crlf + 2;
                    if ($len === 0) {
                        if (strlen($buffers[$id]) < $pos + 2) {
                            break;
                        }
                        $pos += 2;
                        $complete = true;
                        break;
                    }
                    if (strlen($buffers[$id]) < $pos + $len + 2) {
                        break;
                    }
                    $decoded .= substr($buffers[$id], $pos, $len);
                    $pos += $len + 2;
                }
                if (!$complete) {
                    break;
                }
                $body = $decoded;
                $consumed = $pos;
            } else {
                $contentLength = isset($headers['content-length']) ? (int) $headers['content-length'] : 0;
                if (strlen($buffers[$id]) < $bodyStart + $contentLength) {
                    break;
                }
                $body = substr($buffers[$id], $bodyStart, $contentLength);
                $consumed = $bodyStart + $contentLength;
            }

            $buffers[$id] = substr($buffers[$id], $consumed);

            if (isset($headers['content-encoding']) && stripos($headers['content-encoding'], 'gzip') !== false && $body !== '') {
                $unzipped = @gzdecode($body);
                if ($unzipped !== false) {
                    $body = $unzipped;
                }
            }

            if (str_starts_with($path, '/info')) {
                $respBody = $infoBody;
            } elseif (str_starts_with($path, '/v0.6/stats')) {
                if ($body !== '') {
                    file_put_contents($statsFile, base64_encode($body) . "\n", FILE_APPEND | LOCK_EX);
                }
                $respBody = '{}';
            } elseif (str_contains($path, '/traces')) {
                $respBody = '{"rate_by_service":{"service:,env:":1.0}}';
            } else {
                $respBody = '{}';
            }

            $resp = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($respBody) . "\r\nConnection: keep-alive\r\n\r\n" . $respBody;
            @fwrite($sock, $resp);
        }
    }
}
PHP;
    }

    /**
     * Minimal pure-PHP MessagePack decoder for /v0.6/stats payloads (no ext-msgpack required).
     */
    private static function decodeMsgpack(string $data): mixed
    {
        $offset = 0;
        return self::unpackNext($data, $offset);
    }

    private static function unpackNext(string $buf, int &$off): mixed
    {
        $b = ord($buf[$off++]);
        if ($b <= 0x7f) {
            return $b;
        }
        if ($b >= 0xe0) {
            return $b - 256;
        }
        if (($b & 0xf0) === 0x80) {
            return self::unpackMap($buf, $off, $b & 0x0f);
        }
        if (($b & 0xf0) === 0x90) {
            return self::unpackArray($buf, $off, $b & 0x0f);
        }
        if (($b & 0xe0) === 0xa0) {
            $len = $b & 0x1f;
            $s = substr($buf, $off, $len);
            $off += $len;
            return $s;
        }
        switch ($b) {
            case 0xc0: return null;
            case 0xc2: return false;
            case 0xc3: return true;
            case 0xc4: $len = ord($buf[$off++]); $s = substr($buf, $off, $len); $off += $len; return $s;
            case 0xc5: $len = unpack('n', substr($buf, $off, 2))[1]; $off += 2; $s = substr($buf, $off, $len); $off += $len; return $s;
            case 0xc6: $len = unpack('N', substr($buf, $off, 4))[1]; $off += 4; $s = substr($buf, $off, $len); $off += $len; return $s;
            case 0xca: $v = unpack('G', substr($buf, $off, 4))[1]; $off += 4; return $v;
            case 0xcb: $v = unpack('E', substr($buf, $off, 8))[1]; $off += 8; return $v;
            case 0xcc: return ord($buf[$off++]);
            case 0xcd: $v = unpack('n', substr($buf, $off, 2))[1]; $off += 2; return $v;
            case 0xce: $v = unpack('N', substr($buf, $off, 4))[1]; $off += 4; return $v;
            case 0xcf: $v = unpack('J', substr($buf, $off, 8))[1]; $off += 8; return $v;
            case 0xd0: $v = unpack('c', $buf[$off++])[1]; return $v;
            case 0xd1: $v = unpack('n', substr($buf, $off, 2))[1]; $off += 2; return $v >= 0x8000 ? $v - 0x10000 : $v;
            case 0xd2: $v = unpack('N', substr($buf, $off, 4))[1]; $off += 4; return $v >= 0x80000000 ? $v - 0x100000000 : $v;
            case 0xd3: $v = unpack('J', substr($buf, $off, 8))[1]; $off += 8; return $v;
            case 0xd9: $len = ord($buf[$off++]); $s = substr($buf, $off, $len); $off += $len; return $s;
            case 0xda: $len = unpack('n', substr($buf, $off, 2))[1]; $off += 2; $s = substr($buf, $off, $len); $off += $len; return $s;
            case 0xdb: $len = unpack('N', substr($buf, $off, 4))[1]; $off += 4; $s = substr($buf, $off, $len); $off += $len; return $s;
            case 0xdc: $len = unpack('n', substr($buf, $off, 2))[1]; $off += 2; return self::unpackArray($buf, $off, $len);
            case 0xdd: $len = unpack('N', substr($buf, $off, 4))[1]; $off += 4; return self::unpackArray($buf, $off, $len);
            case 0xde: $len = unpack('n', substr($buf, $off, 2))[1]; $off += 2; return self::unpackMap($buf, $off, $len);
            case 0xdf: $len = unpack('N', substr($buf, $off, 4))[1]; $off += 4; return self::unpackMap($buf, $off, $len);
            default:
                throw new \RuntimeException(sprintf('Unsupported msgpack byte 0x%02x at offset %d', $b, $off - 1));
        }
    }

    /** @return list<mixed> */
    private static function unpackArray(string $buf, int &$off, int $len): array
    {
        $arr = [];
        for ($i = 0; $i < $len; $i++) {
            $arr[] = self::unpackNext($buf, $off);
        }
        return $arr;
    }

    /** @return array<mixed, mixed> */
    private static function unpackMap(string $buf, int &$off, int $len): array
    {
        $map = [];
        for ($i = 0; $i < $len; $i++) {
            $k = self::unpackNext($buf, $off);
            $map[$k] = self::unpackNext($buf, $off);
        }
        return $map;
    }
}
