<?php

namespace DDTrace\VirtualPatches;

/**
 * Facts provider for Gate. This class is the runtime implementation
 * (Env::fromRuntime()); Env::synthetic() returns a SyntheticEnv that serves
 * the same API from an injected array (tests and the harness).
 *
 * Tri-state answers (true/false/null) use null for "undecided: needs the
 * class/function/loader to be there first".
 *
 * Side-effect rules at runtime: never call class_exists()/interface_exists()
 * with autoloading, never call an autoloader's loadClass(); Composer's
 * ClassLoader::findFile() is the only autoloader entry point used.
 */
class Env
{
    /** @var array|null name => pretty version, per vendor dir */
    private $installedByDir = array();
    /** @var array|null */
    private $vendorDirs = null;
    /** @var array|null */
    private $iniAll = null;
    /** @var array path => array of lines|false */
    private $fileLines = array();

    /** @return Env */
    public static function fromRuntime()
    {
        return new Env();
    }

    /**
     * Keys: deps (pkg=>ver), php_version, extensions (name=>ver|'absent'),
     * ini, sapi, constants, globals, classes (findable), loaded (classes
     * loaded right now; implies findable), unloaded (classes whose code
     * markers are undecided), functions, methods ('Class::method'),
     * sources (symbol=>source text), unknown_loader (bool: a class that is
     * not in `classes` is undecided instead of missing).
     *
     * @param array $facts
     * @return Env
     */
    public static function synthetic(array $facts)
    {
        return new SyntheticEnv($facts);
    }

    /** @return string */
    public function phpVersion()
    {
        return PHP_VERSION;
    }

    /** @return string */
    public function sapi()
    {
        return PHP_SAPI;
    }

    /**
     * Installed version of a package, or null when not installed.
     *
     * @param string $package
     * @return string|null
     */
    public function depVersion($package)
    {
        $package = strtolower($package);
        if (class_exists('Composer\\InstalledVersions', false)) {
            return $this->fromInstalledVersions($package);
        }
        foreach ($this->vendorDirs() as $dir) {
            $map = $this->installedFor($dir);
            if (isset($map[$package])) {
                return $map[$package];
            }
        }
        return null;
    }

    /**
     * Version of a loaded extension ("0" when loaded without version), or
     * null when absent.
     *
     * @param string $name
     * @return string|null
     */
    public function extensionVersion($name)
    {
        if (!extension_loaded($name)) {
            return null;
        }
        $v = phpversion($name);
        return is_string($v) && $v !== '' ? $v : '0';
    }

    /**
     * INI master (global) value, null when the directive does not exist.
     *
     * @param string $name
     * @return string|null
     */
    public function iniValue($name)
    {
        if ($this->iniAll === null) {
            $all = function_exists('ini_get_all') ? @ini_get_all(null, true) : false;
            $this->iniAll = is_array($all) ? $all : array();
        }
        if (isset($this->iniAll[$name])) {
            $v = $this->iniAll[$name]['global_value'];
            return $v === null ? '' : (string) $v;
        }
        $v = get_cfg_var($name);
        return is_string($v) ? $v : null;
    }

    /**
     * Defined, or findable by a Composer ClassLoader without loading it.
     * null when not defined and a non-Composer autoloader exists (no
     * side-effect-free lookup).
     *
     * @param string $class
     * @return bool|null
     */
    public function classFindable($class)
    {
        $class = ltrim($class, '\\');
        if ($this->classLoaded($class)) {
            return true;
        }
        $unknown = false;
        foreach (spl_autoload_functions() ?: array() as $fn) {
            if (is_array($fn) && isset($fn[0], $fn[1]) && is_object($fn[0])
                && $fn[1] === 'loadClass' && method_exists($fn[0], 'findFile')
            ) {
                try {
                    if ($fn[0]->findFile($class)) {
                        return true;
                    }
                } catch (\Exception $e) {
                    $unknown = true;
                } catch (\Throwable $e) {
                    $unknown = true;
                }
            } else {
                $unknown = true;
            }
        }
        return $unknown ? null : false;
    }

    /**
     * Class/interface/trait defined right now (never autoloads).
     *
     * @param string $class
     * @return bool
     */
    public function classLoaded($class)
    {
        $class = ltrim($class, '\\');
        return class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false);
    }

    /**
     * @param string $function
     * @return bool
     */
    public function functionExists($function)
    {
        return function_exists(ltrim($function, '\\'));
    }

    /**
     * @param string $name
     * @return array array(bool defined, mixed value)
     */
    public function constantValue($name)
    {
        $name = ltrim($name, '\\');
        $pos = strpos($name, '::');
        if ($pos !== false && !$this->classLoaded(substr($name, 0, $pos))) {
            return array(false, null);
        }
        return defined($name) ? array(true, constant($name)) : array(false, null);
    }

    /**
     * Dotted path into $GLOBALS ("global_config.version").
     *
     * @param string $path
     * @return array array(bool defined, mixed value)
     */
    public function globalValue($path)
    {
        return self::walk($GLOBALS, $path);
    }

    /**
     * @param string $class
     * @param string $method
     * @return bool|null null when the class is not loaded
     */
    public function methodExists($class, $method)
    {
        $class = ltrim($class, '\\');
        if (!$this->classLoaded($class)) {
            return null;
        }
        return method_exists($class, $method);
    }

    /**
     * Source text of a function ("ns\fn") or method ("C::m").
     *
     * @param string $symbol
     * @return array array('status'=>'ok','text'=>..) | array('status'=>'undecided')
     *               | array('status'=>'unreadable','why'=>..)
     */
    public function sourceOf($symbol)
    {
        $symbol = ltrim($symbol, '\\');
        try {
            $pos = strpos($symbol, '::');
            if ($pos !== false) {
                $class = substr($symbol, 0, $pos);
                if (!$this->classLoaded($class)) {
                    return array('status' => 'undecided');
                }
                $r = new \ReflectionMethod($class, substr($symbol, $pos + 2));
            } else {
                if (!function_exists($symbol)) {
                    return array('status' => 'undecided');
                }
                $r = new \ReflectionFunction($symbol);
            }
        } catch (\ReflectionException $e) {
            return array('status' => 'unreadable', 'why' => 'no such symbol');
        }
        $file = $r->getFileName();
        $start = $r->getStartLine();
        $end = $r->getEndLine();
        if (!is_string($file) || !$start || !$end) {
            return array('status' => 'unreadable', 'why' => 'no source file (internal or eval)');
        }
        if (!array_key_exists($file, $this->fileLines)) {
            $lines = is_file($file) && is_readable($file) ? @file($file, FILE_IGNORE_NEW_LINES) : false;
            $this->fileLines[$file] = $lines;
        }
        $lines = $this->fileLines[$file];
        if (!is_array($lines) || count($lines) < $end) {
            return array('status' => 'unreadable', 'why' => 'cannot read ' . $file);
        }
        return array('status' => 'ok', 'text' => implode("\n", array_slice($lines, $start - 1, $end - $start + 1)));
    }

    /**
     * Walk a dotted path into arrays/ArrayAccess/objects.
     *
     * @param mixed  $root
     * @param string $path
     * @return array array(bool found, mixed value)
     */
    public static function walk($root, $path)
    {
        $cur = $root;
        foreach (explode('.', $path) as $seg) {
            if (is_array($cur) && array_key_exists($seg, $cur)) {
                $cur = $cur[$seg];
            } elseif ($cur instanceof \ArrayAccess && isset($cur[$seg])) {
                $cur = $cur[$seg];
            } elseif (is_object($cur) && isset($cur->$seg)) {
                $cur = $cur->$seg;
            } else {
                return array(false, null);
            }
        }
        return array(true, $cur);
    }

    // ----- dependency inventory ------------------------------------------

    private function fromInstalledVersions($package)
    {
        try {
            if (!\Composer\InstalledVersions::isInstalled($package)) {
                return null;
            }
            $pretty = \Composer\InstalledVersions::getPrettyVersion($package);
            $norm = \Composer\InstalledVersions::getVersion($package);
        } catch (\Exception $e) {
            return null;
        } catch (\Throwable $e) {
            return null;
        }
        return self::pickVersion($pretty, $norm);
    }

    private static function pickVersion($pretty, $normalized)
    {
        // the pretty version keeps branch names ("dev-main", "2.4.x-dev") that
        // only match an explicit "=" range; the normalized one is the fallback
        return is_string($pretty) && $pretty !== '' ? $pretty : (is_string($normalized) ? $normalized : null);
    }

    private function vendorDirs()
    {
        if ($this->vendorDirs !== null) {
            return $this->vendorDirs;
        }
        $dirs = array();
        foreach (spl_autoload_functions() ?: array() as $fn) {
            if (is_array($fn) && isset($fn[0], $fn[1]) && is_object($fn[0])
                && $fn[1] === 'loadClass' && method_exists($fn[0], 'findFile')
            ) {
                $rc = new \ReflectionClass($fn[0]);
                $file = $rc->getFileName();
                if (is_string($file)) {
                    $dirs[dirname(dirname($file))] = true; // <vendor>/composer/ClassLoader.php
                }
            }
        }
        $starts = array();
        if (isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) {
            $starts[] = dirname($_SERVER['SCRIPT_FILENAME']);
        }
        $cwd = getcwd();
        if (is_string($cwd)) {
            $starts[] = $cwd;
        }
        if (isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT']) && $_SERVER['DOCUMENT_ROOT'] !== '') {
            $starts[] = $_SERVER['DOCUMENT_ROOT'];
        }
        foreach ($starts as $dir) {
            for ($i = 0; $i < 12 && $dir !== '' ; $i++) {
                $vendor = rtrim($dir, '/\\') . '/vendor';
                if (is_file($vendor . '/composer/installed.json') || is_file($vendor . '/composer/installed.php')) {
                    $dirs[$vendor] = true;
                }
                $parent = dirname($dir);
                if ($parent === $dir) {
                    break;
                }
                $dir = $parent;
            }
        }
        $this->vendorDirs = array_keys($dirs);
        return $this->vendorDirs;
    }

    private function installedFor($vendorDir)
    {
        if (isset($this->installedByDir[$vendorDir])) {
            return $this->installedByDir[$vendorDir];
        }
        $map = array();
        $json = $vendorDir . '/composer/installed.json';
        $php = $vendorDir . '/composer/installed.php';
        if (is_readable($json)) {
            $data = json_decode((string) @file_get_contents($json), true);
            if (is_array($data)) {
                $packages = isset($data['packages']) && is_array($data['packages']) ? $data['packages'] : $data;
                foreach ($packages as $p) {
                    if (is_array($p) && isset($p['name'], $p['version'])) {
                        $map[strtolower($p['name'])] = self::pickVersion(
                            $p['version'],
                            isset($p['version_normalized']) ? $p['version_normalized'] : null
                        );
                    }
                }
            }
        } elseif (is_readable($php)) {
            $data = self::includeData($php);
            if (is_array($data) && isset($data['versions']) && is_array($data['versions'])) {
                foreach ($data['versions'] as $name => $p) {
                    if (is_array($p) && (isset($p['pretty_version']) || isset($p['version']))) {
                        $map[strtolower($name)] = self::pickVersion(
                            isset($p['pretty_version']) ? $p['pretty_version'] : null,
                            isset($p['version']) ? $p['version'] : null
                        );
                    }
                }
            }
        }
        $this->installedByDir[$vendorDir] = $map;
        return $map;
    }

    private static function includeData($file)
    {
        try {
            return include $file;
        } catch (\Exception $e) {
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}

/**
 * Env over an injected facts array (see Env::synthetic()).
 */
class SyntheticEnv extends Env
{
    private $f;

    public function __construct(array $facts)
    {
        $this->f = $facts;
    }

    public function phpVersion()
    {
        return isset($this->f['php_version']) ? (string) $this->f['php_version'] : PHP_VERSION;
    }

    public function sapi()
    {
        return isset($this->f['sapi']) ? (string) $this->f['sapi'] : PHP_SAPI;
    }

    public function depVersion($package)
    {
        $package = strtolower($package);
        if (isset($this->f['deps']) && is_array($this->f['deps'])) {
            foreach ($this->f['deps'] as $name => $ver) {
                if (strtolower($name) === $package) {
                    return (string) $ver;
                }
            }
        }
        return null;
    }

    public function extensionVersion($name)
    {
        $name = strtolower($name);
        if (isset($this->f['extensions']) && is_array($this->f['extensions'])) {
            foreach ($this->f['extensions'] as $n => $ver) {
                if (strtolower($n) === $name) {
                    if ($ver === 'absent' || $ver === false || $ver === null) {
                        return null;
                    }
                    return $ver === 'present' || $ver === true || $ver === '' ? '0' : (string) $ver;
                }
            }
        }
        return null;
    }

    public function iniValue($name)
    {
        if (isset($this->f['ini']) && is_array($this->f['ini']) && array_key_exists($name, $this->f['ini'])) {
            $v = $this->f['ini'][$name];
            if ($v === null) {
                return null;
            }
            return is_bool($v) ? ($v ? '1' : '') : (string) $v;
        }
        return null;
    }

    public function classFindable($class)
    {
        if ($this->classLoaded($class) || $this->inList('classes', $class)) {
            return true;
        }
        return !empty($this->f['unknown_loader']) ? null : false;
    }

    public function classLoaded($class)
    {
        return $this->inList('loaded', $class);
    }

    public function functionExists($function)
    {
        return $this->inList('functions', $function);
    }

    public function constantValue($name)
    {
        $name = ltrim($name, '\\');
        if (isset($this->f['constants']) && is_array($this->f['constants']) && array_key_exists($name, $this->f['constants'])) {
            return array(true, $this->f['constants'][$name]);
        }
        return array(false, null);
    }

    public function globalValue($path)
    {
        return Env::walk(isset($this->f['globals']) && is_array($this->f['globals']) ? $this->f['globals'] : array(), $path);
    }

    public function methodExists($class, $method)
    {
        if ($this->inList('unloaded', $class)) {
            return null;
        }
        return $this->inList('methods', ltrim($class, '\\') . '::' . $method);
    }

    public function sourceOf($symbol)
    {
        $symbol = ltrim($symbol, '\\');
        $pos = strpos($symbol, '::');
        if ($this->inList('unloaded', $pos === false ? $symbol : substr($symbol, 0, $pos))) {
            return array('status' => 'undecided');
        }
        if (isset($this->f['sources']) && is_array($this->f['sources'])) {
            foreach ($this->f['sources'] as $sym => $text) {
                if (strtolower(ltrim($sym, '\\')) === strtolower($symbol)) {
                    if (!is_string($text)) {
                        return array('status' => 'unreadable', 'why' => 'source not available');
                    }
                    return array('status' => 'ok', 'text' => $text);
                }
            }
        }
        return array('status' => 'unreadable', 'why' => 'source not available');
    }

    private function inList($key, $value)
    {
        if (!isset($this->f[$key]) || !is_array($this->f[$key])) {
            return false;
        }
        $value = strtolower(ltrim($value, '\\'));
        foreach ($this->f[$key] as $item) {
            if (strtolower(ltrim((string) $item, '\\')) === $value) {
                return true;
            }
        }
        return false;
    }
}
