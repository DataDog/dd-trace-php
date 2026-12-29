<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Integration\OtelEngine;

use PHPUnit\Framework\TestCase;

/**
 * Stage 2 / Layer 2: Trace payload equivalence between native bridge
 * (DD_TRACE_ENGINE=native + DD_TRACE_OTEL_ENABLED=1) and stock OTel SDK engine
 * (DD_TRACE_ENGINE=otel + DD_TRACE_OTEL_ENABLED=1).
 *
 * Runs identical workloads in isolated subprocesses under both engines and diffs
 * the resulting V1 payloads with PayloadDiffHelper (zero unlisted diffs allowed).
 *
 * @requires PHP >= 8.2
 */
final class Layer2TraceEquivalenceTest extends TestCase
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

    /**
     * Runs $workloadCode under both engines and returns [nativeChunks, otelChunks].
     *
     * @param array<string, string> $extraEnv
     * @return array{native: list<array<string, mixed>>, otel: list<array<string, mixed>>}
     */
    private function runBothEngines(string $workloadCode, array $extraEnv = []): array
    {
        $autoload = $this->findVendorAutoload();
        $baseEnv = array_merge([
            'DD_SERVICE' => 'equiv-api',
            'DD_ENV' => 'staging',
            'DD_VERSION' => '1.9.0',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'DD_TRACE_ENABLED' => '1',
            'DD_TRACE_CLI_ENABLED' => '1',
            'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_TRACE_GIT_METADATA_ENABLED' => '0',
            'DD_CODE_ORIGIN_FOR_SPANS_ENABLED' => '0',
            'DD_TRACE_SIDECAR_TRACE_SENDER' => '0',
            'DD_TRACE_AGENT_URL' => 'http://127.0.0.1:1',
            'DD_TRACE_BGS_CONNECT_TIMEOUT' => '1',
            'DD_TRACE_BGS_TIMEOUT' => '1',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ], $extraEnv);

        $nativeScript = sprintf(
            <<<'PHP'
            require %s;
            \dd_trace_serialize_closed_spans();
            $tracer = \OpenTelemetry\API\Globals::tracerProvider()->getTracer('equiv-test');
            %s
            $payload = \dd_trace_serialize_closed_spans();
            echo json_encode($payload['chunks'] ?? []);
            PHP,
            var_export($autoload, true),
            $workloadCode,
        );

        $otelScript = sprintf(
            <<<'PHP'
            require %s;
            $tp = \OpenTelemetry\API\Globals::tracerProvider();
            $exporter = \DDTrace\OtelEngine\Bootstrap::getExporter();
            if ($exporter instanceof \DDTrace\OtelEngine\DatadogExporter) {
                $exporter->setCaptureMode(true, false);
            }
            $tracer = $tp->getTracer('equiv-test');
            %s
            $tp->forceFlush();
            $chunks = $exporter instanceof \DDTrace\OtelEngine\DatadogExporter ? $exporter->drainCapturedChunks() : [];
            echo json_encode($chunks);
            PHP,
            var_export($autoload, true),
            $workloadCode,
        );

        $native = $this->runSubprocess($nativeScript, array_merge($baseEnv, ['DD_TRACE_ENGINE' => 'native']));
        $otel = $this->runSubprocess($otelScript, array_merge($baseEnv, ['DD_TRACE_ENGINE' => 'otel']));

        return ['native' => $native, 'otel' => $otel];
    }

    /**
     * @param array<string, string> $env
     * @return list<array<string, mixed>>
     */
    private function runSubprocess(string $phpCode, array $env): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $mergedEnv = array_merge($_ENV, getenv(), $env);
        $sourcesPath = ini_get('datadog.trace.sources_path');
        if (!is_string($sourcesPath) || $sourcesPath === '') {
            $sourcesPath = realpath(__DIR__ . '/../../../../src') ?: '';
        }

        $cmd = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'datadog.trace.sources_path=' . $sourcesPath, '-r', $phpCode];
        $proc = proc_open($cmd, $descriptors, $pipes, null, $mergedEnv);
        $this->assertIsResource($proc);

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertSame(0, $exitCode, "Subprocess failed (engine={$env['DD_TRACE_ENGINE']}): $stderr");

        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $stdout)), static fn (string $l): bool => $l !== ''));
        $jsonLine = $lines !== [] ? $lines[count($lines) - 1] : '';
        $decoded = json_decode($jsonLine, true);
        $this->assertIsArray($decoded, "Invalid JSON from engine={$env['DD_TRACE_ENGINE']}: stdout=$stdout stderr=$stderr");

        return $decoded;
    }

    private function assertPayloadsEquivalent(array $pair, string $label): void
    {
        $this->assertNotEmpty($pair['native'], "$label: reference native engine produced no chunks");
        $this->assertNotEmpty($pair['otel'], "$label: candidate otel engine produced no chunks");
        $diffs = PayloadDiffHelper::diffChunks($pair['native'], $pair['otel']);
        $this->assertSame([], $diffs, "$label payload diffs:\n" . implode("\n", $diffs));
    }

    public function test_http_server_db_cache_and_http_client_tree_equivalence(): void
    {
        $workload = <<<'PHP'
            $root = $tracer->spanBuilder('GET /orders/{id}')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
                ->setAttribute('http.request.method', 'GET')
                ->setAttribute('http.route', '/orders/{id}')
                ->setAttribute('http.response.status_code', 200)
                ->setAttribute('component', 'slim')
                ->startSpan();
            $rootScope = $root->activate();

            $db = $tracer->spanBuilder('SELECT * FROM orders WHERE id = ?')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->setAttribute('db.system', 'mysql')
                ->setAttribute('service.name', 'orders-raw-db')
                ->setAttribute('db.hostname', 'mysql.internal')
                ->startSpan();
            $db->end();

            $cache = $tracer->spanBuilder('redis.get')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->setAttribute('db.system', 'redis')
                ->setAttribute('cache.hit', true)
                ->startSpan();
            $cache->end();

            $http = $tracer->spanBuilder('POST https://payments.internal/charge')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->setAttribute('http.request.method', 'POST')
                ->setAttribute('http.response.status_code', 201)
                ->startSpan();
            $http->end();

            $rootScope->detach();
            $root->end();
        PHP;

        $pair = $this->runBothEngines($workload, [
            'DD_SERVICE_MAPPING' => 'orders-raw-db:orders-mapped-db',
            'DD_TAGS' => 'team:checkout,region:us-east-1',
        ]);

        $this->assertPayloadsEquivalent($pair, 'HTTP+DB+Cache+Client tree');
    }

    public function test_error_status_ok_override_and_recorded_exception_equivalence(): void
    {
        $workload = <<<'PHP'
            $root = $tracer->spanBuilder('POST /checkout')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
                ->setAttribute('http.request.method', 'POST')
                ->setAttribute('http.response.status_code', 500)
                ->startSpan();
            $scope = $root->activate();

            $failing = $tracer->spanBuilder('charge.card')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->setAttribute('rpc.system', 'grpc')
                ->startSpan();
            $failing->recordException(new \RuntimeException('gateway declined'));
            $failing->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, 'gateway declined');
            $failing->end();

            $recovered = $tracer->spanBuilder('fallback.check')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_INTERNAL)
                ->startSpan();
            $recovered->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, 'transient');
            $recovered->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_OK);
            $recovered->end();

            $scope->detach();
            $root->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, 'checkout failed');
            $root->end();
        PHP;

        $pair = $this->runBothEngines($workload);
        $this->assertPayloadsEquivalent($pair, 'Error status + exception');
    }

    public function test_links_events_custom_overrides_and_distributed_tags_equivalence(): void
    {
        $workload = <<<'PHP'
            $linkedCtx = \OpenTelemetry\API\Trace\SpanContext::createFromRemoteParent(
                '11112222333344445555666677778888',
                '9999aaaabbbbcccc',
                \OpenTelemetry\API\Trace\TraceFlags::SAMPLED,
                new \OpenTelemetry\API\Trace\TraceState('vendor=abc')
            );

            $root = $tracer->spanBuilder('job.process')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CONSUMER)
                ->setAttribute('messaging.system', 'kafka')
                ->setAttribute('messaging.operation', 'process')
                ->setAttribute('span.type', 'queue')
                ->setAttribute('_dd.p.custom', 'v1')
                ->setAttribute('_dd.measured', 1)
                ->addLink($linkedCtx, ['link.kind' => 'batch'])
                ->startSpan();
            $scope = $root->activate();

            $root->addEvent('batch.decoded', ['count' => 12]);

            $custom = $tracer->spanBuilder('initial.name')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_INTERNAL)
                ->setAttribute('operation.name', 'Custom.Op')
                ->setAttribute('resource.name', 'explicit.resource')
                ->setAttribute('nested.list', ['a', 'b'])
                ->startSpan();
            $custom->setAttribute('span.kind', 'custom-kind');
            $custom->end();

            $scope->detach();
            $root->end();
        PHP;

        $pair = $this->runBothEngines($workload);
        $this->assertPayloadsEquivalent($pair, 'Links, events, overrides, distributed tags');
    }

    public function test_fiber_isolated_concurrent_traces_equivalence(): void
    {
        $workload = <<<'PHP'
            $f1 = new \Fiber(function () use ($tracer): void {
                $r = $tracer->spanBuilder('fiber.one.root')->startSpan();
                $s = $r->activate();
                \Fiber::suspend();
                $c = $tracer->spanBuilder('fiber.one.child')->startSpan();
                $c->end();
                $s->detach();
                $r->end();
            });
            $f2 = new \Fiber(function () use ($tracer): void {
                $r = $tracer->spanBuilder('fiber.two.root')->startSpan();
                $s = $r->activate();
                \Fiber::suspend();
                $c = $tracer->spanBuilder('fiber.two.child')->startSpan();
                $c->end();
                $s->detach();
                $r->end();
            });
            $f1->start();
            $f2->start();
            $f1->resume();
            $f2->resume();
        PHP;

        $pair = $this->runBothEngines($workload);
        $nativeTraceIds = array_values(array_unique(array_column($pair['native'], 'trace_id')));
        $otelTraceIds = array_values(array_unique(array_column($pair['otel'], 'trace_id')));
        $this->assertCount(2, $nativeTraceIds);
        $this->assertCount(2, $otelTraceIds);
        $this->assertCount(2, $pair['otel'], 'OTel-SDK engine must export 1 chunk per trace');
        $this->assertNotSame($otelTraceIds[0], $otelTraceIds[1], 'Concurrent fibers must get distinct trace IDs');
        $this->assertPayloadsEquivalent($pair, 'Fiber concurrent traces');
    }

    public function test_spans_limit_chunk_splitting_preserves_all_spans_and_trace_id(): void
    {
        $workload = <<<'PHP'
            $root = $tracer->spanBuilder('batch.root')->startSpan();
            $scope = $root->activate();
            for ($i = 0; $i < 6; $i++) {
                $c = $tracer->spanBuilder("item.$i")->startSpan();
                $c->end();
            }
            $scope->detach();
            $root->end();
        PHP;

        $pair = $this->runBothEngines($workload, [
            'DD_TRACE_SPANS_LIMIT' => '3',
        ]);

        // Under DD_TRACE_ENGINE=otel with spansLimit=3, 7 spans split across multiple chunks with identical trace_id
        $otelChunks = $pair['otel'];
        $this->assertGreaterThanOrEqual(2, count($otelChunks));
        $totalSpans = 0;
        $traceIds = [];
        foreach ($otelChunks as $ch) {
            $totalSpans += count($ch['spans']);
            $traceIds[$ch['trace_id']] = true;
            $this->assertSame(1, $ch['priority']);
        }
        $this->assertSame(7, $totalSpans);
        $this->assertCount(1, $traceIds);
    }
}
