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
 * Reads/triggers lazy sampling decisions from TraceRegistry at injection time
 * (at most one native call per trace).
 */
final class DatadogPropagator implements TextMapPropagatorInterface
{
    public const HEADER_DD_TRACE_ID = 'x-datadog-trace-id';
    public const HEADER_DD_PARENT_ID = 'x-datadog-parent-id';
    public const HEADER_DD_SAMPLING_PRIORITY = 'x-datadog-sampling-priority';
    public const HEADER_DD_ORIGIN = 'x-datadog-origin';
    public const HEADER_DD_TAGS = 'x-datadog-tags';

    private static ?ContextKeyInterface $propagatedPriorityKey = null;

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
            } elseif ($style === 'b3' || $style === 'b3 single header') {
                $fields[] = 'b3';
            } elseif ($style === 'b3multi') {
                $fields[] = 'x-b3-traceid';
                $fields[] = 'x-b3-spanid';
                $fields[] = 'x-b3-sampled';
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

        foreach ($this->injectStyles as $style) {
            if ($style === 'datadog') {
                $lowTraceIdHex = \substr($traceId, 16, 16);
                $highTraceIdHex = \substr($traceId, 0, 16);
                $setter->set($carrier, self::HEADER_DD_TRACE_ID, self::hexToUint64Dec($lowTraceIdHex));
                $setter->set($carrier, self::HEADER_DD_PARENT_ID, self::hexToUint64Dec($spanId));
                $setter->set($carrier, self::HEADER_DD_SAMPLING_PRIORITY, (string) $priority);

                $tags = [];
                if ($highTraceIdHex !== '0000000000000000') {
                    $tags[] = '_dd.p.tid=' . $highTraceIdHex;
                }
                if (isset($decision['decision_maker']) && \is_string($decision['decision_maker']) && $decision['decision_maker'] !== '') {
                    $tags[] = '_dd.p.dm=' . $decision['decision_maker'];
                }
                if ($tags !== []) {
                    $setter->set($carrier, self::HEADER_DD_TAGS, \implode(',', $tags));
                }
            } elseif ($style === 'tracecontext') {
                $traceFlags = $sampled ? TraceFlags::SAMPLED : TraceFlags::DEFAULT;
                $ts = $spanContext->getTraceState() ?? new TraceState();
                $ddEntries = ['s:' . $priority];
                if (isset($decision['decision_maker']) && \is_string($decision['decision_maker']) && $decision['decision_maker'] !== '') {
                    $ddEntries[] = 't.dm:' . $decision['decision_maker'];
                }
                $ts = $ts->with('dd', \implode(';', $ddEntries));

                $injectedSpanContext = SpanContext::create($traceId, $spanId, $traceFlags, $ts);
                $injectedContext = $context->withContextValue(Span::wrap($injectedSpanContext));
                $this->w3cPropagator->inject($carrier, $setter, $injectedContext);
            } elseif ($style === 'baggage') {
                if (!Baggage::fromContext($context)->isEmpty()) {
                    $this->baggagePropagator->inject($carrier, $setter, $context);
                }
            } elseif ($style === 'b3' || $style === 'b3 single header') {
                $setter->set($carrier, 'b3', $traceId . '-' . $spanId . '-' . ($sampled ? '1' : '0'));
            } elseif ($style === 'b3multi') {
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

        $extractedSpanContext = null;
        $extractedPriority = null;

        foreach ($this->extractStyles as $style) {
            if ($style === 'baggage') {
                $context = $this->baggagePropagator->extract($carrier, $getter, $context);
                continue;
            }

            if ($extractedSpanContext !== null) {
                continue;
            }

            if ($style === 'datadog') {
                $ddTraceId = $getter->get($carrier, self::HEADER_DD_TRACE_ID);
                $ddParentId = $getter->get($carrier, self::HEADER_DD_PARENT_ID);
                if (\is_string($ddTraceId) && $ddTraceId !== '' && \is_string($ddParentId) && $ddParentId !== '') {
                    $lowHex = self::uint64DecToHex($ddTraceId);
                    $parentHex = self::uint64DecToHex($ddParentId);
                    $highHex = '0000000000000000';

                    $ddTags = $getter->get($carrier, self::HEADER_DD_TAGS);
                    if (\is_string($ddTags) && \preg_match('/(?:^|,)_dd\.p\.tid=([0-9a-fA-F]{16})(?:,|$)/', $ddTags, $m)) {
                        $highHex = \strtolower($m[1]);
                    }

                    $prioHeader = $getter->get($carrier, self::HEADER_DD_SAMPLING_PRIORITY);
                    if (\is_string($prioHeader) && \is_numeric($prioHeader)) {
                        $extractedPriority = (int) $prioHeader;
                    }

                    $flags = ($extractedPriority !== null && $extractedPriority > 0)
                        ? TraceFlags::SAMPLED
                        : TraceFlags::DEFAULT;

                    $extractedSpanContext = SpanContext::createFromRemoteParent($highHex . $lowHex, $parentHex, $flags);
                }
            } elseif ($style === 'tracecontext') {
                $w3cContext = $this->w3cPropagator->extract($carrier, $getter, $context);
                $sc = Span::fromContext($w3cContext)->getContext();
                if ($sc->isValid()) {
                    $extractedSpanContext = $sc;
                    $ddState = $sc->getTraceState()?->get('dd');
                    if (\is_string($ddState) && \preg_match('/(?:^|;)s:(-?\d+)(?:;|$)/', $ddState, $m)) {
                        $extractedPriority = (int) $m[1];
                    } else {
                        $extractedPriority = $sc->isSampled() ? 1 : 0;
                    }
                }
            } elseif ($style === 'b3' || $style === 'b3 single header') {
                $b3 = $getter->get($carrier, 'b3');
                if (\is_string($b3) && \preg_match('/^([0-9a-fA-F]{16,32})-([0-9a-fA-F]{16})(?:-([01d]))?/', $b3, $m)) {
                    $traceHex = \str_pad(\strtolower($m[1]), 32, '0', \STR_PAD_LEFT);
                    $spanHex = \strtolower($m[2]);
                    $sampledFlag = $m[3] ?? null;
                    if ($sampledFlag === '1' || $sampledFlag === 'd') {
                        $extractedPriority = 1;
                    } elseif ($sampledFlag === '0') {
                        $extractedPriority = 0;
                    }
                    $flags = ($extractedPriority !== null && $extractedPriority > 0) ? TraceFlags::SAMPLED : TraceFlags::DEFAULT;
                    $extractedSpanContext = SpanContext::createFromRemoteParent($traceHex, $spanHex, $flags);
                }
            } elseif ($style === 'b3multi') {
                $b3Trace = $getter->get($carrier, 'x-b3-traceid');
                $b3Span = $getter->get($carrier, 'x-b3-spanid');
                if (\is_string($b3Trace) && \is_string($b3Span) && $b3Trace !== '' && $b3Span !== '') {
                    $traceHex = \str_pad(\strtolower($b3Trace), 32, '0', \STR_PAD_LEFT);
                    $spanHex = \str_pad(\strtolower($b3Span), 16, '0', \STR_PAD_LEFT);
                    $b3Sampled = $getter->get($carrier, 'x-b3-sampled');
                    if ($b3Sampled === '1') {
                        $extractedPriority = 1;
                    } elseif ($b3Sampled === '0') {
                        $extractedPriority = 0;
                    }
                    $flags = ($extractedPriority !== null && $extractedPriority > 0) ? TraceFlags::SAMPLED : TraceFlags::DEFAULT;
                    $extractedSpanContext = SpanContext::createFromRemoteParent($traceHex, $spanHex, $flags);
                }
            }
        }

        if ($extractedSpanContext !== null) {
            $context = $context->withContextValue(Span::wrap($extractedSpanContext));
            if ($extractedPriority !== null) {
                $context = $context->with(self::propagatedPriorityKey(), $extractedPriority);
            }
        }

        return $context;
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
                return \array_values(\array_map('strtolower', $styles));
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

        // High bit set (>= 2^63): split into high 32 and low 32 bits
        $padded = \str_pad($hex16, 16, '0', \STR_PAD_LEFT);
        $hi = \hexdec(\substr($padded, 0, 8));
        $lo = \hexdec(\substr($padded, 8, 8));

        // 2^32 = 4294967296
        if (\function_exists('bcadd') && \function_exists('bcmul')) {
            return \bcadd(\bcmul((string) $hi, '4294967296', 0), (string) $lo, 0);
        }

        // Pure-PHP decimal addition: hi * 4294967296 + lo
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
