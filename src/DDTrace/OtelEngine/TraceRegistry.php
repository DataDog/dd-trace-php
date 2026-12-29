<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\SDK\Trace\SpanDataInterface;

/**
 * Per-request trace state registry for the OTel-SDK engine mode.
 *
 * Holds active span counts, buffered finished spans awaiting local-root completion,
 * propagated trace metadata (origin, _dd.p.* tags, tracestate), and lazy sampling
 * decisions evaluated at most once per trace via the shared C sampler.
 */
final class TraceRegistry
{
    /**
     * @var array<string, array{
     *     localRootSpanId: string,
     *     activeCount: int,
     *     hasParent: bool,
     *     propagatedPriority: ?int,
     *     propagatedDecisionMaker: ?string,
     *     origin: ?string,
     *     propagatedTags: array<string, string>,
     *     tracestate: ?string,
     *     otelRv: ?string,
     *     otelTh: ?string,
     *     rootService: string,
     *     rootEnv: string,
     *     rootVersion: string,
     *     decision: ?array<string, mixed>,
     *     limiterState: ?int,
     *     lateKeepPriority: ?int,
     *     lateKeepMechanism: ?int,
     *     sideChannelAttributes: array<string, mixed>,
     *     spanLinks: array<string, list<array<string, mixed>>>,
     *     spans: list<SpanDataInterface>,
     *     spanAttrs: list<array<string, mixed>>,
     * }>
     */
    private array $traces = [];

    private string $defaultService;
    private string $defaultEnv;
    private int $pid;

    public function __construct(?string $defaultService = null, ?string $defaultEnv = null)
    {
        $this->defaultService = $defaultService ?? self::resolveDefaultService();
        $this->defaultEnv = $defaultEnv ?? self::resolveDefaultEnv();
        $this->pid = (int) \getmypid();
    }

    /**
     * Guards against pcntl_fork(): if the current PID changed since state was
     * recorded, discard parent-owned buffered spans so children never double-export.
     */
    private function ensurePid(): void
    {
        $currentPid = (int) \getmypid();
        if ($currentPid !== $this->pid) {
            $this->traces = [];
            $this->pid = $currentPid;
        }
    }

    /**
     * @param array<string, string> $propagatedTags
     */
    public function onSpanStart(
        string $traceId,
        string $spanId,
        bool $isLocalRoot,
        bool $hasRemoteParent,
        ?int $propagatedPriority = null,
        ?string $origin = null,
        array $propagatedTags = [],
        ?string $propagatedDecisionMaker = null,
        ?string $tracestate = null,
        ?string $otelRv = null,
        ?string $otelTh = null,
    ): void {
        if (!isset($this->traces[$traceId])) {
            $this->ensurePid();
            $this->traces[$traceId] = [
                'localRootSpanId' => $spanId,
                'activeCount' => 1,
                'hasParent' => $hasRemoteParent,
                'propagatedPriority' => $propagatedPriority,
                'propagatedDecisionMaker' => $propagatedDecisionMaker,
                'origin' => $origin,
                'propagatedTags' => $propagatedTags,
                'tracestate' => $tracestate,
                'otelRv' => $otelRv,
                'otelTh' => $otelTh,
                'rootService' => $this->defaultService,
                'rootEnv' => $this->defaultEnv,
                'rootVersion' => '',
                'decision' => null,
                'limiterState' => null,
                'lateKeepPriority' => null,
                'lateKeepMechanism' => null,
                'sideChannelAttributes' => [],
                'spanLinks' => [],
                'spans' => [],
                'spanAttrs' => [],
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
            if ($origin !== null) {
                $this->traces[$traceId]['origin'] = $origin;
            }
            if ($propagatedTags !== []) {
                $this->traces[$traceId]['propagatedTags'] = \array_merge($this->traces[$traceId]['propagatedTags'], $propagatedTags);
            }
            if ($propagatedDecisionMaker !== null) {
                $this->traces[$traceId]['propagatedDecisionMaker'] = $propagatedDecisionMaker;
            }
            if ($tracestate !== null) {
                $this->traces[$traceId]['tracestate'] = $tracestate;
            }
            if ($otelRv !== null) {
                $this->traces[$traceId]['otelRv'] = $otelRv;
            }
            if ($otelTh !== null) {
                $this->traces[$traceId]['otelTh'] = $otelTh;
            }
        }
    }

    public function isLocalRoot(string $traceId, string $spanId): bool
    {
        return isset($this->traces[$traceId]) && $this->traces[$traceId]['localRootSpanId'] === $spanId;
    }

    public function getLocalRootSpanId(string $traceId): ?string
    {
        $id = $this->traces[$traceId]['localRootSpanId'] ?? null;
        return ($id !== null && $id !== '') ? $id : null;
    }

    public function recordLateKeep(string $traceId, int $priority, int $mechanism = 4): void
    {
        $this->ensurePid();
        if (!isset($this->traces[$traceId])) {
            return;
        }

        $this->traces[$traceId]['lateKeepPriority'] = $priority;
        $this->traces[$traceId]['lateKeepMechanism'] = $mechanism;
        // Re-evaluate sampling lazily on flush/injection if already decided
        $this->traces[$traceId]['decision'] = null;
    }

    /**
     * Attaches arbitrary (including nested) product attributes such as AppSec's
     * `_dd.stack.exploit` via a side channel because OTel span attributes cannot nest.
     *
     * @param array<string, mixed> $attributes
     */
    public function addSideChannelAttributes(string $traceId, array $attributes): void
    {
        $this->ensurePid();
        if (!isset($this->traces[$traceId]) || $attributes === []) {
            return;
        }

        foreach ($attributes as $k => $v) {
            $this->traces[$traceId]['sideChannelAttributes'][$k] = $v;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getSideChannelAttributes(string $traceId): array
    {
        return $this->traces[$traceId]['sideChannelAttributes'] ?? [];
    }

    /**
     * Forces USER_KEEP with AppSec mechanism (-8) and `_dd.p.appsec=1` propagated tag.
     */
    public function forceKeepAppSec(string $traceId): void
    {
        $this->ensurePid();
        if (!isset($this->traces[$traceId])) {
            return;
        }

        $this->traces[$traceId]['propagatedTags']['_dd.p.appsec'] = '1';
        $this->recordLateKeep($traceId, 2, 8);
    }

    /**
     * Attaches late-added Datadog SpanData links for a specific span ID.
     *
     * @param list<array<string, mixed>> $links
     */
    public function addSpanLinks(string $traceId, string $spanId, array $links): void
    {
        if (!isset($this->traces[$traceId]) || $links === []) {
            return;
        }
        $existing = $this->traces[$traceId]['spanLinks'][$spanId] ?? [];
        $this->traces[$traceId]['spanLinks'][$spanId] = \array_merge($existing, $links);
    }

    public function setRootOrigin(string $traceId, string $origin): void
    {
        if (!isset($this->traces[$traceId]) || $origin === '') {
            return;
        }
        $this->traces[$traceId]['origin'] = $origin;
    }

    /**
     * @param array<string, string> $tags
     */
    public function addPropagatedTags(string $traceId, array $tags): void
    {
        if (!isset($this->traces[$traceId]) || $tags === []) {
            return;
        }
        foreach ($tags as $k => $v) {
            if ($k !== '_dd.p.dm' && $k !== '_dd.p.tid') {
                $this->traces[$traceId]['propagatedTags'][(string) $k] = (string) $v;
            }
        }
    }

    /**
     * Handles a bridged SpanData span that was dropped before ending.
     * Decrements activeCount without buffering the dropped span, and returns
     * any remaining buffered spans as a ready chunk if the trace is now finished.
     *
     * @return ?array<string, mixed>
     */
    public function onSpanDropped(string $traceId, string $spanId): ?array
    {
        if (!isset($this->traces[$traceId])) {
            return null;
        }

        $trace = &$this->traces[$traceId];
        $trace['activeCount'] = \max(0, $trace['activeCount'] - 1);
        $isRoot = ($trace['localRootSpanId'] === $spanId);

        if (!$isRoot && $trace['activeCount'] > 0) {
            return null;
        }

        if ($trace['spans'] === []) {
            unset($this->traces[$traceId]);
            return null;
        }

        $decision = $this->decideSampling($traceId);
        $chunk = [
            'traceId' => $traceId,
            'localRootSpanId' => $trace['localRootSpanId'],
            'origin' => $trace['origin'],
            'propagatedTags' => $trace['propagatedTags'],
            'sideChannelAttributes' => $trace['sideChannelAttributes'],
            'spanLinks' => $trace['spanLinks'],
            'rootService' => $trace['rootService'],
            'rootEnv' => $trace['rootEnv'],
            'rootVersion' => $trace['rootVersion'],
            'spans' => $trace['spans'],
            'spanAttrs' => $trace['spanAttrs'],
            'decision' => $decision,
        ];
        unset($this->traces[$traceId]);
        return $chunk;
    }

    public function getOrigin(string $traceId): ?string
    {
        return $this->traces[$traceId]['origin'] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function getPropagatedTags(string $traceId): array
    {
        return $this->traces[$traceId]['propagatedTags'] ?? [];
    }

    public function getTraceState(string $traceId): ?string
    {
        return $this->traces[$traceId]['tracestate'] ?? null;
    }

    /**
     * @return array{rv: ?string, th: ?string}
     */
    public function getOtelSamplingState(string $traceId): array
    {
        return [
            'rv' => $this->traces[$traceId]['otelRv'] ?? null,
            'th' => $this->traces[$traceId]['otelTh'] ?? null,
        ];
    }

    /**
     * Records a finished span and returns the chunk to export when ready
     * (either the local root ended, active spans dropped to zero, or the
     * chunk buffer reached $spansLimit).
     *
     * @return ?array{
     *     traceId: string,
     *     localRootSpanId: string,
     *     origin: ?string,
     *     propagatedTags: array<string, string>,
     *     rootService: string,
     *     rootEnv: string,
     *     rootVersion: string,
     *     spans: list<SpanDataInterface>,
     *     decision: array<string, mixed>,
     * }
     */
    public function onSpanEnd(
        SpanDataInterface $spanData,
        int $spansLimit = 1000,
    ): ?array {
        $context = $spanData->getContext();
        $traceId = $context->getTraceId();
        $spanId = $context->getSpanId();

        if (!isset($this->traces[$traceId])) {
            $this->ensurePid();
            $this->traces[$traceId] = [
                'localRootSpanId' => $spanId,
                'activeCount' => 0,
                'hasParent' => $spanData->getParentContext()->isRemote(),
                'propagatedPriority' => null,
                'propagatedDecisionMaker' => null,
                'origin' => null,
                'propagatedTags' => [],
                'tracestate' => null,
                'otelRv' => null,
                'otelTh' => null,
                'rootService' => $this->defaultService,
                'rootEnv' => $this->defaultEnv,
                'rootVersion' => '',
                'decision' => null,
                'limiterState' => null,
                'lateKeepPriority' => null,
                'lateKeepMechanism' => null,
                'sideChannelAttributes' => [],
                'spanLinks' => [],
                'spans' => [],
                'spanAttrs' => [],
            ];
        } else {
            $this->traces[$traceId]['activeCount'] = \max(0, $this->traces[$traceId]['activeCount'] - 1);
        }

        $trace = &$this->traces[$traceId];
        $attrs = $spanData->getAttributes()->toArray();
        $trace['spans'][] = $spanData;
        $trace['spanAttrs'][] = $attrs;

        $isRoot = ($trace['localRootSpanId'] === $spanId);
        if ($isRoot) {
            $resAttrs = $spanData->getResource()->getAttributes()->toArray();
            $service = isset($attrs['service.name']) && \is_string($attrs['service.name']) && $attrs['service.name'] !== ''
                ? $attrs['service.name']
                : (isset($resAttrs['service.name']) && \is_string($resAttrs['service.name']) && $resAttrs['service.name'] !== ''
                    ? $resAttrs['service.name']
                    : $trace['rootService']);
            $trace['rootService'] = $service;
            foreach (['deployment.environment.name', 'deployment.environment', 'env'] as $ek) {
                if (isset($attrs[$ek]) && \is_string($attrs[$ek]) && $attrs[$ek] !== '') {
                    $trace['rootEnv'] = $attrs[$ek];
                    break;
                }
                if (isset($resAttrs[$ek]) && \is_string($resAttrs[$ek]) && $resAttrs[$ek] !== '') {
                    $trace['rootEnv'] = $resAttrs[$ek];
                    break;
                }
            }
            foreach (['service.version', 'version'] as $vk) {
                if (isset($attrs[$vk]) && \is_string($attrs[$vk]) && $attrs[$vk] !== '') {
                    $trace['rootVersion'] = $attrs[$vk];
                    break;
                }
                if (isset($resAttrs[$vk]) && \is_string($resAttrs[$vk]) && $resAttrs[$vk] !== '') {
                    $trace['rootVersion'] = $resAttrs[$vk];
                    break;
                }
            }
        }

        foreach ($attrs as $k => $v) {
            if (\is_string($k) && $k !== '' && $k[0] === '_' && \str_starts_with($k, '_dd.p.') && $k !== '_dd.p.dm' && $k !== '_dd.p.tid' && \is_scalar($v)) {
                $trace['propagatedTags'][$k] = (string) $v;
            }
        }

        // Manual keep/drop tags trigger late keep override (matching native manual.keep / manual.drop)
        if (isset($attrs['manual.keep']) && $attrs['manual.keep']) {
            $trace['lateKeepPriority'] = 2; // USER_KEEP
            $trace['lateKeepMechanism'] = 4; // DD_MECHANISM_MANUAL
            $trace['decision'] = null;
        } elseif (isset($attrs['manual.drop']) && $attrs['manual.drop']) {
            $trace['lateKeepPriority'] = -1; // USER_REJECT
            $trace['lateKeepMechanism'] = 4; // DD_MECHANISM_MANUAL
            $trace['decision'] = null;
        }

        $shouldFlush = $isRoot
            || $trace['activeCount'] === 0
            || ($spansLimit > 0 && \count($trace['spans']) >= $spansLimit);

        if (!$shouldFlush) {
            return null;
        }

        $decision = $this->decideSampling($traceId);
        $chunk = [
            'traceId' => $traceId,
            'localRootSpanId' => $trace['localRootSpanId'],
            'origin' => $trace['origin'],
            'propagatedTags' => $trace['propagatedTags'],
            'sideChannelAttributes' => $trace['sideChannelAttributes'],
            'spanLinks' => $trace['spanLinks'],
            'rootService' => $trace['rootService'],
            'rootEnv' => $trace['rootEnv'],
            'rootVersion' => $trace['rootVersion'],
            'spans' => $trace['spans'],
            'spanAttrs' => $trace['spanAttrs'],
            'decision' => $decision,
        ];
        $trace['spans'] = [];
        $trace['spanAttrs'] = [];
        $trace['sideChannelAttributes'] = [];
        $trace['spanLinks'] = [];

        if ($isRoot || $trace['activeCount'] === 0) {
            unset($this->traces[$traceId]);
        }

        return $chunk;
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

        // Manual / AppSec late-keep/drop sets mechanism=MANUAL (-4) or APPSEC (-8)
        if ($trace['lateKeepPriority'] !== null) {
            $prio = $trace['lateKeepPriority'];
            $mech = $trace['lateKeepMechanism'] ?? 4;
            $decision = [
                'priority' => $prio,
                'mechanism' => $mech,
                'sample_rate' => null,
                'decision_maker' => $prio > 0 ? '-' . $mech : null,
                'rule_psr' => null,
                'agent_psr' => null,
                'limit_psr' => null,
                'ksr' => null,
                'limiter_state' => $trace['limiterState'] ?? 0,
                'otel_rv' => $trace['otelRv'],
                'otel_th' => $trace['otelTh'],
            ];
            $trace['decision'] = $decision;
            return $decision;
        }

        $propagated = $trace['propagatedPriority'];
        $samplingSpans = self::buildSamplingSpans($trace);
        $decision = self::invokeNativeSampler(
            $traceId,
            $samplingSpans,
            $trace['hasParent'],
            $propagated,
            $trace['rootService'],
            $trace['rootEnv'],
            $trace['limiterState'],
        );

        // Preserve upstream decision_maker when keeping an inherited positive decision
        if ($propagated !== null && $propagated > 0 && ($decision['decision_maker'] ?? null) === null && $trace['propagatedDecisionMaker'] !== null) {
            $decision['decision_maker'] = $trace['propagatedDecisionMaker'];
        }

        if (isset($decision['limiter_state']) && \is_int($decision['limiter_state'])) {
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
     * @return list<array{
     *     traceId: string,
     *     localRootSpanId: string,
     *     origin: ?string,
     *     propagatedTags: array<string, string>,
     *     rootService: string,
     *     rootEnv: string,
     *     rootVersion: string,
     *     spans: list<SpanDataInterface>,
     *     decision: array<string, mixed>,
     * }>
     */
    public function drainAll(): array
    {
        $this->ensurePid();
        $chunks = [];
        foreach (\array_keys($this->traces) as $traceId) {
            if ($this->traces[$traceId]['spans'] !== []) {
                $decision = $this->decideSampling($traceId);
                $t = $this->traces[$traceId];
                $chunks[] = [
                    'traceId' => $traceId,
                    'localRootSpanId' => $t['localRootSpanId'],
                    'origin' => $t['origin'],
                    'propagatedTags' => $t['propagatedTags'],
                    'sideChannelAttributes' => $t['sideChannelAttributes'],
                    'spanLinks' => $t['spanLinks'],
                    'rootService' => $t['rootService'],
                    'rootEnv' => $t['rootEnv'],
                    'rootVersion' => $t['rootVersion'],
                    'spans' => $t['spans'],
                    'spanAttrs' => $t['spanAttrs'],
                    'decision' => $decision,
                ];
            }
        }
        $this->traces = [];
        return $chunks;
    }

    public function activeTraceCount(): int
    {
        return \count($this->traces);
    }

    public function reset(): void
    {
        $this->traces = [];
    }

    /**
     * Lazily builds the sampling spans array only when decideSampling() runs.
     * When DD_TRACE_SAMPLING_RULES is empty (the common case), only the local
     * root span is needed, avoiding O(N) per-span array construction.
     *
     * @param array<string, mixed> $trace
     * @return list<array<string, mixed>>
     */
    private static function buildSamplingSpans(array $trace): array
    {
        $spans = $trace['spans'];
        if ($spans === []) {
            return [];
        }

        $rules = \function_exists('dd_trace_env_config') ? \dd_trace_env_config('DD_TRACE_SAMPLING_RULES') : null;
        $hasRules = \is_string($rules) && $rules !== '' && $rules !== '[]';

        $localRootId = $trace['localRootSpanId'];
        $rootService = $trace['rootService'];
        $spanAttrs = $trace['spanAttrs'];
        $samplingSpans = [];

        foreach ($spans as $idx => $spanData) {
            $isRoot = ($spanData->getContext()->getSpanId() === $localRootId);
            if (!$hasRules && !$isRoot) {
                continue;
            }
            $attrs = $spanAttrs[$idx] ?? $spanData->getAttributes()->toArray();
            $service = isset($attrs['service.name']) && \is_string($attrs['service.name']) && $attrs['service.name'] !== ''
                ? $attrs['service.name']
                : $rootService;
            $opName = isset($attrs['operation.name']) && \is_string($attrs['operation.name']) && $attrs['operation.name'] !== ''
                ? $attrs['operation.name']
                : OtelMapping::operationName($spanData->getKind(), $attrs, $spanData->getName());
            $entry = [
                'service' => $service,
                'name' => $opName,
                'resource' => isset($attrs['resource.name']) && \is_scalar($attrs['resource.name']) && (string) $attrs['resource.name'] !== ''
                    ? (string) $attrs['resource.name']
                    : $spanData->getName(),
                'tags' => $attrs,
                'is_root' => $isRoot,
            ];
            if ($isRoot) {
                \array_unshift($samplingSpans, $entry);
            } else {
                $samplingSpans[] = $entry;
            }
        }

        return $samplingSpans;
    }

    /**
     * @param list<array<string, mixed>> $samplingSpans
     * @return array<string, mixed>
     */
    private static function invokeNativeSampler(
        string $traceId,
        array $samplingSpans,
        bool $hasParent,
        ?int $propagatedPriority,
        string $rootService,
        string $rootEnv,
        ?int $limiterState,
    ): array {
        if (\function_exists('DDTrace\\Internal\\sample_trace')) {
            return \DDTrace\Internal\sample_trace(
                $traceId,
                $samplingSpans,
                $hasParent,
                $propagatedPriority,
                $rootService,
                $rootEnv,
                $limiterState,
            );
        }

        // Pure-PHP fallback when extension is not loaded (unit tests without ddtrace.so)
        $priority = $propagatedPriority ?? 1;
        return [
            'priority' => $priority,
            'mechanism' => 0,
            'sample_rate' => $priority > 0 ? 1.0 : 0.0,
            'decision_maker' => $priority > 0 ? '-0' : null,
            'rule_psr' => null,
            'agent_psr' => 1.0,
            'limit_psr' => null,
            'ksr' => null,
            'limiter_state' => 0,
            'otel_rv' => null,
            'otel_th' => null,
        ];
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

    private static function resolveDefaultEnv(): string
    {
        if (\function_exists('dd_trace_env_config')) {
            $env = \dd_trace_env_config('DD_ENV');
            if (\is_string($env) && $env !== '') {
                return $env;
            }
        }
        return '';
    }
}
