<?php

namespace DDTrace\Tests\Integrations\Kafka;

use DDTrace\Tests\Common\IntegrationTestCase;

class KafkaTest extends IntegrationTestCase
{
    private static $host = 'kafka-integration';
    private static $port = '9092';

    const FIELDS_TO_IGNORE = [
        'metrics.php.compilation.total_time_ms',
        'metrics.php.memory.peak_usage_bytes',
        'metrics.php.memory.peak_real_usage_bytes',
        'meta.error.stack',
        'metrics.messaging.kafka.message_offset',
        // Kafka generates a cluster id for each new cluster
        'meta.messaging.kafka.cluster_id',
    ];

    public static function getTestedLibrary()
    {
        return 'ext-rdkafka';
    }

    public static function ddSetUpBeforeClass()
    {
        parent::ddSetUpBeforeClass();
        // Ensure topics (test-lowlevel and test-highlevel) are created
        $conf = new \RdKafka\Conf();
        $conf->set('bootstrap.servers', self::$host . ':' . self::$port);
        $producer = new \RdKafka\Producer($conf);
        $topicConf = new \RdKafka\TopicConf();
        $topicConf->set('message.timeout.ms', (string) 30000);
        $topicConf->set('request.required.acks', (string) -1);
        $topicConf->set('request.timeout.ms', (string) 5000);
        $topicLowLevel = $producer->newTopic('test-lowlevel', $topicConf);
        $topicHighLevel = $producer->newTopic('test-highlevel', $topicConf);
        $topicDsm = $producer->newTopic('test-dsm', $topicConf);
        $topicClusterId = $producer->newTopic('test-cluster-id', $topicConf);
        $topicDefaultConf = $producer->newTopic('test-default-conf', $topicConf);
        $producer->getMetadata(false, $topicLowLevel, 5000);
        $producer->getMetadata(false, $topicHighLevel, 5000);
        $producer->getMetadata(false, $topicDsm, 5000);
        $producer->getMetadata(false, $topicClusterId, 5000);
        $producer->getMetadata(false, $topicDefaultConf, 5000);
    }

    /**
     * librdkafka has the cluster id once a client has had a metadata response. Delivery reports
     * and offset commit callbacks only come after one, so the integration's backlogs carry it.
     */
    public function testClusterId()
    {
        $output = $this->executeCli(__DIR__ . '/scripts/cluster-id.php', [], [], 'test-cluster-id', true);

        $this->assertRegularExpression("/^unreachable producer: NULL$/m", $output);
        $this->assertRegularExpression("/^delivery report: '[A-Za-z0-9_-]+'$/m", $output);
        preg_match("/^delivery report: ('[A-Za-z0-9_-]+')$/m", $output, $matches);
        foreach (['flushed producer', 'low-level consumer', 'consumer', 'offset commit callback'] as $client) {
            $this->assertRegularExpression('/^' . $client . ': ' . preg_quote($matches[1], '/') . '$/m', $output);
        }
        $this->assertRegularExpression("/^closed consumer: NULL$/m", $output);
        $this->assertRegularExpression("/^other object: TypeError$/m", $output);
    }

    const DSM_ENV = [
        'DD_DATA_STREAMS_ENABLED' => 'true',
        'DD_SERVICE' => 'kafka_test',
        'DD_ENV' => 'dsm-test',
        'DD_EXPERIMENTAL_PROPAGATE_PROCESS_TAGS_ENABLED' => 'false',
        'DD_TRACE_CLI_ENABLED' => 'true',
        'DD_TRACE_GENERATE_ROOT_SPAN' => 'false',
        'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
        'DD_TRACE_EXEC_ENABLED' => 'false',
    ];

    /**
     * A produced message carries the Data Streams Monitoring pathway context, and the consumer
     * receives it. Both checkpoints name the Kafka cluster, as the Java tracer's do; how their
     * tags are hashed is covered by components-rs/data_streams.rs.
     */
    public function testDataStreamsContextPropagation()
    {
        $scripts = __DIR__ . '/scripts';
        list(, $producerOutput) = $this->inCli("$scripts/producer-dsm.php", self::DSM_ENV, [], 'test-dsm', true);
        // The integration wraps the application's delivery report callback to record produce
        // offsets; the application's own callback still runs.
        $this->assertStringContains('delivered: true', $producerOutput);
        $produce = '/^checkpoint: direction:out,kafka_cluster_id:([A-Za-z0-9_-]+),topic:test-dsm,type:kafka'
            . ' -> (\d+)$/m';
        $this->assertRegularExpression($produce, $producerOutput);
        preg_match($produce, $producerOutput, $produced);
        list(, $output) = $this->inCli("$scripts/consumer-dsm.php", self::DSM_ENV, [], 'test-dsm', true);

        $this->assertRegularExpression('/^dsm-context: (\\S+)$/m', $output);
        preg_match('/^dsm-context: (\\S+)$/m', $output, $matches);
        $bytes = base64_decode($matches[1], true);
        $this->assertNotFalse($bytes);
        $this->assertSame($produced[2], sprintf('%u', unpack('P', substr($bytes, 0, 8))[1]));
        $this->assertRegularExpression(
            '/^checkpoint: direction:in,group:consumer-dsm,kafka_cluster_id:' . preg_quote($produced[1], '/')
                . ',topic:test-dsm,type:kafka -> \d+$/m',
            $output
        );
    }

    /**
     * The integration reads a client's cluster id from librdkafka once a second, per client, and
     * every time while the client has none.
     */
    public function testClusterIdCachedPerClient()
    {
        $output = $this->executeCli(
            __DIR__ . '/scripts/cluster-id-cache.php',
            self::DSM_ENV,
            [],
            'test-cluster-id',
            true
        );
        $this->assertRegularExpression('/^connected: 1 reads for 5 produces, 5 tagged$/m', $output);
        $this->assertRegularExpression('/^other bootstrap servers: 1 reads for 5 produces, 5 tagged$/m', $output);
        $this->assertRegularExpression('/^unreachable: 5 reads for 5 produces, 0 tagged$/m', $output);
        $this->assertRegularExpression('/^connected after expiry: 1 reads for 1 produces, 1 tagged$/m', $output);
        $this->assertRegularExpression(
            '/^connected after clock stepped back: 1 reads for 1 produces, 1 tagged$/m',
            $output
        );
    }

    /**
     * A consumer exceeding its topic tag cap resets and still tags checkpoints accurately.
     */
    public function testDataStreamsConsumeTagsCap()
    {
        $run = uniqid();
        $script = __DIR__ . '/scripts/dsm-consume-tags-cap.php';
        $topics = 2 * \DDTrace\Integrations\Kafka\KafkaIntegration::DSM_CONSUME_TAGS_TOPICS + 1;
        foreach (['consume', 'queue'] as $mode) {
            $output = $this->executeCli($script, self::DSM_ENV, [], [$mode, $run], true);
            $this->assertRegularExpression("/^cluster id: '[A-Za-z0-9_-]+'$/m", $output);
            $this->assertStringContains('checkpoints: ' . (2 * $topics) . "\n", $output);
            $this->assertStringContains("wrong: 0\n", $output);
            $this->assertStringContains(
                'kept at most: ' . \DDTrace\Integrations\Kafka\KafkaIntegration::DSM_CONSUME_TAGS_TOPICS . "\n",
                $output
            );
        }
    }

    /**
     * DSM enabled at runtime checkpoints clients and topics created while it was off.
     */
    public function testDataStreamsEnabledAtRuntime()
    {
        $run = uniqid();
        $env = ['DD_DATA_STREAMS_ENABLED' => 'false'] + self::DSM_ENV;
        list(, $output) = $this->inCli(__DIR__ . '/scripts/dsm-enabled-at-runtime.php', $env, [], $run, true);
        list($off, $on) = explode("dsm on\n", $output, 2) + [1 => ''];

        $this->assertStringNotContains('checkpoint:', $off);
        $this->assertStringContains("consumer consumed dsm off: no context\n", $off);
        $this->assertStringContains("queue consumed dsm off: no context\n", $off);

        $this->assertStringContains("consumer consumed dsm on: context\n", $on);
        $this->assertStringContains("queue consumed dsm on: context\n", $on);
        $topic = ',topic:test-dsm-runtime-' . $run . ',type:kafka -> \d+$/m';
        $cluster = 'kafka_cluster_id:[A-Za-z0-9_-]+';
        preg_match_all('/^checkpoint: /m', $on, $checkpoints);
        $this->assertCount(3, $checkpoints[0], $output);
        $this->assertRegularExpression("/^checkpoint: direction:out,$cluster$topic", $on);
        $this->assertRegularExpression("/^checkpoint: direction:in,group:dsm-runtime-$run,$cluster$topic", $on);
        $this->assertRegularExpression(
            "/^checkpoint: direction:in,group:dsm-runtime-queue-$run,$cluster$topic",
            $on
        );
    }

    /**
     * Producer, consumer, and queue checkpoints each carry their message's topic tags.
     */
    public function testDataStreamsCheckpointTagsPerTopic()
    {
        $run = uniqid();
        $script = __DIR__ . '/scripts/dsm-topics.php';
        $checkpoints = '/^checkpoint: (.*) -> (\d+)$/m';
        $hashes = [];
        foreach (['produce', 'consume', 'queue'] as $mode) {
            list(, $output) = $this->inCli($script, self::DSM_ENV, [], [$mode, $run], true);
            if ($mode !== 'produce') {
                $this->assertStringContains('missing: none', $output);
            }
            preg_match_all($checkpoints, $output, $matches, PREG_SET_ORDER);
            if ($mode === 'produce') {
                $this->assertCount(4, $matches, $output);
            }
            $byTopic = [];
            foreach ($matches as list(, $tags, $hash)) {
                $this->assertRegularExpression(
                    '/^direction:' . ($mode === 'produce' ? 'out' : 'in,group:dsm-topics-' . $run)
                        . ',kafka_cluster_id:[A-Za-z0-9_-]+,topic:test-dsm-[ab]-' . $run . ',type:kafka$/',
                    $tags
                );
                preg_match('/topic:([^,]+)/', $tags, $topic);
                $byTopic[$topic[1]][$hash] = true;
            }
            // Each topic's messages have one pathway, and the two topics different ones.
            $this->assertCount(2, $byTopic, $output);
            foreach ($byTopic as $topic => $topicHashes) {
                $this->assertCount(1, $topicHashes, $output);
                $hashes[$mode][$topic] = array_keys($topicHashes)[0];
            }
            $this->assertCount(2, array_unique($hashes[$mode]), $output);
        }
        // Both consumers read the same messages with the same tags.
        ksort($hashes['consume']);
        ksort($hashes['queue']);
        $this->assertSame($hashes['consume'], $hashes['queue']);
    }

    /**
     * Application headers precede integration headers; payload size counts payload, key, and headers.
     */
    public function testDataStreamsHeadersAndPayloadSize()
    {
        list(, $output) = $this->inCli(__DIR__ . '/scripts/dsm-headers.php', self::DSM_ENV, [], uniqid(), true);
        $this->assertSame(2, preg_match_all('/^produce size: (\d+)$/m', $output, $produced), $output);
        $this->assertSame(2, preg_match_all('/^consume size: (\d+)$/m', $output, $consumed), $output);
        $this->assertRegularExpression('/^with headers: (\{.*\})$/m', $output);
        $this->assertRegularExpression('/^without headers: (\{.*\})$/m', $output);
        preg_match('/^with headers: (\{.*\})$/m', $output, $with);
        preg_match('/^without headers: (\{.*\})$/m', $output, $without);
        $with = json_decode($with[1], true);
        $without = json_decode($without[1], true);
        $size = function (array $headers) {
            $size = 0;
            foreach ($headers as $name => $value) {
                $size += strlen((string) $name) + strlen((string) $value);
            }
            return $size;
        };
        $context = 'dd-pathway-ctx-base64';

        $keys = array_keys($with);
        $this->assertSame(
            ['x-datadog-trace-id', $context, 'user', 'x-datadog-parent-id'],
            array_values(array_intersect($keys, ['x-datadog-trace-id', $context, 'user', 'x-datadog-parent-id']))
        );
        $this->assertNotSame('42', $with['x-datadog-trace-id']);
        $this->assertNotSame('application context', $with[$context]);
        $this->assertSame('value', $with['user']);
        $keys = array_keys($without);
        $this->assertSame($context, end($keys));
        $this->assertArrayHasKey('x-datadog-parent-id', $without);

        $sent = $with;
        $sent[$context] = 'application context';
        $sent['empty'] = '';
        $this->assertEquals(strlen('with headers') + strlen('key') + $size($sent), $produced[1][0]);
        $sent = $without;
        unset($sent[$context]);
        $this->assertEquals(strlen('without headers') + $size($sent), $produced[1][1]);
        $this->assertEquals(strlen('with headers') + strlen('key') + $size($with), $consumed[1][0]);
        $this->assertEquals(strlen('without headers') + $size($without), $consumed[1][1]);
    }

    /**
     * A header's size is that of its name and value as strings, whatever their types.
     */
    public function testHeadersSize()
    {
        $method = new \ReflectionMethod(\DDTrace\Integrations\Kafka\KafkaIntegration::class, 'headersSize');
        $method->setAccessible(true);
        $cases = [
            [],
            ['name' => 'value'],
            [5 => 'integer name', 'null' => null, 'integer' => 42, 'float' => 1.5, 'true' => true, 'false' => false],
            ['dd-pathway-ctx-base64' => 'application context', '' => ''],
        ];
        foreach ($cases as $headers) {
            $expected = 0;
            foreach ($headers as $name => $value) {
                $expected += strlen((string) $name) + strlen((string) $value);
            }
            $this->assertSame($expected, $method->invoke(null, $headers), json_encode($headers));
        }
        $this->assertSame(0, $method->invoke(null, null));
    }

    /**
     * A producer that has not had its brokers' answer yet gets the cluster id another process read
     * from a client with the same bootstrap servers, through the sidecar.
     */
    public function testClusterIdSharedBetweenProcesses()
    {
        $learned = $this->executeCli(__DIR__ . '/scripts/cluster-id-shared.php', self::DSM_ENV, [], 'learn', true);
        $this->assertRegularExpression("/^learn: '[A-Za-z0-9_-]+'$/m", $learned);
        preg_match("/^learn: ('[A-Za-z0-9_-]+')$/m", $learned, $matches);
        $read = $this->executeCli(__DIR__ . '/scripts/cluster-id-shared.php', self::DSM_ENV, [], 'read', true);
        $this->assertRegularExpression('/^read: ' . preg_quote($matches[1], '/') . '$/m', $read);
    }

    /**
     * Without DSM, a producer shares the cluster id once a flush has delivered its messages, so
     * that a producer created per request has it from its first produce on. The bootstrap
     * servers, spelled with their protocol, are shared by no other test.
     */
    public function testClusterIdSharedAfterFlush()
    {
        $brokers = 'PLAINTEXT://kafka-integration:9092';
        $env = ['DD_DATA_STREAMS_ENABLED' => 'false', 'DD_TRACE_CLI_ENABLED' => 'true'];
        $flushed = $this->executeCli(__DIR__ . '/scripts/cluster-id-shared.php', $env, [], ['flush', $brokers], true);
        $this->assertRegularExpression('/^flush: 0$/m', $flushed);
        $read = $this->executeCli(__DIR__ . '/scripts/cluster-id-shared.php', $env, [], ['read', $brokers], true);
        $this->assertRegularExpression("/^read: '[A-Za-z0-9_-]+'$/m", $read);
    }

    /**
     * A producer whose brokers never answer waits for the cluster id on its first produce only:
     * waiting on every produce would hold up all of them for as long as the brokers stay down.
     */
    public function testOnlyTheFirstProduceWaitsForTheClusterId()
    {
        $output = $this->executeCli(
            __DIR__ . '/scripts/producer-unreachable.php',
            self::DSM_ENV,
            [],
            'test-cluster-id',
            true
        );
        $this->assertRegularExpression('/^produce times: \d+( \d+){4}$/m', $output);
        preg_match('/^produce times: (.*)$/m', $output, $matches);
        $times = array_map('intval', explode(' ', $matches[1]));
        // Without a wait, a produce only queues the message.
        $this->assertLessThan(50, max(array_slice($times, 1)), $output);
    }

    /**
     * A producer that has not had its brokers' answer yet, with bootstrap servers no process has
     * shared a cluster id for, waits for the answer to tag its first produce.
     */
    public function testFirstProduceWaitsForTheClusterId()
    {
        list(, $output) = $this->inCli(
            __DIR__ . '/scripts/producer-dsm.php',
            self::DSM_ENV,
            [],
            ['test-cluster-id', 'first'],
            true
        );
        $this->assertRegularExpression(
            '/^checkpoint: direction:out,kafka_cluster_id:[A-Za-z0-9_-]+,topic:test-cluster-id,type:kafka -> \d+$/m',
            $output
        );
    }

    /**
     * A Producer constructed without a Conf, or with null, is given an empty one, so that the
     * integration's delivery report callback records its produce offsets too.
     */
    public function testDataStreamsProduceOffsetsWithoutConf()
    {
        $env = [
            'DD_DATA_STREAMS_ENABLED' => 'true',
            'DD_TRACE_CLI_ENABLED' => 'true',
            'DD_TRACE_GENERATE_ROOT_SPAN' => 'false',
            'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
            'DD_TRACE_EXEC_ENABLED' => 'false',
        ];
        $script = __DIR__ . '/scripts/producer-default-conf.php';
        $output = $this->executeCli($script, $env, [], 'test-default-conf', true);

        foreach (['no conf', 'null conf'] as $case) {
            $this->assertRegularExpression(
                '/^' . $case . ': topic:test-default-conf,type:kafka_produce,partition:\d+'
                    . '(,kafka_cluster_id:[A-Za-z0-9_-]+)?$/m',
                $output
            );
        }
    }

    /**
     * Produce and consume spans name the cluster their client is connected to, as soon as the
     * client has it, without Data Streams Monitoring. Their bootstrap servers include the brokers
     * added with addBrokers().
     */
    public function testClusterIdOnSpans()
    {
        list($traces, $output) = $this->inCli(
            __DIR__ . '/scripts/cluster-id-spans.php',
            [
                'DD_DATA_STREAMS_ENABLED' => 'false',
                'DD_TRACE_AUTO_FLUSH_ENABLED' => 'true',
                'DD_TRACE_GENERATE_ROOT_SPAN' => 'false',
                'DD_TRACE_CLI_ENABLED' => 'true',
                'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
                'DD_TRACE_EXEC_ENABLED' => 'false',
            ],
            [],
            'test-cluster-id',
            true
        );
        $this->assertRegularExpression('/^consumed$/m', $output);
        $this->assertRegularExpression('/^consumed from queue$/m', $output);

        $clusterIds = [];
        foreach ($traces as $trace) {
            foreach ($trace['spans'] as $span) {
                if (!in_array($span['name'], ['kafka.produce', 'kafka.consume'], true)) {
                    continue;
                }
                $attributes = $span['attributes'] ?? [];
                $this->assertSame('kafka-integration:9092', $attributes['messaging.kafka.bootstrap.servers'] ?? null);
                if (isset($attributes['messaging.kafka.cluster_id'])) {
                    $clusterId = $attributes['messaging.kafka.cluster_id'];
                    $this->assertTrue(is_string($clusterId), $output);
                    $this->assertRegularExpression('/^[A-Za-z0-9_-]+$/', $clusterId);
                    $clusterIds[$span['name'] . ' ' . ($attributes['messaging.kafka.group_id'] ?? '')][] = $clusterId;
                }
            }
        }

        foreach (['kafka.produce ', 'kafka.consume cluster-id-spans', 'kafka.consume cluster-id-spans-lowlevel'] as $client) {
            $this->assertArrayHasKey($client, $clusterIds, $output);
        }
        // All the clients are connected to the same cluster
        $this->assertCount(1, array_unique(call_user_func_array('array_merge', array_values($clusterIds))));
    }

    public function testDistributedTracingHighLevel()
    {
        list($producerTraces, $output) = $this->inCli(
            __DIR__ . '/scripts/producer.php',
            [
                'DD_TRACE_AUTO_FLUSH_ENABLED' => 'true',
                'DD_TRACE_GENERATE_ROOT_SPAN' => 'false',
                'DD_TRACE_CLI_ENABLED' => 'true',
                'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
                'DD_SERVICE' => 'kafka_test',
                'DD_TRACE_EXEC_ENABLED' => 'false',
                'DD_TRACE_128_BIT_TRACEID_GENERATION_ENABLED' => 'false',
                'DD_CODE_ORIGIN_MAX_USER_FRAMES' => '0',
            ],
            [],
            'test-highlevel',
            true
        );

        $producerTrace = $producerTraces[0]['spans'][0];
        $kafkaProduceSpanID = $producerTrace['span_id'];
        $kafkaProduceTraceID = $producerTraces[0]['trace_id'];

        list($consumerTraces, $output) = $this->inCli(
            __DIR__ . '/scripts/consumer-highlevel.php',
            [
                'DD_TRACE_AUTO_FLUSH_ENABLED' => 'true',
                'DD_TRACE_CLI_ENABLED' => 'true',
                'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
                'DD_SERVICE' => 'kafka_test',
                'DD_TRACE_EXEC_ENABLED' => 'false',
                'DD_TRACE_GENERATE_ROOT_SPAN' => 'true',
                'DD_TRACE_128_BIT_TRACEID_GENERATION_ENABLED' => 'false',
                'DD_TRACE_KAFKA_DISTRIBUTED_TRACING' => 'true',
                'DD_CODE_ORIGIN_MAX_USER_FRAMES' => '0',
            ],
            [],
            null,
            true
        );

        $distributedKafkaConsumeTraceID = $consumerTraces[0]['trace_id'];
        $distributedKafkaConsumeParentID = $consumerTraces[0]['spans'][0]['parent_id'];

        $this->assertEquals($kafkaProduceTraceID, $distributedKafkaConsumeTraceID);
        $this->assertEquals($kafkaProduceSpanID, $distributedKafkaConsumeParentID);
        $this->assertCount(1, $consumerTraces[0]['spans']);
    }

    public function testSpanLinksLowLevel()
    {
        self::putEnv('DD_TRACE_DEBUG_PRNG_SEED=42');

        // Get the latest offset of the test-lowlevel topic
        $this->isolateLimitedTracer(function () use (&$low, &$high) {
            $conf = new \RdKafka\Conf();
            $conf->set('bootstrap.servers', 'kafka-integration:9092');
            $conf->set('group.id', 'consumer-lowlevel');
            $conf->set('enable.partition.eof', 'true');

            $consumer = new \RdKafka\KafkaConsumer($conf);
            $consumer->queryWatermarkOffsets('test-lowlevel', 0, $low, $high, 1000);
        });

        echo "Low: $low, High: $high\n";

        $this->snapshotFromTraces(function () use (&$output) {
            list($traces, $output) = $this->inCli(
                __DIR__ . '/scripts/producer.php',
                [
                    'DD_TRACE_AUTO_FLUSH_ENABLED' => 'true',
                    'DD_TRACE_GENERATE_ROOT_SPAN' => 'false',
                    'DD_TRACE_CLI_ENABLED' => 'true',
                    'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
                    'DD_SERVICE' => 'kafka_test',
                    'DD_TRACE_EXEC_ENABLED' => 'false',
                    'DD_TRACE_128_BIT_TRACEID_GENERATION_ENABLED' => 'false',
                    'DD_CODE_ORIGIN_MAX_USER_FRAMES' => '0',
                    'DD_TRACE_AGENT_PROTOCOL_VERSION' => '0.4',
                ],
                [],
                'test-lowlevel',
                true
            );
            return $traces;
        }, self::FIELDS_TO_IGNORE, 'tests.integrations.kafka_test.test_span_links_low_level_producer');

        echo $output;

        $this->snapshotFromTraces(function () use (&$output, $high) {
            list($traces, $output) = $this->inCli(
                __DIR__ . '/scripts/consumer-lowlevel.php',
                [
                    'DD_TRACE_AUTO_FLUSH_ENABLED' => 'true',
                    'DD_TRACE_GENERATE_ROOT_SPAN' => 'false',
                    'DD_TRACE_CLI_ENABLED' => 'true',
                    'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
                    'DD_SERVICE' => 'kafka_test',
                    'DD_TRACE_EXEC_ENABLED' => 'false',
                    'DD_TRACE_128_BIT_TRACEID_GENERATION_ENABLED' => 'false',
                    'DD_TRACE_KAFKA_DISTRIBUTED_TRACING' => 'false',
                    'DD_CODE_ORIGIN_MAX_USER_FRAMES' => '0',
                    'DD_TRACE_AGENT_PROTOCOL_VERSION' => '0.4',
                ],
                [],
                $high,
                true
            );
            return $traces;
        }, self::FIELDS_TO_IGNORE, 'tests.integrations.kafka_test.test_span_links_low_level_consumer');

        echo $output;
    }

    public function testSpanLinksHighLevel()
    {
        self::putEnv('DD_TRACE_DEBUG_PRNG_SEED=42');

        $this->snapshotFromTraces(function () use (&$output) {
            list($traces, $output) = $this->inCli(
                __DIR__ . '/scripts/producerv.php',
                [
                    'DD_TRACE_AUTO_FLUSH_ENABLED' => 'true',
                    'DD_TRACE_GENERATE_ROOT_SPAN' => 'false',
                    'DD_TRACE_CLI_ENABLED' => 'true',
                    'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
                    'DD_SERVICE' => 'kafka_test',
                    'DD_TRACE_EXEC_ENABLED' => 'false',
                    'DD_TRACE_128_BIT_TRACEID_GENERATION_ENABLED' => 'false',
                    'DD_CODE_ORIGIN_MAX_USER_FRAMES' => '0',
                    'DD_TRACE_AGENT_PROTOCOL_VERSION' => '0.4',
                ],
                [],
                'test-highlevel',
                true
            );
            return $traces;
        }, self::FIELDS_TO_IGNORE, 'tests.integrations.kafka_test.test_span_links_high_level_producer');

        echo $output;

        $this->snapshotFromTraces(function () use (&$output) {
            list($traces, $output) = $this->inCli(
                __DIR__ . '/scripts/consumer-highlevel.php',
                [
                    'DD_TRACE_AUTO_FLUSH_ENABLED' => 'true',
                    'DD_TRACE_CLI_ENABLED' => 'true',
                    'DD_INSTRUMENTATION_TELEMETRY_ENABLED' => 'false',
                    'DD_SERVICE' => 'kafka_test',
                    'DD_TRACE_EXEC_ENABLED' => 'false',
                    'DD_TRACE_GENERATE_ROOT_SPAN' => 'false',
                    'DD_TRACE_128_BIT_TRACEID_GENERATION_ENABLED' => 'false',
                    'DD_TRACE_KAFKA_DISTRIBUTED_TRACING' => 'false',
                    'DD_CODE_ORIGIN_MAX_USER_FRAMES' => '0',
                    'DD_TRACE_AGENT_PROTOCOL_VERSION' => '0.4',
                ],
                [],
                null,
                true
            );
            return $traces;
        }, self::FIELDS_TO_IGNORE, 'tests.integrations.kafka_test.test_span_links_high_level_consumer');

        echo $output;
    }
}
