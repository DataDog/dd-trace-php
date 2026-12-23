<?php

namespace DDTrace\Tests\Integrations\Bref\Latest;

use Bref\Context\Context;
use Bref\Runtime\Invoker;
use DDTrace\Integrations\AwsSdk\AwsSdkIntegration;
use DDTrace\Tests\Common\IntegrationTestCase;

class BrefTest extends IntegrationTestCase
{
    const OUT_NOTIFY = ['direction:out', 'topic:notify', 'type:sqs'];

    protected function ddSetUp()
    {
        parent::ddSetUp();
        self::putEnvAndReloadConfig(['DD_DATA_STREAMS_ENABLED=true']);
        AwsSdkIntegration::takeCheckpointRecorded();
    }

    protected function ddTearDown()
    {
        self::putEnvAndReloadConfig(['DD_DATA_STREAMS_ENABLED']);
        parent::ddTearDown();
    }

    private static function dsmHash($context)
    {
        $bytes = base64_decode($context, true);
        return sprintf('%u', unpack('P', substr($bytes, 0, 8))[1]);
    }

    private static function onFreshPathway(callable $fn)
    {
        \DDTrace\Internal\dsm_push_pathway();
        try {
            return $fn();
        } finally {
            \DDTrace\Internal\dsm_pop_pathway();
        }
    }

    private static function producedContext(string $queue)
    {
        return self::onFreshPathway(function () use ($queue) {
            return \DDTrace\Internal\dsm_set_checkpoint(['direction:out', 'topic:' . $queue, 'type:sqs']);
        });
    }

    private static function record(string $queue, array $messageAttributes, string $body = 'order'): array
    {
        return [
            'messageId' => uniqid(),
            'body' => $body,
            'messageAttributes' => $messageAttributes,
            'eventSource' => 'aws:sqs',
            'eventSourceARN' => 'arn:aws:sqs:us-east-1:123456789012:' . $queue,
            'awsRegion' => 'us-east-1',
        ];
    }

    private static function stringCarrier(string $context): array
    {
        return ['_datadog' => [
            'dataType' => 'String',
            'stringValue' => json_encode(['dd-pathway-ctx-base64' => $context]),
        ]];
    }

    private static function invoke(array $event, callable $handler)
    {
        return (new Invoker())->invoke($handler, $event, new Context('request-id', 0, 'arn', ''));
    }

    private static function produceNotify(): string
    {
        return self::dsmHash(\DDTrace\Internal\dsm_set_checkpoint(self::OUT_NOTIFY));
    }

    public function testSqsRecordContinuesItsPathwayInTheHandler()
    {
        $sent = self::producedContext('orders');

        $inHandler = self::invoke(['Records' => [self::record('orders', self::stringCarrier($sent))]], function () {
            return self::produceNotify();
        });

        $expected = self::onFreshPathway(function () use ($sent) {
            \DDTrace\Internal\dsm_set_checkpoint(['direction:in', 'topic:orders', 'type:sqs'], $sent);
            return self::produceNotify();
        });
        $this->assertSame($expected, $inHandler);
    }

    public function testBinaryCarrierIsRead()
    {
        $sent = self::producedContext('orders');
        $attributes = ['_datadog' => [
            'dataType' => 'Binary',
            'binaryValue' => base64_encode(json_encode(['dd-pathway-ctx-base64' => $sent])),
        ]];

        $inHandler = self::invoke(['Records' => [self::record('orders', $attributes)]], function () {
            return self::produceNotify();
        });

        $expected = self::onFreshPathway(function () use ($sent) {
            \DDTrace\Internal\dsm_set_checkpoint(['direction:in', 'topic:orders', 'type:sqs'], $sent);
            return self::produceNotify();
        });
        $this->assertSame($expected, $inHandler);
    }

    public function testEachRecordGetsACheckpoint()
    {
        $checkpoints = [];
        $hook = \DDTrace\install_hook(
            'DDTrace\Internal\dsm_set_checkpoint',
            static function (\DDTrace\HookData $hook) use (&$checkpoints) {
                $checkpoints[] = [$hook->args[0], $hook->args[1] ?? null];
            }
        );
        $first = self::producedContext('orders');
        $second = self::producedContext('orders');
        $checkpoints = [];
        try {
            self::invoke(['Records' => [
                self::record('orders', self::stringCarrier($first)),
                self::record('orders', self::stringCarrier($second)),
                self::record('orders', []),
            ]], function () {
            });
        } finally {
            \DDTrace\remove_hook($hook);
        }

        $in = ['direction:in', 'topic:orders', 'type:sqs'];
        $this->assertSame([[$in, $first], [$in, $second], [$in, null]], $checkpoints);
    }

    public function testEachInvocationStartsAFreshPathway()
    {
        $sent = self::producedContext('orders');
        self::invoke(['Records' => [self::record('orders', self::stringCarrier($sent))]], function () {
        });

        $afterSqsInvocation = self::invoke(['source' => 'aws.events'], function () {
            return self::produceNotify();
        });

        $fresh = self::onFreshPathway(function () {
            return self::produceNotify();
        });
        $this->assertSame($fresh, $afterSqsInvocation);
    }

    public function testNonSqsRecordsAreIgnored()
    {
        $checkpoints = 0;
        $hook = \DDTrace\install_hook('DDTrace\Internal\dsm_set_checkpoint', static function () use (&$checkpoints) {
            $checkpoints++;
        });
        try {
            self::invoke(['Records' => [['eventSource' => 'aws:sns', 'Sns' => ['Message' => 'x']]]], function () {
            });
            self::invoke(['body' => 'http request'], function () {
            });
        } finally {
            \DDTrace\remove_hook($hook);
        }

        $this->assertSame(0, $checkpoints);
    }

    public function testPathwayIsPoppedWhenTheHandlerThrows()
    {
        $sent = self::producedContext('orders');
        $before = self::produceNotify();
        try {
            self::invoke(['Records' => [self::record('orders', self::stringCarrier($sent))]], function () {
                throw new \RuntimeException('handler failed');
            });
            $this->fail('the exception was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('handler failed', $e->getMessage());
        }

        $this->assertSame($before, self::produceNotify());
    }

    public function testMalformedRecordsDoNotBreakTheInvocation()
    {
        $result = self::invoke(['Records' => [
            'not a record',
            ['eventSource' => 'aws:sqs'],
            ['eventSource' => 'aws:sqs', 'eventSourceARN' => 'orders', 'messageAttributes' => 'x', 'body' => ['x']],
            self::record('orders', ['_datadog' => ['dataType' => 'Binary', 'binaryValue' => '%%%']]),
        ]], function () {
            return 'handled';
        });

        $this->assertSame('handled', $result);
    }

    public function testHandlerResultIsReturned()
    {
        $result = self::invoke(['Records' => [self::record('orders', [])]], function () {
            return ['batchItemFailures' => []];
        });

        $this->assertSame(['batchItemFailures' => []], $result);
    }

    private static function recordFlushes(callable $fn): array
    {
        $events = [];
        $hook = \DDTrace\install_hook('dd_trace_synchronous_flush', static function () use (&$events) {
            $events[] = 'flush';
        });
        try {
            $fn(function () use (&$events) {
                $events[] = 'handler';
            });
        } finally {
            \DDTrace\remove_hook($hook);
        }
        return $events;
    }

    public function testSqsInvocationIsFlushedAfterTheHandler()
    {
        $events = self::recordFlushes(function (callable $handler) {
            self::invoke(['Records' => [self::record('orders', [])]], $handler);
        });

        $this->assertSame(['handler', 'flush'], $events);
    }

    public function testInvocationThatSendsToSqsIsFlushed()
    {
        $events = self::recordFlushes(function (callable $handler) {
            self::invoke(['source' => 'aws.events'], function () use ($handler) {
                $handler();
                AwsSdkIntegration::setCheckpoint(self::OUT_NOTIFY, null, 0);
            });
        });

        $this->assertSame(['handler', 'flush'], $events);
    }

    public function testInvocationWithoutCheckpointsIsNotFlushed()
    {
        $events = self::recordFlushes(function (callable $handler) {
            self::invoke(['Records' => [self::record('orders', [])]], $handler);
            self::invoke(['source' => 'aws.events'], $handler);
            self::invoke(['Records' => [['eventSource' => 'aws:sns', 'Sns' => ['Message' => 'x']]]], $handler);
        });

        $this->assertSame(['handler', 'flush', 'handler', 'handler'], $events);
    }

    public function testInvocationIsFlushedWhenTheHandlerThrows()
    {
        $events = self::recordFlushes(function (callable $handler) {
            try {
                self::invoke(['Records' => [self::record('orders', [])]], function () use ($handler) {
                    $handler();
                    throw new \RuntimeException('handler failed');
                });
            } catch (\RuntimeException $e) {
            }
        });

        $this->assertSame(['handler', 'flush'], $events);
    }

    public function testNothingIsFlushedWhenDataStreamsIsDisabled()
    {
        self::putEnvAndReloadConfig(['DD_DATA_STREAMS_ENABLED=false']);
        $events = self::recordFlushes(function (callable $handler) {
            self::invoke(['Records' => [self::record('orders', [])]], $handler);
        });

        $this->assertSame(['handler'], $events);
    }
}
