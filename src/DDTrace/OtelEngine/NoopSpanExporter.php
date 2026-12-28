<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * Stage 1 (D0) no-op exporter for measuring the OTel-SDK + Datadog components
 * cost floor before V1 encoding and sidecar hand-off are wired in (Stage 2).
 */
final class NoopSpanExporter implements SpanExporterInterface
{
    /** @var FutureInterface<bool> */
    private readonly FutureInterface $completedFuture;
    private int $exportedChunks = 0;
    private int $exportedSpans = 0;

    public function __construct()
    {
        $this->completedFuture = new CompletedFuture(true);
    }

    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $this->exportedChunks++;
        if (\is_array($batch)) {
            $this->exportedSpans += \count($batch);
        } else {
            foreach ($batch as $_) {
                $this->exportedSpans++;
            }
        }

        return $this->completedFuture;
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function getExportedChunks(): int
    {
        return $this->exportedChunks;
    }

    public function getExportedSpans(): int
    {
        return $this->exportedSpans;
    }

    public function resetStats(): void
    {
        $this->exportedChunks = 0;
        $this->exportedSpans = 0;
    }
}
