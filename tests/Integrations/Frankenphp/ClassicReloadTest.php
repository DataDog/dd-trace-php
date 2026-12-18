<?php

namespace DDTrace\Tests\Integrations\Frankenphp;

use DDTrace\Tests\Common\SpanAssertion;
use DDTrace\Tests\Common\WebFrameworkTestCase;
use DDTrace\Tests\Frameworks\Util\Request\GetSpec;
use DDTrace\Tests\WebServer;

/**
 * Covers FrankenPHP classic mode (no workers) across config reloads and SIGTERM shutdown
 * when ddtrace.so stays mapped across MSHUTDOWN -> MINIT (issue #4659).
 */
class ClassicReloadTest extends WebFrameworkTestCase
{
    const SHUTDOWN_TIMEOUT_SECONDS = 20;

    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../Frameworks/Custom/Version_Not_Autoloaded/index.php';
    }

    protected static function isFrankenphp()
    {
        return true;
    }

    protected static function configureWebServer(WebServer $server)
    {
        $server->setFrankenphp(false);
    }

    protected static function getEnvs()
    {
        return array_merge(parent::getEnvs(), [
            'ZEND_DONT_UNLOAD_MODULES' => '1',
            'DD_TRACE_SIDECAR_TRACE_SENDER' => '1',
            'DD_TRACE_FORCE_FLUSH_ON_SIGTERM' => '1',
        ]);
    }

    /**
     * The server is stopped at the end of this test, so retrying would hide a failure.
     * @retryAttempts 0
     */
    public function testClassicModeReloadAndGracefulShutdown()
    {
        $traces = $this->tracesFromWebRequest(function () {
            $this->call(GetSpec::create('Classic request before reload', '/'));
        });
        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);

        $this->reloadAppServer();

        $traces = $this->tracesFromWebRequest(function () {
            $this->call(GetSpec::create('Classic request after first reload', '/'));
        });
        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);

        $this->reloadAppServer();

        $traces = $this->tracesFromWebRequest(function () {
            $this->call(GetSpec::create('Classic request after second reload', '/'));
        });
        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);

        $exitedCleanly = self::$appServer->stopGracefully(self::SHUTDOWN_TIMEOUT_SECONDS);
        $this->checkWebserverErrors = false;

        $this->assertTrue(
            $exitedCleanly,
            sprintf(
                'FrankenPHP classic mode did not exit with code 0 within %d seconds of SIGTERM after reload.',
                self::SHUTDOWN_TIMEOUT_SECONDS
            )
        );
    }
}
