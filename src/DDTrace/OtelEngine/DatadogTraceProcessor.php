<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * ExtendedSpanProcessorInterface implementation for the OTel-SDK engine mode.
 *
 * - onStart(): registers the span in TraceRegistry (pure PHP, zero native calls)
 * - onEnding(): finishes Datadog attributes while the span is still recording
 *   (pure PHP, zero native calls, zero ImmutableSpan allocation)
 * - onEnd(): buffers finished spans until local root completes (or spansLimit),
 *   evaluates sampling once per trace, and hands off the chunk to the exporter
 *   in a single export() call.
 */
final class DatadogTraceProcessor implements ExtendedSpanProcessorInterface
{
    private bool $shutdown = false;
    private readonly string $defaultService;
    private readonly int $spansLimit;

    public function __construct(
        private readonly SpanExporterInterface $exporter,
        private readonly TraceRegistry $registry,
        ?string $defaultService = null,
        ?int $spansLimit = null,
    ) {
        $this->defaultService = $defaultService ?? self::resolveDefaultService();
        $this->spansLimit = $spansLimit ?? self::resolveSpansLimit();
    }

    public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
    {
        if ($this->shutdown) {
            return;
        }

        $context = $span->getContext();
        $parentSpanContext = $span->getParentContext();
        $hasRemoteParent = $parentSpanContext->isValid() && $parentSpanContext->isRemote();
        $isLocalRoot = !$parentSpanContext->isValid() || $hasRemoteParent;

        $propagatedPriority = null;
        $origin = null;
        $propagatedTags = [];
        $propagatedDm = null;
        $tracestate = null;
        $otelRv = null;
        $otelTh = null;

        if ($hasRemoteParent) {
            $prio = $parentContext->get(DatadogPropagator::propagatedPriorityKey());
            if (\is_int($prio)) {
                $propagatedPriority = $prio;
            }
            $meta = $parentContext->get(DatadogPropagator::propagatedMetaKey());
            if (\is_array($meta)) {
                $origin = isset($meta['origin']) && \is_string($meta['origin']) ? $meta['origin'] : null;
                $propagatedTags = isset($meta['tags']) && \is_array($meta['tags']) ? $meta['tags'] : [];
                $propagatedDm = isset($meta['dm']) && \is_string($meta['dm']) ? $meta['dm'] : null;
                $tracestate = isset($meta['tracestate']) && \is_string($meta['tracestate']) ? $meta['tracestate'] : null;
                $otelRv = isset($meta['otel_rv']) && \is_string($meta['otel_rv']) ? $meta['otel_rv'] : null;
                $otelTh = isset($meta['otel_th']) && \is_string($meta['otel_th']) ? $meta['otel_th'] : null;

                // Apply extracted non-_dd.p.* diagnostic tags (e.g. _dd.parent_id, _dd.propagation_error) to local root span
                if (isset($meta['span_attrs']) && \is_array($meta['span_attrs'])) {
                    foreach ($meta['span_attrs'] as $ak => $av) {
                        $span->setAttribute((string) $ak, $av);
                    }
                }
            }
        } else {
            // Standalone x-datadog-origin without valid trace id (matching distributed_tracing_headers.c:568)
            $meta = $parentContext->get(DatadogPropagator::propagatedMetaKey());
            if (\is_array($meta) && isset($meta['origin']) && \is_string($meta['origin'])) {
                $origin = $meta['origin'];
            }
        }

        $this->registry->onSpanStart(
            $context->getTraceId(),
            $context->getSpanId(),
            $isLocalRoot,
            $hasRemoteParent,
            $propagatedPriority,
            $origin,
            $propagatedTags,
            $propagatedDm,
            $tracestate,
            $otelRv,
            $otelTh,
        );
    }

    public function onEnding(ReadWriteSpanInterface $span): void
    {
        if ($this->shutdown) {
            return;
        }

        $context = $span->getContext();
        $isLocalRoot = $this->registry->isLocalRoot($context->getTraceId(), $context->getSpanId());
        OtelMapping::finishSpan($span, $isLocalRoot, $this->defaultService);
    }

    public function onEnd(ReadableSpanInterface $span): void
    {
        if ($this->shutdown) {
            return;
        }

        $spanData = $span->toSpanData();
        $readyChunk = $this->registry->onSpanEnd($spanData, $this->spansLimit);

        if ($readyChunk !== null && $readyChunk['spans'] !== []) {
            $this->exportChunk($readyChunk);
        }
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        foreach ($this->registry->drainAll() as $chunk) {
            if ($chunk['spans'] !== []) {
                $this->exportChunk($chunk, $cancellation);
            }
        }

        return $this->exporter->forceFlush($cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        if ($this->shutdown) {
            return false;
        }

        $this->shutdown = true;
        $this->forceFlush($cancellation);
        return $this->exporter->shutdown($cancellation);
    }

    /**
     * @param array<string, mixed> $chunk
     */
    private function exportChunk(array $chunk, ?CancellationInterface $cancellation = null): void
    {
        if ($this->exporter instanceof DatadogExporter) {
            $this->exporter->attachChunkMetadata($chunk['traceId'], $chunk);
        }
        $this->exporter->export($chunk['spans'], $cancellation);
    }

    private static function resolveDefaultService(): string
    {
        if (\function_exists('dd_trace_env_config')) {
            $svc = \dd_trace_env_config('DD_SERVICE');
            if (\is_string($svc) && $svc !== '') {
                return $svc;
            }
        }
        return '';
    }

    private static function resolveSpansLimit(): int
    {
        if (\function_exists('dd_trace_env_config')) {
            $limit = \dd_trace_env_config('DD_TRACE_SPANS_LIMIT');
            if (\is_int($limit) && $limit > 0) {
                return $limit;
            }
        }
        return 1000;
    }
}
