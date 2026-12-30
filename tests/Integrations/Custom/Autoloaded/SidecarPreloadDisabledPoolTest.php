<?php

namespace DDTrace\Tests\Integrations\Custom\Autoloaded;

/**
 * The tracer is only disabled for the pool: it is active in the FPM master.
 */
final class SidecarPreloadDisabledPoolTest extends SidecarPreloadTestCase
{
    protected static function getInis()
    {
        return array_merge(parent::getInis(), ['ddtrace.disable' => '1']);
    }

    public function testWorkersDoNotKeepTheConnectionOfTheMaster()
    {
        $workers = $this->connectionsByWorker($this->requestConcurrently(10 * self::WORKERS));

        $this->assertGreaterThan(1, \count($workers));
        foreach ($workers as $pid => $connections) {
            $this->assertSame([], $connections, "Sidecar connections of worker $pid");
        }
    }
}
