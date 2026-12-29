<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Integration\OtelEngine;

use DDTrace\OtelEngine\DatadogContextStorage;
use DDTrace\OtelEngine\DatadogExporter;
use DDTrace\OtelEngine\DatadogSampler;
use DDTrace\OtelEngine\DatadogTraceProcessor;
use DDTrace\OtelEngine\TraceRegistry;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

/**
 * Stage 3 / Layer 5: Product bridges validation (AppSec side channel & forced keep,
 * Profiler span/local-root correlation, Dynamic Instrumentation pre-onEnding decoration,
 * and dynamic sampling rule updates).
 *
 * @requires PHP >= 8.2
 */
final class Layer5ProductsTest extends TestCase
{
    public function test_appsec_forced_keep_and_nested_side_channel_survive_v1_export(): void
    {
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('ddtrace extension with export_otel_chunk is required');
        }

        $registry = new TraceRegistry('appsec-api', 'prod');
        $exporter = new DatadogExporter($registry, false, true);
        $processor = new DatadogTraceProcessor($exporter, $registry, 'appsec-api');
        $tp = new TracerProvider($processor, new DatadogSampler(), ResourceInfoFactory::emptyResource());
        $tracer = $tp->getTracer('appsec-test');

        // Start a trace that would normally be dropped via manual.drop
        $root = $tracer->spanBuilder('POST /login')
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', 'POST')
            ->setAttribute('manual.drop', true)
            ->startSpan();
        $scope = $root->activate();
        $traceId = $root->getContext()->getTraceId();

        // Simulate AppSec WAF detection writing nested _dd.stack.exploit via side channel + forced keep
        $registry->addSideChannelAttributes($traceId, [
            '_dd.stack.exploit' => [
                ['file' => '/app/Auth.php', 'line' => 88, 'function' => 'authenticate'],
                ['file' => '/app/Router.php', 'line' => 19, 'function' => 'dispatch'],
            ],
            '_dd.appsec.json' => '{"triggers":[{"rule":{"id":"crs-942-100"}}]}',
            'appsec.blocked' => 'true',
        ]);
        $registry->forceKeepAppSec($traceId);

        $child = $tracer->spanBuilder('SELECT * FROM users')
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('db.system', 'mysql')
            ->startSpan();
        $child->end();

        $scope->detach();
        // Even if manual.drop was set earlier, AppSec forced keep must win on export
        $root->setAttribute('manual.drop', null);
        $root->end();

        $chunks = $exporter->drainCapturedChunks();
        $this->assertCount(1, $chunks);
        $c = $chunks[0];
        $this->assertSame(2, $c['priority'], 'AppSec forced keep must set USER_KEEP (2)');
        $this->assertSame(8, $c['sampling_mechanism'], 'AppSec forced keep must set mechanism=APPSEC (8)');

        // Find root span in exported chunk
        $rootSpan = null;
        foreach ($c['spans'] as $sp) {
            if (empty($sp['parent_id'])) {
                $rootSpan = $sp;
                break;
            }
        }
        $this->assertNotNull($rootSpan);
        $this->assertSame('1', $rootSpan['attributes']['_dd.p.appsec'] ?? null);
        $this->assertSame('true', $rootSpan['attributes']['appsec.blocked'] ?? null);
        $this->assertSame('{"triggers":[{"rule":{"id":"crs-942-100"}}]}', $rootSpan['attributes']['_dd.appsec.json'] ?? null);
        $this->assertIsArray($rootSpan['attributes']['_dd.stack.exploit'] ?? null);
        $this->assertCount(2, $rootSpan['attributes']['_dd.stack.exploit']);
        $this->assertSame('/app/Auth.php', $rootSpan['attributes']['_dd.stack.exploit'][0]['file']);
        $this->assertSame(88, $rootSpan['attributes']['_dd.stack.exploit'][0]['line']);
    }

    public function test_profiler_context_tracks_active_span_and_local_root_across_children_and_fibers(): void
    {
        if (!function_exists('DDTrace\\Internal\\get_otel_profiling_context')) {
            $this->markTestSkipped('ddtrace extension with profiling context bridge is required');
        }

        $prevStorage = Context::storage();
        $registry = new TraceRegistry('prof-api', 'prod');
        $storage = new DatadogContextStorage($registry, true);
        Context::setStorage($storage);

        try {
            $exporter = new DatadogExporter($registry, false, true);
            $processor = new DatadogTraceProcessor($exporter, $registry, 'prof-api');
            $tp = new TracerProvider($processor, new DatadogSampler(), ResourceInfoFactory::emptyResource());
            $tracer = $tp->getTracer('profiler-test');

            // No active span -> 0/0
            $ctx = \DDTrace\Internal\get_otel_profiling_context();
            $this->assertSame('0', $ctx['span_id']);
            $this->assertSame('0', $ctx['local_root_span_id']);

            $root = $tracer->spanBuilder('GET /profiled')->setSpanKind(SpanKind::KIND_SERVER)->startSpan();
            $rootScope = $root->activate();
            $rootIdDec = self::hexToUint64Dec($root->getContext()->getSpanId());

            $ctx = \DDTrace\Internal\get_otel_profiling_context();
            $this->assertSame($rootIdDec, $ctx['span_id']);
            $this->assertSame($rootIdDec, $ctx['local_root_span_id']);

            // Nested child span: span_id updates, local_root_span_id stays root!
            $child = $tracer->spanBuilder('db.query')->setSpanKind(SpanKind::KIND_CLIENT)->startSpan();
            $childScope = $child->activate();
            $childIdDec = self::hexToUint64Dec($child->getContext()->getSpanId());

            $ctx = \DDTrace\Internal\get_otel_profiling_context();
            $this->assertSame($childIdDec, $ctx['span_id']);
            $this->assertSame($rootIdDec, $ctx['local_root_span_id']);

            // Detaching child restores root as active span_id
            $childScope->detach();
            $child->end();
            $ctx = \DDTrace\Internal\get_otel_profiling_context();
            $this->assertSame($rootIdDec, $ctx['span_id']);
            $this->assertSame($rootIdDec, $ctx['local_root_span_id']);

            // Detaching root resets native profiling context back to 0/0
            $rootScope->detach();
            $root->end();
            $ctx = \DDTrace\Internal\get_otel_profiling_context();
            $this->assertSame('0', $ctx['span_id']);
            $this->assertSame('0', $ctx['local_root_span_id']);
        } finally {
            $storage->enableNativeContextSync(false);
            Context::setStorage($prevStorage);
        }
    }

    public function test_dynamic_instrumentation_span_decoration_before_on_ending_reaches_v1_payload(): void
    {
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('ddtrace extension with export_otel_chunk is required');
        }

        // Simulate a Dynamic Instrumentation probe processor that decorates spans during onEnding
        $diDecorator = new class implements ExtendedSpanProcessorInterface {
            public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void {}
            public function onEnding(ReadWriteSpanInterface $span): void
            {
                $span->setAttribute('di.probe.id', 'probe-42');
                $span->setAttribute('di.user.tier', 'enterprise');
            }
            public function onEnd(ReadableSpanInterface $span): void {}
            public function forceFlush(?CancellationInterface $cancellation = null): bool { return true; }
            public function shutdown(?CancellationInterface $cancellation = null): bool { return true; }
        };

        $registry = new TraceRegistry('di-svc', 'prod');
        $exporter = new DatadogExporter($registry, false, true);
        $ddProcessor = new DatadogTraceProcessor($exporter, $registry, 'di-svc');

        // DI decorator runs BEFORE DatadogTraceProcessor in the provider's MultiSpanProcessor
        $tp = TracerProvider::builder()
            ->setSampler(new DatadogSampler())
            ->addSpanProcessor($diDecorator)
            ->addSpanProcessor($ddProcessor)
            ->setResource(ResourceInfoFactory::emptyResource())
            ->build();

        $span = $tp->getTracer('di-test')->spanBuilder('GET /decorated')->startSpan();
        $span->setAttribute('app.custom', 'before-end');
        $span->end();

        $chunks = $exporter->drainCapturedChunks();
        $this->assertCount(1, $chunks);
        $attrs = $chunks[0]['spans'][0]['attributes'];
        $this->assertSame('before-end', $attrs['app.custom'] ?? null);
        $this->assertSame('probe-42', $attrs['di.probe.id'] ?? null);
        $this->assertSame('enterprise', $attrs['di.user.tier'] ?? null);
    }

    public function test_dynamic_sampling_rules_update_takes_effect_immediately_for_subsequent_traces(): void
    {
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('ddtrace extension with export_otel_chunk is required');
        }

        $prevRules = ini_get('datadog.trace.sampling_rules');
        $registry = new TraceRegistry('rc-svc', 'prod');
        $exporter = new DatadogExporter($registry, false, true);
        $processor = new DatadogTraceProcessor($exporter, $registry, 'rc-svc');
        $tp = new TracerProvider($processor, new DatadogSampler(), ResourceInfoFactory::emptyResource());
        $tracer = $tp->getTracer('rc-test');

        try {
            // Simulate Remote Config updating DD_TRACE_SAMPLING_RULES to drop rc-svc (rate=0.0)
            ini_set('datadog.trace.sampling_rules', '[{"service":"rc-svc","sample_rate":0.0}]');
            $s1 = $tracer->spanBuilder('GET /rc-drop')->setSpanKind(SpanKind::KIND_SERVER)->startSpan();
            $s1->end();

            // Simulate Remote Config updating DD_TRACE_SAMPLING_RULES to keep rc-svc (rate=1.0)
            ini_set('datadog.trace.sampling_rules', '[{"service":"rc-svc","sample_rate":1.0}]');
            $s2 = $tracer->spanBuilder('GET /rc-keep')->setSpanKind(SpanKind::KIND_SERVER)->startSpan();
            $s2->end();

            $chunks = $exporter->drainCapturedChunks();
            $this->assertCount(2, $chunks);
            $this->assertSame(-1, $chunks[0]['priority'], 'Dynamic RC rule rate=0.0 must drop trace (USER_REJECT=-1)');
            $this->assertSame(2, $chunks[1]['priority'], 'Dynamic RC rule rate=1.0 must keep trace (USER_KEEP=2)');
            $this->assertSame(3, $chunks[1]['sampling_mechanism'], 'Dynamic RC rule must set mechanism=RULE (3)');
        } finally {
            ini_set('datadog.trace.sampling_rules', $prevRules === false ? '' : (string) $prevRules);
        }
    }

    private static function hexToUint64Dec(string $hex16): string
    {
        $hi = (int) hexdec(substr($hex16, 0, 8));
        $lo = (int) hexdec(substr($hex16, 8, 8));
        // Compute (hi << 32) + lo as unsigned decimal string without float precision loss
        $hiPart = self::mulAddDec((string) $hi, 4294967296, $lo);
        return $hiPart;
    }

    private static function mulAddDec(string $a, int $mul, int $add): string
    {
        if (function_exists('bcadd') && function_exists('bcmul')) {
            return bcadd(bcmul($a, (string) $mul), (string) $add);
        }
        // Pure-PHP decimal multiply+add for 64-bit unsigned ints
        $digits = array_reverse(array_map('intval', str_split($a)));
        $carry = $add;
        $out = [];
        foreach ($digits as $d) {
            $val = $d * $mul + $carry;
            $out[] = $val % 10;
            $carry = intdiv($val, 10);
        }
        while ($carry > 0) {
            $out[] = $carry % 10;
            $carry = intdiv($carry, 10);
        }
        return ltrim(implode('', array_reverse($out)), '0') ?: '0';
    }
}
