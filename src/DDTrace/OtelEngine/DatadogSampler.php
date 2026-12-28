<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;

/**
 * Datadog sampler for the OTel-SDK engine mode.
 *
 * Always returns RECORD_ONLY so every span is recorded and the final priority
 * decision can wait until local-root end or first outbound header injection,
 * matching the native engine's lazy sampling semantics with zero native calls
 * per span.
 */
final class DatadogSampler implements SamplerInterface
{
    private readonly SamplingResult $recordOnlyResult;

    public function __construct()
    {
        $this->recordOnlyResult = new SamplingResult(SamplingResult::RECORD_ONLY);
    }

    public function shouldSample(
        ContextInterface $parentContext,
        string $traceId,
        string $spanName,
        int $spanKind,
        AttributesInterface $attributes,
        array $links,
    ): SamplingResult {
        $parentSpanContext = Span::fromContext($parentContext)->getContext();
        if ($parentSpanContext->isValid()) {
            $traceState = $parentSpanContext->getTraceState();
            if ($traceState !== null) {
                return new SamplingResult(SamplingResult::RECORD_ONLY, [], $traceState);
            }
        }

        return $this->recordOnlyResult;
    }

    public function getDescription(): string
    {
        return 'DatadogSampler';
    }
}
