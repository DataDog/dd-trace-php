<?php

namespace DDTrace\Tests\Integrations\Laravel\V12_x;

class TelemetryTest extends \DDTrace\Tests\Integrations\Laravel\V9_x\TelemetryTest
{
    public static $database = "laravel12";

    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../../Frameworks/Laravel/Version_12_x/public/index.php';
    }
}
