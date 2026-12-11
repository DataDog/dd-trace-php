<?php

namespace DDTrace\Tests\Integrations\Slim\Latest;

use DDTrace\Tests\Integrations\Slim\TelemetryTestSuite;

class TelemetryTest extends TelemetryTestSuite
{
    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../../Frameworks/Slim/Latest/public/index.php';
    }

    // Mirrors tests/Frameworks/Slim/Latest/app/routes.php, after RFC-1125
    // normalization applied by registerSlimEndpoints: optional segments and
    // catch-alls produce one row per expansion.
    protected function expectedEndpoints()
    {
        return [
            ['/{routes}', 'OPTIONS'],
            ['/', 'OPTIONS'],
            ['/', 'GET'],
            ['/users', 'GET'],
            ['/users/{id}', 'GET'],
            ['/simple', 'GET'],
            ['/simple_view', 'GET'],
            ['/error', 'GET'],
            ['/parameterized/{value}', 'GET'],
            ['/dynamic-path/{param01}', 'GET'],
            ['/dynamic_route/{param01}', 'GET'],
            ['/dynamic_route/{param01}/static/{param02}', 'GET'],
            ['/rasp', 'GET'],
            ['/multi-method', 'GET'],
            ['/multi-method', 'POST'],
            ['/telemetry', 'GET'],
        ];
    }
}
