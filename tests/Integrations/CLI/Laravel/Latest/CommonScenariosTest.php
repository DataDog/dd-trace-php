<?php

namespace DDTrace\Tests\Integrations\CLI\Laravel\Latest;

class CommonScenariosTest extends \DDTrace\Tests\Integrations\CLI\Laravel\V12_X\CommonScenariosTest
{
    protected function getScriptLocation()
    {
        return __DIR__ . '/../../../../Frameworks/Laravel/Latest/artisan';
    }
}
