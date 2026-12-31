<?php


use DDTrace\Tests\Common\SpanAssertion;
use DDTrace\Tests\Common\WebFrameworkTestCase;
use DDTrace\Tests\Frameworks\Util\Request\GetSpec;

final class ApacheReloadTest extends WebFrameworkTestCase
{
    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../../Frameworks/Custom/Version_Not_Autoloaded/index.php';
    }

    protected static function getEnvs()
    {
        return array_merge(parent::getEnvs(), [
            'APP_NAME' => 'custom_no_autoloaded_app',
            'DD_TRACE_NO_AUTOLOADER' => 'true',
        ]);
    }

    public function testWebserverReload()
    {
        $traces = $this->tracesFromWebRequest(function () {
            $this->call(GetSpec::create('A web request to a framework not using auto loaders', '/'));
        });

        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);

        $this->reloadAppServer();

        $traces = $this->tracesFromWebRequest(function () {
            $this->call(GetSpec::create('A web request to a framework not using auto loaders', '/'));
        });

        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);
    }

    public function testRequestRightAfterRestartForConfigChange()
    {
        if (\getenv('DD_TRACE_TEST_SAPI') !== 'apache2handler') {
            $this->markTestSkipped('Only apache2handler restarts its server when the config changes');
        }

        // A unique env changes the config on every (re)try, so apache2 restarts each time
        self::setUpWebServer(['APACHE_RESTART_ID' => uniqid()]);

        // One request without sendRequest()'s retry loop: start() must only return once apache2 accepts connections
        $traces = $this->tracesFromWebRequest(function () {
            $ch = curl_init(self::HOST . ':' . self::PORT . '/');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            $this->assertNotFalse(curl_exec($ch), curl_error($ch));
        });

        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);
    }
}
