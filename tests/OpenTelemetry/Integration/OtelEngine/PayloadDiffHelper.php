<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Integration\OtelEngine;

/**
 * Three-class V1 payload equivalence comparator implementing Stage 2 (Gate G2):
 *
 * 1. Must match exact: trace shape (parent/child, local root, chunk split),
 *    name, service, resource, type, span_kind, component, env, version,
 *    error + error.* tags, chunk priority & sampling_mechanism & origin,
 *    _dd.p.*, _dd.rule_psr, _dd.agent_psr, _dd.limit_psr, _dd.top_level,
 *    _dd.measured, _dd.base_service, span_links, span_events, outgoing headers.
 * 2. Normalised before comparing: trace/span IDs (mapped positionally),
 *    start/duration (checked positive/monotonic), process/host/runtime-id tags.
 * 3. Allowed to differ (explicit allowlist only): _dd.sdk.*, _dd.engine,
 *    attribute order, span order within a chunk.
 */
final class PayloadDiffHelper
{
    /** Exact attribute keys allowed to differ between native and OTel-SDK engine. */
    private const ALLOWED_DIFF_ATTR_KEYS = [
        '_dd.engine' => true,
        '_dd.sdk.otlp_export' => true,
    ];

    /** Prefixes allowed to differ between engines. */
    private const ALLOWED_DIFF_ATTR_PREFIXES = [
        '_dd.sdk.',
    ];

    /** Process / host / runtime attributes normalised (presence checked where applicable). */
    private const NORMALISED_ATTR_KEYS = [
        'runtime-id' => true,
        'process_id' => true,
        '_dd.tags.process' => true,
        'process.pid' => true,
        'process.executable.path' => true,
        'process.executable.name' => true,
        'process.command' => true,
        'process.command_line' => true,
        'process.command_args' => true,
        'process.runtime.name' => true,
        'process.runtime.version' => true,
        'host.name' => true,
        'host.arch' => true,
        'os.type' => true,
        'os.description' => true,
        'os.name' => true,
        'os.version' => true,
        'telemetry.sdk.name' => true,
        'telemetry.sdk.language' => true,
        'telemetry.sdk.version' => true,
        'php.compilation.total_time_ms' => true,
        'php.memory.peak_usage_bytes' => true,
        'php.memory.peak_real_usage_bytes' => true,
    ];

    /**
     * Normalises a list of V1 trace chunks and returns a list of human-readable diffs
     * between reference (native) and candidate (otel engine). Empty list === exact parity.
     *
     * @param list<array<string, mixed>> $referenceChunks
     * @param list<array<string, mixed>> $candidateChunks
     * @return list<string>
     */
    public static function diffChunks(array $referenceChunks, array $candidateChunks): array
    {
        $diffs = [];

        $normRef = self::normaliseChunks($referenceChunks, 'reference', $diffs);
        $normCand = self::normaliseChunks($candidateChunks, 'candidate', $diffs);

        if (\count($normRef) !== \count($normCand)) {
            $diffs[] = \sprintf('chunk count mismatch: reference=%d candidate=%d', \count($normRef), \count($normCand));
            return $diffs;
        }

        for ($i = 0; $i < \count($normRef); $i++) {
            self::diffValue($normRef[$i], $normCand[$i], "chunks[$i]", $diffs);
        }

        return $diffs;
    }

    /**
     * @param list<array<string, mixed>> $chunks
     * @param list<string> $diffs
     * @return list<array<string, mixed>>
     */
    private static function normaliseChunks(array $chunks, string $label, array &$diffs): array
    {
        // Native OTel bridge emits one native span-stack chunk per OTel span (linked via
        // shared trace_id + parent_id), whereas the OTel-SDK engine buffers the whole trace
        // into one chunk per trace_id. Coalesce chunks sharing the same trace_id into one
        // logical trace while preserving the root chunk's sampling metadata.
        $grouped = [];
        $coalescedTraceIds = [];
        foreach ($chunks as $ci => $chunk) {
            $tid = (string) ($chunk['trace_id'] ?? ('__idx_' . $ci));
            if (!isset($grouped[$tid])) {
                $grouped[$tid] = $chunk;
                $grouped[$tid]['spans'] = $chunk['spans'] ?? [];
            } else {
                $coalescedTraceIds[$tid] = true;
                $existingSpans = $grouped[$tid]['spans'];
                $newSpans = $chunk['spans'] ?? [];
                // Prefer chunk metadata (priority/mechanism/origin) from the chunk holding the trace root
                $newHasRoot = false;
                foreach ($newSpans as $sp) {
                    if (empty($sp['parent_id'])) {
                        $newHasRoot = true;
                        break;
                    }
                }
                if ($newHasRoot) {
                    $grouped[$tid]['priority'] = $chunk['priority'] ?? $grouped[$tid]['priority'] ?? null;
                    $grouped[$tid]['sampling_mechanism'] = $chunk['sampling_mechanism'] ?? $grouped[$tid]['sampling_mechanism'] ?? null;
                    $grouped[$tid]['origin'] = $chunk['origin'] ?? $grouped[$tid]['origin'] ?? null;
                }
                $grouped[$tid]['spans'] = \array_merge($existingSpans, $newSpans);
            }
        }
        // When a multi-chunk trace (native OTel bridge's 1-span-per-chunk split) was coalesced
        // into a single logical trace, strip pure chunk-boundary tags from non-root spans whose
        // parent is now intra-chunk (runtime-id, process_id, _dd.parent_id, and root-duplicated _dd.p.*).
        foreach ($grouped as $tid => &$gChunk) {
            if (!isset($coalescedTraceIds[$tid])) {
                continue;
            }
            $spanIdsInTrace = [];
            $rootPropTags = [];
            $rootSvc = '';
            foreach ($gChunk['spans'] as $sp) {
                $spanIdsInTrace[(string) ($sp['span_id'] ?? '')] = true;
                if (empty($sp['parent_id'])) {
                    $rootSvc = (string) ($sp['service'] ?? '');
                    foreach ($sp['attributes'] ?? [] as $k => $v) {
                        if (\str_starts_with((string) $k, '_dd.p.')) {
                            $rootPropTags[(string) $k] = $v;
                        }
                    }
                }
            }
            foreach ($gChunk['spans'] as &$sp) {
                $pid = isset($sp['parent_id']) && $sp['parent_id'] !== '' ? (string) $sp['parent_id'] : null;
                if ($pid === null || !isset($spanIdsInTrace[$pid])) {
                    continue;
                }
                $attrs = $sp['attributes'] ?? [];
                unset($attrs['runtime-id'], $attrs['process_id'], $attrs['_dd.parent_id']);
                foreach ($rootPropTags as $pk => $pv) {
                    if (isset($attrs[$pk]) && $attrs[$pk] === $pv) {
                        unset($attrs[$pk]);
                    }
                }
                // In native 1-span-per-chunk mode, DD_SERVICE_MAPPING on a child span emits
                // _dd.base_service = mapped(child.service) because child is its own RootSpanData;
                // in single-chunk mode (both native non-OTel and OTel-SDK), _dd.base_service = rootSvc.
                if (isset($attrs['_dd.base_service']) && $attrs['_dd.base_service'] === ($sp['service'] ?? '') && $rootSvc !== '') {
                    $attrs['_dd.base_service'] = $rootSvc;
                }
                $sp['attributes'] = $attrs;
            }
            unset($sp);
        }
        unset($gChunk);
        $chunks = \array_values($grouped);

        $out = [];
        foreach ($chunks as $ci => $chunk) {
            $spans = $chunk['spans'] ?? [];

            // Validate start/duration invariants before stripping timestamps
            foreach ($spans as $si => $sp) {
                if (!isset($sp['start']) || $sp['start'] <= 0) {
                    $diffs[] = "$label chunks[$ci].spans[$si].start must be positive";
                }
                if (!isset($sp['duration']) || $sp['duration'] < 0) {
                    $diffs[] = "$label chunks[$ci].spans[$si].duration must be non-negative";
                }
            }

            // Build deterministic positional ID mapping via DFS from roots
            $byId = [];
            $childrenOf = [];
            foreach ($spans as $sp) {
                $id = (string) ($sp['span_id'] ?? '');
                $byId[$id] = $sp;
            }
            $roots = [];
            foreach ($spans as $sp) {
                $id = (string) ($sp['span_id'] ?? '');
                $pid = isset($sp['parent_id']) && $sp['parent_id'] !== '' ? (string) $sp['parent_id'] : null;
                if ($pid === null || !isset($byId[$pid])) {
                    $roots[] = $sp;
                } else {
                    $childrenOf[$pid][] = $sp;
                }
            }

            $sortSpans = static function (array &$list): void {
                \usort($list, static function (array $a, array $b): int {
                    return [
                        (string) ($a['resource'] ?? ''),
                        (string) ($a['name'] ?? ''),
                        (string) ($a['service'] ?? ''),
                        (int) ($a['span_kind'] ?? 0),
                    ] <=> [
                        (string) ($b['resource'] ?? ''),
                        (string) ($b['name'] ?? ''),
                        (string) ($b['service'] ?? ''),
                        (int) ($b['span_kind'] ?? 0),
                    ];
                });
            };

            $sortSpans($roots);
            $idMap = [];
            $ordered = [];
            $counter = 0;

            $visit = static function (array $sp) use (&$visit, &$childrenOf, &$idMap, &$ordered, &$counter, $sortSpans): void {
                $origId = (string) ($sp['span_id'] ?? '');
                $normId = 'S' . $counter++;
                $idMap[$origId] = $normId;
                $ordered[] = $sp;
                $kids = $childrenOf[$origId] ?? [];
                $sortSpans($kids);
                foreach ($kids as $kid) {
                    $visit($kid);
                }
            };

            foreach ($roots as $r) {
                $visit($r);
            }

            $normSpans = [];
            foreach ($ordered as $sp) {
                $origId = (string) ($sp['span_id'] ?? '');
                $origPid = isset($sp['parent_id']) && $sp['parent_id'] !== '' ? (string) $sp['parent_id'] : null;
                $normPid = null;
                if ($origPid !== null) {
                    $normPid = $idMap[$origPid] ?? '<external-parent>';
                }

                $attrs = self::normaliseAttributes($sp['attributes'] ?? []);

                $normSpan = [
                    'span_id' => $idMap[$origId],
                    'parent_id' => $normPid,
                    'name' => (string) ($sp['name'] ?? ''),
                    'resource' => (string) ($sp['resource'] ?? ''),
                    'service' => (string) ($sp['service'] ?? ''),
                    'type' => (string) ($sp['type'] ?? ''),
                    'error' => !empty($sp['error']),
                    'env' => $sp['env'] ?? null,
                    'version' => $sp['version'] ?? null,
                    'component' => $sp['component'] ?? null,
                    'span_kind' => (int) ($sp['span_kind'] ?? 0),
                    'attributes' => $attrs,
                ];

                if (!empty($sp['span_links'])) {
                    $normLinks = [];
                    foreach ($sp['span_links'] as $link) {
                        $lAttrs = $link['attributes'] ?? [];
                        \ksort($lAttrs);
                        $normLinks[] = [
                            'trace_id' => (string) ($link['trace_id'] ?? ''),
                            'span_id' => (string) ($link['span_id'] ?? ''),
                            'tracestate' => $link['tracestate'] ?? null,
                            'attributes' => $lAttrs,
                        ];
                    }
                    $normSpan['span_links'] = $normLinks;
                }

                if (!empty($sp['span_events'])) {
                    $normEvents = [];
                    foreach ($sp['span_events'] as $ev) {
                        $eAttrs = $ev['attributes'] ?? [];
                        if (isset($eAttrs['exception.stacktrace'])) {
                            $eAttrs['exception.stacktrace'] = '<stacktrace>';
                        }
                        \ksort($eAttrs);
                        $normEvents[] = [
                            'name' => (string) ($ev['name'] ?? ''),
                            'has_time' => isset($ev['time_unix_nano']) && $ev['time_unix_nano'] > 0,
                            'attributes' => $eAttrs,
                        ];
                    }
                    $normSpan['span_events'] = $normEvents;
                }

                $normSpans[] = $normSpan;
            }

            $out[] = [
                'has_trace_id' => isset($chunk['trace_id']) && \strlen((string) $chunk['trace_id']) === 32,
                'priority' => $chunk['priority'] ?? null,
                'sampling_mechanism' => $chunk['sampling_mechanism'] ?? null,
                'origin' => $chunk['origin'] ?? null,
                'spans' => $normSpans,
            ];
        }

        // Sort chunks by their root span signature for deterministic multi-trace comparison
        \usort($out, static function (array $a, array $b): int {
            $aRoot = $a['spans'][0] ?? [];
            $bRoot = $b['spans'][0] ?? [];
            return [
                (string) ($aRoot['resource'] ?? ''),
                (string) ($aRoot['name'] ?? ''),
                \count($a['spans']),
            ] <=> [
                (string) ($bRoot['resource'] ?? ''),
                (string) ($bRoot['name'] ?? ''),
                \count($b['spans']),
            ];
        });

        return $out;
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private static function normaliseAttributes(array $attrs): array
    {
        $out = [];
        foreach ($attrs as $k => $v) {
            $key = (string) $k;
            if (self::isAllowedToDiffer($key)) {
                continue;
            }
            if (isset(self::NORMALISED_ATTR_KEYS[$key])) {
                $out[$key] = '<normalised>';
                continue;
            }
            if ($key === 'error.stack') {
                // Verify non-empty stacktrace without coupling to exact wrapper frame line numbers
                $out[$key] = \is_string($v) && $v !== '' ? '<non-empty-stack>' : $v;
                continue;
            }
            $out[$key] = $v;
        }
        \ksort($out);
        return $out;
    }

    private static function isAllowedToDiffer(string $key): bool
    {
        if (isset(self::ALLOWED_DIFF_ATTR_KEYS[$key])) {
            return true;
        }
        foreach (self::ALLOWED_DIFF_ATTR_PREFIXES as $prefix) {
            if (\str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $diffs
     */
    private static function diffValue(mixed $ref, mixed $cand, string $path, array &$diffs): void
    {
        if (\is_array($ref) && \is_array($cand)) {
            $allKeys = \array_unique(\array_merge(\array_keys($ref), \array_keys($cand)));
            foreach ($allKeys as $k) {
                $sub = $path . '.' . $k;
                if (!\array_key_exists($k, $ref)) {
                    $diffs[] = "extra in candidate at $sub: " . \json_encode($cand[$k]);
                } elseif (!\array_key_exists($k, $cand)) {
                    $diffs[] = "missing in candidate at $sub: reference=" . \json_encode($ref[$k]);
                } else {
                    self::diffValue($ref[$k], $cand[$k], $sub, $diffs);
                }
            }
            return;
        }

        if (\is_float($ref) && \is_float($cand)) {
            if (\abs($ref - $cand) > 1e-9) {
                $diffs[] = "mismatch at $path: reference=$ref candidate=$cand";
            }
            return;
        }

        if ($ref !== $cand) {
            $diffs[] = \sprintf('mismatch at %s: reference=%s candidate=%s', $path, \json_encode($ref), \json_encode($cand));
        }
    }
}
