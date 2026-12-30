<?php

namespace DDTrace\Tests\Integrations\Custom\Autoloaded;

use DDTrace\Tests\Common\WebFrameworkTestCase;
use DDTrace\Tests\WebServer;

/**
 * PHP-FPM with opcache.preload. The FPM master handles the preload request itself if it does not have to switch to
 * another user for it, and is then connected to the sidecar when it forks the workers.
 */
abstract class SidecarPreloadTestCase extends WebFrameworkTestCase
{
    const WORKERS = 4;
    // Workers must be replaced during the tests
    const REQUESTS_PER_WORKER = 20;

    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../../Frameworks/Custom/Preload/index.php';
    }

    protected static function getEnvs()
    {
        return array_merge(parent::getEnvs(), [
            'DD_SERVICE' => 'sidecar-preload-test',
            'DD_AGENT_HOST' => 'request-replayer',
            'DD_TRACE_AGENT_PORT' => 80,
        ]);
    }

    public static function ddSetUpBeforeClass()
    {
        if (\getenv('DD_TRACE_TEST_SAPI') !== 'fpm-fcgi') {
            self::markTestSkipped('This test only runs under fpm-fcgi SAPI');
        }
        if (PHP_VERSION_ID < 70400) {
            self::markTestSkipped('opcache.preload needs PHP 7.4+');
        }
        if (PHP_OS !== 'Linux') {
            self::markTestSkipped('This test reads /proc');
        }
        if (\posix_geteuid() === 0) {
            self::markTestSkipped('PHP-FPM does not run its workers as root');
        }

        parent::ddSetUpBeforeClass();
    }

    protected static function configureWebServer(WebServer $server)
    {
        $server->setPhpFpmMaxChildren(self::WORKERS);
        $server->setPhpFpmMaxRequests(self::REQUESTS_PER_WORKER);
        $server->setPhpFpmMasterIni([
            'opcache.enable' => '1',
            'opcache.preload' => dirname(static::getAppIndexScript()) . '/preload.php',
            // To read the OTel thread context
            'ffi.enable' => '1',
            'datadog.trace.sidecar_connection_mode' => 'subprocess',
            // The default if the FPM master is PID 1, as it usually is in a container
            'datadog.trace.force_flush_on_shutdown' => '1',
            // The preload request runs with these, before FPM applies the settings of the pool.
            'datadog.agent_host' => 'request-replayer',
            'datadog.trace.agent_port' => '80',
            'datadog.experimental.flagging_provider_enabled' => '1',
            'datadog.remote_config_enabled' => '0',
            'datadog.trace.sources_path' => realpath(__DIR__ . '/../../../../src'),
            'datadog.instrumentation_telemetry_enabled' => '0',
            // PHP 8.5+ has OPcache built in: there is no opcache.so to load
        ] + (PHP_VERSION_ID < 80500 ? ['zend_extension' => 'opcache.so'] : []));
    }

    /**
     * @param int $count
     * @param string $queryPrefix Precedes the number of each request in its query string.
     * @return array[] What each request reported, see Frameworks/Custom/Preload/index.php.
     */
    protected function requestConcurrently($count, $queryPrefix = '')
    {
        $reports = [];
        $multi = \curl_multi_init();
        $start = function () use ($multi, &$count, $queryPrefix) {
            $query = $queryPrefix ? "?$queryPrefix$count" : '';
            $handle = \curl_init('http://localhost:' . self::PORT . "/index.php$query");
            \curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
            \curl_setopt($handle, CURLOPT_TIMEOUT, 30);
            \curl_multi_add_handle($multi, $handle);
            --$count;
        };
        for ($i = 0; $i < 2 * self::WORKERS && $count > 0; ++$i) {
            $start();
        }
        do {
            \curl_multi_exec($multi, $running);
            \curl_multi_select($multi, 0.1);
            while ($info = \curl_multi_info_read($multi)) {
                $body = (string) \curl_multi_getcontent($info['handle']);
                $report = \json_decode($body, true);
                $this->assertIsArray($report, "Request failed ({$info['result']}): $body");
                $reports[] = $report;
                \curl_multi_remove_handle($multi, $info['handle']);
                if ($count > 0) {
                    $start();
                    $running = true;
                }
            }
        } while ($running);
        \curl_multi_close($multi);

        return $reports;
    }

    /**
     * @return int[] The sidecar connections of each worker, keyed by its PID.
     */
    protected function connectionsByWorker(array $reports)
    {
        $workers = [];
        foreach ($reports as $report) {
            $this->assertTrue($report['preloaded'], 'opcache.preload did not run');
            $workers[$report['pid']] = $report['connections'];
        }
        return $workers;
    }
}
