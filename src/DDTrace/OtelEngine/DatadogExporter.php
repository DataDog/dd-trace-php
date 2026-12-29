<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * Datadog V1 span exporter for DD_TRACE_ENGINE=otel.
 *
 * Encodes each finished trace chunk in a single native call via
 * \DDTrace\Internal\export_otel_chunk(), which populates ddog_v1_new_builder(),
 * feeds the native client-side stats concentrator, and hands off to the
 * sidecar (or v0.4 in-process sender when DD_TRACE_SIDECAR_TRACE_SENDER=0).
 */
final class DatadogExporter implements SpanExporterInterface
{
    private const PROPERTY_ATTR_KEYS = [
        'operation.name' => true,
        'resource.name' => true,
        'span.type' => true,
        'service.name' => true,
        'component' => true,
        'span.kind' => true,
        '_dd.bridge' => true,
        '_dd.bridge.span_kind' => true,
        '_dd.bridge.error' => true,
        '_dd.bridge.ignore_error' => true,
    ];

    private bool $shutdown = false;
    private int $exportedChunks = 0;
    private int $exportedSpans = 0;
    private int $nativeExportCalls = 0;

    /** @var array<string, array<string, mixed>> */
    private array $pendingChunkMeta = [];

    /** @var list<array<string, mixed>> */
    private array $capturedPayloads = [];

    public function __construct(
        private readonly ?TraceRegistry $registry = null,
        private bool $send = true,
        private bool $captureViews = false,
    ) {
    }

    /**
     * Enables or disables in-memory V1 payload view capture (used by equivalence tests).
     */
    public function setCaptureMode(bool $captureViews, ?bool $send = null): void
    {
        $this->captureViews = $captureViews;
        if ($send !== null) {
            $this->send = $send;
        }
    }

    /**
     * Attaches chunk metadata + sampling decision computed by DatadogTraceProcessor
     * immediately before export() so export() remains a single native call per chunk.
     *
     * @param array<string, mixed> $meta
     */
    public function attachChunkMetadata(string $traceId, array $meta): void
    {
        $this->pendingChunkMeta[$traceId] = $meta;
    }

    /**
     * @param iterable<SpanDataInterface> $batch
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        if ($this->shutdown) {
            return new CompletedFuture(false);
        }

        /** @var array<string, list<SpanDataInterface>> $byTrace */
        $byTrace = [];
        foreach ($batch as $span) {
            $traceId = $span->getContext()->getTraceId();
            $byTrace[$traceId][] = $span;
        }

        if ($byTrace === []) {
            return new CompletedFuture(true);
        }

        $allOk = true;
        foreach ($byTrace as $traceId => $spans) {
            $meta = $this->pendingChunkMeta[$traceId] ?? null;
            unset($this->pendingChunkMeta[$traceId]);

            $descriptor = $this->buildChunkDescriptor($traceId, $spans, $meta);

            if (\function_exists('DDTrace\\Internal\\export_otel_chunk')) {
                $this->nativeExportCalls++;
                $result = \DDTrace\Internal\export_otel_chunk($descriptor, $this->send, $this->captureViews);
                if ($this->captureViews && \is_array($result)) {
                    $this->capturedPayloads[] = $result;
                } elseif ($result === false) {
                    $allOk = false;
                }
            }

            $this->exportedChunks++;
            $this->exportedSpans += \count($spans);
        }

        return new CompletedFuture($allOk);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        $this->shutdown = true;
        $this->pendingChunkMeta = [];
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

    public function getNativeExportCalls(): int
    {
        return $this->nativeExportCalls;
    }

    /**
     * Returns and clears all captured V1 payload views (same shape as dd_trace_serialize_closed_spans()).
     *
     * @return list<array<string, mixed>>
     */
    public function drainCapturedPayloads(): array
    {
        $payloads = $this->capturedPayloads;
        $this->capturedPayloads = [];
        return $payloads;
    }

    /**
     * Returns and clears all captured V1 trace chunks flattened across payloads.
     *
     * @return list<array<string, mixed>>
     */
    public function drainCapturedChunks(): array
    {
        $chunks = [];
        foreach ($this->drainCapturedPayloads() as $payload) {
            foreach ($payload['chunks'] ?? [] as $chunk) {
                $chunks[] = $chunk;
            }
        }
        return $chunks;
    }

    public function resetCounters(): void
    {
        $this->exportedChunks = 0;
        $this->exportedSpans = 0;
        $this->nativeExportCalls = 0;
        $this->capturedPayloads = [];
        $this->pendingChunkMeta = [];
    }

    /**
     * @param list<SpanDataInterface> $spans
     * @param ?array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function buildChunkDescriptor(string $traceId, array $spans, ?array $meta): array
    {
        $decision = $meta['decision'] ?? ($this->registry !== null ? $this->registry->decideSampling($traceId) : []);
        $localRootSpanId = $meta['localRootSpanId'] ?? self::detectLocalRootSpanId($spans);
        $origin = $meta['origin'] ?? null;
        $propagatedTags = $meta['propagatedTags'] ?? [];
        $sideChannelAttrs = $meta['sideChannelAttributes'] ?? ($this->registry !== null ? $this->registry->getSideChannelAttributes($traceId) : []);
        $bridgedSpanLinks = $meta['spanLinks'] ?? [];
        $rootEnv = $meta['rootEnv'] ?? '';
        $rootVersion = $meta['rootVersion'] ?? '';
        $defaultType = \PHP_SAPI === 'cli' ? 'cli' : 'web';

        $spanAttrsList = $meta['spanAttrs'] ?? null;

        // Pass 1: index spans + pre-cached attribute arrays and detect whether any span overrides span.type.
        $spanById = [];
        $attrsById = [];
        $hasAnySpanType = false;
        foreach ($spans as $idx => $span) {
            $sid = $span->getContext()->getSpanId();
            $spanById[$sid] = $span;
            $a = ($spanAttrsList !== null && isset($spanAttrsList[$idx]))
                ? $spanAttrsList[$idx]
                : $span->getAttributes()->toArray();
            $attrsById[$sid] = $a;
            if (!$hasAnySpanType && isset($a['span.type']) && \is_scalar($a['span.type']) && (string) $a['span.type'] !== '') {
                $hasAnySpanType = true;
            }
        }

        // Resolve local root service/type/env/version first so children inherit consistently.
        $resolvedType = [];
        $ddServiceConfig = \function_exists('dd_trace_env_config') ? \dd_trace_env_config('DD_SERVICE') : '';
        if (!\is_string($ddServiceConfig)) {
            $ddServiceConfig = '';
        }

        $rootService = $meta['rootService'] ?? '';
        $rootResAttrs = [];
        if (isset($spanById[$localRootSpanId])) {
            $rootSpan = $spanById[$localRootSpanId];
            $rootAttrs = $attrsById[$localRootSpanId];
            $rootResAttrs = $rootSpan->getResource()->getAttributes()->toArray();
            if (!$hasAnySpanType && isset($rootResAttrs['span.type']) && \is_scalar($rootResAttrs['span.type']) && (string) $rootResAttrs['span.type'] !== '') {
                $hasAnySpanType = true;
            }
            $rootService = self::resolveSpanService($rootAttrs, $rootResAttrs, $ddServiceConfig, '');
            if ($rootEnv === '') {
                $rootEnv = self::resolveEnvFromAttrs($rootAttrs, $rootResAttrs);
            }
            if ($rootVersion === '') {
                $rootVersion = self::resolveVersionFromAttrs($rootAttrs, $rootResAttrs);
            }
        }

        // Only allocate recursive span.type resolution when at least one span/resource sets span.type.
        $resolveType = null;
        if ($hasAnySpanType) {
            $resolveType = static function (string $sid) use (&$resolveType, &$resolvedType, $spanById, $attrsById, $rootResAttrs, $localRootSpanId, $defaultType): string {
                if (isset($resolvedType[$sid])) {
                    return $resolvedType[$sid];
                }
                if (!isset($spanById[$sid])) {
                    return $defaultType;
                }
                $attrs = $attrsById[$sid];
                if (isset($attrs['span.type']) && \is_scalar($attrs['span.type']) && (string) $attrs['span.type'] !== '') {
                    return $resolvedType[$sid] = (string) $attrs['span.type'];
                }
                if ($sid === $localRootSpanId && isset($rootResAttrs['span.type']) && \is_scalar($rootResAttrs['span.type']) && (string) $rootResAttrs['span.type'] !== '') {
                    return $resolvedType[$sid] = (string) $rootResAttrs['span.type'];
                }
                $pCtx = $spanById[$sid]->getParentContext();
                if ($pCtx->isValid()) {
                    $pid = $pCtx->getSpanId();
                    if ($pid !== $sid && isset($spanById[$pid])) {
                        return $resolvedType[$sid] = $resolveType($pid);
                    }
                }
                return $resolvedType[$sid] = $defaultType;
            };
        }

        $encodedSpans = [];
        foreach ($spans as $span) {
            $ctx = $span->getContext();
            $spanId = $ctx->getSpanId();
            $parentCtx = $span->getParentContext();
            $parentId = $parentCtx->isValid() ? $parentCtx->getSpanId() : null;
            $isLocalRoot = ($spanId === $localRootSpanId);
            $isTraceRoot = $isLocalRoot && !$parentCtx->isValid();

            $rawAttrs = $attrsById[$spanId];
            $resAttrs = $isLocalRoot ? $rootResAttrs : [];

            $isBridged = ($rawAttrs['_dd.bridge'] ?? false) === true;

            $service = self::resolveSpanService($rawAttrs, $resAttrs, $ddServiceConfig, $rootService);
            $manualServiceOverride = !$isBridged
                && isset($rawAttrs['service.name'])
                && \is_string($rawAttrs['service.name'])
                && $rawAttrs['service.name'] !== ''
                && $rawAttrs['service.name'] !== ($isLocalRoot ? $ddServiceConfig : $rootService);

            $spanType = $resolveType !== null ? $resolveType($spanId) : $defaultType;

            // Span kind: attribute override takes precedence (matching Span.php:406-414).
            $ddSpanKind = OtelMapping::DD_SPAN_KIND_MAP[$span->getKind()] ?? 1;
            $nonCanonicalSpanKind = null;
            if ($isBridged && isset($rawAttrs['_dd.bridge.span_kind']) && \is_int($rawAttrs['_dd.bridge.span_kind'])) {
                $ddSpanKind = $rawAttrs['_dd.bridge.span_kind'];
            } elseif (\array_key_exists('span.kind', $rawAttrs)) {
                $skVal = $rawAttrs['span.kind'];
                if (\is_string($skVal) && isset(OtelMapping::DD_SPAN_KIND_BY_NAME[$skVal])) {
                    $ddSpanKind = OtelMapping::DD_SPAN_KIND_BY_NAME[$skVal];
                } elseif ($skVal !== null) {
                    $ddSpanKind = 0; // DDTRACE_SPAN_KIND_UNSPECIFIED
                    $nonCanonicalSpanKind = $skVal;
                }
            }

            // Operation name: fast-path when onEnding() already populated operation.name
            if (isset($rawAttrs['operation.name']) && \is_string($rawAttrs['operation.name']) && $rawAttrs['operation.name'] !== '') {
                $opName = $rawAttrs['operation.name'];
            } else {
                $opName = OtelMapping::operationName(
                    $span->getKind(),
                    $rawAttrs,
                    $span->getName(),
                );
            }

            // Resource: resource.name attribute > OTel span name (matching SpanBuilder.php:256 & Span.php:518)
            $resource = $span->getName();
            if (isset($rawAttrs['resource.name']) && \is_scalar($rawAttrs['resource.name']) && (string) $rawAttrs['resource.name'] !== '') {
                $resource = (string) $rawAttrs['resource.name'];
            } elseif ($isLocalRoot && isset($resAttrs['resource.name']) && \is_scalar($resAttrs['resource.name']) && (string) $resAttrs['resource.name'] !== '') {
                $resource = (string) $resAttrs['resource.name'];
            }

            $component = null;
            if (isset($rawAttrs['component']) && \is_scalar($rawAttrs['component']) && (string) $rawAttrs['component'] !== '') {
                $component = (string) $rawAttrs['component'];
            } elseif ($isLocalRoot && isset($resAttrs['component']) && \is_scalar($resAttrs['component']) && (string) $resAttrs['component'] !== '') {
                $component = (string) $resAttrs['component'];
            }

            $spanEnv = self::resolveEnvFromAttrs($rawAttrs, $resAttrs);
            $spanVersion = self::resolveVersionFromAttrs($rawAttrs, $resAttrs);

            // Build clean Datadog attribute map matching native Span.php::_setAttribute()
            $cleanAttrs = [];

            // Resource attributes on local root (span attributes win on collision, matching SpanBuilder/Span).
            // Bridged DDTrace\SpanData roots do not emit OTel ResourceInfo attributes.
            if ($isLocalRoot && !$isBridged) {
                foreach ($resAttrs as $rk => $rv) {
                    if ($rv === null || isset(self::PROPERTY_ATTR_KEYS[$rk])) {
                        continue;
                    }
                    if (\is_string($rk) && $rk !== '' && $rk[0] === '_' && \str_starts_with($rk, '_dd.p.')) {
                        $propagatedTags[$rk] = (string) $rv;
                        continue;
                    }
                    if (!\array_key_exists($rk, $rawAttrs)) {
                        $cleanAttrs[$rk] = $rv;
                    }
                }
            }

            $numericHttpResponseStatus = null;
            foreach ($rawAttrs as $k => $v) {
                if ($v === null) {
                    continue;
                }
                if ($k === 'http.response.status_code') {
                    if (!\is_string($v)) {
                        $numericHttpResponseStatus = (string) $v;
                        continue;
                    }
                    $cleanAttrs[$k] = $v;
                    continue;
                }
                if ($k === 'http.status_code') {
                    $cleanAttrs[$k] = (string) $v;
                    continue;
                }
                if (isset(self::PROPERTY_ATTR_KEYS[$k])) {
                    continue;
                }
                if ($isBridged && ($k === 'env' || $k === 'version')) {
                    continue;
                }
                if (\is_string($k) && $k !== '' && $k[0] === '_' && \str_starts_with($k, '_dd.p.')) {
                    if ($k !== '_dd.p.dm' && $k !== '_dd.p.tid') {
                        $propagatedTags[$k] = (string) $v;
                    }
                    continue;
                }
                $cleanAttrs[$k] = $v;
            }

            if ($numericHttpResponseStatus !== null) {
                $cleanAttrs['http.status_code'] = $numericHttpResponseStatus;
            }
            if ($nonCanonicalSpanKind !== null) {
                $cleanAttrs['span.kind'] = $nonCanonicalSpanKind;
            }
            if ($manualServiceOverride && !isset($cleanAttrs['_dd.svc_src'])) {
                $cleanAttrs['_dd.svc_src'] = 'm';
            }

            // Events + exception stack propagation (matching Span.php:496-505)
            $encodedEvents = [];
            $events = $span->getEvents();
            if ($events !== []) {
                foreach ($events as $event) {
                    $evAttrs = $event->getAttributes()->toArray();
                    if ($event->getName() === 'exception' && !isset($cleanAttrs['error.stack']) && isset($evAttrs['exception.stacktrace']) && \is_string($evAttrs['exception.stacktrace'])) {
                        $cleanAttrs['error.stack'] = $evAttrs['exception.stacktrace'];
                    }
                    $encodedEvents[] = [
                        'name' => $event->getName(),
                        'time_unix_nano' => $event->getEpochNanos(),
                        'attributes' => $evAttrs,
                    ];
                }
            }

            // Status -> error flag + error.message (matching Span.php:543-549)
            $status = $span->getStatus();
            $isError = ($rawAttrs['_dd.bridge.error'] ?? false) === true;
            if (($rawAttrs['_dd.bridge.ignore_error'] ?? false) === true) {
                $isError = false;
            } elseif ($status->getCode() === StatusCode::STATUS_ERROR) {
                $isError = true;
                if (!isset($cleanAttrs['error.message'])) {
                    $desc = $status->getDescription();
                    if ($desc !== null && $desc !== '') {
                        $cleanAttrs['error.message'] = $desc;
                    }
                }
            } elseif (isset($cleanAttrs['error.message']) || isset($cleanAttrs['error.type'])) {
                $isError = true;
            }

            // Links (matching Span.php:688-702)
            $encodedLinks = [];
            $links = $span->getLinks();
            if ($links !== []) {
                foreach ($links as $link) {
                    $linkCtx = $link->getSpanContext();
                    if (!$linkCtx->isValid()) {
                        continue;
                    }
                    $linkEntry = [
                        'trace_id' => $linkCtx->getTraceId(),
                        'span_id' => $linkCtx->getSpanId(),
                        'attributes' => $link->getAttributes()->toArray(),
                    ];
                    $ts = $linkCtx->getTraceState();
                    if ($ts !== null && (string) $ts !== '') {
                        $linkEntry['tracestate'] = (string) $ts;
                    }
                    $encodedLinks[] = $linkEntry;
                }
            }
            if (isset($bridgedSpanLinks[$spanId])) {
                foreach ($bridgedSpanLinks[$spanId] as $extraLink) {
                    $encodedLinks[] = $extraLink;
                }
            }

            $startNs = $span->getStartEpochNanos();
            $endNs = $span->getEndEpochNanos();
            $durationNs = $endNs > $startNs ? $endNs - $startNs : 0;

            $isMeasured = isset($cleanAttrs['_dd.measured']) && (float) $cleanAttrs['_dd.measured'] !== 0.0;

            $spanEntry = [
                'span_id' => $spanId,
                'parent_id' => $parentId,
                'name' => $opName,
                'resource' => $resource,
                'service' => $service,
                'type' => $spanType,
                'start' => $startNs,
                'duration' => $durationNs,
                'error' => $isError,
                'span_kind' => $ddSpanKind,
                'env' => $spanEnv !== '' ? $spanEnv : null,
                'version' => $spanVersion !== '' ? $spanVersion : null,
                'component' => $component,
                'is_local_root' => $isLocalRoot,
                'is_trace_root' => $isTraceRoot,
                'is_measured' => $isMeasured,
                'attributes' => $cleanAttrs,
            ];
            if ($encodedLinks !== []) {
                $spanEntry['links'] = $encodedLinks;
            }
            if ($encodedEvents !== []) {
                $spanEntry['events'] = $encodedEvents;
            }

            $encodedSpans[] = $spanEntry;
        }

        // Sampling rates on local root (matching priority_sampling.c)
        $rates = [];
        if (isset($decision['rule_psr']) && \is_float($decision['rule_psr'])) {
            $rates['_dd.rule_psr'] = $decision['rule_psr'];
        }
        if (isset($decision['agent_psr']) && \is_float($decision['agent_psr'])) {
            $rates['_dd.agent_psr'] = $decision['agent_psr'];
        }
        if (isset($decision['limit_psr']) && \is_float($decision['limit_psr'])) {
            $rates['_dd.limit_psr'] = $decision['limit_psr'];
        }
        if (isset($decision['ksr']) && \is_string($decision['ksr']) && $decision['ksr'] !== '') {
            $rates['_dd.p.ksr'] = $decision['ksr'];
        }

        $descriptor = [
            'trace_id' => $traceId,
            'priority' => isset($decision['priority']) && \is_int($decision['priority']) ? $decision['priority'] : null,
            'decision_maker' => isset($decision['decision_maker']) && \is_string($decision['decision_maker']) ? $decision['decision_maker'] : null,
            'origin' => \is_string($origin) && $origin !== '' ? $origin : null,
            'rates' => $rates,
            'propagated_tags' => $propagatedTags,
            'root_env' => $rootEnv !== '' ? $rootEnv : null,
            'root_version' => $rootVersion !== '' ? $rootVersion : null,
            'spans' => $encodedSpans,
        ];
        if ($sideChannelAttrs !== []) {
            $descriptor['side_channel_attributes'] = $sideChannelAttrs;
        }

        return $descriptor;
    }

    /**
     * @param list<SpanDataInterface> $spans
     */
    private static function detectLocalRootSpanId(array $spans): string
    {
        $ids = [];
        foreach ($spans as $span) {
            $ids[$span->getContext()->getSpanId()] = true;
        }
        foreach ($spans as $span) {
            $parent = $span->getParentContext();
            if (!$parent->isValid() || $parent->isRemote() || !isset($ids[$parent->getSpanId()])) {
                return $span->getContext()->getSpanId();
            }
        }
        return $spans[0]->getContext()->getSpanId();
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<string, mixed> $resAttrs
     */
    private static function resolveSpanService(array $attrs, array $resAttrs, string $ddServiceConfig, string $inherited): string
    {
        if (isset($attrs['service.name']) && \is_string($attrs['service.name']) && $attrs['service.name'] !== '') {
            return $attrs['service.name'];
        }
        if (isset($resAttrs['service.name']) && \is_string($resAttrs['service.name']) && $resAttrs['service.name'] !== '') {
            // Native SpanBuilder applies ResourceInfo::service.name on root spans (and Service detector injects DD_SERVICE)
            return $resAttrs['service.name'];
        }
        if ($inherited !== '') {
            return $inherited;
        }
        return $ddServiceConfig;
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<string, mixed> $resAttrs
     */
    private static function resolveEnvFromAttrs(array $attrs, array $resAttrs): string
    {
        foreach (['deployment.environment.name', 'deployment.environment', 'env'] as $key) {
            if (isset($attrs[$key]) && \is_string($attrs[$key]) && $attrs[$key] !== '') {
                return $attrs[$key];
            }
            if (isset($resAttrs[$key]) && \is_string($resAttrs[$key]) && $resAttrs[$key] !== '') {
                return $resAttrs[$key];
            }
        }
        return '';
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<string, mixed> $resAttrs
     */
    private static function resolveVersionFromAttrs(array $attrs, array $resAttrs): string
    {
        foreach (['service.version', 'version'] as $key) {
            if (isset($attrs[$key]) && \is_string($attrs[$key]) && $attrs[$key] !== '') {
                return $attrs[$key];
            }
            if (isset($resAttrs[$key]) && \is_string($resAttrs[$key]) && $resAttrs[$key] !== '') {
                return $resAttrs[$key];
            }
        }
        return '';
    }
}
