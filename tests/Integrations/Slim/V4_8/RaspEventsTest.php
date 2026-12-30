<?php

namespace DDTrace\Tests\Integrations\Slim\V4_8;

use DDTrace\Tests\Integrations\Slim\RaspEventsTestSuite;

/**
 * @group appsec
 */
class RaspEventsTest extends RaspEventsTestSuite
{
    public static function getAppIndexScript()
    {
        return __DIR__ . '/../../../Frameworks/Slim/Version_4_8/public/index.php';
    }
}
