<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Integration\OtelEngine;

use DDTrace\OtelEngine\DatadogExporter;
use DDTrace\OtelEngine\DatadogPropagator;
use DDTrace\OtelEngine\DatadogSampler;
use DDTrace\OtelEngine\DatadogTraceProcessor;
use DDTrace\OtelEngine\TraceRegistry;
use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\IdGeneratorInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

/**
 * Stage 2 / Layer 3: Sampling & propagation equivalence across all 5 protocol scenarios:
 *
 * 1. Default sample rate, sampling rules, and rate limiter (deterministic trace IDs)
 * 2. Late keep via manual.keep / manual.drop / error
 * 3. Inbound DD-only, W3C-only, B3 single & multi headers
 * 4. Conflicting DD + W3C headers, baggage limits, tracestate dd= & ot= (th, rv)
 * 5. Header injection before sampling decision (lazy sampling lock-in)
 *
 * @requires PHP >= 8.2
 */
final class Layer3SamplingAndPropagationTest extends TestCase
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
     * @param array<string, string> $env
     * @return array<string, mixed>
     */
    private function runJsonSubprocess(string $phpCode, array $env): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $mergedEnv = array_merge($_ENV, getenv(), [
            'DD_TRACE_ENABLED' => '1',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'DD_TRACE_CLI_ENABLED' => '1',
            'DD_TRACE_AUTO_FLUSH_ENABLED' => '0',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_TRACE_GIT_METADATA_ENABLED' => '0',
            'DD_TRACE_SIDECAR_TRACE_SENDER' => '0',
            'DD_TRACE_AGENT_URL' => 'http://127.0.0.1:1',
            'DD_TRACE_BGS_CONNECT_TIMEOUT' => '1',
            'DD_TRACE_BGS_TIMEOUT' => '1',
        ], $env);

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

        $this->assertSame(0, $exitCode, "Subprocess failed: $stderr");
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $stdout)), static fn (string $l): bool => $l !== ''));
        $decoded = json_decode($lines[count($lines) - 1] ?? '', true);
        $this->assertIsArray($decoded, "Invalid JSON: stdout=$stdout stderr=$stderr");
        return $decoded;
    }

    public function test_scenario_1_deterministic_sample_rate_rules_and_limiter_match_native(): void
    {
        $autoload = $this->findVendorAutoload();

        // Fixed grid of 10 deterministic 128-bit trace IDs so Knuth hashing decisions are 100% reproducible
        $traceIds = [
            '00000000000000010000000000000001',
            '00000000000000010000000000000002',
            '00000000000000010000000000000003',
            '00000000000000010000000000000004',
            '00000000000000010000000000000005',
            '00000000000000010000000000000006',
            '00000000000000010000000000000007',
            '00000000000000010000000000000008',
            '00000000000000010000000000000009',
            '0000000000000001000000000000000a',
        ];

        $rules = json_encode([
            ['service' => 'billing-*', 'name' => 'http.server.request', 'tags' => ['tier' => 'gold'], 'sample_rate' => 1.0],
            ['service' => 'billing-*', 'sample_rate' => 0.5],
        ]);

        // 1a. Reference native engine decisions on fixed trace IDs
        $nativeCode = sprintf(
            <<<'PHP'
            $ids = %s;
            $out = [];
            foreach ($ids as $i => $tid) {
                \dd_trace_serialize_closed_spans();
                $root = \DDTrace\start_trace_span();
                $root->traceId = $tid;
                $root->service = 'billing-api';
                $root->name = 'http.server.request';
                $root->resource = 'POST /pay';
                $root->attributes['tier'] = ($i === 0) ? 'gold' : 'silver';
                \DDTrace\get_priority_sampling();
                \DDTrace\close_span();
                $p = \dd_trace_serialize_closed_spans();
                $c = $p['chunks'][0];
                $out[$tid] = [
                    'priority' => $c['priority'] ?? null,
                    'mechanism' => $c['sampling_mechanism'] ?? null,
                    'rule_psr' => $c['spans'][0]['attributes']['_dd.rule_psr'] ?? null,
                ];
            }
            echo json_encode($out);
            PHP,
            var_export($traceIds, true),
        );

        // 1b. Candidate OTel-SDK engine with custom fixed IdGeneratorInterface
        $otelCode = sprintf(
            <<<'PHP'
            require %s;
            $ids = %s;
            $idGen = new class($ids) implements \OpenTelemetry\SDK\Trace\IdGeneratorInterface {
                private int $idx = 0;
                public function __construct(private array $ids) {}
                public function generateTraceId(): string { return $this->ids[$this->idx++]; }
                public function generateSpanId(): string { return str_pad(dechex($this->idx + 100), 16, '0', STR_PAD_LEFT); }
            };
            $registry = new \DDTrace\OtelEngine\TraceRegistry('billing-api', 'prod');
            $exporter = new \DDTrace\OtelEngine\DatadogExporter($registry, false, true);
            $processor = new \DDTrace\OtelEngine\DatadogTraceProcessor($exporter, $registry, 'billing-api');
            $tp = new \OpenTelemetry\SDK\Trace\TracerProvider(
                $processor,
                new \DDTrace\OtelEngine\DatadogSampler(),
                \OpenTelemetry\SDK\Resource\ResourceInfoFactory::emptyResource(),
                null,
                $idGen,
            );
            $tracer = $tp->getTracer('sampling-test');
            $out = [];
            foreach ($ids as $i => $tid) {
                $span = $tracer->spanBuilder('POST /pay')
                    ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
                    ->setAttribute('http.request.method', 'POST')
                    ->setAttribute('service.name', 'billing-api')
                    ->setAttribute('tier', ($i === 0) ? 'gold' : 'silver')
                    ->startSpan();
                $span->end();
                $chunks = $exporter->drainCapturedChunks();
                $c = $chunks[0];
                $out[$c['trace_id']] = [
                    'priority' => $c['priority'] ?? null,
                    'mechanism' => $c['sampling_mechanism'] ?? null,
                    'rule_psr' => $c['spans'][0]['attributes']['_dd.rule_psr'] ?? null,
                ];
            }
            echo json_encode($out);
            PHP,
            var_export($autoload, true),
            var_export($traceIds, true),
        );

        $env = [
            'DD_SERVICE' => 'billing-api',
            'DD_ENV' => 'prod',
            'DD_TRACE_SAMPLING_RULES' => (string) $rules,
            'DD_TRACE_RATE_LIMIT' => '1000',
        ];

        $nativeRes = $this->runJsonSubprocess($nativeCode, array_merge($env, ['DD_TRACE_ENGINE' => 'native']));
        $otelRes = $this->runJsonSubprocess($otelCode, array_merge($env, ['DD_TRACE_ENGINE' => 'otel']));

        $this->assertSame($nativeRes, $otelRes, 'Sampling rule + rate decisions must match native byte-for-byte on fixed trace IDs');
        // Verify rule 0 (tier:gold, sample_rate=1.0) matched trace 0 and rule 1 (0.5) matched the rest
        $this->assertSame(2, $otelRes[$traceIds[0]]['priority']);
        $this->assertSame(3, $otelRes[$traceIds[0]]['mechanism']); // DD_MECHANISM_RULE
        $this->assertEquals(1.0, $otelRes[$traceIds[0]]['rule_psr']);
        $this->assertEquals(0.5, $otelRes[$traceIds[1]]['rule_psr']);
    }

    public function test_scenario_2_late_keep_manual_keep_and_manual_drop(): void
    {
        $autoload = $this->findVendorAutoload();

        $code = sprintf(
            <<<'PHP'
            require %s;
            $tp = \OpenTelemetry\API\Globals::tracerProvider();
            $exporter = \DDTrace\OtelEngine\Bootstrap::getExporter();
            $exporter->setCaptureMode(true, false);
            $tracer = $tp->getTracer('late-keep-test');

            // Trace 1: default sample rate is 0.0, but child sets manual.keep=true -> USER_KEEP (2), mechanism=4
            $r1 = $tracer->spanBuilder('keep.root')->startSpan();
            $s1 = $r1->activate();
            $c1 = $tracer->spanBuilder('keep.child')->setAttribute('manual.keep', true)->startSpan();
            $c1->end();
            $s1->detach();
            $r1->end();

            // Trace 2: manual.drop=true -> USER_REJECT (-1)
            $r2 = $tracer->spanBuilder('drop.root')->setAttribute('manual.drop', true)->startSpan();
            $r2->end();

            // Trace 3: default 0.0 without override -> AUTO_REJECT (0)
            $r3 = $tracer->spanBuilder('default.root')->startSpan();
            $r3->end();

            $chunks = $exporter->drainCapturedChunks();
            $out = [];
            foreach ($chunks as $ch) {
                $rootRes = '';
                foreach ($ch['spans'] as $sp) {
                    if (!isset($sp['parent_id'])) {
                        $rootRes = $sp['resource'];
                    }
                }
                $out[$rootRes] = [
                    'priority' => $ch['priority'] ?? null,
                    'mechanism' => $ch['sampling_mechanism'] ?? null,
                ];
            }
            echo json_encode($out);
            PHP,
            var_export($autoload, true),
        );

        $res = $this->runJsonSubprocess($code, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_SAMPLE_RATE' => '0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
        ]);

        $this->assertSame(['priority' => 2, 'mechanism' => 4], $res['keep.root']);
        $this->assertSame(-1, $res['drop.root']['priority']);
        // DD_TRACE_SAMPLE_RATE=0 evaluates as USER_REJECT (-1) via rule mechanism, matching native priority_sampling.c
        $this->assertSame(-1, $res['default.root']['priority']);
    }

    public function test_scenario_3_and_4_propagation_styles_conflicts_tracestate_and_baggage_limits(): void
    {
        if (!interface_exists(\OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface::class)) {
            $this->markTestSkipped('Requires open-telemetry/sdk >= 1.16');
        }

        $registry = new TraceRegistry('prop-svc', 'prod');
        $propagator = new DatadogPropagator(
            $registry,
            ['datadog', 'tracecontext', 'b3', 'b3 single header', 'baggage'],
            ['datadog', 'tracecontext', 'baggage'],
        );

        // 3a. Inbound DD-only with 128-bit _dd.p.tid, origin, _dd.p.dm, and custom _dd.p.usr.id
        $ddCarrier = [
            'x-datadog-trace-id' => '1234567890123456789',
            'x-datadog-parent-id' => '9876543210987654321',
            'x-datadog-sampling-priority' => '2',
            'x-datadog-origin' => 'synthetics',
            'x-datadog-tags' => '_dd.p.tid=6543210fedcba987,_dd.p.dm=-4,_dd.p.usr.id=alice',
        ];
        $ctxDd = $propagator->extract($ddCarrier, null, Context::getRoot());
        $scDd = Span::fromContext($ctxDd)->getContext();
        $this->assertTrue($scDd->isValid());
        $this->assertTrue($scDd->isRemote());
        $this->assertStringStartsWith('6543210fedcba987', $scDd->getTraceId());
        $this->assertSame(2, $ctxDd->get(DatadogPropagator::propagatedPriorityKey()));
        $metaDd = $ctxDd->get(DatadogPropagator::propagatedMetaKey());
        $this->assertSame('synthetics', $metaDd['origin']);
        $this->assertSame('-4', $metaDd['dm']);
        $this->assertSame(['_dd.p.usr.id' => 'alice'], $metaDd['tags']);

        // 3b. Inbound W3C-only with dd= + ot= (th, rv) + third-party vendor
        $w3cCarrier = [
            'traceparent' => '00-0123456789abcdef1122334455667788-fedcba9876543210-01',
            'tracestate' => 'dd=s:2;o:rum;p:0011223344556677;t.dm:-3;t.usr.id:bob~1,ot=th:8;rv:abcdef12345678,acme=foo',
        ];
        $ctxW3c = $propagator->extract($w3cCarrier, null, Context::getRoot());
        $scW3c = Span::fromContext($ctxW3c)->getContext();
        $this->assertSame('0123456789abcdef1122334455667788', $scW3c->getTraceId());
        $this->assertSame('fedcba9876543210', $scW3c->getSpanId());
        $this->assertSame(2, $ctxW3c->get(DatadogPropagator::propagatedPriorityKey()));
        $metaW3c = $ctxW3c->get(DatadogPropagator::propagatedMetaKey());
        $this->assertSame('rum', $metaW3c['origin']);
        $this->assertSame('-3', $metaW3c['dm']);
        $this->assertSame(['_dd.p.usr.id' => 'bob=1'], $metaW3c['tags']);
        $this->assertSame('8', $metaW3c['otel_th']);
        $this->assertSame('abcdef12345678', $metaW3c['otel_rv']);
        $this->assertSame('acme=foo', $metaW3c['tracestate']);
        $this->assertSame('0011223344556677', $metaW3c['span_attrs']['_dd.parent_id']);

        // 3c. Inbound B3 single header ('d' -> USER_KEEP=2) and B3 multi
        $b3Single = $propagator->extract(['b3' => '0123456789abcdef1122334455667788-1111222233334444-d'], null, Context::getRoot());
        $this->assertSame('0123456789abcdef1122334455667788', Span::fromContext($b3Single)->getContext()->getTraceId());
        $this->assertSame(2, $b3Single->get(DatadogPropagator::propagatedPriorityKey()));

        $b3Multi = $propagator->extract([
            'x-b3-traceid' => 'abcdef0123456789',
            'x-b3-spanid' => '1122334455667788',
            'x-b3-sampled' => '0',
        ], null, Context::getRoot());
        $this->assertSame('0000000000000000abcdef0123456789', Span::fromContext($b3Multi)->getContext()->getTraceId());
        $this->assertSame(0, $b3Multi->get(DatadogPropagator::propagatedPriorityKey()));

        // 4a. Conflicting DD + W3C headers: SAME trace ID with different parent IDs merges tracestate + _dd.parent_id
        $sameTraceConflict = [
            'x-datadog-trace-id' => '1', // 0000000000000001
            'x-datadog-parent-id' => '2', // 0000000000000002
            'x-datadog-sampling-priority' => '1',
            'x-datadog-tags' => '_dd.p.tid=0123456789abcdef',
            'traceparent' => '00-0123456789abcdef0000000000000001-0000000000000099-01',
            'tracestate' => 'ot=th:c;rv:1234567890abcd,vendor=keepme',
        ];
        $ctxMerged = $propagator->extract($sameTraceConflict, null, Context::getRoot());
        $scMerged = Span::fromContext($ctxMerged)->getContext();
        $this->assertSame('0123456789abcdef0000000000000001', $scMerged->getTraceId());
        $this->assertSame('0000000000000099', $scMerged->getSpanId()); // W3C parent wins on same trace
        $metaMerged = $ctxMerged->get(DatadogPropagator::propagatedMetaKey());
        $this->assertSame('0000000000000002', $metaMerged['span_attrs']['_dd.parent_id']); // Last DD parent preserved
        $this->assertSame('vendor=keepme', $metaMerged['tracestate']);
        $this->assertSame('c', $metaMerged['otel_th']);

        // 4b. Conflicting DD + W3C headers: DIFFERENT trace IDs keeps first configured extraction style (datadog)
        $diffTraceConflict = [
            'x-datadog-trace-id' => '100',
            'x-datadog-parent-id' => '200',
            'x-datadog-sampling-priority' => '1',
            'traceparent' => '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-00',
        ];
        $ctxDiff = $propagator->extract($diffTraceConflict, null, Context::getRoot());
        $this->assertSame('00000000000000000000000000000064', Span::fromContext($ctxDiff)->getContext()->getTraceId());
        $this->assertSame(1, $ctxDiff->get(DatadogPropagator::propagatedPriorityKey()));

        // 4c. Conflicting dd=s: sign vs traceparent sampled flag keeps traceparent sign
        $signConflict = [
            'traceparent' => '00-0123456789abcdef1122334455667788-fedcba9876543210-00',
            'tracestate' => 'dd=s:2',
        ];
        $ctxSign = $propagator->extract($signConflict, null, Context::getRoot());
        $this->assertSame(0, $ctxSign->get(DatadogPropagator::propagatedPriorityKey()));

        // 4d. Malformed baggage header is discarded entirely (matching distributed_tracing_headers.c:260)
        $badBaggage = $propagator->extract(['baggage' => 'k1=v1,malformed_entry,k2=v2'], null, Context::getRoot());
        $this->assertTrue(Baggage::fromContext($badBaggage)->isEmpty());
    }

    public function test_scenario_4_baggage_limits_enforced_from_env(): void
    {
        $autoload = $this->findVendorAutoload();

        $code = sprintf(
            <<<'PHP'
            require %s;
            $prop = \OpenTelemetry\API\Globals::propagator();
            $ctx = $prop->extract(['baggage' => 'a=1,b=2,c=3,d=4'], null, \OpenTelemetry\Context\Context::getRoot());
            $bag = \OpenTelemetry\API\Baggage\Baggage::fromContext($ctx);
            $extractedKeys = [];
            foreach ($bag->getAll() as $k => $entry) {
                $extractedKeys[$k] = $entry->getValue();
            }
            echo json_encode(['extracted' => $extractedKeys]);
            PHP,
            var_export($autoload, true),
        );

        $res = $this->runJsonSubprocess($code, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_BAGGAGE_MAX_ITEMS' => '2',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
        ]);

        $this->assertSame(['a' => '1', 'b' => '2'], $res['extracted']);
    }

    public function test_scenario_5_injection_before_root_end_locks_in_sampling_decision(): void
    {
        $autoload = $this->findVendorAutoload();

        $code = sprintf(
            <<<'PHP'
            require %s;
            $tp = \OpenTelemetry\API\Globals::tracerProvider();
            $exporter = \DDTrace\OtelEngine\Bootstrap::getExporter();
            $exporter->setCaptureMode(true, false);
            $prop = \OpenTelemetry\API\Globals::propagator();
            $tracer = $tp->getTracer('inject-before-decision');

            $root = $tracer->spanBuilder('http.in')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
                ->setAttribute('http.request.method', 'GET')
                ->startSpan();
            $scope = $root->activate();

            // Inject outbound headers BEFORE root span ends!
            $outbound = [];
            $prop->inject($outbound);

            $child = $tracer->spanBuilder('http.out')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->startSpan();
            $child->end();

            $scope->detach();
            $root->end();

            $chunks = $exporter->drainCapturedChunks();
            echo json_encode([
                'outbound' => $outbound,
                'chunk_priority' => $chunks[0]['priority'] ?? null,
                'chunk_mechanism' => $chunks[0]['sampling_mechanism'] ?? null,
                'chunk_trace_id' => $chunks[0]['trace_id'] ?? null,
            ]);
            PHP,
            var_export($autoload, true),
        );

        $res = $this->runJsonSubprocess($code, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_SAMPLE_RATE' => '1.0',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
        ]);

        $outbound = $res['outbound'];
        $this->assertArrayHasKey('x-datadog-sampling-priority', $outbound);
        $this->assertArrayHasKey('traceparent', $outbound);
        $this->assertArrayHasKey('tracestate', $outbound);

        // Outgoing header priority MUST equal exported chunk priority
        $this->assertSame((string) $res['chunk_priority'], $outbound['x-datadog-sampling-priority']);
        $this->assertStringContainsString('dd=s:' . $res['chunk_priority'], $outbound['tracestate']);
        $this->assertStringContainsString($res['chunk_trace_id'], $outbound['traceparent']);
    }
}
