<?php

namespace DDTrace\VirtualPatches;

/**
 * Three-valued evaluation of a patch's `applies_when` tree (PATCH_MODEL.md,
 * "Gate" and "Code markers under lazy loading"). Pure and stateless.
 *
 * Results: true (active), false (drop the patch), null (undecided: keep the
 * targets hooked, patch pending). all_of is false if any child is false,
 * any_of is true if any child is true, otherwise undecided if any child is.
 * Evaluation short-circuits.
 *
 * Markers are objects `{ "<kind>": spec, "evaluation": E }`; E is
 *  - after_packages (default; class_*, function_*, constant, global): decided
 *    when evaluated, against the Env at that moment. class_exists/class_missing
 *    with no side-effect-free lookup is undecided and recorded in `no_lookup`;
 *  - class_load (fixed for method_*, source_contains): undecided while the
 *    class is not loaded; evaluated in every phase;
 *  - probe_hit_anchor (presence markers only: constant {name} defined,
 *    function_exists, class_exists = currently loaded): an anchor;
 *  - after_anchor: needs at least one anchor (else validate()/evaluate()
 *    report `needs_anchor`, and the prototype engine evaluates it with
 *    phase 'anchor' at the first in-request hit).
 * `anchor:` markers and `when:` keys are not part of the bundle format (make_bundle.py
 * converts them) and are rejected.
 *
 * API
 *   Gate::evaluate($appliesWhen, Env $env, array $opts = [])
 *     opts['phase'] = 'packages' (default): everything except anchors and
 *        after_anchor markers (those are null).
 *     opts['phase'] = 'anchor': opts['anchor_state'] = map id=>true (or list
 *        of ids) of anchors already true; the others are looked up in $env.
 *        When all anchors hold, after_anchor markers are evaluated too and
 *        the final result is returned; otherwise result is null (unless
 *        short-circuit rules decide it) and `pending` lists the unsatisfied
 *        anchors. A patch without anchors is treated as satisfied.
 *     returns array(result, unsupported, pending, trace, reasons (source_unreadable),
 *        anchors [{id,kind,name}], anchors_satisfied (bool), anchor_results (id=>bool,
 *        phase 'anchor' only), needs_anchor (bool), no_lookup (list)).
 *     Unsupported elements: result false with `unsupported` filled.
 *   Gate::collectAnchors($appliesWhen)  list of {id,kind,name}
 *   Gate::validate($appliesWhen)        array(unsupported => [..], needs_anchor => bool)
 *
 * Plain PHP 7.0+ code.
 */
final class Gate
{
    private static $LEAVES = array('deps', 'php_version', 'php_sapi', 'php_extension', 'php_ini');
    private static $MARKERS = array(
        'class_exists', 'class_missing', 'method_exists', 'method_missing',
        'function_exists', 'function_missing', 'constant', 'global', 'source_contains',
    );
    private static $CMP = array('lt' => '<', 'le' => '<=', 'gt' => '>', 'ge' => '>=', 'eq' => '=');

    /**
     * @param array $appliesWhen
     * @param Env   $env
     * @param array $opts
     * @return array keys: result (true|false|null), unsupported, pending, trace, reasons,
     *               anchors, anchors_satisfied, anchor_results (id=>bool), needs_anchor, no_lookup
     */
    public static function evaluate(array $appliesWhen, Env $env, array $opts = array())
    {
        $phase = isset($opts['phase']) ? $opts['phase'] : 'packages';
        $ctx = array(
            'env' => $env,
            'phase' => $phase,
            'anchors_ok' => false,
            'unsupported' => array(),
            'pending' => array(),
            'trace' => array(),
            'reasons' => array(),
            'no_lookup' => array(),
            'anchors' => array(),
            'anchor_results' => array(),
            'needs_anchor' => false,
        );
        if ($phase !== 'packages' && $phase !== 'anchor') {
            $ctx['unsupported'][] = "opts.phase: unknown phase '$phase'";
        }
        $info = self::inspect($appliesWhen);
        $ctx['unsupported'] = array_merge($ctx['unsupported'], $info['unsupported']);
        $ctx['anchors'] = $info['anchors'];
        $ctx['needs_anchor'] = $info['needs_anchor'];
        if ($ctx['unsupported']) {
            $ctx['trace'][] = 'rejected: unsupported elements';
            return self::finish(false, $ctx);
        }
        if ($phase === 'anchor') {
            $state = isset($opts['anchor_state']) && is_array($opts['anchor_state']) ? $opts['anchor_state'] : array();
            $ok = true;
            foreach ($info['anchors'] as $a) {
                $already = isset($state[$a['id']]) ? $state[$a['id']] === true : in_array($a['id'], $state, true);
                $sat = $already || self::anchorDefined($a, $env);
                $ctx['anchor_results'][$a['id']] = $sat;
                if (!$sat) {
                    $ok = false;
                    $ctx['pending'][] = $a['id'] . ": anchor {$a['kind']} {$a['name']} not defined yet";
                }
            }
            $ctx['anchors_ok'] = $ok;
        }
        $r = self::node($appliesWhen, 'applies_when', false, $ctx);
        return self::finish($r === 'skip' ? true : $r, $ctx);
    }

    /**
     * Anchor markers (evaluation: probe_hit_anchor) of a patch, as a list of
     * array('id'=>..,'kind'=>'constant'|'function'|'class','name'=>..).
     *
     * @param array $appliesWhen
     * @return array
     */
    public static function collectAnchors(array $appliesWhen)
    {
        $info = self::inspect($appliesWhen);
        return $info['anchors'];
    }

    /**
     * Structural validation without an Env.
     *
     * @param array $appliesWhen
     * @return array array('unsupported' => list of "where: what", 'needs_anchor' => bool)
     */
    public static function validate(array $appliesWhen)
    {
        $info = self::inspect($appliesWhen);
        return array('unsupported' => $info['unsupported'], 'needs_anchor' => $info['needs_anchor']);
    }

    private static function inspect(array $appliesWhen)
    {
        $info = array('unsupported' => array(), 'anchors' => array(), 'after_anchor' => 0, 'needs_anchor' => false);
        if (!$appliesWhen) {
            $info['unsupported'][] = 'applies_when: empty';
        }
        self::validateNode($appliesWhen, 'applies_when', false, $info);
        $info['needs_anchor'] = $info['after_anchor'] > 0 && !$info['anchors'];
        return $info;
    }

    // ----- result ---------------------------------------------------------

    private static function finish($result, array $ctx)
    {
        return array(
            'result' => $result,
            'unsupported' => $ctx['unsupported'],
            'pending' => $ctx['pending'],
            'trace' => $ctx['trace'],
            'reasons' => $ctx['reasons'],
            'anchors' => $ctx['anchors'],
            'anchors_satisfied' => !$ctx['anchors'] || ($ctx['phase'] === 'anchor' && $ctx['anchors_ok']),
            'anchor_results' => $ctx['anchor_results'],
            'needs_anchor' => $ctx['needs_anchor'],
            'no_lookup' => $ctx['no_lookup'],
        );
    }

    private static function anchorDefined(array $anchor, Env $env)
    {
        switch ($anchor['kind']) {
            case 'constant':
                $c = $env->constantValue($anchor['name']);
                return $c[0];
            case 'function':
                return $env->functionExists($anchor['name']);
            default:
                return $env->classLoaded($anchor['name']);
        }
    }

    // ----- validation -----------------------------------------------------

    private static function isList(array $a)
    {
        return $a === array() || array_keys($a) === range(0, count($a) - 1);
    }

    private static function validateNode($node, $where, $inMarkers, array &$info)
    {
        if (!is_array($node) || self::isList($node)) {
            $info['unsupported'][] = "$where: expected a mapping";
            return;
        }
        $kinds = 0;
        foreach ($node as $key => $value) {
            $at = "$where.$key";
            if ($key === 'all_of' || $key === 'any_of') {
                if (!is_array($value) || !self::isList($value)) {
                    $info['unsupported'][] = "$at: expected a list";
                    continue;
                }
                foreach ($value as $i => $child) {
                    self::validateNode($child, $at . "[$i]", $inMarkers, $info);
                }
            } elseif ($key === 'markers') {
                if (!is_array($value) || !self::isList($value)) {
                    $info['unsupported'][] = "$at: expected a list";
                    continue;
                }
                foreach ($value as $i => $child) {
                    self::validateNode($child, $at . "[$i]", true, $info);
                }
            } elseif (!$inMarkers && in_array($key, self::$LEAVES, true)) {
                self::validateLeaf($key, $value, $at, $info);
            } elseif ($inMarkers && $key === 'evaluation') {
                continue; // checked below, together with the kinds
            } elseif ($inMarkers && in_array($key, self::$MARKERS, true)) {
                $kinds++;
                $eval = isset($node['evaluation']) ? $node['evaluation'] : null;
                self::validateMarker($key, $value, $at, $eval, $info);
            } else {
                $info['unsupported'][] = "$at: unknown " . ($inMarkers ? 'marker' : 'leaf') . " '$key'";
            }
        }
        if ($inMarkers && array_key_exists('evaluation', $node) && $kinds === 0) {
            $info['unsupported'][] = "$where.evaluation: no marker to apply it to";
        }
    }

    private static function validateLeaf($key, $value, $at, array &$info)
    {
        $bad = &$info['unsupported'];
        switch ($key) {
            case 'php_version':
                self::checkRange($value, $at, $bad);
                return;
            case 'php_sapi':
                $list = is_string($value) ? array($value) : $value;
                if (!is_array($list) || !$list) {
                    $bad[] = "$at: expected a string or non-empty list of strings";
                    return;
                }
                foreach ($list as $s) {
                    if (!is_string($s)) {
                        $bad[] = "$at: expected strings";
                    }
                }
                return;
        }
        // deps, php_extension, php_ini: non-empty maps
        if (!is_array($value) || !$value || self::isList($value)) {
            $bad[] = "$at: expected a non-empty mapping";
            return;
        }
        foreach ($value as $name => $v) {
            $name = (string) $name;
            if ($key === 'php_ini') {
                if (!is_scalar($v)) {
                    $bad[] = "$at.$name: expected a scalar";
                }
            } elseif ($key === 'php_extension' && ($v === 'present' || $v === 'absent')) {
                continue;
            } else {
                self::checkRange($v, "$at.$name", $bad);
            }
        }
    }

    private static function checkRange($range, $at, array &$bad)
    {
        try {
            Range::parse($range);
        } catch (\InvalidArgumentException $e) {
            $bad[] = "$at: " . $e->getMessage();
        }
    }

    private static function validateMarker($key, $value, $at, $eval, array &$info)
    {
        $bad = &$info['unsupported'];
        $codeMarker = $key === 'method_exists' || $key === 'method_missing' || $key === 'source_contains';
        if ($eval === null) {
            $eval = $codeMarker ? 'class_load' : 'after_packages';
        }
        $allowed = $codeMarker ? array('class_load') : array('after_packages', 'probe_hit_anchor', 'after_anchor');
        if (!is_string($eval) || !in_array($eval, $allowed, true)) {
            $bad[] = "$at: evaluation " . (is_string($eval) ? "'$eval'" : '(non-string)') . ' not allowed for ' . $key . ' (allowed: ' . implode(', ', $allowed) . ')';
            return;
        }
        $anchorKind = null;
        switch ($key) {
            case 'class_exists':
            case 'class_missing':
            case 'function_exists':
            case 'function_missing':
                if (!is_string($value) || trim($value, '\\ ') === '') {
                    $bad[] = "$at: expected a name";
                    return;
                }
                if ($key === 'class_exists') {
                    $anchorKind = 'class';
                } elseif ($key === 'function_exists') {
                    $anchorKind = 'function';
                }
                break;
            case 'method_exists':
            case 'method_missing':
                if (!is_string($value) || !preg_match('/^\\\\?[^:\s]+::[^:\s]+$/', $value)) {
                    $bad[] = "$at: expected 'Class::method'";
                }
                return;
            case 'constant':
            case 'global':
                $nameKey = $key === 'constant' ? 'name' : 'path';
                if (!is_array($value) || !isset($value[$nameKey]) || !is_string($value[$nameKey]) || $value[$nameKey] === '') {
                    $bad[] = "$at: expected a mapping with '$nameKey'";
                    return;
                }
                $cmps = 0;
                foreach ($value as $k => $v) {
                    if ($k === $nameKey) {
                        continue;
                    }
                    if ($k === 'defined') {
                        if (!is_bool($v)) {
                            $bad[] = "$at.defined: expected bool";
                        }
                    } elseif (isset(self::$CMP[$k]) && is_scalar($v)) {
                        $cmps++;
                    } else {
                        $bad[] = "$at.$k: unknown key";
                    }
                }
                if ($cmps > 1) {
                    $bad[] = "$at: at most one of lt, le, gt, ge, eq";
                }
                if ($key === 'constant' && $cmps === 0 && (!isset($value['defined']) || $value['defined'] === true)) {
                    $anchorKind = 'constant';
                }
                $value = $key === 'constant' ? $value['name'] : $value['path'];
                break;
            case 'source_contains':
                if (!is_array($value) || !isset($value['symbol'], $value['text'])
                    || !is_string($value['symbol']) || !is_string($value['text']) || $value['symbol'] === ''
                ) {
                    $bad[] = "$at: expected a mapping with symbol and text";
                    return;
                }
                foreach ($value as $k => $v) {
                    if ($k === 'negate') {
                        if (!is_bool($v)) {
                            $bad[] = "$at.negate: expected bool";
                        }
                    } elseif ($k !== 'symbol' && $k !== 'text') {
                        $bad[] = "$at.$k: unknown key";
                    }
                }
                return;
        }
        if ($eval === 'probe_hit_anchor') {
            if ($anchorKind === null) {
                $bad[] = "$at: probe_hit_anchor needs a presence marker (constant defined, function_exists, class_exists)";
            } else {
                $info['anchors'][] = array('id' => $at, 'kind' => $anchorKind, 'name' => ltrim($value, '\\'));
            }
        } elseif ($eval === 'after_anchor') {
            $info['after_anchor']++;
        }
    }

    // ----- evaluation -----------------------------------------------------

    /** @return bool|null|string true/false/null, or 'skip' (anchor: no value of its own) */
    private static function node(array $node, $where, $inMarkers, array &$ctx)
    {
        $undecided = false;
        foreach ($node as $key => $value) {
            $at = "$where.$key";
            if ($key === 'all_of' || $key === 'any_of') {
                $r = self::combine($key === 'all_of', $value, $at, $inMarkers, $ctx);
            } elseif ($key === 'markers') {
                $r = self::combine(true, $value, $at, true, $ctx);
            } elseif ($inMarkers) {
                if ($key === 'evaluation') {
                    continue;
                }
                $r = self::marker($key, $value, $at, isset($node['evaluation']) ? $node['evaluation'] : null, $ctx);
            } else {
                $r = self::leaf($key, $value, $at, $ctx);
            }
            if ($r === false) {
                return false;
            }
            if ($r === null) {
                $undecided = true;
            }
        }
        return $undecided ? null : true;
    }

    private static function combine($all, array $children, $at, $inMarkers, array &$ctx)
    {
        $undecided = false;
        $seen = 0;
        foreach ($children as $i => $child) {
            $r = self::node($child, $at . "[$i]", $inMarkers, $ctx);
            if ($r === 'skip') {
                continue;
            }
            $seen++;
            if ($all && $r === false) {
                return false;
            }
            if (!$all && $r === true) {
                return true;
            }
            if ($r === null) {
                $undecided = true;
            }
        }
        if ($undecided) {
            return null;
        }
        return $all ? true : ($seen === 0 && $children ? true : false);
    }

    private static function leaf($key, $value, $at, array &$ctx)
    {
        $env = $ctx['env'];
        switch ($key) {
            case 'php_version':
                return self::done($ctx, $at, Range::satisfies($env->phpVersion(), $value), "php_version {$env->phpVersion()} in '$value'");
            case 'php_sapi':
                $list = is_string($value) ? array($value) : $value;
                return self::done($ctx, $at, in_array($env->sapi(), $list, true), 'php_sapi ' . $env->sapi() . ' in [' . implode(',', $list) . ']');
            case 'deps':
                foreach ($value as $pkg => $range) {
                    $v = $env->depVersion((string) $pkg);
                    $ok = $v !== null && Range::satisfies($v, $range);
                    $r = self::done($ctx, "$at.$pkg", $ok, "deps $pkg " . ($v === null ? '(not installed)' : $v) . " in '$range'");
                    if ($r === false) {
                        return false;
                    }
                }
                return true;
            case 'php_extension':
                foreach ($value as $ext => $want) {
                    $v = $env->extensionVersion((string) $ext);
                    if ($want === 'present') {
                        $ok = $v !== null;
                    } elseif ($want === 'absent') {
                        $ok = $v === null;
                    } else {
                        $ok = $v !== null && Range::satisfies($v, $want);
                    }
                    $r = self::done($ctx, "$at.$ext", $ok, "php_extension $ext " . ($v === null ? 'absent' : $v) . " wants '$want'");
                    if ($r === false) {
                        return false;
                    }
                }
                return true;
            case 'php_ini':
                foreach ($value as $name => $want) {
                    $v = $env->iniValue((string) $name);
                    $want = is_bool($want) ? ($want ? '1' : '') : (string) $want;
                    $r = self::done($ctx, "$at.$name", $v !== null && $v === $want, "php_ini $name = " . ($v === null ? '(unset)' : "'$v'") . " wants '$want'");
                    if ($r === false) {
                        return false;
                    }
                }
                return true;
        }
        return self::unsupportedNow($ctx, $at, $key);
    }

    private static function marker($key, $value, $at, $eval, array &$ctx)
    {
        $env = $ctx['env'];
        if ($eval === 'probe_hit_anchor') {
            if ($ctx['phase'] === 'anchor' && !empty($ctx['anchor_results'][$at])) {
                return self::done($ctx, $at, true, "$key anchor defined right now");
            }
            return self::tri($ctx, $at, null, "$key anchor", $ctx['phase'] === 'anchor' ? 'anchor not defined yet' : 'anchors are checked at probe hits');
        }
        if ($eval === 'after_anchor' && !$ctx['anchors_ok'] && $ctx['anchors']) {
            return self::tri($ctx, $at, null, "$key", 'waiting for anchors');
        }
        if ($eval === 'after_anchor' && $ctx['phase'] !== 'anchor') {
            return self::tri($ctx, $at, null, "$key", 'evaluated at the first in-request hit');
        }
        switch ($key) {
            case 'class_exists':
            case 'class_missing':
                $f = $env->classFindable($value);
                if ($f === null && $eval === 'after_anchor') {
                    $f = $env->classLoaded($value); // the author chose to decide by what is loaded then
                }
                if ($f === null) {
                    $ctx['no_lookup'][] = "$at: $value";
                }
                return self::tri($ctx, $at, $f === null ? null : ($key === 'class_exists' ? $f : !$f), "$key $value", 'no_lookup: no side-effect-free class lookup (use evaluation: after_anchor)');
            case 'method_exists':
            case 'method_missing':
                $pos = strrpos($value, '::');
                $m = $env->methodExists(substr($value, 0, $pos), substr($value, $pos + 2));
                return self::tri($ctx, $at, $m === null ? null : ($key === 'method_exists' ? $m : !$m), "$key $value", 'class not loaded');
            case 'function_exists':
            case 'function_missing':
                $e = $env->functionExists($value);
                return self::tri($ctx, $at, $key === 'function_exists' ? $e : !$e, "$key $value", '');
            case 'constant':
            case 'global':
                return self::valueMarker($key, $value, $at, $ctx);
            case 'source_contains':
                $s = $env->sourceOf($value['symbol']);
                $negate = !empty($value['negate']);
                if ($s['status'] === 'undecided') {
                    return self::tri($ctx, $at, null, "source_contains {$value['symbol']}", 'symbol not loaded');
                }
                if ($s['status'] === 'unreadable') {
                    $ctx['reasons'][] = "source_unreadable: {$value['symbol']} ({$s['why']})";
                    return self::done($ctx, $at, false, "source_contains {$value['symbol']}: source_unreadable ({$s['why']})");
                }
                $has = strpos($s['text'], $value['text']) !== false;
                return self::done($ctx, $at, $negate ? !$has : $has, "source_contains {$value['symbol']} " . ($negate ? 'negated ' : '') . ($has ? 'found' : 'not found'));
        }
        return self::unsupportedNow($ctx, $at, $key);
    }

    private static function valueMarker($key, array $spec, $at, array &$ctx)
    {
        $env = $ctx['env'];
        $name = $key === 'constant' ? $spec['name'] : $spec['path'];
        $d = $key === 'constant' ? $env->constantValue($name) : $env->globalValue($name);
        $defined = $d[0];
        $want = isset($spec['defined']) ? $spec['defined'] : true;
        $ok = $defined === $want;
        $desc = "$key $name " . ($defined ? 'defined' : 'undefined');
        foreach (self::$CMP as $k => $op) {
            if (array_key_exists($k, $spec)) {
                if ($defined) {
                    $ok = $ok && self::compareValue($d[1], $op, $spec[$k]);
                } else {
                    $ok = false;
                }
                $desc .= " $op " . (string) $spec[$k];
            }
        }
        return self::done($ctx, $at, $ok, $desc);
    }

    private static function compareValue($actual, $op, $expected)
    {
        if (is_bool($actual)) {
            $actual = $actual ? '1' : '';
        }
        if (!is_scalar($actual)) {
            return false;
        }
        if (is_bool($expected)) {
            $expected = $expected ? '1' : '';
        }
        if (Range::looksLikeVersion($actual) && Range::looksLikeVersion($expected)) {
            return Range::compare(Range::normalize($actual), $op, Range::normalize($expected));
        }
        $c = strcmp((string) $actual, (string) $expected);
        switch ($op) {
            case '<':
                return $c < 0;
            case '<=':
                return $c <= 0;
            case '>':
                return $c > 0;
            case '>=':
                return $c >= 0;
            default:
                return $c === 0;
        }
    }

    private static function done(array &$ctx, $at, $result, $desc)
    {
        $ctx['trace'][] = "$at: $desc => " . ($result ? 'true' : 'false');
        return (bool) $result;
    }

    private static function tri(array &$ctx, $at, $result, $desc, $why)
    {
        if ($result === null) {
            $ctx['trace'][] = "$at: $desc => undecided ($why)";
            $ctx['pending'][] = "$at: $desc: $why";
            return null;
        }
        return self::done($ctx, $at, $result, $desc);
    }

    private static function unsupportedNow(array &$ctx, $at, $key)
    {
        $ctx['unsupported'][] = "$at: unknown '$key'";
        return false;
    }
}
