<?php

namespace DDTrace\Tests\Integrations\Frankenphp;

use DDTrace\Tests\Common\SpanAssertion;
use DDTrace\Tests\Common\WebFrameworkTestCase;
use DDTrace\Tests\Frameworks\Util\Request\GetSpec;

/**
 * Covers FrankenPHP config reload when ddtrace.so stays mapped across MSHUTDOWN -> MINIT.
 *
 * On macOS (dyld TLV/ObjC pinning) and Alpine/musl (no-op dlclose), ddtrace.so is not unloaded
 * between PHP lifecycles. ZEND_DONT_UNLOAD_MODULES=1 forces the same condition on glibc too
 * (issue #4659).
 */
class ReloadTest extends WebFrameworkTestCase
{
    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../Frameworks/Frankenphp/index.php';
    }

    protected static function isFrankenphp()
    {
        return true;
    }

    protected static function getEnvs()
    {
        return array_merge(parent::getEnvs(), [
            'ZEND_DONT_UNLOAD_MODULES' => '1',
        ]);
    }

    public function testReloadKeepsServingRequests()
    {
        $spec = GetSpec::create('Request before reload', '/simple');

        $traces = $this->tracesFromWebRequest(function () use ($spec) {
            $this->call($spec);
        });
        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);

        $this->reloadAppServer();

        $traces = $this->tracesFromWebRequest(function () {
            $this->call(GetSpec::create('Request after first reload', '/simple'));
        });
        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);

        $this->reloadAppServer();

        $traces = $this->tracesFromWebRequest(function () {
            $this->call(GetSpec::create('Request after second reload', '/simple'));
        });
        $this->assertSpans($traces, [
            SpanAssertion::exists('web.request'),
        ]);
    }
}
