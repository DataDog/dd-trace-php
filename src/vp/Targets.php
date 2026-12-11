<?php

namespace DDTrace\VirtualPatches;

/**
 * Probe targets: parsing of the target forms into specs, target status,
 * hierarchy membership (implementations_of / overrides_of /
 * php_trait_copies_of) and native build selection. The hooks themselves
 * are installed by the Engine (one hook per concrete target, shared by all
 * patches).
 *
 * Spec shapes:
 *   callable:  array('kind'=>'callable', 'name'=>'fn' | 'Class::method')
 *   hierarchy: array('kind'=>'hierarchy', 'form'=>..., 'name'=>'Base::m', 'class'=>..., 'method'=>...)
 *   engine:    array('kind'=>'engine', 'point'=>..., 'arg'=>string|null)
 *   got:       array('kind'=>'got', 'target'=>array('got'=>...))
 */
final class Targets
{
    /** engine points with PHP handlers (C engine_hook) */
    public static $PHP_POINTS = array('compile_file' => false, 'stream_open' => true, 'session_upload_progress' => false);
    /** engine points with native handlers only */
    public static $NATIVE_POINTS = array('request_shutdown', 'request_startup', 'user_request_end', 'error');

    private static $FORMS = array('implementations_of', 'overrides_of', 'php_trait_copies_of');

    /**
     * Sweep for new hierarchy members now (Engine::sweep(); also run after
     * each Composer autoload). For tests.
     */
    public static function sweep()
    {
        Engine::instance()->sweep();
    }

    /**
     * @param mixed $target the probe's `target`
     * @return array array('specs' => [...], 'error' => string|null)
     */
    public static function expand($target)
    {
        if (is_string($target)) {
            return self::callables(array($target));
        }
        if (!is_array($target) || !$target) {
            return array('specs' => array(), 'error' => 'unsupported_target:' . json_encode($target));
        }
        if (array_keys($target) === range(0, count($target) - 1)) {
            return self::callables($target);
        }
        if (count($target) !== 1) {
            return array('specs' => array(), 'error' => 'unsupported_target:' . json_encode($target));
        }
        $form = key($target);
        $value = current($target);
        if (in_array($form, self::$FORMS, true)) {
            $parts = is_string($value) ? self::split($value) : null;
            if ($parts === null || $parts[0] === null) {
                return array('specs' => array(), 'error' => "unsupported_target:$form needs Class::method");
            }
            return array('specs' => array(array(
                'kind' => 'hierarchy', 'form' => $form, 'name' => $parts[0] . '::' . $parts[1],
                'class' => $parts[0], 'method' => $parts[1],
            )), 'error' => null);
        }
        if ($form === 'php_engine') {
            if (is_string($value)) {
                return array('specs' => array(array('kind' => 'engine', 'point' => $value, 'arg' => null)), 'error' => null);
            }
            if (is_array($value) && count($value) === 1 && is_string(current($value))) {
                return array('specs' => array(array('kind' => 'engine', 'point' => key($value), 'arg' => current($value))),
                    'error' => null);
            }
            return array('specs' => array(), 'error' => 'unsupported_target:php_engine ' . json_encode($value));
        }
        if ($form === 'got') {
            if (is_array($value) && array_key_exists('in', $value)) {
                return array('specs' => array(), 'error' => 'unsupported_target:got has no `in` key, use in_any_of or in_all_of');
            }
            $lists = is_array($value) ? array_intersect(array_keys($value), array('in_any_of', 'in_all_of')) : array();
            $list = count($lists) === 1 ? $value[current($lists)] : null;
            if (isset($value['symbol']) && self::gotSymbolLabel($value['symbol']) !== null && count($value) === 2
                && is_array($list) && $list
            ) {
                return array('specs' => array(array('kind' => 'got', 'target' => $target)), 'error' => null);
            }
            return array('specs' => array(), 'error' => 'unsupported_target:got needs symbol and one of in_any_of / in_all_of');
        }
        return array('specs' => array(), 'error' => 'unsupported_target_form:' . $form);
    }

    private static function callables(array $names)
    {
        $specs = array();
        foreach ($names as $n) {
            $parts = is_string($n) ? self::split($n) : null;
            if ($parts === null) {
                return array('specs' => array(), 'error' => 'unsupported_target:' . json_encode($n));
            }
            $specs[] = array('kind' => 'callable', 'name' => $parts[0] === null ? $parts[1] : $parts[0] . '::' . $parts[1]);
        }
        return array('specs' => $specs, 'error' => null);
    }

    /**
     * "Ns\C::m" => array("Ns\C", "m"); "ns\fn" => array(null, "ns\fn"); invalid => null.
     *
     * @param string $name
     * @return array|null
     */
    public static function split($name)
    {
        $name = ltrim(trim($name), '\\');
        $id = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
        if (preg_match('/^((?:' . $id . '\\\\)*' . $id . ')::(' . $id . ')$/', $name, $m)) {
            return array($m[1], $m[2]);
        }
        if (preg_match('/^(?:' . $id . '\\\\)*' . $id . '$/', $name)) {
            return array(null, $name);
        }
        return null;
    }

    /** @return bool class, interface or trait defined right now (never autoloads) */
    public static function classLoaded($class)
    {
        return class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false);
    }

    /**
     * Whether $name is a currently defined internal function or a concrete
     * internal method (abstract/interface methods are hooked with
     * install_hook, which propagates to implementations).
     *
     * @param string $name
     * @return bool
     */
    public static function isInternal($name)
    {
        list($class, $fn) = self::split($name);
        try {
            if ($class === null) {
                if (!function_exists($fn)) {
                    return false;
                }
                $r = new \ReflectionFunction($fn);
                return $r->isInternal();
            }
            if (!self::classLoaded($class) || !method_exists($class, $fn)) {
                return false;
            }
            $r = new \ReflectionMethod($class, $fn);
            return $r->isInternal() && !$r->isAbstract();
        } catch (\Exception $e) {
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Status of a user target right now: hooked (defined), pending (not yet
     * defined), failed:method_missing (class defined, method not).
     *
     * @param string $name
     * @return string
     */
    public static function userStatus($name)
    {
        list($class, $fn) = self::split($name);
        if ($class === null) {
            return function_exists($fn) ? 'hooked' : 'pending';
        }
        if (!self::classLoaded($class)) {
            return 'pending';
        }
        return method_exists($class, $fn) ? 'hooked' : 'failed:method_missing';
    }

    /**
     * Is class $c a member of the hierarchy watcher $w? Returns null (not a
     * member), 'covered' (member already reached by the base hook through
     * the tracer's own inheritance of hooks) or 'own' (needs its own hook).
     *
     * The tracer propagates a hook on an abstract method (interface methods
     * included) to implementations, recursing through abstract re-declarations
     * and stopping at the first concrete one; interface hooks reach every
     * implementing class; a hook on a trait method reaches every class
     * using the trait copy. Concrete method hooks do not propagate.
     *
     * @param array  $w array('form','class','method','abstract','interface')
     * @param string $c
     * @return string|null
     */
    public static function memberKind(array $w, $c)
    {
        if (strcasecmp($c, $w['class']) === 0 || !method_exists($c, $w['method'])) {
            return null;
        }
        try {
            if ($w['form'] === 'php_trait_copies_of') {
                return self::isTraitCopy($c, $w['class'], $w['method']) ? 'covered' : null;
            }
            if (!is_subclass_of($c, $w['class'])) {
                return null;
            }
            $rm = new \ReflectionMethod($c, $w['method']);
            if ($rm->isAbstract() || strcasecmp($rm->getDeclaringClass()->getName(), $c) !== 0) {
                return null;
            }
            if ($w['interface']) {
                return 'covered';
            }
            if (!$w['abstract']) {
                return 'own';
            }
            for ($p = get_parent_class($c); $p; $p = get_parent_class($p)) {
                $pm = new \ReflectionMethod($p, $w['method']);
                if (strcasecmp($pm->getDeclaringClass()->getName(), $p) !== 0) {
                    continue;
                }
                if (strcasecmp($p, $w['class']) === 0) {
                    return 'covered';
                }
                if (!$pm->isAbstract()) {
                    return 'own';
                }
            }
            return 'own';
        } catch (\Exception $e) {
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Class $c declares $method as the copy of $trait's method (not inherited
     * from a parent, not overridden).
     *
     * @param string $c
     * @param string $trait
     * @param string $method
     * @return bool
     */
    public static function isTraitCopy($c, $trait, $method)
    {
        try {
            if (strcasecmp($c, $trait) === 0 || !method_exists($c, $method) || !self::usesTrait($c, $trait)) {
                return false;
            }
            $rm = new \ReflectionMethod($c, $method);
            if (strcasecmp($rm->getDeclaringClass()->getName(), $c) !== 0) {
                return false; // inherited: the parent is the copy
            }
            $rt = new \ReflectionMethod($trait, $method);
            return $rm->getFileName() === $rt->getFileName() && $rm->getStartLine() === $rt->getStartLine();
        } catch (\Exception $e) {
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param string $c
     * @param string $trait
     * @return bool
     */
    public static function usesTrait($c, $trait)
    {
        for ($k = $c; $k; $k = get_parent_class($k)) {
            $todo = array_values(class_uses($k, false) ?: array());
            while ($todo) {
                $t = array_pop($todo);
                if (strcasecmp($t, $trait) === 0) {
                    return true;
                }
                foreach (class_uses($t, false) ?: array() as $u) {
                    $todo[] = $u;
                }
            }
        }
        return false;
    }

    /**
     * Composer ClassLoader instances registered right now.
     *
     * @return array
     */
    public static function composerLoaders()
    {
        $out = array();
        foreach (spl_autoload_functions() ?: array() as $fn) {
            if (is_array($fn) && isset($fn[0], $fn[1]) && is_object($fn[0]) && $fn[1] === 'loadClass'
                && $fn[0] instanceof \Composer\Autoload\ClassLoader
            ) {
                $out[] = $fn[0];
            }
        }
        return $out;
    }

    /**
     * Hash of the installed dependency sets (vendor dirs of the registered
     * Composer loaders and their installed.php/json metadata).
     *
     * @return string
     */
    public static function depsHash()
    {
        $parts = array();
        foreach (self::composerLoaders() as $loader) {
            $rc = new \ReflectionClass($loader);
            $dir = dirname((string) $rc->getFileName());
            foreach (array('installed.php', 'installed.json') as $f) {
                $path = $dir . '/' . $f;
                $parts[] = $path . ':' . (is_file($path) ? filesize($path) . ':' . filemtime($path) : '-');
            }
        }
        sort($parts);
        return md5(implode("\n", $parts));
    }

    /**
     * The most specific build matching this platform among builds whose
     * build_status is "built", or null.
     *
     * @param array $builds
     * @return array|null
     */
    /**
     * A got target's `symbol`: a name, or array('any_of' => [names]) (aliases of one function, e.g.
     * pwrite / pwrite64). Returns its label ("a" or "a|b"), null when malformed.
     *
     * @param mixed $symbol
     * @return string|null
     */
    public static function gotSymbolLabel($symbol)
    {
        if (is_string($symbol)) {
            return $symbol !== '' ? $symbol : null;
        }
        if (!is_array($symbol) || count($symbol) !== 1 || !isset($symbol['any_of']) || !is_array($symbol['any_of'])
            || !$symbol['any_of']) {
            return null;
        }
        foreach ($symbol['any_of'] as $s) {
            if (!is_string($s) || $s === '') {
                return null;
            }
        }
        return implode('|', $symbol['any_of']);
    }

    public static function selectBuild(array $builds)
    {
        $plat = self::platform();
        $best = null;
        $bestScore = -1;
        foreach ($builds as $b) {
            if (!is_array($b) || !isset($b['build_status']) || $b['build_status'] !== 'built' || !isset($b['so'], $b['sha256'])) {
                continue;
            }
            $req = isset($b['platform']) && is_array($b['platform']) ? $b['platform'] : array();
            $ok = true;
            foreach ($req as $k => $v) {
                if (!array_key_exists($k, $plat)) {
                    $ok = false;
                    break;
                }
                $have = $plat[$k];
                if (is_bool($have) ? (bool) $v !== $have : (string) $v !== (string) $have) {
                    $ok = false;
                    break;
                }
            }
            if ($ok && count($req) > $bestScore) {
                $best = $b;
                $bestScore = count($req);
            }
        }
        return $best;
    }

    /** @return array arch, libc, php_api, zts of this process */
    public static function platform()
    {
        $apis = array(
            '7.0' => '20151012', '7.1' => '20160303', '7.2' => '20170718', '7.3' => '20180731', '7.4' => '20190902',
            '8.0' => '20200930', '8.1' => '20210902', '8.2' => '20220829', '8.3' => '20230831', '8.4' => '20240924',
            '8.5' => '20250925',
        );
        $mm = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $arch = php_uname('m');
        if ($arch === 'arm64') {
            $arch = 'aarch64';
        } elseif ($arch === 'amd64') {
            $arch = 'x86_64';
        }
        $libc = stripos(PHP_OS, 'linux') === 0 ? (glob('/lib/ld-musl-*.so.1') ? 'musl' : 'glibc') : 'none';
        return array(
            'arch' => $arch,
            'libc' => $libc,
            'php_api' => isset($apis[$mm]) ? $apis[$mm] : 'unknown',
            'zts' => defined('ZEND_THREAD_SAFE') ? (bool) ZEND_THREAD_SAFE : false,
        );
    }
}

