<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Integration\SDK;

use DDTrace\Tests\Common\BaseTestCase;
use DDTrace\Tests\Common\SpanAssertionTrait;
use DDTrace\Tests\Common\TracerTestTrait;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextStorage;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\Behavior\SpanExporterTrait;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;

/**
 * @coversNothing
 */
class SpanProcessorTest extends BaseTestCase
{
    use TracerTestTrait, SpanAssertionTrait;

    public function ddSetUp(): void
    {
        \dd_trace_serialize_closed_spans();
        self::putEnv("DD_TRACE_GENERATE_ROOT_SPAN=0");
        parent::ddSetUp();
    }

    public function ddTearDown()
    {
        Context::setStorage(new ContextStorage()); // Reset OpenTelemetry context
        self::putEnv("DD_TRACE_GENERATE_ROOT_SPAN=");
        parent::ddTearDown();
        \dd_trace_serialize_closed_spans();
    }

    public function test_parent_context_should_be_passed_to_span_processor(): void
    {
        $parentContext = Context::getRoot();

        $spanProcessor = $this->createMock(SpanProcessorInterface::class);
        $spanProcessor
            ->expects($this->once())
            ->method('onStart')
            ->with($this->isInstanceOf(SpanInterface::class), $this->equalTo($parentContext))
        ;

        $tracerProvider = new TracerProvider($spanProcessor);
        $tracer = $tracerProvider->getTracer('OpenTelemetry.Test');
        $tracer->spanBuilder('test.span')->setParent($parentContext)->startSpan();
    }

    public function test_current_context_should_be_passed_to_span_processor_by_default(): void
    {
        $currentContext = Context::getCurrent();

        $spanProcessor = $this->createMock(SpanProcessorInterface::class);
        $spanProcessor
            ->expects($this->once())
            ->method('onStart')
            ->with($this->isInstanceOf(SpanInterface::class), $this->equalTo($currentContext))
        ;

        $tracerProvider = new TracerProvider($spanProcessor);
        $tracer = $tracerProvider->getTracer('OpenTelemetry.Test');
        $tracer->spanBuilder('test.span')->startSpan();
    }

    public function test_overwrite_span_resource_in_span_processor(): void
    {
        $overwriteSpanProcessor = new class implements SpanProcessorInterface {
            public function onStart(SpanInterface $span, ContextInterface $parentContext): void
            {
                $span->updateName('overwritten');
            }

            public function onEnd(ReadableSpanInterface $span): void
            {
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
            }

            /**
             * @inheritDoc
             */
            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
            }
        };

        $traces = $this->isolateTracer(function () use ($overwriteSpanProcessor) {
            $tracer =  (new TracerProvider($overwriteSpanProcessor))->getTracer('OpenTelemetry.Test');
            $span = $tracer->spanBuilder('test.span')->startSpan();
            $span->end();
        });

        $span = $traces[0]['spans'][0];
        $this->assertSame('overwritten', $span['resource']);
    }

    public function test_span_exporter_to_array(): void
    {
        $spanExporter = new class implements SpanExporterInterface
        {
            use SpanExporterTrait;

            private array $spans = [];

            public function __construct(?array $spans = null)
            {
                $this->spans = $spans ?? [];
            }

            protected function doExport(iterable $spans): bool
            {
                foreach ($spans as $span) {
                    $this->spans[] = $span;
                }

                return true;
            }

            public function getSpans(): array
            {
                return $this->spans;
            }

            public function getStorage(): array
            {
                return $this->spans;
            }
        };

        $tracerProvider = new TracerProvider(new SimpleSpanProcessor($spanExporter));
        $tracer = $tracerProvider->getTracer('OpenTelemetry.Test');

        $span = $tracer->spanBuilder('test.span')->startSpan();
        $span->end();

        $this->assertCount(1, $spanExporter->getSpans());
        $this->assertSame($span->getContext(), $spanExporter->getSpans()[0]->getContext());
    }

    public function test_extended_span_processor_on_ending_mutates_span_before_on_end(): void
    {
        if (!interface_exists(ExtendedSpanProcessorInterface::class)) {
            $this->markTestSkipped('ExtendedSpanProcessorInterface is not available in this SDK version');
        }

        $events = [];
        $processor = new class ($events) implements ExtendedSpanProcessorInterface {
            /** @var array<int, array<string, mixed>> */
            private array $events;

            public function __construct(array &$events)
            {
                $this->events = &$events;
            }

            public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
            {
                $this->events[] = ['hook' => 'onStart', 'recording' => $span->isRecording(), 'ended' => $span->hasEnded()];
            }

            public function onEnding(ReadWriteSpanInterface $span): void
            {
                $this->events[] = [
                    'hook' => 'onEnding',
                    'recording' => $span->isRecording(),
                    'ended' => $span->hasEnded(),
                    'end_epoch_nanos' => $span->toSpanData()->getEndEpochNanos(),
                ];
                // Re-entrant end() must be a no-op
                $span->end();
                $span->updateName('resource.from.onEnding');
                $span->setAttribute('ending.tag', 'applied');
                $span->setAttribute('operation.name', 'custom.op');
                $span->setStatus(StatusCode::STATUS_ERROR, 'ending error');
            }

            public function onEnd(ReadableSpanInterface $span): void
            {
                $this->events[] = [
                    'hook' => 'onEnd',
                    'recording' => $span->isRecording(),
                    'ended' => $span->hasEnded(),
                    'name' => $span->getName(),
                    'attr' => $span->getAttribute('ending.tag'),
                ];
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }

            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }
        };

        $explicitEnd = null;
        $traces = $this->isolateTracer(function () use ($processor, &$explicitEnd) {
            // Multiple processors go through MultiSpanProcessor, which also forwards onEnding.
            $noop = new class implements SpanProcessorInterface {
                public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void {}
                public function onEnd(ReadableSpanInterface $span): void {}
                public function shutdown(?CancellationInterface $cancellation = null): bool { return true; }
                public function forceFlush(?CancellationInterface $cancellation = null): bool { return true; }
            };
            $tracer = (new TracerProvider([$processor, $noop]))->getTracer('OpenTelemetry.Test');
            $span = $tracer->spanBuilder('initial.span')->startSpan();
            $explicitEnd = $span->getStartEpochNanos() + 5_000_000;
            $span->end($explicitEnd);
        });

        $this->assertCount(3, $events);
        $this->assertSame('onStart', $events[0]['hook']);
        $this->assertSame('onEnding', $events[1]['hook']);
        $this->assertTrue($events[1]['recording']);
        $this->assertFalse($events[1]['ended']);
        $this->assertSame($explicitEnd, $events[1]['end_epoch_nanos']);
        $this->assertSame('onEnd', $events[2]['hook']);
        $this->assertFalse($events[2]['recording']);
        $this->assertTrue($events[2]['ended']);
        $this->assertSame('resource.from.onEnding', $events[2]['name']);
        $this->assertSame('applied', $events[2]['attr']);

        $ddSpan = $traces[0]['spans'][0];
        $this->assertSame('resource.from.onEnding', $ddSpan['resource']);
        $this->assertSame('custom.op', $ddSpan['name']);
        $this->assertSame('applied', $ddSpan['attributes']['ending.tag'] ?? null);
        $this->assertSame('ending error', $ddSpan['attributes']['error.message'] ?? null);
    }

    public function test_extended_span_processor_on_ending_exception_still_closes_span(): void
    {
        if (!interface_exists(ExtendedSpanProcessorInterface::class)) {
            $this->markTestSkipped('ExtendedSpanProcessorInterface is not available in this SDK version');
        }

        $onEndCalled = false;
        $processor = new class ($onEndCalled) implements ExtendedSpanProcessorInterface {
            private bool $onEndCalled;

            public function __construct(bool &$onEndCalled)
            {
                $this->onEndCalled = &$onEndCalled;
            }

            public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void {}

            public function onEnding(ReadWriteSpanInterface $span): void
            {
                throw new \RuntimeException('boom in onEnding');
            }

            public function onEnd(ReadableSpanInterface $span): void
            {
                $this->onEndCalled = true;
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool { return true; }
            public function forceFlush(?CancellationInterface $cancellation = null): bool { return true; }
        };

        $caught = null;
        $endedAfter = false;
        $traces = $this->isolateTracer(function () use ($processor, &$caught, &$endedAfter) {
            $tracer = (new TracerProvider($processor))->getTracer('OpenTelemetry.Test');
            $span = $tracer->spanBuilder('throwing.span')->startSpan();
            try {
                $span->end();
            } catch (\RuntimeException $e) {
                $caught = $e->getMessage();
            }
            $endedAfter = $span->hasEnded();
        });

        $this->assertSame('boom in onEnding', $caught);
        $this->assertTrue($endedAfter);
        $this->assertFalse($onEndCalled);
        $this->assertCount(1, $traces[0]['spans']);
    }
}
