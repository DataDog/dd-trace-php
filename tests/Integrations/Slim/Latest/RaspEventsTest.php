<?php

namespace DDTrace\Tests\Integrations\Slim\Latest;

use DDTrace\Tests\Integrations\Slim\RaspEventsTestSuite;

/**
 * @group appsec
 */
class RaspEventsTest extends RaspEventsTestSuite
{
    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../../Frameworks/Slim/Latest/public/index.php';
    }
}
