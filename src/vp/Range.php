<?php

namespace DDTrace\VirtualPatches;

/**
 * Version range grammar shared by all gate leaves.
 *
 *   range       := alternative ( "||" alternative )*
 *   alternative := comparison ( whitespace comparison )*     (ANDed)
 *   comparison  := ( "<" | "<=" | ">" | ">=" | "=" ) version
 *
 * Versions are ordered with PHP's version_compare() after normalisation (see
 * normalize()). Anything else (^, ~, *, !=, bare versions, ",") is rejected by
 * parse() with an \InvalidArgumentException.
 *
 * Plain PHP 7.0+ code: no typed properties, nullable types, etc.
 */
final class Range
{
    /** @var array range string => parsed alternatives */
    private static $cache = array();

    /**
     * True when $version lies in $range. A $version that cannot be ordered
     * (e.g. "dev-master", empty, non-string) satisfies nothing.
     *
     * @param mixed  $version
     * @param string $range
     * @return bool
     * @throws \InvalidArgumentException if $range is not valid
     */
    public static function satisfies($version, $range)
    {
        $alternatives = self::parse($range);
        $v = self::normalize($version);
        $raw = is_string($version) ? trim($version) : null;
        if ($v === null && ($raw === null || !self::isUnordered($raw))) {
            return false;
        }
        foreach ($alternatives as $alternative) {
            $ok = true;
            foreach ($alternative as $cmp) {
                if ($cmp[1] === null || $v === null) {
                    // unordered side: only an explicit "=" with the exact string matches
                    $hit = $cmp[0] === '=' && $cmp[1] === null && $raw === $cmp[2];
                } else {
                    $hit = self::compare($v, $cmp[0], $cmp[1]);
                }
                if (!$hit) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    /**
     * Parse and validate a range.
     *
     * @param string $range
     * @return array list of alternatives; each a list of array(op, normalizedVersion)
     * @throws \InvalidArgumentException
     */
    public static function parse($range)
    {
        if (!is_string($range)) {
            throw new \InvalidArgumentException('range must be a string');
        }
        if (isset(self::$cache[$range])) {
            return self::$cache[$range];
        }
        if (trim($range) === '') {
            throw new \InvalidArgumentException('empty range');
        }
        $alternatives = array();
        foreach (explode('||', $range) as $part) {
            $part = trim($part);
            if ($part === '') {
                throw new \InvalidArgumentException("empty alternative in range '$range'");
            }
            $tokens = preg_split('/\s+/', $part);
            $n = count($tokens);
            $i = 0;
            $cmps = array();
            while ($i < $n) {
                $tok = $tokens[$i++];
                if (!preg_match('/^(<=|>=|<|>|=)(.*)$/s', $tok, $m)) {
                    throw new \InvalidArgumentException("unsupported range syntax '$tok' in '$range'");
                }
                $ver = $m[2];
                if ($ver === '') {
                    if ($i >= $n) {
                        throw new \InvalidArgumentException("operator without version in '$range'");
                    }
                    $ver = $tokens[$i++];
                }
                $norm = self::looksLikeVersion($ver) ? self::normalize($ver, false) : null;
                if ($norm === null && $m[1] === '=' && self::isUnordered($ver)) {
                    $cmps[] = array('=', null, $ver); // exact-string match only
                    continue;
                }
                if ($norm === null) {
                    throw new \InvalidArgumentException("unsupported version '$ver' in range '$range'");
                }
                $cmps[] = array($m[1], $norm, $ver);
            }
            $alternatives[] = $cmps;
        }
        self::$cache[$range] = $alternatives;
        return $alternatives;
    }

    /**
     * True for versions with no place in the ordering: Composer `dev-*`
     * branches and wildcard branch aliases such as `2.4.x-dev`. They satisfy
     * no comparison except an explicit "=" with the identical string.
     *
     * @param string $version
     * @return bool
     */
    public static function isUnordered($version)
    {
        $v = trim((string) $version);
        return (bool) preg_match('/^dev-./i', $v) || (bool) preg_match('/^v?\d+(?:\.\d+)*\.(?:x|\*)(?:-dev)?$/i', $v);
    }

    /**
     * Canonical form usable with version_compare(), or null if $version has
     * no orderable numeric prefix (dev-* branches, garbage).
     *
     * - leading "v" dropped; numeric part padded to 3 components and trailing
     *   ".0" beyond 3 components dropped (so "1.2" == "1.2.0" == "1.2.0.0");
     * - ".x"/".*" (composer "1.2.x-dev") becomes ".9999999" when allowed;
     * - a stability suffix (dev, alpha, beta, RC, patch/pl, a, b, p, with an
     *   optional number) is kept; any other tail (build metadata, distro
     *   suffixes like "-1ubuntu2") is dropped.
     *
     * @param mixed $version
     * @param bool  $allowWildcard
     * @return string|null
     */
    public static function normalize($version, $allowWildcard = false)
    {
        if (!is_string($version) && !is_int($version) && !is_float($version)) {
            return null;
        }
        $v = trim((string) $version);
        if (preg_match('/^v(?=\d)/i', $v)) {
            $v = substr($v, 1);
        }
        if ($v === '' || !ctype_digit($v[0])) {
            return null;
        }
        if (preg_match('/\.(x|\*)(?=$|[-.+_])/i', $v)) {
            if (!$allowWildcard) {
                return null;
            }
            $v = preg_replace('/\.(x|\*)(?=$|[-.+_])/i', '.9999999', $v);
        }
        if (!preg_match('/^(\d+(?:\.\d+)*)(.*)$/s', $v, $m)) {
            return null;
        }
        $nums = explode('.', $m[1]);
        while (count($nums) < 3) {
            $nums[] = '0';
        }
        while (count($nums) > 3 && end($nums) === '0') {
            array_pop($nums);
        }
        $suffix = '';
        if ($m[2] !== ''
            && preg_match('/^[-_.+]?(dev|alpha|beta|rc|patch|pl|a|b|p)(?![a-z])(?:[-_.]?(\d+))?/i', $m[2], $s)
        ) {
            $word = strtolower($s[1]);
            if ($word === 'patch') {
                $word = 'pl';
            }
            $suffix = '-' . $word . (isset($s[2]) ? $s[2] : '');
        }
        return implode('.', $nums) . $suffix;
    }

    /**
     * True for strings that are plain versions (used by the constant/global
     * comparison: "compared as versions when both sides look like versions").
     *
     * @param mixed $s
     * @return bool
     */
    public static function looksLikeVersion($s)
    {
        if (!is_string($s) && !is_int($s) && !is_float($s)) {
            return false;
        }
        return (bool) preg_match(
            '/^v?\d+(?:\.\d+)*(?:[-_.+]?(?:dev|alpha|beta|rc|patch|pl|a|b|p)[-_.]?\d*)?$/i',
            trim((string) $s)
        );
    }

    /**
     * version_compare() on two normalized versions with a range operator.
     *
     * @param string $a
     * @param string $op one of < <= > >= =
     * @param string $b
     * @return bool
     */
    public static function compare($a, $op, $b)
    {
        return version_compare($a, $b, $op === '=' ? '==' : $op);
    }
}
