<?php

namespace DDTrace\VirtualPatches;

/**
 * Report records (DESIGN.md "Report record"): built at the end of the
 * request from each patch's report slot and action log, written to the JSONL
 * file DD_VIRTUAL_PATCHES_REPORT_FILE and set as root span tag
 * `_dd.vp.<patch-id>`.
 */
final class Report
{
    const MAX_STRING = 1024;
    const MAX_ITEMS = 32;
    const MAX_DEPTH = 3;
    const MAX_ACTIONS = 20;

    /**
     * Details: scalars or arrays of scalars, size-capped. Objects become
     * their class name.
     *
     * @param mixed $v
     * @param int   $depth
     * @return mixed
     */
    public static function sanitize($v, $depth = 0)
    {
        if (is_array($v)) {
            if ($depth >= self::MAX_DEPTH) {
                return '[array]';
            }
            $out = array();
            $n = 0;
            foreach ($v as $k => $item) {
                if (++$n > self::MAX_ITEMS) {
                    $out['_truncated'] = true;
                    break;
                }
                $out[$k] = self::sanitize($item, $depth + 1);
            }
            return $out;
        }
        if (is_string($v)) {
            return strlen($v) > self::MAX_STRING ? substr($v, 0, self::MAX_STRING) . '...' : $v;
        }
        if (is_object($v)) {
            return '[object ' . get_class($v) . ']';
        }
        if (is_resource($v)) {
            return '[resource]';
        }
        if (is_float($v) && (is_nan($v) || is_infinite($v))) {
            return (string) $v;
        }
        return $v;
    }

    /**
     * Outcome from the patch's actions in this request.
     *
     * @param array  $actions action log entries of the patch
     * @param string $mode
     * @return string detected|would_block|would_modify|blocked|modified
     */
    public static function outcome(array $actions, $mode)
    {
        $term = false;
        $mod = false;
        $appliedTerm = false;
        $appliedMod = false;
        foreach ($actions as $a) {
            if ($a['terminating']) {
                $term = true;
                $appliedTerm = $appliedTerm || $a['applied'];
            } else {
                $mod = true;
                $appliedMod = $appliedMod || $a['applied'];
            }
        }
        if ($appliedTerm) {
            return 'blocked';
        }
        if ($appliedMod) {
            return 'modified';
        }
        if ($mode !== 'enforce') {
            if ($term) {
                return 'would_block';
            }
            if ($mod) {
                return 'would_modify';
            }
        }
        return 'detected';
    }

    /**
     * @param Patch  $patch
     * @param string $mode
     * @param string $requestId
     * @return array
     */
    public static function build(Patch $patch, $mode, $requestId)
    {
        $actions = array();
        foreach ($patch->actions as $a) {
            if (count($actions) >= self::MAX_ACTIONS) {
                break;
            }
            $actions[] = array('type' => $a['type'], 'phase' => $a['phase'], 'target' => $a['target'], 'applied' => $a['applied']);
        }
        $rec = array('patch_id' => $patch->id);
        if (isset($patch->def['rank'])) {
            $rec['rank'] = $patch->def['rank'];
        }
        $rec['level'] = $patch->report[0];
        $rec['outcome'] = self::outcome($patch->actions, $mode);
        $rec['details'] = $patch->report[1];
        $rec['actions'] = $actions;
        $rec['mode'] = $mode;
        $rec['request_id'] = $requestId;
        $rec['ts'] = microtime(true);
        return $rec;
    }

    /**
     * Telemetry record for a report raised outside the active request phase.
     *
     * @return array
     */
    public static function telemetry(Patch $patch, $level, array $details, array $actions, $mode, $phase, $requestId)
    {
        $acts = array();
        foreach ($actions as $a) {
            if (count($acts) < self::MAX_ACTIONS) {
                $acts[] = array('type' => $a['type'], 'phase' => $a['phase'], 'target' => $a['target'], 'applied' => $a['applied']);
            }
        }
        $rec = array('patch_id' => $patch->id);
        if (isset($patch->def['rank'])) {
            $rec['rank'] = $patch->def['rank'];
        }
        $rec['level'] = $level;
        $rec['outcome'] = self::outcome($actions, $mode);
        $rec['details'] = $details;
        $rec['actions'] = $acts;
        $rec['mode'] = $mode;
        $rec['phase'] = $phase;
        $rec['request_id'] = $phase === 'none' ? null : $requestId;
        $rec['ts'] = microtime(true);
        return $rec;
    }

    /**
     * Write records to the JSONL sink and the root span.
     *
     * @param array       $records
     * @param string|null $file
     */
    public static function emit(array $records, $file, $tagSpan = true)
    {
        if (!$records) {
            return;
        }
        $lines = '';
        foreach ($records as $rec) {
            $json = json_encode($rec, defined('JSON_PARTIAL_OUTPUT_ON_ERROR') ? JSON_PARTIAL_OUTPUT_ON_ERROR : 0);
            if (!is_string($json)) {
                continue;
            }
            $lines .= $json . "\n";
            if ($tagSpan) {
                self::tagRootSpan('_dd.vp.' . $rec['patch_id'], $json);
            }
        }
        if (is_string($file) && $file !== '' && $lines !== '') {
            if (@file_put_contents($file, $lines, FILE_APPEND | LOCK_EX) === false) {
                error_log('[vp] cannot write reports to ' . $file);
            }
        }
    }

    private static function tagRootSpan($tag, $json)
    {
        if (!function_exists('DDTrace\\root_span')) {
            return;
        }
        try {
            $span = \DDTrace\root_span();
            if ($span !== null && is_object($span)) {
                $span->meta[$tag] = $json;
            }
        } catch (\Exception $e) {
        } catch (\Throwable $e) {
        }
    }
}

/**
 * Request inputs for Patch::fromRequest(): a substring match (input within
 * value, inputs of at least 8 bytes) over $_GET/$_POST/$_COOKIE values,
 * $_SERVER HTTP_*, REQUEST_URI, QUERY_STRING and php://input, plus their
 * URL-decoded variants. Collected lazily once per request.
 */
final class RequestInputs
{
    const MIN_LENGTH = 8;
    const MAX_BODY = 1048576;

    /** @var array|null */
    private static $inputs = null;
    /** @var array|null injected inputs (tests) */
    private static $override = null;

    /**
     * @param mixed $value
     * @return bool
     */
    public static function matches($value)
    {
        if (is_array($value)) {
            foreach ($value as $v) {
                if (self::matches($v)) {
                    return true;
                }
            }
            return false;
        }
        if (is_bool($value) || $value === null || !is_scalar($value)) {
            return false;
        }
        $value = (string) $value;
        if (strlen($value) < self::MIN_LENGTH) {
            return false;
        }
        foreach (self::inputs() as $in) {
            if (strlen($in) <= strlen($value) && strpos($value, $in) !== false) {
                return true;
            }
        }
        return false;
    }

    /** Forget the collected inputs (end of request). */
    public static function reset()
    {
        self::$inputs = null;
    }

    /**
     * Tests: use these raw inputs instead of the superglobals (null to undo).
     *
     * @param array|null $inputs
     */
    public static function inject($inputs)
    {
        self::$override = $inputs;
        self::$inputs = null;
    }

    /** @return array distinct input strings (raw and decoded) */
    public static function inputs()
    {
        if (self::$inputs !== null) {
            return self::$inputs;
        }
        $raw = array();
        if (self::$override !== null) {
            self::collect(self::$override, $raw, 0);
        } else {
            foreach (array('_GET', '_POST', '_COOKIE') as $g) {
                if (isset($GLOBALS[$g]) && is_array($GLOBALS[$g])) {
                    self::collect($GLOBALS[$g], $raw, 0);
                }
            }
            if (isset($_SERVER) && is_array($_SERVER)) {
                foreach ($_SERVER as $k => $v) {
                    if (is_string($k) && (strncmp($k, 'HTTP_', 5) === 0 || $k === 'REQUEST_URI' || $k === 'QUERY_STRING')) {
                        self::collect($v, $raw, 0);
                    }
                }
            }
            if (PHP_SAPI !== 'cli') {
                $body = @file_get_contents('php://input', false, null, 0, self::MAX_BODY);
                if (is_string($body) && $body !== '') {
                    $raw[] = $body;
                }
            }
        }
        $out = array();
        foreach ($raw as $s) {
            foreach (array($s, urldecode($s), rawurldecode($s)) as $c) {
                if (strlen($c) >= self::MIN_LENGTH) {
                    $out[$c] = true;
                }
            }
        }
        self::$inputs = array_keys($out);
        foreach (self::$inputs as $i => $s) {
            self::$inputs[$i] = (string) $s; // numeric-string keys come back as ints
        }
        return self::$inputs;
    }

    private static function collect($v, array &$out, $depth)
    {
        if (is_array($v)) {
            if ($depth > 16) {
                return;
            }
            foreach ($v as $item) {
                self::collect($item, $out, $depth + 1);
            }
        } elseif (is_scalar($v) && !is_bool($v)) {
            $s = (string) $v;
            if (strlen($s) >= self::MIN_LENGTH) {
                $out[] = $s;
            }
        }
    }
}
