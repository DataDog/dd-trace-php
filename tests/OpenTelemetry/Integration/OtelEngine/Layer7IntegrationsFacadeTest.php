<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Integration\OtelEngine;

use PHPUnit\Framework\TestCase;

/**
 * Stage 4: DDTrace\SpanData facade over stock OTel SDK spans.
 *
 * Verifies that Datadog's SpanData API, trace_method/trace_function/install_hook,
 * and real Datadog integrations (PDOIntegration) run through the stock OTel SDK
 * under DD_TRACE_ENGINE=otel with:
 * - V1 payload equivalence against DD_TRACE_ENGINE=native (PayloadDiffHelper)
 * - Zero double-export (native closed_ring stays empty)
 * - Full bidirectional interoperability with OTel API spans (unified trace tree)
 * - User OTel SpanProcessorInterface visibility over Datadog integration spans
 *
 * @requires PHP >= 8.2
 */
final class Layer7IntegrationsFacadeTest extends TestCase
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
     * Runs $workloadCode under both DD_TRACE_ENGINE=native and DD_TRACE_ENGINE=otel.
     *
     * @param array<string, string> $extraEnv
     * @return array{native: list<array<string, mixed>>, otel: list<array<string, mixed>>, native_leaked_in_otel: int}
     */
    private function runBothEngines(string $workloadCode, array $extraEnv = []): array
    {
        $autoload = $this->findVendorAutoload();
        $baseEnv = array_merge([
            'DD_SERVICE' => 'stage4-svc',
            'DD_ENV' => 'staging',
            'DD_VERSION' => '2.4.0',
            'DD_TRACE_ENABLED' => '1',
            'DD_TRACE_CLI_ENABLED' => '1',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_TRACE_GIT_METADATA_ENABLED' => '0',
            'DD_CODE_ORIGIN_FOR_SPANS_ENABLED' => '0',
            'DD_TRACE_PEER_SERVICE_DEFAULTS_ENABLED' => '1',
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
            require %s; \dd_trace_serialize_closed_spans();
            %s
            $payload = \dd_trace_serialize_closed_spans();
            echo json_encode(['chunks' => $payload['chunks'] ?? [], 'native_leaked' => 0]);
            PHP,
            var_export($autoload, true),
            $workloadCode,
        );

        $otelScript = sprintf(
            <<<'PHP'
            require %s; $tp = \OpenTelemetry\API\Globals::tracerProvider(); $exporter = \DDTrace\OtelEngine\Bootstrap::getExporter(); if ($exporter instanceof \DDTrace\OtelEngine\DatadogExporter) { $exporter->setCaptureMode(true, false); }
            %s
            $tp->forceFlush();
            $chunks = $exporter instanceof \DDTrace\OtelEngine\DatadogExporter ? $exporter->drainCapturedChunks() : [];
            $nativeLeftover = \dd_trace_serialize_closed_spans();
            echo json_encode([
                'chunks' => $chunks,
                'native_leaked' => count($nativeLeftover['chunks'] ?? []),
            ]);
            PHP,
            var_export($autoload, true),
            $workloadCode,
        );

        $native = $this->runSubprocess($nativeScript, array_merge($baseEnv, ['DD_TRACE_ENGINE' => 'native']));
        $otel = $this->runSubprocess($otelScript, array_merge($baseEnv, ['DD_TRACE_ENGINE' => 'otel']));

        return [
            'native' => $native['chunks'],
            'otel' => $otel['chunks'],
            'native_leaked_in_otel' => $otel['native_leaked'],
        ];
    }

    /**
     * @param array<string, string> $env
     * @return array<string, mixed>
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

        $cmd = [
            PHP_BINARY,
            '-d', 'datadog.trace.sources_path=' . $sourcesPath,
            '-d', 'display_errors=0',
            '-r', $phpCode,
        ];

        $proc = proc_open($cmd, $descriptors, $pipes, null, $mergedEnv);
        $this->assertIsResource($proc, 'Failed to launch subprocess');

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertSame(
            0,
            $exitCode,
            sprintf("Subprocess failed (exit=%d)\nSTDOUT: %s\nSTDERR: %s", $exitCode, (string) $stdout, (string) $stderr),
        );

        $decoded = json_decode((string) $stdout, true);
        $this->assertIsArray($decoded, sprintf("Invalid JSON from subprocess\nSTDOUT: %s\nSTDERR: %s", (string) $stdout, (string) $stderr));

        return $decoded;
    }

    public function testSpanDataDirectApiEquivalence(): void
    {
        $workload = <<<'PHP'
            $root = \DDTrace\start_trace_span();
            $root->name = 'http.request';
            $root->resource = 'GET /orders/{id}';
            $root->type = 'web';
            $root->spanKind = \DDTrace\SpanKind::SERVER;
            $root->component = 'custom-router';
            $root->meta['http.method'] = 'GET';
            $root->meta['http.status_code'] = '200';
            $root->metrics['order.items'] = 3.5;

            $child = \DDTrace\start_span();
            $child->name = 'cache.get';
            $child->resource = 'orders:42';
            $child->type = 'cache';
            $child->spanKind = \DDTrace\SpanKind::CLIENT;
            $child->attributes['cache.hit'] = true;
            $child->attributes['db.instance'] = 'redis-primary';
            $child->peerServiceSources[] = 'db.instance';
            $child->events[] = new \DDTrace\SpanEvent('cache.lookup', ['shard' => 'a']);
            \DDTrace\close_span();

            // Dropped child must not appear in either engine
            $dropped = \DDTrace\start_span();
            $dropped->name = 'noise.span';
            \DDTrace\try_drop_span($dropped);

            // Ignored error child must keep error=false
            $ignored = \DDTrace\start_span();
            $ignored->name = 'soft.check';
            $ignored->resource = 'soft.check';
            $ignored->exception = new \RuntimeException('expected warning');
            $ignored->ignoreError = true;
            \DDTrace\close_span();

            // Real error child must report error=true + error.* attributes
            $err = \DDTrace\start_span();
            $err->name = 'payment.charge';
            $err->resource = 'charge';
            $err->exception = new \RuntimeException('card declined');
            \DDTrace\close_span();

            \DDTrace\close_span();
        PHP;

        $res = $this->runBothEngines($workload);
        $this->assertSame(0, $res['native_leaked_in_otel'], 'Native engine must not double-export bridged spans');
        $this->assertCount(1, $res['native']);
        $this->assertCount(1, $res['otel']);
        $this->assertCount(4, $res['otel'][0]['spans'], 'Dropped span must be excluded');

        $diffs = PayloadDiffHelper::diffChunks($res['native'], $res['otel']);
        $this->assertSame([], $diffs, "Unexpected V1 diffs:\n" . implode("\n", $diffs));
    }

    public function testRealPdoIntegrationEquivalence(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension is required');
        }

        $workload = <<<'PHP'
            $root = \DDTrace\start_trace_span();
            $root->name = 'web.request';
            $root->resource = 'GET /users';
            $root->type = 'web';

            $pdo = new \PDO('sqlite::memory:');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

            $stmt = $pdo->prepare('INSERT INTO users (name) VALUES (?)');
            $stmt->execute(['alice']);

            $rows = $pdo->query('SELECT id, name FROM users')->fetchAll(\PDO::FETCH_ASSOC);

            try {
                $pdo->query('SELECT * FROM non_existent_table');
            } catch (\PDOException $e) {
                // expected error span
            }

            \DDTrace\close_span();
        PHP;

        $res = $this->runBothEngines($workload, [
            'DD_TRACE_PDO_ENABLED' => '1',
            'DD_TRACE_REMOVE_INTEGRATION_SERVICE_NAMES_ENABLED' => '1',
        ]);

        $this->assertSame(0, $res['native_leaked_in_otel'], 'Native engine must not double-export PDO spans');
        $this->assertCount(1, $res['native']);
        $this->assertCount(1, $res['otel']);

        // Verify PDO spans were produced and have exact parity
        $otelNames = array_map(static fn (array $s): string => (string) $s['name'], $res['otel'][0]['spans']);
        $this->assertContains('PDO.__construct', $otelNames);
        $this->assertContains('PDO.exec', $otelNames);
        $this->assertContains('PDO.prepare', $otelNames);
        $this->assertContains('PDOStatement.execute', $otelNames);
        $this->assertContains('PDO.query', $otelNames);

        $diffs = PayloadDiffHelper::diffChunks($res['native'], $res['otel']);
        $this->assertSame([], $diffs, "Unexpected PDO V1 diffs:\n" . implode("\n", $diffs));
    }

    public function testTraceMethodAndInstallHookEquivalence(): void
    {
        $workload = <<<'PHP'
            class DemoService {
                public function fetch(string $key): string {
                    return 'val:' . $key;
                }
                public function compute(int $n): int {
                    return $n * 2;
                }
            }

            \DDTrace\trace_method('DemoService', 'fetch', static function (\DDTrace\SpanData $span, array $args, $ret): void {
                $span->resource = 'DemoService.fetch:' . $args[0];
                $span->type = 'custom';
                $span->spanKind = \DDTrace\SpanKind::INTERNAL;
                $span->attributes['demo.key'] = $args[0];
                $span->attributes['demo.ret'] = $ret;
            });

            \DDTrace\install_hook('DemoService::compute', static function (\DDTrace\HookData $hook): void {
                $span = $hook->span();
                $span->name = 'demo.compute';
                $span->resource = 'compute';
                $span->attributes['demo.input'] = $hook->args[0];
            }, static function (\DDTrace\HookData $hook): void {
                $span = $hook->span();
                $span->attributes['demo.output'] = $hook->returned;
            });

            $root = \DDTrace\start_trace_span();
            $root->name = 'app.entry';
            $root->resource = 'app.entry';

            $svc = new DemoService();
            $svc->fetch('k1');
            $svc->compute(21);

            \DDTrace\close_span();
        PHP;

        $res = $this->runBothEngines($workload);
        $this->assertSame(0, $res['native_leaked_in_otel']);
        $this->assertCount(1, $res['native']);
        $this->assertCount(1, $res['otel']);
        $this->assertCount(3, $res['otel'][0]['spans']);

        $diffs = PayloadDiffHelper::diffChunks($res['native'], $res['otel']);
        $this->assertSame([], $diffs, "Unexpected hook V1 diffs:\n" . implode("\n", $diffs));
    }

    public function testBidirectionalOtelAndDatadogIntegrationInteropAndUserProcessorVisibility(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension is required');
        }

        $autoload = $this->findVendorAutoload();
        $script = sprintf(
            <<<'PHP'
            require %s;

            // User-registered OTel SpanProcessor observing BOTH OTel API and Datadog PDO/hook spans
            $observed = [];
            $userProcessor = new class($observed) implements \OpenTelemetry\SDK\Trace\SpanProcessorInterface {
                public function __construct(private array &$observed) {}
                public function onStart(\OpenTelemetry\SDK\Trace\ReadWriteSpanInterface $span, \OpenTelemetry\Context\ContextInterface $parentContext): void {}
                public function onEnd(\OpenTelemetry\SDK\Trace\ReadableSpanInterface $span): void {
                    $sd = $span->toSpanData();
                    $this->observed[] = [
                        'name' => $sd->getName(),
                        'op' => $sd->getAttributes()->get('operation.name'),
                        'trace_id' => $sd->getContext()->getTraceId(),
                        'span_id' => $sd->getContext()->getSpanId(),
                        'parent_id' => $sd->getParentContext()->isValid() ? $sd->getParentContext()->getSpanId() : null,
                    ];
                }
                public function forceFlush(?\OpenTelemetry\SDK\Common\Future\CancellationInterface $cancellation = null): bool { return true; }
                public function shutdown(?\OpenTelemetry\SDK\Common\Future\CancellationInterface $cancellation = null): bool { return true; }
            };

            \DDTrace\OtelEngine\Bootstrap::reset();
            \DDTrace\OtelEngine\Bootstrap::activate(null, false);
            $registry = \DDTrace\OtelEngine\Bootstrap::getRegistry();
            $exporter = \DDTrace\OtelEngine\Bootstrap::getExporter();
            if ($exporter instanceof \DDTrace\OtelEngine\DatadogExporter) {
                $exporter->setCaptureMode(true, false);
            }
            $processor = new \DDTrace\OtelEngine\DatadogTraceProcessor($exporter, $registry);
            $tp = \OpenTelemetry\SDK\Trace\TracerProvider::builder()
                ->setSampler(new \DDTrace\OtelEngine\DatadogSampler())
                ->setResource(\OpenTelemetry\SDK\Resource\ResourceInfoFactory::emptyResource())
                ->addSpanProcessor($userProcessor)
                ->addSpanProcessor($processor)
                ->build();
            \DDTrace\OtelEngine\SpanDataBridge::setTracerProvider($tp);

            class InteropHelper {
                public function run(\OpenTelemetry\API\Trace\TracerInterface $tracer): void {
                    // Nested OTel API grandchild inside a Datadog trace_method span!
                    $grandchild = $tracer->spanBuilder('otel.grandchild')
                        ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_INTERNAL)
                        ->startSpan();
                    $grandchild->end();
                }
            }

            \DDTrace\trace_method('InteropHelper', 'run', static function (\DDTrace\SpanData $span): void {
                $span->name = 'dd.traced_method';
                $span->resource = 'InteropHelper::run';
            });

            $tracer = $tp->getTracer('interop-test');

            // 1. OTel API root span
            $root = $tracer->spanBuilder('GET /interop')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
                ->setAttribute('http.request.method', 'GET')
                ->startSpan();
            $rootScope = $root->activate();
            $rootTraceId = $root->getContext()->getTraceId();
            $rootSpanId = $root->getContext()->getSpanId();

            // 2. Real Datadog PDOIntegration inside OTel root
            $pdo = new \PDO('sqlite::memory:');
            $pdo->query('SELECT 1');

            // 3. Datadog trace_method wrapping nested OTel API grandchild
            (new InteropHelper())->run($tracer);

            $rootScope->detach();
            $root->end();
            $tp->forceFlush();

            $chunks = $exporter->drainCapturedChunks();
            $nativeLeftover = \dd_trace_serialize_closed_spans();

            echo json_encode([
                'root_trace_id' => $rootTraceId,
                'root_span_id' => $rootSpanId,
                'observed' => $observed,
                'chunk_count' => count($chunks),
                'span_count' => isset($chunks[0]['spans']) ? count($chunks[0]['spans']) : 0,
                'native_leaked' => count($nativeLeftover['chunks'] ?? []),
            ]);
            PHP,
            var_export($autoload, true),
        );

        $out = $this->runSubprocess($script, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_SERVICE' => 'interop-svc',
            'DD_TRACE_ENABLED' => '1',
            'DD_TRACE_CLI_ENABLED' => '1',
            'DD_TRACE_PDO_ENABLED' => '1',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
            'DD_TRACE_SIDECAR_TRACE_SENDER' => '0',
            'DD_TRACE_AGENT_URL' => 'http://127.0.0.1:1',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'false',
        ]);

        $this->assertSame(0, $out['native_leaked'], 'Zero native spans leaked');
        $this->assertSame(1, $out['chunk_count'], 'All OTel + PDO + trace_method spans must belong to ONE unified chunk');
        $this->assertSame(5, $out['span_count'], 'Expected 5 spans: GET /interop, PDO.__construct, PDO.query, dd.traced_method, otel.grandchild');

        $byKey = [];
        foreach ($out['observed'] as $obs) {
            $this->assertSame($out['root_trace_id'], $obs['trace_id'], 'Every span must share the OTel root trace_id');
            $byKey[$obs['name']] = $obs;
            if (is_string($obs['op']) && $obs['op'] !== '' && !isset($byKey[$obs['op']])) {
                $byKey[$obs['op']] = $obs;
            }
        }

        // User OTel SpanProcessor saw Datadog PDO + trace_method spans AND OTel API grandchild!
        $this->assertArrayHasKey('PDO.query', $byKey);
        $this->assertArrayHasKey('dd.traced_method', $byKey);
        $this->assertArrayHasKey('otel.grandchild', $byKey);

        // Parent chain: OTel root -> PDO.query, OTel root -> dd.traced_method -> otel.grandchild
        $this->assertSame($out['root_span_id'], $byKey['PDO.query']['parent_id']);
        $this->assertSame($out['root_span_id'], $byKey['dd.traced_method']['parent_id']);
        $this->assertSame($byKey['dd.traced_method']['span_id'], $byKey['otel.grandchild']['parent_id']);
    }
}
