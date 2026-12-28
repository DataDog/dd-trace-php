<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;

/**
 * Pure-PHP OTel-to-Datadog semantic convention mapping shared by the OTel-SDK
 * engine processor (onEnding) so both engines produce identical operation names,
 * span types, and span kind names.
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

    /**
     * Applies Datadog finishing metadata (operation name, resource, span type,
     * service, top-level/measured markers) directly on a recording span inside
     * ExtendedSpanProcessorInterface::onEnding(), avoiding ImmutableSpan allocation.
     */
    public static function finishSpan(ReadWriteSpanInterface $span, bool $isLocalRoot, string $defaultService): void
    {
        $kind = $span->getKind();
        $spanKind = self::SPAN_KIND_NAMES[$kind] ?? 'internal';
        $spanName = $span->getName();

        $opName = $span->getAttribute('operation.name');
        if (!\is_string($opName) || $opName === '') {
            $opName = self::computeOperationNameFromSpan($span, $spanKind, $spanName);
            if ($opName !== '') {
                $span->setAttribute('operation.name', $opName);
            }
        }

        $resource = $span->getAttribute('resource.name');
        if (!\is_string($resource) || $resource === '') {
            $resource = self::computeResourceNameFromSpan($span, $kind, $spanName);
            $span->setAttribute('resource.name', $resource);
        }

        $spanType = $span->getAttribute('span.type');
        if (!\is_string($spanType) || $spanType === '') {
            $span->setAttribute('span.type', self::computeSpanTypeFromSpan($span, $kind));
        }

        $service = $span->getAttribute('service.name');
        if (!\is_string($service) || $service === '') {
            $ddService = $span->getAttribute('dd.service');
            if (!\is_string($ddService) || $ddService === '') {
                $span->setAttribute('service.name', $defaultService);
            }
        }

        if ($span->getAttribute('span.kind') === null) {
            $span->setAttribute('span.kind', $spanKind);
        }

        if ($isLocalRoot) {
            $span->setAttribute('_dd.top_level', 1);
            $span->setAttribute('_dd.engine', 'otel');
        } elseif ($kind === SpanKind::KIND_CLIENT || $kind === SpanKind::KIND_PRODUCER || $kind === SpanKind::KIND_CONSUMER) {
            if ($span->getAttribute('_dd.measured') === null) {
                $span->setAttribute('_dd.measured', 1);
            }
        }
    }

    private static function computeOperationNameFromSpan(ReadWriteSpanInterface $span, string $spanKind, string $fallbackSpanName): string
    {
        if ($span->getAttribute('http.request.method') !== null) {
            if ($spanKind === 'server') {
                return 'http.server.request';
            }
            if ($spanKind === 'client') {
                return 'http.client.request';
            }
        }

        $dbSystem = $span->getAttribute('db.system');
        if (\is_string($dbSystem) && $spanKind === 'client') {
            return \strtolower($dbSystem) . '.query';
        }

        $msgSystem = $span->getAttribute('messaging.system');
        if (\is_string($msgSystem)) {
            $msgOp = $span->getAttribute('messaging.operation');
            if (\is_string($msgOp) && ($spanKind === 'consumer' || $spanKind === 'producer' || $spanKind === 'server' || $spanKind === 'client')) {
                return \strtolower($msgSystem) . '.' . \strtolower($msgOp);
            }
        }

        $rpcSystem = $span->getAttribute('rpc.system');
        if (\is_string($rpcSystem)) {
            if ($rpcSystem === 'aws-api' && $spanKind === 'client') {
                $rpcService = $span->getAttribute('rpc.service');
                return \is_string($rpcService) ? 'aws.' . \strtolower($rpcService) . '.request' : 'aws.client.request';
            }
            if ($spanKind === 'client') {
                return \strtolower($rpcSystem) . '.client.request';
            }
            if ($spanKind === 'server') {
                return \strtolower($rpcSystem) . '.server.request';
            }
        }

        $faasTrigger = $span->getAttribute('faas.trigger');
        if (\is_string($faasTrigger) && $spanKind === 'server') {
            return \strtolower($faasTrigger) . '.invoke';
        }

        $faasProvider = $span->getAttribute('faas.invoked_provider');
        if (\is_string($faasProvider) && $spanKind === 'client') {
            $faasName = $span->getAttribute('faas.invoked_name');
            if (\is_string($faasName)) {
                return \strtolower($faasProvider) . '.' . \strtolower($faasName) . '.invoke';
            }
        }

        if ($span->getAttribute('graphql.operation.type') !== null) {
            return 'graphql.server.request';
        }

        if ($spanKind === 'server' || $spanKind === 'client') {
            $netProto = $span->getAttribute('network.protocol.name');
            return \is_string($netProto)
                ? \strtolower($netProto) . '.' . $spanKind . '.request'
                : $spanKind . '.request';
        }

        return $spanKind !== '' ? $spanKind : $fallbackSpanName;
    }

    private static function computeSpanTypeFromSpan(ReadWriteSpanInterface $span, int $kind): string
    {
        if ($kind === SpanKind::KIND_SERVER) {
            return 'web';
        }

        if ($span->getAttribute('http.request.method') !== null || $span->getAttribute('http.method') !== null) {
            return $kind === SpanKind::KIND_CLIENT ? 'http' : 'web';
        }

        $dbSystem = $span->getAttribute('db.system');
        if (\is_string($dbSystem)) {
            $sys = \strtolower($dbSystem);
            if ($sys === 'redis' || $sys === 'memcached') {
                return 'cache';
            }
            if (\in_array($sys, ['mysql', 'postgresql', 'postgres', 'sqlite', 'mssql', 'oracle', 'mariadb'], true)) {
                return 'sql';
            }
            return 'db';
        }

        return 'custom';
    }

    private static function computeResourceNameFromSpan(ReadWriteSpanInterface $span, int $kind, string $spanName): string
    {
        $httpMethod = $span->getAttribute('http.request.method') ?? $span->getAttribute('http.method');
        if (\is_string($httpMethod) && $httpMethod !== '') {
            if ($kind === SpanKind::KIND_SERVER) {
                $route = $span->getAttribute('http.route');
                return \is_string($route) && $route !== '' ? $httpMethod . ' ' . $route : $httpMethod;
            }
            return $httpMethod;
        }

        $dbStatement = $span->getAttribute('db.statement') ?? $span->getAttribute('db.query.text');
        if (\is_string($dbStatement) && $dbStatement !== '') {
            return $dbStatement;
        }

        return $spanName;
    }

    public static function spanKindName(int $kind): string
    {
        return self::SPAN_KIND_NAMES[$kind] ?? 'internal';
    }

    /**
     * Computes the Datadog operation name from OTel span kind and attributes.
     *
     * @param array<string, mixed> $attributes
     */
    public static function operationName(int $kind, array $attributes, string $fallbackSpanName): string
    {
        if (isset($attributes['operation.name']) && \is_string($attributes['operation.name']) && $attributes['operation.name'] !== '') {
            return $attributes['operation.name'];
        }

        $spanKind = self::spanKindName($kind);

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
            return isset($attributes['network.protocol.name']) && \is_string($attributes['network.protocol.name'])
                ? \strtolower($attributes['network.protocol.name']) . '.' . $spanKind . '.request'
                : $spanKind . '.request';
        }

        return $spanKind !== '' ? $spanKind : $fallbackSpanName;
    }

    /**
     * Computes the Datadog span type (web, http, sql, cache, db, custom).
     *
     * @param array<string, mixed> $attributes
     */
    public static function spanType(int $kind, array $attributes): string
    {
        if (isset($attributes['span.type']) && \is_string($attributes['span.type']) && $attributes['span.type'] !== '') {
            return $attributes['span.type'];
        }

        if ($kind === SpanKind::KIND_SERVER) {
            return 'web';
        }

        if (isset($attributes['http.request.method']) || isset($attributes['http.method'])) {
            return $kind === SpanKind::KIND_CLIENT ? 'http' : 'web';
        }

        if (isset($attributes['db.system']) && \is_string($attributes['db.system'])) {
            $sys = \strtolower($attributes['db.system']);
            if ($sys === 'redis' || $sys === 'memcached') {
                return 'cache';
            }
            if (\in_array($sys, ['mysql', 'postgresql', 'postgres', 'sqlite', 'mssql', 'oracle', 'mariadb'], true)) {
                return 'sql';
            }
            return 'db';
        }

        return 'custom';
    }

    /**
     * Computes the Datadog resource name from OTel semantic conventions.
     *
     * @param array<string, mixed> $attributes
     */
    public static function resourceName(int $kind, array $attributes, string $spanName): string
    {
        if (isset($attributes['resource.name']) && \is_string($attributes['resource.name']) && $attributes['resource.name'] !== '') {
            return $attributes['resource.name'];
        }

        $httpMethod = $attributes['http.request.method'] ?? $attributes['http.method'] ?? null;
        if (\is_string($httpMethod) && $httpMethod !== '') {
            if ($kind === SpanKind::KIND_SERVER) {
                $route = $attributes['http.route'] ?? null;
                return \is_string($route) && $route !== '' ? $httpMethod . ' ' . $route : $httpMethod;
            }
            return $httpMethod;
        }

        if (isset($attributes['db.statement']) && \is_string($attributes['db.statement']) && $attributes['db.statement'] !== '') {
            return $attributes['db.statement'];
        }
        if (isset($attributes['db.query.text']) && \is_string($attributes['db.query.text']) && $attributes['db.query.text'] !== '') {
            return $attributes['db.query.text'];
        }

        return $spanName;
    }
}
