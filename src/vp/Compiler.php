<?php

namespace DDTrace\VirtualPatches;

/**
 * Compiles a patch's handler sources once per process into closures
 * `static function ($call, $patch) {...}` in the patch-private namespace
 * `DDTrace\VirtualPatches\P_<id with non-alnum -> _>`, after the patch's
 * helpers (helper functions/classes/constants are bare names there).
 *
 * The generated file is written to sys_get_temp_dir()/vp-<pid>/ and
 * required, so errors carry a file and line; when that directory is not
 * writable the source is eval()'d. A ParseError makes the patch inactive
 * (reason `handler_parse_error:<msg>`). Compile-time fatal errors that PHP
 * does not turn into exceptions cannot be caught here (see lint()).
 */
final class Compiler
{
    /** @var array namespace => sha1 of the source compiled under it */
    private static $namespaces = array();
    /** @var array sha1 => array of closures */
    private static $cache = array();

    /**
     * @param array $def bundle patch object
     * @return array array('handlers' => [probe index => Closure], 'error' => string|null, 'file' => string|null)
     */
    public static function compile(array $def)
    {
        $ns = self::namespaceFor($def['id']);
        $src = self::source($def, $ns);
        $hash = sha1($src);
        if (isset(self::$cache[$hash])) {
            return array('handlers' => self::$cache[$hash], 'error' => null, 'file' => null);
        }
        if (isset(self::$namespaces[$ns]) && self::$namespaces[$ns] !== $hash) {
            // same id, different code in this process (tests): use a distinct namespace
            $ns .= '_' . substr($hash, 0, 8);
            $src = self::source($def, $ns);
            $hash = sha1($src);
            if (isset(self::$cache[$hash])) {
                return array('handlers' => self::$cache[$hash], 'error' => null, 'file' => null);
            }
        }
        $file = self::write($def['id'], $hash, $src);
        if (isset(self::$cache[$hash])) { // compiled by a reentrant call during write(): never require twice
            return array('handlers' => self::$cache[$hash], 'error' => null, 'file' => $file);
        }
        try {
            if ($file !== null) {
                $result = require $file;
            } else {
                $result = eval('?>' . $src);
            }
        } catch (\ParseError $e) {
            return array('handlers' => array(), 'file' => $file,
                'error' => 'handler_parse_error:' . $e->getMessage() . ' (line ' . $e->getLine() . ')');
        } catch (\Exception $e) {
            return array('handlers' => array(), 'file' => $file, 'error' => 'handler_compile_error:' . $e->getMessage());
        } catch (\Throwable $e) {
            return array('handlers' => array(), 'file' => $file,
                'error' => 'handler_compile_error:' . get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ')');
        }
        if (!is_array($result)) {
            return array('handlers' => array(), 'file' => $file, 'error' => 'handler_compile_error:no handler table');
        }
        self::$namespaces[$ns] = $hash;
        self::$cache[$hash] = $result;
        return array('handlers' => $result, 'error' => null, 'file' => $file);
    }

    /**
     * @param string $id
     * @return string
     */
    public static function namespaceFor($id)
    {
        return 'DDTrace\\VirtualPatches\\P_' . preg_replace('/[^A-Za-z0-9]/', '_', (string) $id);
    }

    /**
     * PHP source of the patch's handler file.
     *
     * @param array  $def
     * @param string $ns
     * @return string
     */
    public static function source(array $def, $ns)
    {
        $src = "<?php\nnamespace $ns;\n";
        if (isset($def['helpers']) && is_string($def['helpers']) && trim($def['helpers']) !== '') {
            $src .= "// ---- helpers\n" . $def['helpers'] . "\n";
        }
        $src .= "// ---- handlers\nreturn array(\n";
        foreach ($def['probes'] as $i => $probe) {
            if (!isset($probe['handler']) || !is_string($probe['handler'])) {
                continue;
            }
            $src .= "$i => static function (\$call, \$patch) {\n" . $probe['handler'] . "\n},\n";
        }
        return $src . ");\n";
    }

    /**
     * Lint the generated source with `php -l` in a subprocess (catches compile
     * errors that are fatal, not exceptions). For tooling only.
     *
     * @param array       $def
     * @param string|null $php PHP binary (default PHP_BINARY)
     * @return string|null error message, null when clean
     */
    public static function lint(array $def, $php = null)
    {
        $src = self::source($def, self::namespaceFor($def['id']));
        $file = self::write($def['id'] . '-lint', sha1($src), $src);
        if ($file === null) {
            return 'cannot write temp file';
        }
        $php = $php === null ? PHP_BINARY : $php;
        $out = array();
        $rc = 0;
        exec(escapeshellarg($php) . ' -n -l ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        if ($rc === 0) {
            return null;
        }
        $msg = array();
        foreach ($out as $line) {
            if (trim($line) !== '' && strpos($line, 'Errors parsing') !== 0) {
                $msg[] = trim(str_replace($file, '<handler file>', $line));
            }
        }
        return implode(' | ', $msg);
    }

    private static function write($id, $hash, $src)
    {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/vp-' . getmypid();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $file = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $id) . '-' . substr($hash, 0, 12) . '.php';
        if (is_file($file) && @sha1_file($file) === sha1($src)) {
            return $file;
        }
        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        if (@file_put_contents($tmp, $src) !== strlen($src) || !@rename($tmp, $file)) {
            @unlink($tmp);
            return null;
        }
        return $file;
    }
}
