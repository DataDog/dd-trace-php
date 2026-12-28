<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\SDK\Trace\SpanDataInterface;

/**
 * Per-request trace state registry for the OTel-SDK engine mode.
 *
 * Holds active span counts, buffered finished spans awaiting local-root completion,
 * and lazy sampling decisions evaluated at most once per trace via the shared C sampler.
 */
final class TraceRegistry
{
    /**
     * @var array<string, array{
     *     localRootSpanId: string,
     *     activeCount: int,
     *     hasParent: bool,
     *     propagatedPriority: ?int,
     *     rootService: string,
     *     rootEnv: string,
     *     decision: ?array<string, mixed>,
     *     limiterState: ?int,
     *     lateKeepPriority: ?int,
     *     spans: list<SpanDataInterface>,
     *     samplingSpans: list<array<string, mixed>>,
     * }>
     */
    private array $traces = [];

    private string $defaultService;
    private string $defaultEnv;

    public function __construct(?string $defaultService = null, ?string $defaultEnv = null)
    {
        $this->defaultService = $defaultService ?? self::resolveDefaultService();
        $this->defaultEnv = $defaultEnv ?? self::resolveDefaultEnv();
    }

    public function onSpanStart(
        string $traceId,
        string $spanId,
        bool $isLocalRoot,
        bool $hasRemoteParent,
        ?int $propagatedPriority = null,
    ): void {
        if (!isset($this->traces[$traceId])) {
            $this->traces[$traceId] = [
                'localRootSpanId' => $spanId,
                'activeCount' => 1,
                'hasParent' => $hasRemoteParent,
                'propagatedPriority' => $propagatedPriority,
                'rootService' => $this->defaultService,
                'rootEnv' => $this->defaultEnv,
                'decision' => null,
                'limiterState' => null,
                'lateKeepPriority' => null,
                'spans' => [],
                'samplingSpans' => [],
            ];
            return;
        }

        $this->traces[$traceId]['activeCount']++;
        if ($isLocalRoot && $this->traces[$traceId]['localRootSpanId'] === '') {
            $this->traces[$traceId]['localRootSpanId'] = $spanId;
            $this->traces[$traceId]['hasParent'] = $hasRemoteParent;
            if ($propagatedPriority !== null) {
                $this->traces[$traceId]['propagatedPriority'] = $propagatedPriority;
            }
        }
    }

    public function isLocalRoot(string $traceId, string $spanId): bool
    {
        return isset($this->traces[$traceId]) && $this->traces[$traceId]['localRootSpanId'] === $spanId;
    }

    public function recordLateKeep(string $traceId, int $priority): void
    {
        if (!isset($this->traces[$traceId])) {
            return;
        }

        $this->traces[$traceId]['lateKeepPriority'] = $priority;
        // Re-evaluate sampling lazily on flush/injection if already decided
        $this->traces[$traceId]['decision'] = null;
    }

    /**
     * Records a finished span and returns the chunk to export when ready
     * (either the local root ended, active spans dropped to zero, or the
     * chunk buffer reached $spansLimit).
     *
     * @return ?array{spans: list<SpanDataInterface>, decision: array<string, mixed>}
     */
    public function onSpanEnd(
        SpanDataInterface $spanData,
        int $spansLimit = 1000,
    ): ?array {
        $context = $spanData->getContext();
        $traceId = $context->getTraceId();
        $spanId = $context->getSpanId();

        if (!isset($this->traces[$traceId])) {
            $this->traces[$traceId] = [
                'localRootSpanId' => $spanId,
                'activeCount' => 0,
                'hasParent' => $spanData->getParentContext()->isRemote(),
                'propagatedPriority' => null,
                'rootService' => $this->defaultService,
                'rootEnv' => $this->defaultEnv,
                'decision' => null,
                'limiterState' => null,
                'lateKeepPriority' => null,
                'spans' => [],
                'samplingSpans' => [],
            ];
        } else {
            $this->traces[$traceId]['activeCount'] = max(0, $this->traces[$traceId]['activeCount'] - 1);
        }

        $trace = &$this->traces[$traceId];
        $trace['spans'][] = $spanData;

        $attrs = $spanData->getAttributes()->toArray();
        $service = isset($attrs['service.name']) && is_string($attrs['service.name']) && $attrs['service.name'] !== ''
            ? $attrs['service.name']
            : (isset($attrs['dd.service']) && is_string($attrs['dd.service']) && $attrs['dd.service'] !== ''
                ? $attrs['dd.service']
                : $trace['rootService']);

        $isRoot = ($trace['localRootSpanId'] === $spanId);
        if ($isRoot) {
            $trace['rootService'] = $service;
            if (isset($attrs['deployment.environment.name']) && is_string($attrs['deployment.environment.name'])) {
                $trace['rootEnv'] = $attrs['deployment.environment.name'];
            } elseif (isset($attrs['deployment.environment']) && is_string($attrs['deployment.environment'])) {
                $trace['rootEnv'] = $attrs['deployment.environment'];
            }
        }

        $samplingSpan = [
            'service' => $service,
            'name' => isset($attrs['operation.name']) && is_string($attrs['operation.name'])
                ? $attrs['operation.name']
                : $spanData->getName(),
            'resource' => isset($attrs['resource.name']) && is_string($attrs['resource.name'])
                ? $attrs['resource.name']
                : $spanData->getName(),
            'meta' => self::extractStringTags($attrs),
            'metrics' => self::extractNumericTags($attrs),
        ];

        // Manual keep/drop tags trigger late keep override
        if (isset($attrs['manual.keep']) && $attrs['manual.keep']) {
            $trace['lateKeepPriority'] = 2; // USER_KEEP
            $trace['decision'] = null;
        } elseif (isset($attrs['manual.drop']) && $attrs['manual.drop']) {
            $trace['lateKeepPriority'] = -1; // USER_REJECT
            $trace['decision'] = null;
        }

        if ($isRoot) {
            array_unshift($trace['samplingSpans'], $samplingSpan);
        } else {
            $trace['samplingSpans'][] = $samplingSpan;
        }

        $shouldFlush = $isRoot
            || $trace['activeCount'] === 0
            || ($spansLimit > 0 && count($trace['spans']) >= $spansLimit);

        if (!$shouldFlush) {
            return null;
        }

        $decision = $this->decideSampling($traceId);
        $chunk = $trace['spans'];
        $trace['spans'] = [];

        if ($isRoot || $trace['activeCount'] === 0) {
            unset($this->traces[$traceId]);
        }

        return [
            'spans' => $chunk,
            'decision' => $decision,
        ];
    }

    /**
     * Evaluates (or returns cached) sampling decision via the shared C sampler.
     * At most one native call per trace unless invalidated by a late keep.
     *
     * @return array<string, mixed>
     */
    public function decideSampling(string $traceId): array
    {
        if (!isset($this->traces[$traceId])) {
            return self::invokeNativeSampler($traceId, [], false, null, $this->defaultService, $this->defaultEnv, null);
        }

        $trace = &$this->traces[$traceId];
        if ($trace['decision'] !== null) {
            return $trace['decision'];
        }

        $propagated = $trace['lateKeepPriority'] ?? $trace['propagatedPriority'];
        $decision = self::invokeNativeSampler(
            $traceId,
            $trace['samplingSpans'],
            $trace['hasParent'],
            $propagated,
            $trace['rootService'],
            $trace['rootEnv'],
            $trace['limiterState'],
        );

        if (isset($decision['limiter_state']) && is_int($decision['limiter_state'])) {
            $trace['limiterState'] = $decision['limiter_state'];
        }

        $trace['decision'] = $decision;
        return $decision;
    }

    /**
     * Returns the cached sampling decision for a trace, if already evaluated.
     *
     * @return ?array<string, mixed>
     */
    public function getDecision(string $traceId): ?array
    {
        return $this->traces[$traceId]['decision'] ?? null;
    }

    /**
     * Drains all remaining buffered chunks (used on forceFlush / shutdown).
     *
     * @return list<array{traceId: string, spans: list<SpanDataInterface>, decision: array<string, mixed>}>
     */
    public function drainAll(): array
    {
        $chunks = [];
        foreach (array_keys($this->traces) as $traceId) {
            if ($this->traces[$traceId]['spans'] !== []) {
                $decision = $this->decideSampling($traceId);
                $chunks[] = [
                    'traceId' => $traceId,
                    'spans' => $this->traces[$traceId]['spans'],
                    'decision' => $decision,
                ];
            }
        }
        $this->traces = [];
        return $chunks;
    }

    public function reset(): void
    {
        $this->traces = [];
    }

    public function activeTraceCount(): int
    {
        return count($this->traces);
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return array<string, mixed>
     */
    private static function invokeNativeSampler(
        string $traceId,
        array $spans,
        bool $hasParent,
        ?int $propagatedPriority,
        string $rootService,
        string $rootEnv,
        ?int $limiterState,
    ): array {
        if (\function_exists('DDTrace\\Internal\\sample_trace')) {
            return \DDTrace\Internal\sample_trace(
                $traceId,
                $spans,
                $hasParent,
                $propagatedPriority,
                $rootService,
                $rootEnv,
                $limiterState,
            );
        }

        // Fallback when extension is not loaded (e.g. pure unit tests)
        return [
            'priority' => $propagatedPriority ?? 1,
            'mechanism' => 0,
            'sample_rate' => 1.0,
            'decision_maker' => '-0',
            'rule_psr' => null,
            'agent_psr' => null,
            'limit_psr' => null,
            'ksr' => null,
            'limiter_state' => 0,
            'otel_rv' => null,
            'otel_th' => null,
        ];
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, string>
     */
    private static function extractStringTags(array $attrs): array
    {
        $meta = [];
        foreach ($attrs as $k => $v) {
            if (\is_string($v)) {
                $meta[$k] = $v;
            } elseif (\is_bool($v)) {
                $meta[$k] = $v ? 'true' : 'false';
            }
        }
        return $meta;
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, float>
     */
    private static function extractNumericTags(array $attrs): array
    {
        $metrics = [];
        foreach ($attrs as $k => $v) {
            if (\is_int($v) || \is_float($v)) {
                $metrics[$k] = (float) $v;
            }
        }
        return $metrics;
    }

    private static function resolveDefaultService(): string
    {
        if (\function_exists('dd_trace_env_config')) {
            $svc = \dd_trace_env_config('DD_SERVICE');
            if (\is_string($svc) && $svc !== '') {
                return $svc;
            }
        }
        return 'unnamed-php-service';
    }

    private static function resolveDefaultEnv(): string
    {
        if (\function_exists('dd_trace_env_config')) {
            $env = \dd_trace_env_config('DD_ENV');
            if (\is_string($env)) {
                return $env;
            }
        }
        return '';
    }
}
