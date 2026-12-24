<?php

namespace DDTrace\Tests\Integrations\Frankenphp;

use DDTrace\Tests\WebServer;

/**
 * Covers FrankenPHP classic mode (no workers) across config reloads and SIGTERM shutdown
 * when ddtrace.so stays mapped across MSHUTDOWN -> MINIT (issue #4659).
 */
class ClassicReloadTest extends ReloadTest
{
    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../Frameworks/Custom/Version_Not_Autoloaded/index.php';
    }

    protected static function configureWebServer(WebServer $server)
    {
        $server->setFrankenphp(false);
    }
}
