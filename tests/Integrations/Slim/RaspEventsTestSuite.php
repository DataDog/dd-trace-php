<?php

namespace DDTrace\Tests\Integrations\Slim;

use DDTrace\Tests\Common\AppsecTestCase;
use DDTrace\Tests\Frameworks\Util\Request\GetSpec;
use datadog\appsec\AppsecStatus;

abstract class RaspEventsTestSuite extends AppsecTestCase
{
    public function testWhenRequestIsBlockedSlimPageIsNotDisplayed()
    {
        $eventToBlock = [
            "rasp_rule" => "lfi",
            0 => [
              "server.io.fs.file" => "index.php"
            ],
            "eventName" => "push_addresses"
        ];
        AppsecStatus::getInstance()->simulateBlockOnEvent($eventToBlock);
        $response = $this->call(
            GetSpec::create('Rasp endpoint', "/rasp?data=index.php")
        );

        $events = AppsecStatus::getInstance()->getEvents(['push_addresses'], ['server.io.fs.file']);
        $this->assertCount(1, $events);
        $this->assertFalse(strpos($response, 'Rasp page'), 'controller output should not reach the client when AppSec blocks');
    }
}
