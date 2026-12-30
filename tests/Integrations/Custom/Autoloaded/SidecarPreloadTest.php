<?php

namespace DDTrace\Tests\Integrations\Custom\Autoloaded;

final class SidecarPreloadTest extends SidecarPreloadTestCase
{
    /**
     * Workers which share a connection consume the acks of each other, in particular those which exit and wait for
     * their own. The others then assume that the sidecar does not keep up, and drop most feature flag exposures and
     * telemetry.
     */
    public function testWorkersDeliverTheirDataOnTheirOwnConnection()
    {
        $this->assertWorkersDoNotShareConnections($this->requestConcurrently(200 * self::WORKERS));

        $count = 10 * self::WORKERS;
        $this->resetRequestDumper();
        // The sidecar deduplicates exposures: use other subjects if this test is retried
        $this->requestConcurrently($count, 'subject=' . \uniqid() . '-');
        $this->assertSame($count, $this->countDeliveredExposures($count), 'Delivered exposures');
    }

    /**
     * A worker waits for the outstanding acks when it exits. On a connection it shares, they may never arrive.
     */
    public function testReplacedWorkersExitPromptlyAndConnectAgain()
    {
        $elapsed = $this->replaceWorkers($this->requestUntilAllWorkersAreUsed());
        $this->assertLessThan(5, $elapsed, 'Seconds until the used workers exited');
        // None of the new workers has handled a request
        $elapsed = $this->replaceWorkers($this->workerPids());
        $this->assertLessThan(5, $elapsed, 'Seconds until the unused workers exited');

        $this->assertWorkersDoNotShareConnections($this->requestConcurrently(10 * self::WORKERS));
    }

    /**
     * The master determined its own thread ID in the preload request.
     */
    public function testWorkersPublishTheirOwnThreadId()
    {
        foreach ($this->requestConcurrently(10 * self::WORKERS) as $report) {
            if (!$report['ffi']) {
                $this->markTestSkipped('The workers read the OTel thread context with FFI');
            }
            $this->assertSame((string) $report['pid'], $report['otel_thread_id']);
        }
    }

    private function assertWorkersDoNotShareConnections(array $reports)
    {
        $workers = $this->connectionsByWorker($reports);
        $this->assertGreaterThan(1, \count($workers));
        foreach ($workers as $pid => $connections) {
            $this->assertCount(1, $connections, "Sidecar connections of worker $pid");
        }
        $connections = \array_merge(...\array_values($workers));
        $this->assertSame($connections, \array_values(\array_unique($connections)), 'Workers share a connection');
    }

    /**
     * @return int How many different subjects the agent received an exposure for.
     */
    private function countDeliveredExposures($expected)
    {
        $subjects = [];
        $this->retrieveDumpedData(function ($request) use (&$subjects, $expected) {
            if (\strpos($request['uri'], '/exposures') !== false) {
                foreach (\json_decode($request['body'], true)['exposures'] as $exposure) {
                    $subjects[$exposure['subject']['id']] = true;
                }
            }
            return \count($subjects) >= $expected;
        });
        return \count($subjects);
    }

    /**
     * @return int[] The PIDs of the workers, each of which has handled a request.
     */
    private function requestUntilAllWorkersAreUsed()
    {
        $used = [];
        $start = \microtime(true);
        do {
            $used += $this->connectionsByWorker($this->requestConcurrently(2 * self::WORKERS));
            $workers = $this->workerPids();
            $unused = \array_diff($workers, \array_keys($used));
            // There are fewer workers while FPM replaces one which reached its request limit
            if (!$unused && \count($workers) === self::WORKERS) {
                return $workers;
            }
            // A worker from before the first request here may still be exiting, and then never handles one
        } while (\microtime(true) - $start < 30);
        $this->fail('Workers: ' . \implode(', ', $workers) . '; without a request: ' . \implode(', ', $unused));
    }

    /**
     * @param int[] $workers The PIDs of all current workers.
     * @return float Seconds until they have exited, and FPM has forked others.
     */
    private function replaceWorkers(array $workers)
    {
        $this->assertCount(self::WORKERS, $workers);
        $start = \microtime(true);
        foreach ($workers as $pid) {
            \posix_kill($pid, SIGQUIT);
        }
        do {
            \usleep(20000);
            $current = $this->workerPids();
            $elapsed = \microtime(true) - $start;
        } while ((\array_intersect($workers, $current) || \count($current) < self::WORKERS) && $elapsed < 30);
        return $elapsed;
    }

    private function workerPids()
    {
        $master = self::$appServer->getFpmPid();
        $children = (string) @\file_get_contents("/proc/$master/task/$master/children");
        return \array_values(\array_filter(\array_map('intval', \explode(' ', $children)), function ($pid) {
            return \strpos((string) @\file_get_contents("/proc/$pid/cmdline"), 'php-fpm: pool') === 0;
        }));
    }
}
