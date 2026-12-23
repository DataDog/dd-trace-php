<?php

namespace DDTrace\Tests\Sapi\PhpFpm;

use DDTrace\Tests\Sapi\Sapi;
use Symfony\Component\Process\Process;

final class PhpFpm implements Sapi
{
    const ERROR_LOG = 'php_fpm_error.log';

    /**
     * @var Process
     */
    private $process;

    /**
     * @var array
     */
    private $envs;

    /**
     * @var array
     */
    private $inis;

    /**
     * @var string
     */
    private $configFile;

    /**
     * @var resource
     */
    private $logFile;

    /**
     * @var string
     */
    private $host;

    /**
     * @var int
     */
    private $port;

    /**
     * @var int
     */
    private $maxChildren;

    /**
     * @var bool
     */
    private $runAsSudo;

    /**
     * @var array
     */
    private $masterInis;

    /**
     * @param string $rootPath
     * @param string $host
     * @param int $port
     * @param array $envs
     * @param array $inis
     * @param int $maxChildren
     * @param string|null $fpmUser
     * @param string|null $fpmGroup
     * @param bool $runAsSudo
     * @param array $masterInis
     * @param int $maxRequests Requests after which FPM replaces a worker, 0 for no limit.
     */
    public function __construct($rootPath, $host, $port, array $envs = [], array $inis = [], $maxChildren = 1, $fpmUser = null, $fpmGroup = null, $runAsSudo = false, array $masterInis = [], $maxRequests = 0)
    {
        $this->envs = $envs;
        $this->inis = $inis;
        $this->host = $host;
        $this->port = $port;
        $this->maxChildren = $maxChildren;
        $this->runAsSudo = $runAsSudo;
        $this->masterInis = $masterInis;

        $logPath = $rootPath . '/' . self::ERROR_LOG;

        $userGroup = '';
        if ($fpmUser !== null) {
            $userGroup = "user = $fpmUser\ngroup = " . ($fpmGroup !== null ? $fpmGroup : $fpmUser);
        }

        $replacements = [
            '{{fcgi_host}}' => $host,
            '{{fcgi_port}}' => $port,
            '{{max_children}}' => $maxChildren,
            '{{max_requests}}' => $maxRequests,
            '{{envs}}' => $this->envsForConfFile(),
            '{{inis}}' => $this->inisForConfFile(),
            '{{error_log}}' => $logPath,
            '{{user_group}}' => $userGroup,
        ];
        $configContent = str_replace(
            array_keys($replacements),
            array_values($replacements),
            file_get_contents(__DIR__ . '/www.conf')
        );

        $this->configFile = sys_get_temp_dir() . uniqid('/www-conf-', true);
        $this->logFile = fopen($logPath, "a+");
        fseek($this->logFile, 0, SEEK_END);

        // This gets logged to phpunit_error.log (check CircleCI artifacts)
        error_log("[php-fpm] Generated config file '{$this->configFile}'");
        error_log("[php-fpm] Error log: '" . $replacements['{{error_log}}'] . "'");
        error_log("[php-fpm]\n{$configContent}");

        if (false === file_put_contents($this->configFile, $configContent)) {
            throw new \Exception('Error creating temp PHP-FPM config file: ' . $this->configFile);
        }
    }

    public function start()
    {
        $iniFlags = '';
        foreach ($this->masterInis as $name => $value) {
            $iniFlags .= sprintf(' -d %s=%s', $name, escapeshellarg((string)$value));
        }

        $cmd = sprintf(
            '%sphp-fpm%s -p %s --fpm-config %s -F',
            $this->runAsSudo ? 'sudo ' : '',
            $iniFlags,
            __DIR__,
            $this->configFile
        );
        $processCmd = "exec $cmd";

        // See phpunit_error.log in CircleCI artifacts
        error_log("[php-fpm] Starting: '{$cmd}'");

        $this->process = new Process($processCmd);
        $this->process->start();

        // php-fpm only binds its socket after module startup (all MINITs), which can take seconds on a loaded CI pod
        if (!$this->waitUntilServerRunning()) {
            $message = sprintf(
                "[php-fpm] Server never came up (%s)...\nstdout: %s\nstderr: %s",
                $this->process->isRunning() ? 'still running' : 'exit code ' . $this->process->getExitCode(),
                $this->process->getOutput(),
                $this->process->getErrorOutput()
            );
            error_log($message);
            throw new \RuntimeException($message);
        }
        error_log("[php-fpm] Server is up and responding...");
    }

    public function waitUntilServerRunning($timeout = 30)
    {
        $deadline = microtime(true) + $timeout;
        do {
            $socket = @fsockopen($this->host, $this->port);
            if ($socket !== false) {
                fclose($socket);
                return true;
            }
            if (!$this->process->isRunning()) {
                return false;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public function getProcessPid()
    {
        return $this->process ? $this->process->getPid() : null;
    }

    public function stop()
    {
        error_log("[php-fpm] Stopping...");
        // In case of SEGFAULT nginx takes a few more millisecond to return an appropriate 502 code and then exit.
        $this->process->stop(1);
        // Waiting 200 ms for PHP-FPM to give the socket back
        \usleep(200 * 1000);
    }

    public function isFastCgi()
    {
        return true;
    }

    private function envsForConfFile()
    {
        $lines = [];
        foreach ($this->envs as $name => $value) {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            if ('' !== $value) {
                $lines[] = sprintf("env[%s] = '%s'", $name, str_replace("'", "\'", $value));
            }
        }
        return implode(PHP_EOL, $lines);
    }

    private function inisForConfFile()
    {
        $lines = [];
        foreach ($this->inis as $name => $value) {
            switch ($value) {
                case '0':
                case '1':
                case 'true':
                case 'false':
                case 'on':
                case 'off':
                case 'yes':
                case 'no':
                    $lines[] = sprintf('php_admin_flag[%s] = %s', $name, $value);
                    break;
                default:
                    $lines[] = sprintf('php_admin_value[%s] = %s', $name, $value);
                    break;
            }
        }
        return implode(PHP_EOL, $lines);
    }

    public function __destruct()
    {
        if ($this->configFile) {
            unlink($this->configFile);
        }
    }

    public function checkErrors()
    {
        $newLogs = stream_get_contents($this->logFile);
        if (preg_match("(=== Total [0-9]+ memory leaks detected ===)", $newLogs)) {
            return $newLogs;
        }

        if (preg_match("(child [0-9]+ exited on signal)", $newLogs)) {
            return $newLogs;
        }

        return null;
    }
}
