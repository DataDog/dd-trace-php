<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use DDTrace\RootSpanData;
use DDTrace\SpanData;
use DDTrace\SpanEvent;
use DDTrace\SpanLink;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind as OtelSpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;

/**
 * Stage 4 facade bridging native DDTrace\SpanData (used by Datadog's 42
 * integrations, trace_method/trace_function/install_hook, and start_span APIs)
 * onto stock OpenTelemetry SDK spans when DD_TRACE_ENGINE=otel is active.
 *
 * Lifecycle:
 * - On native SpanData start: opens a stock OTel ReadWriteSpanInterface in the
 *   current OTel Context, activates its Scope, and syncs trace/span IDs back
 *   onto the C SpanData object.
 * - While open: integrations write directly to C SpanData properties/views at
 *   native C speed (zero OTel SDK calls per attribute mutation).
 * - On native SpanData close: transfers final properties/attributes/exception/
 *   links/events in a single batch onto the backing OTel span, ends it with
 *   exact monotonic duration, detaches its Scope, and returns true so the C
 *   serializer never double-exports the span.
 */
final class SpanDataBridge
{
    /** Maps DDTrace\SpanKind constants (1..5) to canonical span.kind names. */
    private const DD_KIND_TO_NAME = [
        1 => 'internal',
        2 => 'server',
        3 => 'client',
        4 => 'producer',
        5 => 'consumer',
    ];

    /** Maps DDTrace\SpanKind constants (1..5) to OTel SpanKind::KIND_*. */
    private const DD_KIND_TO_OTEL = [
        1 => OtelSpanKind::KIND_INTERNAL,
        2 => OtelSpanKind::KIND_SERVER,
        3 => OtelSpanKind::KIND_CLIENT,
        4 => OtelSpanKind::KIND_PRODUCER,
        5 => OtelSpanKind::KIND_CONSUMER,
    ];

    private static bool $enabled = false;
    private static int $paused = 0;
    private static ?TracerProviderInterface $tracerProvider = null;
    private static ?TracerInterface $tracer = null;

    /**
     * WeakMap ensures abandoned SpanData objects can never leak OTel spans.
     *
     * @var ?\WeakMap<SpanData, array{span: ReadWriteSpanInterface, scope: ScopeInterface}>
     */
    private static ?\WeakMap $spans = null;

    /**
     * Enables the C <-> PHP SpanData lifecycle bridge.
     */
    public static function enable(?TracerProviderInterface $tracerProvider = null): void
    {
        if (!\function_exists('DDTrace\\Internal\\register_otel_span_bridge')) {
            return;
        }

        if ($tracerProvider !== null) {
            self::$tracerProvider = $tracerProvider;
            self::$tracer = null;
        }

        if (self::$spans === null) {
            /** @var \WeakMap<SpanData, array{span: ReadWriteSpanInterface, scope: ScopeInterface}> $map */
            $map = new \WeakMap();
            self::$spans = $map;
        }

        if (!self::$enabled) {
            self::$enabled = true;
            \DDTrace\Internal\register_otel_span_bridge(
                self::onNativeSpanStart(...),
                self::onNativeSpanClose(...),
            );
        }
    }

    /**
     * Overrides the TracerProvider used to allocate backing OTel spans.
     */
    public static function setTracerProvider(?TracerProviderInterface $tracerProvider): void
    {
        self::$tracerProvider = $tracerProvider;
        self::$tracer = null;
    }

    /**
     * Disables and resets all bridge state (used on Bootstrap::reset()).
     */
    public static function reset(): void
    {
        if (self::$enabled && \function_exists('DDTrace\\Internal\\unregister_otel_span_bridge')) {
            \DDTrace\Internal\unregister_otel_span_bridge();
        }
        self::$enabled = false;
        self::$paused = 0;
        self::$tracerProvider = null;
        self::$tracer = null;
        self::$spans = null;
    }

    public static function isEnabled(): bool
    {
        return self::$enabled;
    }

    public static function pause(): void
    {
        self::$paused++;
    }

    public static function resume(): void
    {
        if (self::$paused > 0) {
            self::$paused--;
        }
    }

    /**
     * Invoked by C ddtrace_open_span() when DD_TRACE_ENGINE=otel and bridge is active.
     */
    public static function onNativeSpanStart(SpanData $span, bool $isRoot): void
    {
        if (!self::$enabled || self::$paused > 0) {
            return;
        }

        $tracer = self::resolveTracer();
        if ($tracer === null) {
            return;
        }

        $initialName = ($span->name !== null && $span->name !== '') ? $span->name : 'unnamed';
        $builder = $tracer->spanBuilder($initialName);

        $startNs = $span->getStartTime();
        if ($startNs > 0) {
            $builder->setStartTimestamp($startNs);
        }

        $ddKind = $span->spanKind;
        if ($ddKind !== 0 && isset(self::DD_KIND_TO_OTEL[$ddKind])) {
            $builder->setSpanKind(self::DD_KIND_TO_OTEL[$ddKind]);
        }

        $otelSpan = $builder->startSpan();
        if (!$otelSpan instanceof ReadWriteSpanInterface) {
            return;
        }

        $scope = $otelSpan->activate();

        if (self::$spans === null) {
            /** @var \WeakMap<SpanData, array{span: ReadWriteSpanInterface, scope: ScopeInterface}> $map */
            $map = new \WeakMap();
            self::$spans = $map;
        }
        self::$spans[$span] = [
            'span' => $otelSpan,
            'scope' => $scope,
        ];

        $ctx = $otelSpan->getContext();
        $parentCtx = $otelSpan->getParentContext();
        \DDTrace\Internal\sync_span_data_ids(
            $span,
            $ctx->getTraceId(),
            $ctx->getSpanId(),
            $parentCtx->isValid() ? $parentCtx->getSpanId() : null,
        );
    }

    /**
     * Invoked by C ddtrace_close_top_span_without_stack_swap() / ddtrace_drop_span().
     * Returns true when this bridge owned the span so C skips native closed_ring serialization.
     */
    public static function onNativeSpanClose(SpanData $span, bool $dropped): bool
    {
        if (self::$spans === null || !isset(self::$spans[$span])) {
            return false;
        }

        $entry = self::$spans[$span];
        unset(self::$spans[$span]);

        $otelSpan = $entry['span'];
        $scope = $entry['scope'];
        $scope->detach();

        $ctx = $otelSpan->getContext();
        $traceId = $ctx->getTraceId();
        $spanId = $ctx->getSpanId();
        $registry = Bootstrap::getRegistry();

        if ($dropped) {
            if ($registry !== null) {
                $readyChunk = $registry->onSpanDropped($traceId, $spanId);
                if ($readyChunk !== null && $readyChunk['spans'] !== []) {
                    $exporter = Bootstrap::getExporter();
                    if ($exporter instanceof DatadogExporter) {
                        $exporter->attachChunkMetadata($readyChunk['traceId'], $readyChunk);
                    }
                    $exporter?->export($readyChunk['spans']);
                }
            }
            return true;
        }

        $name = $span->name;
        $resource = $span->resource;
        $displayName = ($resource !== null && $resource !== '')
            ? $resource
            : (($name !== null && $name !== '') ? $name : 'unnamed');
        $otelSpan->updateName($displayName);

        $attrs = [
            '_dd.bridge' => true,
            '_dd.bridge.span_kind' => $span->spanKind,
        ];

        if ($name !== null && $name !== '') {
            $attrs['operation.name'] = $name;
        }
        if ($resource !== null && $resource !== '') {
            $attrs['resource.name'] = $resource;
        }
        if ($span->service !== null && $span->service !== '') {
            $attrs['service.name'] = $span->service;
        }
        if ($span->type !== null && $span->type !== '') {
            $attrs['span.type'] = $span->type;
        }
        if ($span->env !== null && $span->env !== '') {
            $attrs['env'] = $span->env;
        }
        if ($span->version !== null && $span->version !== '') {
            $attrs['version'] = $span->version;
        }
        if ($span->component !== null && $span->component !== '') {
            $attrs['component'] = $span->component;
        }
        if ($span->spanKind !== 0 && isset(self::DD_KIND_TO_NAME[$span->spanKind])) {
            $attrs['span.kind'] = self::DD_KIND_TO_NAME[$span->spanKind];
        }

        // Transfer $span->attributes (which backs both $span->meta and $span->metrics)
        $sideChannel = [];
        foreach ($span->attributes as $k => $v) {
            if ($v === null) {
                continue;
            }
            $key = (string) $k;
            if (\is_array($v)) {
                if (self::isOtelScalarList($v)) {
                    $attrs[$key] = $v;
                } else {
                    $sideChannel[$key] = $v;
                }
            } elseif (\is_scalar($v)) {
                $attrs[$key] = $v;
            }
        }

        // Resolve peer.service from $span->peerServiceSources (matching serializer.c:1738-1764)
        if (
            $span->peerServiceSources !== []
            && !isset($attrs['peer.service'])
            && \function_exists('dd_trace_env_config')
            && \dd_trace_env_config('DD_TRACE_PEER_SERVICE_DEFAULTS_ENABLED')
        ) {
            foreach ($span->peerServiceSources as $srcKey) {
                if (\is_string($srcKey) && isset($attrs[$srcKey]) && \is_string($attrs[$srcKey])) {
                    $attrs['_dd.peer.service.source'] = $srcKey;
                    $attrs['peer.service'] = $attrs[$srcKey];
                    break;
                }
            }
        }

        // Exception & error handling (matching native serializer.c:1712-1719 + exception_serialize.c:19-83)
        if ($span->ignoreError) {
            $attrs['_dd.bridge.ignore_error'] = true;
        } elseif ($span->exception instanceof \Throwable) {
            $ex = $span->exception;
            $exClass = \get_class($ex);
            $exMsg = $ex->getMessage();
            $formattedMsg = \sprintf(
                'Thrown %s%s%s in %s:%d',
                $exClass,
                $exMsg !== '' ? ': ' : '',
                $exMsg,
                $ex->getFile(),
                $ex->getLine(),
            );
            $attrs['_dd.bridge.error'] = true;
            $attrs['error.type'] = $exClass;
            $attrs['error.message'] = $formattedMsg;
            if (\function_exists('DDTrace\\get_sanitized_exception_trace')) {
                $attrs['error.stack'] = \DDTrace\get_sanitized_exception_trace($ex);
            }
            $otelSpan->setStatus(StatusCode::STATUS_ERROR, $formattedMsg);
        }

        $otelSpan->setAttributes($attrs);

        // Side-channel nested attributes (e.g. AppSec _dd.stack.exploit)
        if ($sideChannel !== [] && $registry !== null) {
            $registry->addSideChannelAttributes($traceId, $sideChannel);
        }

        // Span events
        if ($span->events !== []) {
            foreach ($span->events as $event) {
                if ($event instanceof \DDTrace\ExceptionSpanEvent) {
                    $otelSpan->recordException($event->exception, $event->attributes);
                } elseif ($event instanceof SpanEvent) {
                    $otelSpan->addEvent(
                        $event->name,
                        $event->attributes,
                        $event->timestamp > 0 ? $event->timestamp : null,
                    );
                }
            }
        }

        // Late-added span links
        if ($span->links !== [] && $registry !== null) {
            $encodedLinks = [];
            foreach ($span->links as $link) {
                if ($link instanceof SpanLink && $link->traceId !== '' && $link->spanId !== '') {
                    $entryLink = [
                        'trace_id' => $link->traceId,
                        'span_id' => $link->spanId,
                        'attributes' => $link->attributes,
                    ];
                    if ($link->traceState !== '') {
                        $entryLink['tracestate'] = $link->traceState;
                    }
                    $encodedLinks[] = $entryLink;
                }
            }
            if ($encodedLinks !== []) {
                $registry->addSpanLinks($traceId, $spanId, $encodedLinks);
            }
        }

        // RootSpanData metadata (origin, propagatedTags, explicit samplingPriority)
        if ($span instanceof RootSpanData && $registry !== null) {
            if (isset($span->origin) && $span->origin !== '') {
                $registry->setRootOrigin($traceId, $span->origin);
            }
            if ($span->propagatedTags !== []) {
                $registry->addPropagatedTags($traceId, $span->propagatedTags);
            }
            if (isset($span->samplingPriority) && $span->samplingPriority >= -1 && $span->samplingPriority <= 2) {
                $registry->recordLateKeep($traceId, $span->samplingPriority, 4);
            }
        }

        $startNs = $span->getStartTime();
        $durNs = $span->getDuration();
        $endNs = ($startNs > 0 && $durNs >= 0) ? ($startNs + $durNs) : null;
        $otelSpan->end($endNs);

        return true;
    }

    private static function resolveTracer(): ?TracerInterface
    {
        if (self::$tracer !== null) {
            return self::$tracer;
        }

        $provider = self::$tracerProvider;
        if ($provider === null && \class_exists(Globals::class)) {
            $provider = Globals::tracerProvider();
        }
        if ($provider === null) {
            return null;
        }

        return self::$tracer = $provider->getTracer('ddtrace.integration');
    }

    /**
     * Checks whether an array is a flat list of scalars acceptable by OTel Attributes.
     *
     * @param array<mixed> $arr
     */
    private static function isOtelScalarList(array $arr): bool
    {
        if (!\array_is_list($arr)) {
            return false;
        }
        foreach ($arr as $item) {
            if (!\is_scalar($item)) {
                return false;
            }
        }
        return true;
    }
}
