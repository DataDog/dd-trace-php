<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Baggage\Propagation\BaggagePropagator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;
use OpenTelemetry\Context\Propagation\ArrayAccessGetterSetter;
use OpenTelemetry\Context\Propagation\PropagationGetterInterface;
use OpenTelemetry\Context\Propagation\PropagationSetterInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;

/**
 * Datadog + W3C tracecontext + B3 + Baggage propagator for the OTel-SDK engine mode.
 *
 * Mirrors tracer/distributed_tracing_headers.c semantics:
 * - Lazy sampling decision on inject() via TraceRegistry (at most one native call per trace)
 * - Conflicting DD + W3C header resolution (same trace ID merges tracestate + _dd.parent_id;
 *   different trace ID keeps first configured extraction style)
 * - W3C tracestate dd= (s:, o:, p:, t.*) and ot= (th:, rv:) plus preserved vendor members
 * - Baggage limits (DD_TRACE_BAGGAGE_MAX_ITEMS / DD_TRACE_BAGGAGE_MAX_BYTES)
 */
final class DatadogPropagator implements TextMapPropagatorInterface
{
    public const HEADER_DD_TRACE_ID = 'x-datadog-trace-id';
    public const HEADER_DD_PARENT_ID = 'x-datadog-parent-id';
    public const HEADER_DD_SAMPLING_PRIORITY = 'x-datadog-sampling-priority';
    public const HEADER_DD_ORIGIN = 'x-datadog-origin';
    public const HEADER_DD_TAGS = 'x-datadog-tags';

    private const MAX_VENDOR_MEMBERS = 30;
    private const MAX_TAGS_BYTES = 512;

    private static ?ContextKeyInterface $propagatedPriorityKey = null;
    private static ?ContextKeyInterface $propagatedMetaKey = null;

    /** @var list<string> */
    private readonly array $extractStyles;
    /** @var list<string> */
    private readonly array $injectStyles;
    private readonly TraceContextPropagator $w3cPropagator;
    private readonly BaggagePropagator $baggagePropagator;

    /**
     * @param ?list<string> $extractStyles
     * @param ?list<string> $injectStyles
     */
    public function __construct(
        private readonly TraceRegistry $registry,
        ?array $extractStyles = null,
        ?array $injectStyles = null,
    ) {
        $this->extractStyles = $extractStyles ?? self::resolveStyles('DD_TRACE_PROPAGATION_STYLE_EXTRACT', ['datadog', 'tracecontext', 'b3', 'b3 single header', 'baggage']);
        $this->injectStyles = $injectStyles ?? self::resolveStyles('DD_TRACE_PROPAGATION_STYLE_INJECT', ['datadog', 'tracecontext', 'baggage']);
        $this->w3cPropagator = TraceContextPropagator::getInstance();
        $this->baggagePropagator = BaggagePropagator::getInstance();
    }

    public static function propagatedPriorityKey(): ContextKeyInterface
    {
        return self::$propagatedPriorityKey ??= Context::createKey('ddtrace.propagated_priority');
    }

    public static function propagatedMetaKey(): ContextKeyInterface
    {
        return self::$propagatedMetaKey ??= Context::createKey('ddtrace.propagated_meta');
    }

    public function fields(): array
    {
        $fields = [];
        $allStyles = \array_unique(\array_merge($this->extractStyles, $this->injectStyles));
        foreach ($allStyles as $style) {
            if ($style === 'datadog') {
                $fields[] = self::HEADER_DD_TRACE_ID;
                $fields[] = self::HEADER_DD_PARENT_ID;
                $fields[] = self::HEADER_DD_SAMPLING_PRIORITY;
                $fields[] = self::HEADER_DD_ORIGIN;
                $fields[] = self::HEADER_DD_TAGS;
            } elseif ($style === 'tracecontext') {
                $fields = \array_merge($fields, $this->w3cPropagator->fields());
            } elseif ($style === 'baggage') {
                $fields = \array_merge($fields, $this->baggagePropagator->fields());
            } elseif ($style === 'b3 single header') {
                $fields[] = 'b3';
            } elseif ($style === 'b3' || $style === 'b3multi') {
                $fields[] = 'x-b3-traceid';
                $fields[] = 'x-b3-spanid';
                $fields[] = 'x-b3-sampled';
                $fields[] = 'b3';
            }
        }

        return \array_values(\array_unique($fields));
    }

    public function inject(mixed &$carrier, ?PropagationSetterInterface $setter = null, ?ContextInterface $context = null): void
    {
        $setter ??= ArrayAccessGetterSetter::getInstance();
        $context ??= Context::getCurrent();

        $spanContext = Span::fromContext($context)->getContext();
        if (!$spanContext->isValid()) {
            return;
        }

        $traceId = $spanContext->getTraceId();
        $spanId = $spanContext->getSpanId();

        // Trigger lazy sampling decision once per trace
        $decision = $this->registry->decideSampling($traceId);
        $priority = isset($decision['priority']) && \is_int($decision['priority']) ? $decision['priority'] : 1;
        $sampled = $priority > 0;
        $decisionMaker = isset($decision['decision_maker']) && \is_string($decision['decision_maker']) && $decision['decision_maker'] !== ''
            ? $decision['decision_maker']
            : null;
        $origin = $this->registry->getOrigin($traceId);
        $propTags = $this->registry->getPropagatedTags($traceId);
        $otelState = $this->registry->getOtelSamplingState($traceId);
        $otelTh = isset($decision['otel_th']) && \is_string($decision['otel_th']) && $decision['otel_th'] !== ''
            ? $decision['otel_th']
            : $otelState['th'];
        $otelRv = isset($decision['otel_rv']) && \is_string($decision['otel_rv']) && $decision['otel_rv'] !== ''
            ? $decision['otel_rv']
            : $otelState['rv'];

        foreach ($this->injectStyles as $style) {
            if ($style === 'datadog') {
                $lowTraceIdHex = \substr($traceId, 16, 16);
                $highTraceIdHex = \substr($traceId, 0, 16);
                $setter->set($carrier, self::HEADER_DD_TRACE_ID, self::hexToUint64Dec($lowTraceIdHex));
                $setter->set($carrier, self::HEADER_DD_PARENT_ID, self::hexToUint64Dec($spanId));
                $setter->set($carrier, self::HEADER_DD_SAMPLING_PRIORITY, (string) $priority);

                if ($origin !== null && $origin !== '') {
                    $setter->set($carrier, self::HEADER_DD_ORIGIN, $origin);
                }

                $tags = [];
                if ($highTraceIdHex !== '0000000000000000') {
                    $tags[] = '_dd.p.tid=' . $highTraceIdHex;
                }
                if ($decisionMaker !== null) {
                    $tags[] = '_dd.p.dm=' . $decisionMaker;
                }
                foreach ($propTags as $tk => $tv) {
                    if ($tk !== '_dd.p.tid' && $tk !== '_dd.p.dm') {
                        $tags[] = $tk . '=' . $tv;
                    }
                }
                if ($tags !== []) {
                    $setter->set($carrier, self::HEADER_DD_TAGS, \implode(',', $tags));
                }
            } elseif ($style === 'tracecontext') {
                $traceFlags = $sampled ? TraceFlags::SAMPLED : TraceFlags::DEFAULT;
                $ddEntries = ['s:' . $priority];
                if ($origin !== null && $origin !== '') {
                    $ddEntries[] = 'o:' . \str_replace('=', '~', $origin);
                }
                $ddEntries[] = 'p:' . $spanId;
                if ($decisionMaker !== null) {
                    $ddEntries[] = 't.dm:' . $decisionMaker;
                }
                foreach ($propTags as $tk => $tv) {
                    if (\str_starts_with($tk, '_dd.p.') && $tk !== '_dd.p.tid' && $tk !== '_dd.p.dm') {
                        $shortKey = \substr($tk, 6);
                        $ddEntries[] = 't.' . $shortKey . ':' . \str_replace('=', '~', $tv);
                    }
                }

                // Build tracestate preserving non-dd/non-ot vendor members + ot= (if present)
                $tsParts = ['dd=' . \implode(';', $ddEntries)];
                if ($otelTh !== null || $otelRv !== null) {
                    $otParts = [];
                    if ($otelTh !== null) {
                        $otParts[] = 'th:' . $otelTh;
                    }
                    if ($otelRv !== null) {
                        $otParts[] = 'rv:' . $otelRv;
                    }
                    $tsParts[] = 'ot=' . \implode(';', $otParts);
                }

                $baseTs = $this->registry->getTraceState($traceId);
                if ($baseTs === null) {
                    $scTs = $spanContext->getTraceState();
                    if ($scTs !== null) {
                        $baseTs = (string) $scTs->without('dd')->without('ot');
                    }
                }
                if ($baseTs !== null && $baseTs !== '') {
                    $tsParts[] = $baseTs;
                }

                $ts = new TraceState(\implode(',', $tsParts));
                $injectedSpanContext = SpanContext::create($traceId, $spanId, $traceFlags, $ts);
                $injectedContext = $context->withContextValue(Span::wrap($injectedSpanContext));
                $this->w3cPropagator->inject($carrier, $setter, $injectedContext);
            } elseif ($style === 'baggage') {
                $this->injectBaggageWithLimits($carrier, $setter, $context);
            } elseif ($style === 'b3 single header') {
                $setter->set($carrier, 'b3', $traceId . '-' . $spanId . '-' . ($sampled ? '1' : '0'));
            } elseif ($style === 'b3' || $style === 'b3multi') {
                $setter->set($carrier, 'x-b3-traceid', $traceId);
                $setter->set($carrier, 'x-b3-spanid', $spanId);
                $setter->set($carrier, 'x-b3-sampled', $sampled ? '1' : '0');
            }
        }
    }

    public function extract($carrier, ?PropagationGetterInterface $getter = null, ?ContextInterface $context = null): ContextInterface
    {
        $getter ??= ArrayAccessGetterSetter::getInstance();
        $context ??= Context::getCurrent();

        $extracted = null;
        $standaloneOrigin = null;

        foreach ($this->extractStyles as $style) {
            if ($style === 'baggage') {
                $context = $this->extractBaggageWithLimits($carrier, $getter, $context);
                continue;
            }

            if ($extracted === null) {
                $res = $this->extractStyle($style, $carrier, $getter, $context);
                if ($res !== null && $res['trace_id'] !== null) {
                    $extracted = $res;
                } elseif ($res !== null && $res['origin'] !== null && $standaloneOrigin === null) {
                    $standaloneOrigin = $res['origin'];
                }
            } elseif ($style === 'tracecontext') {
                // Match distributed_tracing_headers.c:580-607: when tracecontext follows another style
                // and has the SAME trace ID, merge tracestate + ot= + _dd.parent_id!
                $w3c = $this->extractStyle('tracecontext', $carrier, $getter, $context);
                if ($w3c !== null && $w3c['trace_id'] === $extracted['trace_id']) {
                    if ($extracted['tracestate'] === null && $w3c['tracestate'] !== null) {
                        $extracted['tracestate'] = $w3c['tracestate'];
                        $extracted['otel_rv'] = $w3c['otel_rv'];
                        $extracted['otel_th'] = $w3c['otel_th'];
                        $extracted['raw_tracestate'] = $w3c['raw_tracestate'];
                    }
                    if ($extracted['parent_id'] !== $w3c['parent_id']) {
                        $w3cLastParent = $w3c['span_attrs']['_dd.parent_id'] ?? null;
                        if (\is_string($w3cLastParent) && $w3cLastParent !== '0000000000000000') {
                            $extracted['span_attrs']['_dd.parent_id'] = $w3cLastParent;
                        } elseif ($extracted['parent_id'] !== '0000000000000000') {
                            $extracted['span_attrs']['_dd.parent_id'] = $extracted['parent_id'];
                        }
                        $extracted['parent_id'] = $w3c['parent_id'];
                    }
                }
            }
        }

        if ($extracted !== null && $extracted['trace_id'] !== null) {
            $prio = $extracted['priority'];
            $flags = ($prio !== null && $prio > 0) ? TraceFlags::SAMPLED : TraceFlags::DEFAULT;
            $tsObj = $extracted['raw_tracestate'] ?? ($extracted['tracestate'] !== null && $extracted['tracestate'] !== '' ? new TraceState($extracted['tracestate']) : null);

            $sc = SpanContext::createFromRemoteParent(
                $extracted['trace_id'],
                $extracted['parent_id'],
                $flags,
                $tsObj,
            );
            $context = $context->withContextValue(Span::wrap($sc));
            if ($prio !== null) {
                $context = $context->with(self::propagatedPriorityKey(), $prio);
            }
            $context = $context->with(self::propagatedMetaKey(), [
                'origin' => $extracted['origin'],
                'tags' => $extracted['tags'],
                'dm' => $extracted['dm'],
                'tracestate' => $extracted['tracestate'],
                'otel_rv' => $extracted['otel_rv'],
                'otel_th' => $extracted['otel_th'],
                'span_attrs' => $extracted['span_attrs'],
            ]);
        } elseif ($standaloneOrigin !== null) {
            $context = $context->with(self::propagatedMetaKey(), [
                'origin' => $standaloneOrigin,
                'tags' => [],
                'dm' => null,
                'tracestate' => null,
                'otel_rv' => null,
                'otel_th' => null,
                'span_attrs' => [],
            ]);
        }

        return $context;
    }

    /**
     * @return ?array{
     *     trace_id: ?string,
     *     parent_id: string,
     *     priority: ?int,
     *     origin: ?string,
     *     tags: array<string, string>,
     *     dm: ?string,
     *     tracestate: ?string,
     *     raw_tracestate: ?\OpenTelemetry\API\Trace\TraceStateInterface,
     *     otel_rv: ?string,
     *     otel_th: ?string,
     *     span_attrs: array<string, string>,
     * }
     */
    private function extractStyle(string $style, mixed $carrier, PropagationGetterInterface $getter, ContextInterface $context): ?array
    {
        if ($style === 'datadog') {
            $origin = $getter->get($carrier, self::HEADER_DD_ORIGIN);
            $origin = (\is_string($origin) && $origin !== '') ? $origin : null;

            $ddTraceId = $getter->get($carrier, self::HEADER_DD_TRACE_ID);
            if (!\is_string($ddTraceId) || $ddTraceId === '' || !\ctype_digit(\trim($ddTraceId))) {
                return $origin !== null ? self::emptyExtractResult($origin) : null;
            }
            $lowHex = self::uint64DecToHex($ddTraceId);
            if ($lowHex === '0000000000000000') {
                return $origin !== null ? self::emptyExtractResult($origin) : null;
            }

            $ddParentId = $getter->get($carrier, self::HEADER_DD_PARENT_ID);
            $parentHex = (\is_string($ddParentId) && $ddParentId !== '' && \ctype_digit(\trim($ddParentId)))
                ? self::uint64DecToHex($ddParentId)
                : '0000000000000000';

            $priority = null;
            $prioHeader = $getter->get($carrier, self::HEADER_DD_SAMPLING_PRIORITY);
            if (\is_string($prioHeader) && \is_numeric(\trim($prioHeader))) {
                $priority = (int) \trim($prioHeader);
            }

            $highHex = '0000000000000000';
            $tags = [];
            $dm = null;
            $spanAttrs = [];
            $ddTags = $getter->get($carrier, self::HEADER_DD_TAGS);
            if (\is_string($ddTags) && $ddTags !== '') {
                foreach (\explode(',', $ddTags) as $pair) {
                    $eq = \strpos($pair, '=');
                    if ($eq === false) {
                        continue;
                    }
                    $k = \trim(\substr($pair, 0, $eq));
                    $v = \trim(\substr($pair, $eq + 1));
                    if ($k === '_dd.p.tid') {
                        if (\strlen($v) === 16 && \ctype_xdigit($v) && $v !== '0000000000000000') {
                            $highHex = \strtolower($v);
                        } elseif ($v !== '0') {
                            $spanAttrs['_dd.propagation_error'] = 'malformed_tid ' . $v;
                        }
                    } elseif ($k === '_dd.p.dm') {
                        $dm = $v;
                    } elseif (\str_starts_with($k, '_dd.p.')) {
                        $tags[$k] = $v;
                    }
                }
            }

            return [
                'trace_id' => $highHex . $lowHex,
                'parent_id' => $parentHex,
                'priority' => $priority,
                'origin' => $origin,
                'tags' => $tags,
                'dm' => $dm,
                'tracestate' => null,
                'raw_tracestate' => null,
                'otel_rv' => null,
                'otel_th' => null,
                'span_attrs' => $spanAttrs,
            ];
        }

        if ($style === 'tracecontext') {
            $w3cContext = $this->w3cPropagator->extract($carrier, $getter, $context);
            $sc = Span::fromContext($w3cContext)->getContext();
            if (!$sc->isValid()) {
                return null;
            }

            $priority = $sc->isSampled() ? 1 : 0;
            $origin = null;
            $tags = [];
            $dm = null;
            $otelRv = null;
            $otelTh = null;
            $spanAttrs = [];
            $vendorMembers = [];
            $tagsBytes = 0;
            $hasDdParent = false;

            $rawTsHeader = $getter->get($carrier, 'tracestate');
            if (\is_string($rawTsHeader) && $rawTsHeader !== '') {
                $foundOt = false;
                foreach (\explode(',', $rawTsHeader) as $member) {
                    $trimmed = \trim($member);
                    if ($trimmed === '') {
                        continue;
                    }
                    if (\str_starts_with($trimmed, 'ot=')) {
                        if (!$foundOt) {
                            $foundOt = true;
                            foreach (\explode(';', \substr($trimmed, 3)) as $entry) {
                                $colon = \strpos($entry, ':');
                                if ($colon === false) {
                                    continue;
                                }
                                $ek = \substr($entry, 0, $colon);
                                $ev = \trim(\substr($entry, $colon + 1));
                                if ($ek === 'th') {
                                    $otelTh = $ev;
                                } elseif ($ek === 'rv') {
                                    $otelRv = $ev;
                                }
                            }
                        }
                    } elseif (\str_starts_with($trimmed, 'dd=')) {
                        foreach (\explode(';', \substr($trimmed, 3)) as $entry) {
                            $colon = \strpos($entry, ':');
                            if ($colon === false) {
                                continue;
                            }
                            $ek = \substr($entry, 0, $colon);
                            $ev = \trim(\substr($entry, $colon + 1));
                            if ($ek === 's' && \is_numeric($ev)) {
                                $ddPrio = (int) $ev;
                                if (($priority > 0) === ($ddPrio > 0)) {
                                    $priority = $ddPrio;
                                }
                                // Conflicting sign keeps traceparent's priority (matching distributed_tracing_headers.c:100-104)
                            } elseif ($ek === 'o') {
                                $origin = \str_replace('~', '=', $ev);
                            } elseif ($ek === 'p') {
                                $hasDdParent = true;
                                $spanAttrs['_dd.parent_id'] = $ev;
                            } elseif (\str_starts_with($ek, 't.') && \strlen($ek) > 2) {
                                $tagsBytes += \strlen($ek) + 5 + \strlen($ev);
                                if ($tagsBytes < self::MAX_TAGS_BYTES) {
                                    $decoded = \str_replace('~', '=', $ev);
                                    $fullKey = '_dd.p.' . \substr($ek, 2);
                                    if ($fullKey === '_dd.p.dm') {
                                        $dm = $decoded;
                                    } else {
                                        $tags[$fullKey] = $decoded;
                                    }
                                } else {
                                    $spanAttrs['_dd.propagation_error'] = 'extract_max_size';
                                }
                            }
                        }
                    } elseif (\count($vendorMembers) < self::MAX_VENDOR_MEMBERS) {
                        $vendorMembers[] = $trimmed;
                    }
                }
            }

            if (!$hasDdParent) {
                $spanAttrs['_dd.parent_id'] = '0000000000000000';
            }

            return [
                'trace_id' => $sc->getTraceId(),
                'parent_id' => $sc->getSpanId(),
                'priority' => $priority,
                'origin' => $origin,
                'tags' => $tags,
                'dm' => $dm,
                'tracestate' => \implode(',', $vendorMembers),
                'raw_tracestate' => $sc->getTraceState(),
                'otel_rv' => $otelRv,
                'otel_th' => $otelTh,
                'span_attrs' => $spanAttrs,
            ];
        }

        if ($style === 'b3 single header') {
            $b3 = $getter->get($carrier, 'b3');
            if (\is_string($b3) && \preg_match('/^([0-9a-fA-F]{16,32})-([0-9a-fA-F]{16})(?:-([01d]|true|false))?/', \trim($b3), $m)) {
                $traceHex = \str_pad(\strtolower($m[1]), 32, '0', \STR_PAD_LEFT);
                $spanHex = \strtolower($m[2]);
                $sampledFlag = $m[3] ?? null;
                $priority = null;
                if ($sampledFlag === '1' || $sampledFlag === 'true') {
                    $priority = 1;
                } elseif ($sampledFlag === 'd') {
                    $priority = 2; // USER_KEEP matching distributed_tracing_headers.c:338
                } elseif ($sampledFlag === '0' || $sampledFlag === 'false') {
                    $priority = 0;
                }
                return [
                    'trace_id' => $traceHex,
                    'parent_id' => $spanHex,
                    'priority' => $priority,
                    'origin' => null,
                    'tags' => [],
                    'dm' => null,
                    'tracestate' => null,
                    'raw_tracestate' => null,
                    'otel_rv' => null,
                    'otel_th' => null,
                    'span_attrs' => [],
                ];
            }
            return null;
        }

        if ($style === 'b3' || $style === 'b3multi') {
            $b3Trace = $getter->get($carrier, 'x-b3-traceid');
            $b3Span = $getter->get($carrier, 'x-b3-spanid');
            if (\is_string($b3Trace) && \is_string($b3Span) && $b3Trace !== '' && $b3Span !== '') {
                $traceHex = \str_pad(\strtolower(\trim($b3Trace)), 32, '0', \STR_PAD_LEFT);
                $spanHex = \str_pad(\strtolower(\trim($b3Span)), 16, '0', \STR_PAD_LEFT);
                $b3Sampled = $getter->get($carrier, 'x-b3-sampled');
                $priority = null;
                if ($b3Sampled === '1' || $b3Sampled === 'true') {
                    $priority = 1;
                } elseif ($b3Sampled === '0' || $b3Sampled === 'false') {
                    $priority = 0;
                }
                return [
                    'trace_id' => $traceHex,
                    'parent_id' => $spanHex,
                    'priority' => $priority,
                    'origin' => null,
                    'tags' => [],
                    'dm' => null,
                    'tracestate' => null,
                    'raw_tracestate' => null,
                    'otel_rv' => null,
                    'otel_th' => null,
                    'span_attrs' => [],
                ];
            }
            // Fallback for single-header 'b3' when style is 'b3'
            if ($style === 'b3') {
                return $this->extractStyle('b3 single header', $carrier, $getter, $context);
            }
            return null;
        }

        return null;
    }

    /**
     * @return array{
     *     trace_id: ?string,
     *     parent_id: string,
     *     priority: ?int,
     *     origin: ?string,
     *     tags: array<string, string>,
     *     dm: ?string,
     *     tracestate: ?string,
     *     raw_tracestate: ?\OpenTelemetry\API\Trace\TraceStateInterface,
     *     otel_rv: ?string,
     *     otel_th: ?string,
     *     span_attrs: array<string, string>,
     * }
     */
    private static function emptyExtractResult(?string $origin): array
    {
        return [
            'trace_id' => null,
            'parent_id' => '0000000000000000',
            'priority' => null,
            'origin' => $origin,
            'tags' => [],
            'dm' => null,
            'tracestate' => null,
            'raw_tracestate' => null,
            'otel_rv' => null,
            'otel_th' => null,
            'span_attrs' => [],
        ];
    }

    private function extractBaggageWithLimits(mixed $carrier, PropagationGetterInterface $getter, ContextInterface $context): ContextInterface
    {
        $raw = $getter->get($carrier, 'baggage');
        if (!\is_string($raw) || $raw === '') {
            return $context;
        }

        $maxItems = self::resolveIntConfig('DD_TRACE_BAGGAGE_MAX_ITEMS', 64);
        $maxBytes = self::resolveIntConfig('DD_TRACE_BAGGAGE_MAX_BYTES', 8192);
        if ($maxItems <= 0 || $maxBytes <= 0) {
            return $context;
        }

        $builder = Baggage::getBuilder();
        $itemCount = 0;
        $totalBytes = 0;
        foreach (\explode(',', $raw) as $segment) {
            $eq = \strpos($segment, '=');
            if ($eq === false || $eq === 0) {
                // Malformed baggage header -> discard all items (matching distributed_tracing_headers.c:260)
                return $context;
            }
            $kRaw = \substr($segment, 0, $eq);
            $vRaw = \substr($segment, $eq + 1);
            if ($vRaw === '') {
                return $context;
            }
            $segBytes = \strlen($kRaw) + 1 + \strlen($vRaw) + ($itemCount > 0 ? 1 : 0);
            if ($itemCount >= $maxItems || ($totalBytes + $segBytes) > $maxBytes) {
                break;
            }
            $builder->set(\rawurldecode($kRaw), \rawurldecode($vRaw));
            $totalBytes += $segBytes;
            $itemCount++;
        }

        if ($itemCount === 0) {
            return $context;
        }

        return $context->withContextValue($builder->build());
    }

    private function injectBaggageWithLimits(mixed &$carrier, PropagationSetterInterface $setter, ContextInterface $context): void
    {
        $baggage = Baggage::fromContext($context);
        if ($baggage->isEmpty()) {
            return;
        }

        $maxItems = self::resolveIntConfig('DD_TRACE_BAGGAGE_MAX_ITEMS', 64);
        $maxBytes = self::resolveIntConfig('DD_TRACE_BAGGAGE_MAX_BYTES', 8192);
        if ($maxItems <= 0 || $maxBytes <= 0) {
            return;
        }

        $parts = [];
        $totalBytes = 0;
        $itemCount = 0;
        foreach ($baggage->getAll() as $key => $entry) {
            $encoded = \rawurlencode((string) $key) . '=' . \rawurlencode((string) $entry->getValue());
            $segBytes = \strlen($encoded) + ($itemCount > 0 ? 1 : 0);
            if ($itemCount >= $maxItems || ($totalBytes + $segBytes) > $maxBytes) {
                break;
            }
            $parts[] = $encoded;
            $totalBytes += $segBytes;
            $itemCount++;
        }

        if ($parts !== []) {
            $setter->set($carrier, 'baggage', \implode(',', $parts));
        }
    }

    private static function resolveIntConfig(string $envKey, int $default): int
    {
        if (\function_exists('dd_trace_env_config')) {
            $val = \dd_trace_env_config($envKey);
            if (\is_int($val)) {
                return $val;
            }
        }
        return $default;
    }

    /**
     * @param list<string> $defaults
     * @return list<string>
     */
    private static function resolveStyles(string $envKey, array $defaults): array
    {
        if (\function_exists('dd_trace_env_config')) {
            $styles = \dd_trace_env_config($envKey);
            if (\is_array($styles) && $styles !== []) {
                // dd_trace_env_config returns map [style => true] or list of styles
                $list = \array_is_list($styles) ? $styles : \array_keys($styles);
                return \array_values(\array_map(static fn ($s): string => \strtolower((string) $s), $list));
            }
        }
        return $defaults;
    }

    /**
     * Converts a 16-hex-char unsigned 64-bit integer to base-10 decimal string
     * without losing precision on signed 64-bit PHP ints.
     */
    private static function hexToUint64Dec(string $hex16): string
    {
        $hex16 = \ltrim(\strtolower($hex16), '0');
        if ($hex16 === '') {
            return '0';
        }
        if (\strlen($hex16) < 16 || $hex16[0] < '8') {
            return (string) \hexdec($hex16);
        }

        $padded = \str_pad($hex16, 16, '0', \STR_PAD_LEFT);
        $hi = \hexdec(\substr($padded, 0, 8));
        $lo = \hexdec(\substr($padded, 8, 8));

        if (\function_exists('bcadd') && \function_exists('bcmul')) {
            return \bcadd(\bcmul((string) $hi, '4294967296', 0), (string) $lo, 0);
        }

        return self::addDecimal(self::mulDecimal((string) $hi, 4294967296), (string) $lo);
    }

    /**
     * Converts a base-10 unsigned 64-bit integer string to 16 lowercase hex chars.
     */
    private static function uint64DecToHex(string $dec): string
    {
        $dec = \ltrim(\trim($dec), '0');
        if ($dec === '') {
            return '0000000000000000';
        }

        $hex = '';
        $num = $dec;
        while ($num !== '0') {
            $rem = 0;
            $quot = '';
            $len = \strlen($num);
            for ($i = 0; $i < $len; $i++) {
                $cur = $rem * 10 + (int) $num[$i];
                $q = \intdiv($cur, 16);
                $rem = $cur % 16;
                if ($quot !== '' || $q > 0) {
                    $quot .= (string) $q;
                }
            }
            $hex = \dechex($rem) . $hex;
            $num = $quot === '' ? '0' : $quot;
        }

        return \str_pad(\substr($hex, -16), 16, '0', \STR_PAD_LEFT);
    }

    private static function mulDecimal(string $a, int $b): string
    {
        $carry = 0;
        $out = '';
        for ($i = \strlen($a) - 1; $i >= 0; $i--) {
            $prod = ((int) $a[$i]) * $b + $carry;
            $out = ($prod % 10) . $out;
            $carry = \intdiv($prod, 10);
        }
        while ($carry > 0) {
            $out = ($carry % 10) . $out;
            $carry = \intdiv($carry, 10);
        }
        return $out === '' ? '0' : $out;
    }

    private static function addDecimal(string $a, string $b): string
    {
        $i = \strlen($a) - 1;
        $j = \strlen($b) - 1;
        $carry = 0;
        $out = '';
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = $carry
                + ($i >= 0 ? (int) $a[$i--] : 0)
                + ($j >= 0 ? (int) $b[$j--] : 0);
            $out = ($sum % 10) . $out;
            $carry = \intdiv($sum, 10);
        }
        return $out === '' ? '0' : $out;
    }
}
