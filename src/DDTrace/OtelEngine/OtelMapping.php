<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;

/**
 * Pure-PHP OTel-to-Datadog semantic convention mapping shared by the OTel-SDK
 * engine processor (onEnding) and DatadogExporter so both engines produce
 * identical operation names, resource names, span types, and span kind names.
 */
final class OtelMapping
{
    public const SPAN_KIND_NAMES = [
        SpanKind::KIND_INTERNAL => 'internal',
        SpanKind::KIND_CLIENT => 'client',
        SpanKind::KIND_SERVER => 'server',
        SpanKind::KIND_PRODUCER => 'producer',
        SpanKind::KIND_CONSUMER => 'consumer',
    ];

    /** Maps OTel SpanKind::KIND_* to native DDTRACE_SPAN_KIND_* (tracer/span.h). */
    public const DD_SPAN_KIND_MAP = [
        SpanKind::KIND_INTERNAL => 1,
        SpanKind::KIND_SERVER => 2,
        SpanKind::KIND_CLIENT => 3,
        SpanKind::KIND_PRODUCER => 4,
        SpanKind::KIND_CONSUMER => 5,
    ];

    /** Maps canonical span.kind string values to native DDTRACE_SPAN_KIND_*. */
    public const DD_SPAN_KIND_BY_NAME = [
        'internal' => 1,
        'server' => 2,
        'client' => 3,
        'producer' => 4,
        'consumer' => 5,
    ];

    /**
     * Applies Datadog finishing metadata directly on a recording span inside
     * ExtendedSpanProcessorInterface::onEnding(), avoiding ImmutableSpan allocation.
     *
     * Matches native DDTrace\OpenTelemetry\Span + Convention::defaultOperationName().
     */
    public static function finishSpan(ReadWriteSpanInterface $span, bool $isLocalRoot, string $defaultService): void
    {
        $kind = $span->getKind();
        $spanKind = self::resolveSpanKindString($kind, $span->getAttribute('span.kind'));
        $spanName = $span->getName();

        $opName = $span->getAttribute('operation.name');
        if (\is_scalar($opName) && (string) $opName !== '') {
            if ($span->getAttribute('_dd.bridge') !== true) {
                $lowerOp = \strtolower((string) $opName);
                if ($lowerOp !== $opName) {
                    $span->setAttribute('operation.name', $lowerOp);
                }
            }
        } else {
            $computedOp = self::computeOperationNameFromSpan($span, $spanKind, $spanName);
            if ($computedOp !== '') {
                $span->setAttribute('operation.name', $computedOp);
            }
        }

        if ($isLocalRoot) {
            $span->setAttribute('_dd.engine', 'otel');
        }
    }

    private static function resolveSpanKindString(int $kind, mixed $attrSpanKind): string
    {
        if (\is_string($attrSpanKind) && $attrSpanKind !== '') {
            return $attrSpanKind;
        }
        return self::SPAN_KIND_NAMES[$kind] ?? 'internal';
    }

    private static function computeOperationNameFromSpan(ReadWriteSpanInterface $span, string $spanKind, string $fallbackSpanName): string
    {
        if ($spanKind === 'client') {
            $dbSystem = $span->getAttribute('db.system');
            if (\is_string($dbSystem)) {
                return \strtolower($dbSystem) . '.query';
            }
            if ($span->getAttribute('http.request.method') !== null) {
                return 'http.client.request';
            }
            $msgSystem = $span->getAttribute('messaging.system');
            if (\is_string($msgSystem)) {
                $msgOp = $span->getAttribute('messaging.operation');
                if (\is_string($msgOp)) {
                    return \strtolower($msgSystem) . '.' . \strtolower($msgOp);
                }
            }
            $rpcSystem = $span->getAttribute('rpc.system');
            if (\is_string($rpcSystem)) {
                if ($rpcSystem === 'aws-api') {
                    $rpcService = $span->getAttribute('rpc.service');
                    return \is_string($rpcService) ? 'aws.' . \strtolower($rpcService) . '.request' : 'aws.client.request';
                }
                return \strtolower($rpcSystem) . '.client.request';
            }
            $faasProvider = $span->getAttribute('faas.invoked_provider');
            if (\is_string($faasProvider)) {
                $faasName = $span->getAttribute('faas.invoked_name');
                if (\is_string($faasName)) {
                    return \strtolower($faasProvider) . '.' . \strtolower($faasName) . '.invoke';
                }
            }
            if ($span->getAttribute('graphql.operation.type') !== null) {
                return 'graphql.server.request';
            }
            $netProto = $span->getAttribute('network.protocol.name');
            return \is_string($netProto) ? \strtolower($netProto) . '.client.request' : 'client.request';
        }

        if ($spanKind === 'server') {
            if ($span->getAttribute('http.request.method') !== null) {
                return 'http.server.request';
            }
            $msgSystem = $span->getAttribute('messaging.system');
            if (\is_string($msgSystem)) {
                $msgOp = $span->getAttribute('messaging.operation');
                if (\is_string($msgOp)) {
                    return \strtolower($msgSystem) . '.' . \strtolower($msgOp);
                }
            }
            $rpcSystem = $span->getAttribute('rpc.system');
            if (\is_string($rpcSystem)) {
                return \strtolower($rpcSystem) . '.server.request';
            }
            $faasTrigger = $span->getAttribute('faas.trigger');
            if (\is_string($faasTrigger)) {
                return \strtolower($faasTrigger) . '.invoke';
            }
            if ($span->getAttribute('graphql.operation.type') !== null) {
                return 'graphql.server.request';
            }
            $netProto = $span->getAttribute('network.protocol.name');
            return \is_string($netProto) ? \strtolower($netProto) . '.server.request' : 'server.request';
        }

        if ($spanKind === 'consumer' || $spanKind === 'producer') {
            $msgSystem = $span->getAttribute('messaging.system');
            if (\is_string($msgSystem)) {
                $msgOp = $span->getAttribute('messaging.operation');
                if (\is_string($msgOp)) {
                    return \strtolower($msgSystem) . '.' . \strtolower($msgOp);
                }
            }
        }

        if ($span->getAttribute('graphql.operation.type') !== null) {
            return 'graphql.server.request';
        }

        return $spanKind !== '' ? $spanKind : $fallbackSpanName;
    }

    public static function spanKindName(int $kind): string
    {
        return self::SPAN_KIND_NAMES[$kind] ?? 'internal';
    }

    /**
     * Computes the Datadog operation name from OTel span kind and attributes,
     * matching DDTrace\OpenTelemetry\Convention::defaultOperationName().
     *
     * @param array<string, mixed> $attributes
     */
    public static function operationName(int $kind, array $attributes, string $fallbackSpanName): string
    {
        if (isset($attributes['operation.name']) && \is_scalar($attributes['operation.name']) && (string) $attributes['operation.name'] !== '') {
            return \strtolower((string) $attributes['operation.name']);
        }

        $spanKind = self::resolveSpanKindString($kind, $attributes['span.kind'] ?? null);

        if (isset($attributes['http.request.method'])) {
            if ($spanKind === 'server') {
                return 'http.server.request';
            }
            if ($spanKind === 'client') {
                return 'http.client.request';
            }
        }

        if (isset($attributes['db.system']) && \is_string($attributes['db.system']) && $spanKind === 'client') {
            return \strtolower($attributes['db.system']) . '.query';
        }

        if (
            isset($attributes['messaging.system'], $attributes['messaging.operation'])
            && \is_string($attributes['messaging.system'])
            && \is_string($attributes['messaging.operation'])
            && \in_array($spanKind, ['consumer', 'producer', 'server', 'client'], true)
        ) {
            return \strtolower($attributes['messaging.system']) . '.' . \strtolower($attributes['messaging.operation']);
        }

        if (isset($attributes['rpc.system']) && \is_string($attributes['rpc.system'])) {
            if ($attributes['rpc.system'] === 'aws-api' && $spanKind === 'client') {
                return isset($attributes['rpc.service']) && \is_string($attributes['rpc.service'])
                    ? 'aws.' . \strtolower($attributes['rpc.service']) . '.request'
                    : 'aws.client.request';
            }
            if ($spanKind === 'client') {
                return \strtolower($attributes['rpc.system']) . '.client.request';
            }
            if ($spanKind === 'server') {
                return \strtolower($attributes['rpc.system']) . '.server.request';
            }
        }

        if (isset($attributes['faas.trigger']) && \is_string($attributes['faas.trigger']) && $spanKind === 'server') {
            return \strtolower($attributes['faas.trigger']) . '.invoke';
        }

        if (
            isset($attributes['faas.invoked_provider'], $attributes['faas.invoked_name'])
            && \is_string($attributes['faas.invoked_provider'])
            && \is_string($attributes['faas.invoked_name'])
            && $spanKind === 'client'
        ) {
            return \strtolower($attributes['faas.invoked_provider']) . '.' . \strtolower($attributes['faas.invoked_name']) . '.invoke';
        }

        if (isset($attributes['graphql.operation.type'])) {
            return 'graphql.server.request';
        }

        if ($spanKind === 'server' || $spanKind === 'client') {
            if (isset($attributes['network.protocol.name']) && \is_string($attributes['network.protocol.name'])) {
                return \strtolower($attributes['network.protocol.name']) . '.' . $spanKind . '.request';
            }
            return $spanKind . '.request';
        }

        return $spanKind !== '' ? $spanKind : $fallbackSpanName;
    }

    /**
     * Computes Datadog span type (explicit span.type attribute, else CLI/web default matching native).
     *
     * @param array<string, mixed> $attributes
     */
    public static function spanType(int $kind, array $attributes): string
    {
        if (isset($attributes['span.type']) && \is_scalar($attributes['span.type']) && (string) $attributes['span.type'] !== '') {
            return (string) $attributes['span.type'];
        }

        return \PHP_SAPI === 'cli' ? 'cli' : 'web';
    }

    /**
     * Computes Datadog resource name (explicit resource.name attribute, else OTel span name).
     *
     * @param array<string, mixed> $attributes
     */
    public static function resourceName(int $kind, array $attributes, string $spanName): string
    {
        if (isset($attributes['resource.name']) && \is_scalar($attributes['resource.name']) && (string) $attributes['resource.name'] !== '') {
            return (string) $attributes['resource.name'];
        }

        return $spanName;
    }
}
