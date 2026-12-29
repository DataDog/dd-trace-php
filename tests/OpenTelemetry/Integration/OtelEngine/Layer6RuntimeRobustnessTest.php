<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Integration\OtelEngine;

use DDTrace\OtelEngine\DatadogExporter;
use DDTrace\OtelEngine\DatadogSampler;
use DDTrace\OtelEngine\DatadogTraceProcessor;
use DDTrace\OtelEngine\TraceRegistry;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

/**
 * Stage 3 / Layer 6: Runtime robustness validation:
 * - 1,000-span limit chunk splitting (DD_TRACE_SPANS_LIMIT)
 * - Request ending with open/unclosed spans (drain on shutdown without crash/leak)
 * - Throwing user SpanProcessorInterface does not corrupt Datadog processor
 * - pcntl_fork child isolation (no double-export of parent buffered spans)
 * - Long-running worker memory stability across thousands of traces
 *
 * @requires PHP >= 8.2
 */
final class Layer6RuntimeRobustnessTest extends TestCase
{
    public function test_1000_span_limit_splits_chunks_with_consistent_trace_id_and_priority(): void
    {
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('ddtrace extension with export_otel_chunk is required');
        }

        $registry = new TraceRegistry('robust-svc', 'prod');
        $exporter = new DatadogExporter($registry, false, true);
        $processor = new DatadogTraceProcessor($exporter, $registry, 'robust-svc', 1000);
        $tp = new TracerProvider($processor, new DatadogSampler(), ResourceInfoFactory::emptyResource());
        $tracer = $tp->getTracer('limit-test');

        $root = $tracer->spanBuilder('batch.1050')->setSpanKind(SpanKind::KIND_SERVER)->startSpan();
        $scope = $root->activate();
        for ($i = 0; $i < 1049; $i++) {
            $c = $tracer->spanBuilder("op.$i")->startSpan();
            $c->end();
        }
        $scope->detach();
        $root->end();

        $chunks = $exporter->drainCapturedChunks();
        $this->assertCount(2, $chunks, '1,050 spans with limit=1000 must split into 2 chunks (1000 + 50)');
        $this->assertCount(1000, $chunks[0]['spans']);
        $this->assertCount(50, $chunks[1]['spans']);
        $this->assertSame($chunks[0]['trace_id'], $chunks[1]['trace_id']);
        $this->assertSame($chunks[0]['priority'], $chunks[1]['priority']);
        $this->assertSame(0, $registry->activeTraceCount(), 'Registry must be empty after root span ends');
    }

    public function test_request_ending_with_open_spans_flushes_closed_spans_cleanly_on_shutdown(): void
    {
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('ddtrace extension with export_otel_chunk is required');
        }

        $registry = new TraceRegistry('open-svc', 'prod');
        $exporter = new DatadogExporter($registry, false, true);
        $processor = new DatadogTraceProcessor($exporter, $registry, 'open-svc');
        $tp = new TracerProvider($processor, new DatadogSampler(), ResourceInfoFactory::emptyResource());
        $tracer = $tp->getTracer('open-span-test');

        // Root span is leaked (never ended!), while 3 child spans finished
        $root = $tracer->spanBuilder('leaked.root')->startSpan();
        $scope = $root->activate();
        for ($i = 0; $i < 3; $i++) {
            $c = $tracer->spanBuilder("finished.child.$i")->startSpan();
            $c->end();
        }
        // Intentionally do NOT call $root->end(); simulate request end via shutdown()
        $scope->detach();

        $this->assertSame(1, $registry->activeTraceCount());
        $this->assertTrue($tp->shutdown());
        $this->assertSame(0, $registry->activeTraceCount());

        $chunks = $exporter->drainCapturedChunks();
        $this->assertCount(1, $chunks, 'Closed child spans must still be exported on shutdown');
        $this->assertCount(3, $chunks[0]['spans']);
    }

    public function test_throwing_user_processor_does_not_drop_datadog_chunk(): void
    {
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('ddtrace extension with export_otel_chunk is required');
        }

        $throwingProcessor = new class implements ExtendedSpanProcessorInterface {
            public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void {}
            public function onEnding(ReadWriteSpanInterface $span): void {}
            public function onEnd(ReadableSpanInterface $span): void
            {
                throw new \RuntimeException('user processor boom');
            }
            public function forceFlush(?CancellationInterface $cancellation = null): bool { return true; }
            public function shutdown(?CancellationInterface $cancellation = null): bool { return true; }
        };

        $registry = new TraceRegistry('throw-svc', 'prod');
        $exporter = new DatadogExporter($registry, false, true);
        $ddProcessor = new DatadogTraceProcessor($exporter, $registry, 'throw-svc');

        // Per protocol: Datadog's processor runs BEFORE user processors so a throwing
        // user processor cannot prevent Datadog from exporting the completed trace.
        $tp = TracerProvider::builder()
            ->setSampler(new DatadogSampler())
            ->addSpanProcessor($ddProcessor)
            ->addSpanProcessor($throwingProcessor)
            ->setResource(ResourceInfoFactory::emptyResource())
            ->build();

        $span = $tp->getTracer('throw-test')->spanBuilder('GET /safe')->startSpan();
        try {
            $span->end();
        } catch (\RuntimeException $e) {
            $this->assertSame('user processor boom', $e->getMessage());
        }

        $chunks = $exporter->drainCapturedChunks();
        $this->assertCount(1, $chunks, 'Datadog chunk must still export even when a user processor throws');
        $this->assertSame('GET /safe', $chunks[0]['spans'][0]['resource']);
        $this->assertSame(0, $registry->activeTraceCount());
    }

    public function test_pcntl_fork_child_does_not_double_export_parent_buffered_trace(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('pcntl extension is required for fork robustness test');
        }
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('ddtrace extension with export_otel_chunk is required');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'dd_otel_fork_');
        $this->assertIsString($tmpFile);

        try {
            $registry = new TraceRegistry('fork-svc', 'prod');
            $exporter = new DatadogExporter($registry, false, true);
            $processor = new DatadogTraceProcessor($exporter, $registry, 'fork-svc');
            $tp = new TracerProvider($processor, new DatadogSampler(), ResourceInfoFactory::emptyResource());
            $tracer = $tp->getTracer('fork-test');

            // Parent starts root + finishes 1 child BEFORE forking
            $parentRoot = $tracer->spanBuilder('parent.root')->startSpan();
            $parentScope = $parentRoot->activate();
            $preChild = $tracer->spanBuilder('parent.pre_fork_child')->startSpan();
            $preChild->end();

            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'pcntl_fork failed');

            if ($pid === 0) {
                // Child process: start and finish its own trace, then flush & write exported resources
                $parentScope->detach();
                $childRoot = $tracer->spanBuilder('child.own_root')->setParent(false)->startSpan();
                $childRoot->end();
                $tp->forceFlush();

                $resources = [];
                foreach ($exporter->drainCapturedChunks() as $ch) {
                    foreach ($ch['spans'] as $sp) {
                        $resources[] = $sp['resource'];
                    }
                }
                file_put_contents($tmpFile, json_encode($resources));
                exit(0);
            }

            // Parent waits for child, then finishes its own trace
            $status = 0;
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));

            $parentScope->detach();
            $parentRoot->end();

            $parentResources = [];
            foreach ($exporter->drainCapturedChunks() as $ch) {
                foreach ($ch['spans'] as $sp) {
                    $parentResources[] = $sp['resource'];
                }
            }
            $childResources = json_decode((string) file_get_contents($tmpFile), true);

            $this->assertContains('parent.root', $parentResources);
            $this->assertContains('parent.pre_fork_child', $parentResources);
            $this->assertSame(['child.own_root'], $childResources, 'Forked child must NOT re-export parent buffered spans');
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_long_running_worker_memory_stays_flat_across_5000_traces(): void
    {
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('ddtrace extension with export_otel_chunk is required');
        }

        $registry = new TraceRegistry('worker-svc', 'prod');
        // send=false, returnView=false -> exercises full C V1 builder + free without network or capture buffering
        $exporter = new DatadogExporter($registry, false, false);
        $processor = new DatadogTraceProcessor($exporter, $registry, 'worker-svc');
        $tp = new TracerProvider($processor, new DatadogSampler(), ResourceInfoFactory::emptyResource());
        $tracer = $tp->getTracer('leak-test');

        $runBatch = static function (int $count) use ($tracer): void {
            for ($i = 0; $i < $count; $i++) {
                $r = $tracer->spanBuilder('worker.job')->setSpanKind(SpanKind::KIND_SERVER)->startSpan();
                $s = $r->activate();
                for ($j = 0; $j < 4; $j++) {
                    $c = $tracer->spanBuilder("step.$j")->setAttribute('step', $j)->startSpan();
                    $c->end();
                }
                $s->detach();
                $r->end();
            }
        };

        // Warm-up 500 traces (2,500 spans)
        $runBatch(500);
        gc_collect_cycles();
        $memAfterWarmup = memory_get_usage(false);

        // Steady-state 4,500 traces (22,500 spans)
        $runBatch(4500);
        gc_collect_cycles();
        $memAfterSteady = memory_get_usage(false);

        $this->assertSame(0, $registry->activeTraceCount(), 'Registry must retain 0 entries after steady-state traces');
        $this->assertSame(5000, $exporter->getExportedChunks());
        $this->assertSame(25000, $exporter->getExportedSpans());
        $this->assertSame(5000, $exporter->getNativeExportCalls(), 'Must stay <= 1 native export call per trace');

        $deltaBytes = $memAfterSteady - $memAfterWarmup;
        $this->assertLessThan(262144, $deltaBytes, "Memory grew by {$deltaBytes} bytes across 4,500 traces (possible leak)");
    }
}
