<?php

namespace DDTrace\Tests\Integrations\AwsSdk\Latest;

use Aws\CommandInterface;
use Aws\Middleware;
use Aws\MockHandler;
use Aws\Result;
use Aws\Sqs\SqsClient;
use DDTrace\Integrations\AwsSdk\AwsSdkIntegration;
use DDTrace\Integrations\Bref\BrefIntegration;
use DDTrace\Tests\Common\IntegrationTestCase;
use GuzzleHttp\Psr7\Utils;

class AwsSdkTest extends IntegrationTestCase
{
    const QUEUE_URL = 'http://localhost:4566/000000000000/orders';

    private $sent = [];

    protected function ddSetUp()
    {
        parent::ddSetUp();
        self::putEnvAndReloadConfig(['DD_DATA_STREAMS_ENABLED=true']);
        $this->sent = [];
    }

    protected function ddTearDown()
    {
        self::putEnvAndReloadConfig(['DD_DATA_STREAMS_ENABLED']);
        parent::ddTearDown();
    }

    private function client(int $results = 1): SqsClient
    {
        $mock = new MockHandler();
        for ($i = 0; $i < $results; $i++) {
            $mock->append(new Result(['MessageId' => (string)$i]));
        }
        $client = new SqsClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $mock,
        ]);
        $client->getHandlerList()->appendSign(Middleware::tap(function (CommandInterface $command) {
            $this->sent[] = $command->toArray();
        }));
        return $client;
    }

    private static function dsmContext(array $attributes)
    {
        if (!isset($attributes['_datadog'])) {
            return null;
        }
        return json_decode($attributes['_datadog']['StringValue'], true)['dd-pathway-ctx-base64'] ?? null;
    }

    private static function dsmHash($context)
    {
        $bytes = base64_decode($context, true);
        return sprintf('%u', unpack('P', substr($bytes, 0, 8))[1]);
    }

    private static function dsmHashOnFreshPathway(array $edgeTags)
    {
        \DDTrace\Internal\dsm_push_pathway();
        try {
            return self::dsmHash(\DDTrace\Internal\dsm_set_checkpoint($edgeTags));
        } finally {
            \DDTrace\Internal\dsm_pop_pathway();
        }
    }

    private function withFreshPathway(callable $fn)
    {
        \DDTrace\Internal\dsm_push_pathway();
        try {
            $fn();
        } finally {
            \DDTrace\Internal\dsm_pop_pathway();
        }
    }

    private function assertProduceCheckpointWithoutContext(callable $send)
    {
        $probe = ['type:probe'];
        $actual = null;
        $this->withFreshPathway(function () use ($send, $probe, &$actual) {
            $send();
            $actual = self::dsmHash(\DDTrace\Internal\dsm_set_checkpoint($probe));
        });

        \DDTrace\Internal\dsm_push_pathway();
        try {
            \DDTrace\Internal\dsm_set_checkpoint(['direction:out', 'topic:orders', 'type:sqs']);
            $expected = self::dsmHash(\DDTrace\Internal\dsm_set_checkpoint($probe));
        } finally {
            \DDTrace\Internal\dsm_pop_pathway();
        }

        $this->assertSame($expected, $actual);
    }

    public function testSendMessageSetsProduceCheckpoint()
    {
        $this->withFreshPathway(function () {
            $this->client()->sendMessage([
                'QueueUrl' => self::QUEUE_URL,
                'MessageBody' => 'order',
                'MessageAttributes' => ['tenant' => ['DataType' => 'String', 'StringValue' => 'acme']],
            ]);
        });

        $this->assertCount(1, $this->sent);
        $attributes = $this->sent[0]['MessageAttributes'];
        $this->assertSame(['DataType' => 'String', 'StringValue' => 'acme'], $attributes['tenant']);
        $this->assertSame('String', $attributes['_datadog']['DataType']);
        $this->assertSame(
            self::dsmHashOnFreshPathway(['direction:out', 'topic:orders', 'type:sqs']),
            self::dsmHash(self::dsmContext($attributes))
        );
    }

    public function testSendMessageAsyncSetsProduceCheckpoint()
    {
        $this->withFreshPathway(function () {
            $this->client()->sendMessageAsync([
                'QueueUrl' => 'https://sqs.us-east-1.amazonaws.com/123456789012/orders.fifo',
                'MessageBody' => 'order',
                'MessageGroupId' => 'g',
            ])->wait();
        });

        $this->assertSame(
            self::dsmHashOnFreshPathway(['direction:out', 'topic:orders.fifo', 'type:sqs']),
            self::dsmHash(self::dsmContext($this->sent[0]['MessageAttributes']))
        );
    }

    public function testSendMessageBatchSetsACheckpointPerEntry()
    {
        $this->withFreshPathway(function () {
            $this->client()->sendMessageBatch([
                'QueueUrl' => self::QUEUE_URL,
                'Entries' => [
                    ['Id' => 'a', 'MessageBody' => 'first'],
                    ['Id' => 'b', 'MessageBody' => 'second'],
                ],
            ]);
        });

        $expected = self::dsmHashOnFreshPathway(['direction:out', 'topic:orders', 'type:sqs']);
        foreach ($this->sent[0]['Entries'] as $entry) {
            $this->assertSame($expected, self::dsmHash(self::dsmContext($entry['MessageAttributes'])));
        }
    }

    public function testMessageWithTenAttributesIsSentUnchanged()
    {
        $attributes = [];
        for ($i = 0; $i < 10; $i++) {
            $attributes["a$i"] = ['DataType' => 'String', 'StringValue' => (string)$i];
        }

        $this->assertProduceCheckpointWithoutContext(function () use ($attributes) {
            $this->client()->sendMessage([
                'QueueUrl' => self::QUEUE_URL,
                'MessageBody' => 'order',
                'MessageAttributes' => $attributes,
            ]);
        });

        $this->assertSame($attributes, $this->sent[0]['MessageAttributes']);
    }

    public function testBinaryDatadogAttributeIsSentUnchanged()
    {
        $attributes = ['_datadog' => ['DataType' => 'Binary', 'BinaryValue' => 'app-data']];

        $this->assertProduceCheckpointWithoutContext(function () use ($attributes) {
            $this->client()->sendMessage([
                'QueueUrl' => self::QUEUE_URL,
                'MessageBody' => 'order',
                'MessageAttributes' => $attributes,
            ]);
        });

        $this->assertSame($attributes, $this->sent[0]['MessageAttributes']);
    }

    public function testMessageWithAStreamAttributeIsSentUnchanged()
    {
        $attributes = ['blob' => ['DataType' => 'Binary', 'BinaryValue' => Utils::streamFor('bytes')]];

        $this->assertProduceCheckpointWithoutContext(function () use ($attributes) {
            $this->client()->sendMessage([
                'QueueUrl' => self::QUEUE_URL,
                'MessageBody' => 'order',
                'MessageAttributes' => $attributes,
            ]);
        });

        $this->assertSame(['blob'], array_keys($this->sent[0]['MessageAttributes']));
    }

    public function testBatchIsSentUnchangedWhenAnEntryHasAStreamAttribute()
    {
        $this->withFreshPathway(function () {
            $this->client()->sendMessageBatch([
                'QueueUrl' => self::QUEUE_URL,
                'Entries' => [
                    [
                        'Id' => 'stream',
                        'MessageBody' => 'first',
                        'MessageAttributes' => [
                            'blob' => ['DataType' => 'Binary', 'BinaryValue' => Utils::streamFor('bytes')],
                        ],
                    ],
                    ['Id' => 'plain', 'MessageBody' => 'second'],
                ],
            ]);
        });

        $this->assertSame(['blob'], array_keys($this->sent[0]['Entries'][0]['MessageAttributes']));
        $this->assertArrayNotHasKey('MessageAttributes', $this->sent[0]['Entries'][1]);
    }

    public function testExistingDatadogAttributeKeepsItsOtherKeys()
    {
        $this->withFreshPathway(function () {
            $this->client()->sendMessage([
                'QueueUrl' => self::QUEUE_URL,
                'MessageBody' => 'order',
                'MessageAttributes' => [
                    '_datadog' => [
                        'DataType' => 'String',
                        'StringValue' => '{"x-datadog-trace-id":"1","dd-pathway-ctx-base64":"stale"}',
                    ],
                ],
            ]);
        });

        $carrier = json_decode($this->sent[0]['MessageAttributes']['_datadog']['StringValue'], true);
        $this->assertSame('1', $carrier['x-datadog-trace-id']);
        $this->assertSame(
            self::dsmHashOnFreshPathway(['direction:out', 'topic:orders', 'type:sqs']),
            self::dsmHash($carrier['dd-pathway-ctx-base64'])
        );
    }

    public function testBatchEntryWithTenAttributesIsSentUnchanged()
    {
        $attributes = [];
        for ($i = 0; $i < 10; $i++) {
            $attributes["a$i"] = ['DataType' => 'String', 'StringValue' => (string)$i];
        }

        $this->withFreshPathway(function () use ($attributes) {
            $this->client()->sendMessageBatch([
                'QueueUrl' => self::QUEUE_URL,
                'Entries' => [
                    ['Id' => 'full', 'MessageBody' => 'first', 'MessageAttributes' => $attributes],
                    ['Id' => 'room', 'MessageBody' => 'second'],
                ],
            ]);
        });

        $this->assertSame($attributes, $this->sent[0]['Entries'][0]['MessageAttributes']);
        $this->assertNotNull(self::dsmContext($this->sent[0]['Entries'][1]['MessageAttributes']));
    }

    public function testMessageThatWouldExceedThePayloadLimitIsSentUnchanged()
    {
        $body = str_repeat('x', AwsSdkIntegration::SQS_LEGACY_QUEUE_MAX_PAYLOAD_BYTES - 10);

        $this->withFreshPathway(function () use ($body) {
            $this->client()->sendMessage([
                'QueueUrl' => self::QUEUE_URL,
                'MessageBody' => $body,
            ]);
        });

        $this->assertArrayNotHasKey('MessageAttributes', $this->sent[0]);
    }

    public function testBatchEntriesAreSentUnchangedWhenTheBatchWouldExceedThePayloadLimit()
    {
        $this->withFreshPathway(function () {
            $this->client()->sendMessageBatch([
                'QueueUrl' => self::QUEUE_URL,
                'Entries' => [
                    ['Id' => 'a', 'MessageBody' => 'first'],
                    ['Id' => 'b', 'MessageBody' => str_repeat('x', AwsSdkIntegration::SQS_LEGACY_QUEUE_MAX_PAYLOAD_BYTES - 20)],
                ],
            ]);
        });

        foreach ($this->sent[0]['Entries'] as $entry) {
            $this->assertArrayNotHasKey('MessageAttributes', $entry);
        }
    }

    public function testClientsFromTheSdkFactoryGetCheckpoints()
    {
        $mock = new MockHandler([new Result(['MessageId' => '1'])]);
        $sdk = new \Aws\Sdk([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $mock,
        ]);
        $client = $sdk->createSqs();
        $client->getHandlerList()->appendSign(Middleware::tap(function (CommandInterface $command) {
            $this->sent[] = $command->toArray();
        }));

        $this->withFreshPathway(function () use ($client) {
            $client->sendMessage(['QueueUrl' => self::QUEUE_URL, 'MessageBody' => 'order']);
        });

        $this->assertNotNull(self::dsmContext($this->sent[0]['MessageAttributes']));
    }

    public function testQueueNames()
    {
        $this->assertSame('orders', AwsSdkIntegration::queueName('https://sqs.us-east-1.amazonaws.com/123456789012/orders'));
        $this->assertSame('orders.fifo', AwsSdkIntegration::queueName('https://sqs.us-east-1.amazonaws.com/123456789012/orders.fifo'));
        $this->assertSame('orders', AwsSdkIntegration::queueName('http://localhost:4566/queue/us-east-1/000000000000/orders/'));
        $this->assertSame('orders', AwsSdkIntegration::queueName('orders'));
        $this->assertSame('', AwsSdkIntegration::queueName(''));
    }

    public function testSizeCountsBodyAttributesAndFifoIds()
    {
        $this->assertSame(
            strlen('order') + strlen('tenant') + strlen('DataType') + strlen('String')
                + strlen('StringValue') + strlen('acme') + strlen('g') + strlen('d'),
            AwsSdkIntegration::messageSize(
                'order',
                ['tenant' => ['DataType' => 'String', 'StringValue' => 'acme']],
                ['g', 'd', null]
            )
        );
    }

    public function testNothingIsAddedWhenDataStreamsIsDisabled()
    {
        self::putEnvAndReloadConfig(['DD_DATA_STREAMS_ENABLED=false']);
        $this->client()->sendMessage(['QueueUrl' => self::QUEUE_URL, 'MessageBody' => 'order']);

        $this->assertArrayNotHasKey('MessageAttributes', $this->sent[0]);
    }

    public function testOtherOperationsAreUnchanged()
    {
        $this->client()->getQueueUrl(['QueueName' => 'orders']);

        $this->assertSame(['QueueName' => 'orders'], array_intersect_key($this->sent[0], ['QueueName' => 1]));
        $this->assertArrayNotHasKey('MessageAttributes', $this->sent[0]);
    }

    private static function checkpointSizes(callable $fn): array
    {
        $sizes = [];
        $hook = \DDTrace\install_hook(
            'DDTrace\Internal\dsm_set_checkpoint',
            static function (\DDTrace\HookData $hook) use (&$sizes) {
                $sizes[] = [$hook->args[0][0], $hook->args[2]];
            }
        );
        try {
            \DDTrace\Internal\dsm_push_pathway();
            try {
                $fn();
            } finally {
                \DDTrace\Internal\dsm_pop_pathway();
            }
        } finally {
            \DDTrace\remove_hook($hook);
        }
        return $sizes;
    }

    private static function lambdaRecord(array $message): array
    {
        $attributes = [];
        foreach ($message['MessageAttributes'] ?? [] as $name => $attribute) {
            $attributes[$name] = ['dataType' => $attribute['DataType']];
            if (isset($attribute['StringValue'])) {
                $attributes[$name]['stringValue'] = $attribute['StringValue'];
            }
            if (isset($attribute['BinaryValue'])) {
                $attributes[$name]['binaryValue'] = base64_encode($attribute['BinaryValue']);
            }
        }
        return [
            'body' => $message['MessageBody'],
            'messageAttributes' => $attributes,
            'attributes' => array_intersect_key($message, ['MessageGroupId' => 1, 'MessageDeduplicationId' => 1]),
            'eventSource' => 'aws:sqs',
            'eventSourceARN' => 'arn:aws:sqs:us-east-1:123456789012:orders',
        ];
    }

    private function assertConsumeSizeMatches(array $producedSizes, array $sentMessages)
    {
        $consumedSizes = self::checkpointSizes(function () use ($sentMessages) {
            BrefIntegration::setSqsConsumeCheckpoints(['Records' => array_map([self::class, 'lambdaRecord'], $sentMessages)]);
        });

        $this->assertCount(count($sentMessages), $producedSizes);
        $this->assertSame(
            array_column($producedSizes, 1),
            array_column($consumedSizes, 1)
        );
    }

    public function testProduceAndConsumeReportTheSameSize()
    {
        $produced = self::checkpointSizes(function () {
            $this->client()->sendMessage([
                'QueueUrl' => 'https://sqs.us-east-1.amazonaws.com/123456789012/orders.fifo',
                'MessageBody' => 'order',
                'MessageGroupId' => 'g',
                'MessageDeduplicationId' => 'd',
                'MessageAttributes' => [
                    'tenant' => ['DataType' => 'String', 'StringValue' => 'acme'],
                    'blob' => ['DataType' => 'Binary', 'BinaryValue' => 'bytes'],
                    '_datadog' => ['DataType' => 'String', 'StringValue' => '{"x-datadog-trace-id":"1"}'],
                ],
            ]);
        });

        $this->assertConsumeSizeMatches($produced, [$this->sent[0]]);
    }

    public function testProduceAndConsumeReportTheSameSizeForABatch()
    {
        $produced = self::checkpointSizes(function () {
            $this->client()->sendMessageBatch([
                'QueueUrl' => self::QUEUE_URL,
                'Entries' => [
                    ['Id' => 'a', 'MessageBody' => 'first'],
                    ['Id' => 'b', 'MessageBody' => 'second', 'MessageAttributes' => [
                        'tenant' => ['DataType' => 'String', 'StringValue' => 'acme'],
                    ]],
                ],
            ]);
        });

        $this->assertConsumeSizeMatches($produced, $this->sent[0]['Entries']);
    }

    public function testMessagesSentWithoutContextReportTheirOwnSize()
    {
        $produced = self::checkpointSizes(function () {
            $this->client()->sendMessageBatch([
                'QueueUrl' => self::QUEUE_URL,
                'Entries' => [
                    ['Id' => 'a', 'MessageBody' => 'first'],
                    [
                        'Id' => 'b',
                        'MessageBody' => str_repeat('x', AwsSdkIntegration::SQS_LEGACY_QUEUE_MAX_PAYLOAD_BYTES - 20),
                    ],
                ],
            ]);
        });

        $this->assertArrayNotHasKey('MessageAttributes', $this->sent[0]['Entries'][0]);
        $this->assertConsumeSizeMatches($produced, $this->sent[0]['Entries']);
    }
}
