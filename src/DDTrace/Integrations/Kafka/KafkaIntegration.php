<?php

namespace DDTrace\Integrations\Kafka;

use DDTrace\HookData;
use DDTrace\Integrations\Integration;
use DDTrace\SpanKind;
use DDTrace\SpanLink;
use DDTrace\Tag;
use DDTrace\Type;
use DDTrace\Util\ObjectKVStore;

class KafkaIntegration extends Integration
{
    const NAME = 'kafka';

    // Header carrying the Data Streams Monitoring pathway context.
    const DSM_CONTEXT_HEADER = 'dd-pathway-ctx-base64';

    // How long a producer that has not had its brokers' first answer waits for it, for the
    // cluster id, when no process has shared one for its bootstrap servers. Only its first
    // produce waits.
    const DSM_CLUSTER_ID_WAIT_MS = 100;

    // How long a client's cluster id is reused before reading librdkafka again.
    const DSM_CLUSTER_ID_CACHE_NS = 1000000000;

    // Per client: [cluster id, expiry ns, DSM waited]. WeakMap or null (ObjectKVStore).
    private static $clusterIds;

    // Per ProducerTopic: fixed checkpoint tags. WeakMap or null (ObjectKVStore).
    private static $produceTags;

    // Per KafkaConsumer or Queue: [topic => fixed checkpoint tags]. WeakMap or null.
    private static $consumeTags;

    // Topics whose consume tags a consumer keeps before starting over.
    const DSM_CONSUME_TAGS_TOPICS = 128;

    // Set while the integration installs its own callback on a Conf, so that the hooks on the
    // setters do not wrap it a second time.
    private static $installingDataStreamsCallback = false;

    const METADATA_MAPPING = [
        'metadata.broker.list' => Tag::KAFKA_HOST_LIST,
        'group.id' => Tag::KAFKA_GROUP_ID,
        'client.id' => Tag::KAFKA_CLIENT_ID
    ];

    public static function init(): int
    {
        if (strtok(phpversion('rdkafka'), '.') < 6) {
            return Integration::NOT_LOADED;
        }

        $weakMaps = \class_exists('WeakMap', false);
        self::$clusterIds = $weakMaps ? new \WeakMap() : null;
        self::$produceTags = $weakMaps ? new \WeakMap() : null;
        self::$consumeTags = $weakMaps ? new \WeakMap() : null;

        self::installProducerTopicHooks();
        self::installConsumerHooks();
        self::installConfigurationHooks();
        self::installDataStreamsCallbackHooks();

        return Integration::LOADED;
    }

    private static function installProducerTopicHooks()
    {
        \DDTrace\install_hook(
            'RdKafka\ProducerTopic::producev',
            static function (HookData $hook) {
                /** @var \RdKafka\ProducerTopic $this */
                KafkaIntegration::setupKafkaProduceSpan($hook, $hook->instance);
            }
        );
    }

    public static function setupKafkaProduceSpan(HookData $hook, \RdKafka\ProducerTopic $producerTopic)
    {
        $span = $hook->span();
        self::setupCommonSpanMetadata($span, Tag::KAFKA_PRODUCE, SpanKind::PRODUCER, Tag::MQ_OPERATION_SEND);

        $span->attributes[Tag::MQ_DESTINATION] = $producerTopic->getName();
        $span->attributes[Tag::MQ_DESTINATION_KIND] = Type::QUEUE;

        $conf = ObjectKVStore::get($producerTopic, 'conf');
        self::addProducerSpanMetadata($span, $conf, $hook->args);

        $headers = [];
        $inject = \dd_trace_env_config('DD_DISTRIBUTED_TRACING');
        if ($inject) {
            $headers = \DDTrace\generate_distributed_tracing_headers();
        }
        $producer = ObjectKVStore::get($producerTopic, 'kafka');
        $dsm = (bool) \dd_trace_env_config('DD_DATA_STREAMS_ENABLED');
        $clusterId = self::produceClusterId($producer, $dsm);
        self::addClientMetadataToSpan($span, $producer, $clusterId);
        if (!$inject && !$dsm) {
            return;
        }
        // Application headers first, then integration headers.
        $args = $hook->args;
        if (isset($args[4])) {
            $headers = array_merge($args[4], $headers);
        }
        if ($dsm) {
            $context = self::setDataStreamsProduceCheckpoint($producerTopic, $args, $headers, $clusterId);
            if ($context !== null) {
                $headers[self::DSM_CONTEXT_HEADER] = $context;
                $inject = true;
            }
        }
        if ($inject) {
            $hook->args = self::injectHeadersIntoArgs($args, $headers);
            $hook->overrideArguments($hook->args);
        }
    }

    /**
     * The cluster id for a produce, read once for its span and its checkpoint. With DSM on, a
     * producer's first produce waits for it; waiting on every produce would hold up all of them
     * for as long as the brokers do not answer. A span alone never waits.
     */
    private static function produceClusterId($producer, bool $dsm)
    {
        return self::readClusterId($producer, $dsm, 0);
    }

    /**
     * Call when DSM is on. `$headers` includes all headers except the pathway context header.
     *
     * @param string|null $clusterId the id of the cluster the producer is connected to, if known
     * @return string|null the pathway context to send, or null when no checkpoint was set
     */
    public static function setDataStreamsProduceCheckpoint(\RdKafka\ProducerTopic $producerTopic, array $args, array $headers, $clusterId = null)
    {
        $payloadSize = strlen($args[2] ?? '') + strlen($args[3] ?? '') + self::headersSize($headers);
        $produceTags = self::$produceTags;
        $edgeTags = $produceTags
            ? ($produceTags[$producerTopic] ?? null)
            : ObjectKVStore::get($producerTopic, 'dsm_produce_tags');
        if ($edgeTags === null) {
            $edgeTags = ['direction:out', 'topic:' . $producerTopic->getName(), 'type:kafka'];
            if ($produceTags) {
                $produceTags[$producerTopic] = $edgeTags;
            } else {
                ObjectKVStore::put($producerTopic, 'dsm_produce_tags', $edgeTags);
            }
        }
        if ($clusterId !== null) {
            $edgeTags[] = 'kafka_cluster_id:' . $clusterId;
        }
        return \DDTrace\Internal\dsm_set_checkpoint($edgeTags, null, $payloadSize);
    }

    public static function addProducerSpanMetadata($span, $conf, $args)
    {
        self::addMetadataToSpan($span, $conf);
        $span->attributes[Tag::KAFKA_PARTITION] = $args[0];
        $span->attributes[Tag::MQ_MESSAGE_PAYLOAD_SIZE] = strlen($args[2]);
        if (isset($args[3])) {
            $span->attributes[Tag::KAFKA_MESSAGE_KEY] = $args[3];
        }
    }

    // `$headers` are all headers sent, including the application's.
    private static function injectHeadersIntoArgs(array $args, array $headers): array
    {
        // public RdKafka\ProducerTopic::producev (
        //      integer $partition ,
        //      integer $msgflags ,
        //      string $payload [,
        //      string $key = NULL [,
        //      array $headers = NULL [,
        //      integer $timestamp_ms = NULL [,
        //      string $opaque = NULL
        // ]]]] ) : void
        $argsCount = count($args);
        if ($argsCount >= 5) {
            $args[4] = $headers;
        } elseif ($argsCount === 4) {
            $args[] = $headers;
        } elseif ($argsCount === 3) {
            $args[] = null;  // $key
            $args[] = $headers;
        }
        return $args;
    }

    private static function installConsumerHooks()
    {
        $consumerMethods = [
            'RdKafka\KafkaConsumer::consume',
            'RdKafka\Queue::consume'
        ];

        foreach ($consumerMethods as $method) {
            \DDTrace\install_hook(
                $method,
                static function (HookData $hook) {
                    $hook->data['start'] = microtime(true);
                },
                static function (HookData $hook) {
                    /** @var \RdKafka\Message $message */
                    $message = $hook->returned;

                    if ($message) {
                        if ($message->headers && $link = SpanLink::fromHeaders($message->headers)) {
                            if (\dd_trace_env_config('DD_TRACE_KAFKA_DISTRIBUTED_TRACING')) {
                                $span = \DDTrace\start_trace_span($hook->data['start']);
                                \DDTrace\consume_distributed_tracing_headers($message->headers);
                            } else {
                                $span = \DDTrace\start_span($hook->data['start']);
                                $span->links[] = $link;
                            }
                        } else {
                            $span = \DDTrace\start_span($hook->data['start']);
                        }

                        $span->attributes[Tag::MQ_DESTINATION] = $message->topic_name;
                        $span->attributes[Tag::MQ_DESTINATION_KIND] = Type::QUEUE;
                        $span->attributes[Tag::KAFKA_PARTITION] = $message->partition;
                        $span->attributes[Tag::KAFKA_MESSAGE_OFFSET] = $message->offset;
                        $span->attributes[Tag::MQ_MESSAGE_PAYLOAD_SIZE] = strlen($message->payload ?? '');
                    } else {
                        $span = \DDTrace\start_span($hook->data['start']);
                    }

                    if (!$message || $message->payload === null || $message->err === RD_KAFKA_RESP_ERR__PARTITION_EOF) {
                        $span->attributes[Tag::KAFKA_TOMBSTONE] = true;
                    }

                    $hook->data['span'] = $span;
                    // Read once, for the span and the checkpoint
                    $clusterId = KafkaIntegration::clusterId(KafkaIntegration::consumerClient($hook->instance));
                    KafkaIntegration::setupKafkaConsumeSpan($hook, $hook->instance, $clusterId);
                    if ($message) {
                        KafkaIntegration::setDataStreamsConsumeCheckpoint($message, $hook->instance, $clusterId);
                    }
                    \DDTrace\collect_code_origins(1);
                    \DDTrace\close_span();
                }
            );
        }
    }

    /** @param string|null $clusterId the id of the cluster the consumer is connected to, if known */
    public static function setupKafkaConsumeSpan(HookData $hook, $consumer, $clusterId = null)
    {
        $span = $hook->data['span'];
        self::setupCommonSpanMetadata($span, Tag::KAFKA_CONSUME, SpanKind::CONSUMER, Tag::MQ_OPERATION_RECEIVE);

        $conf = ObjectKVStore::get($consumer, 'conf');
        self::addMetadataToSpan($span, $conf);
        self::addClientMetadataToSpan($span, self::consumerClient($consumer), $clusterId);
    }

    // The client a KafkaConsumer or a low-level Consumer's Queue consumes from
    public static function consumerClient($consumer)
    {
        return $consumer instanceof \RdKafka\Queue ? ObjectKVStore::get($consumer, 'kafka') : $consumer;
    }

    /** @param string|null $clusterId the id of the cluster the consumer is connected to, if known */
    public static function setDataStreamsConsumeCheckpoint(\RdKafka\Message $message, $consumer, $clusterId = null)
    {
        if (!\dd_trace_env_config('DD_DATA_STREAMS_ENABLED') || $message->err !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            return;
        }

        $consumeTags = self::$consumeTags;
        $byTopic = $consumeTags
            ? ($consumeTags[$consumer] ?? null)
            : ObjectKVStore::get($consumer, 'dsm_consume_tags');
        $topic = $message->topic_name;
        if (!isset($byTopic[$topic])) {
            if ($byTopic === null || count($byTopic) >= self::DSM_CONSUME_TAGS_TOPICS) {
                $byTopic = [];
            }
            $tags = ['direction:in'];
            $conf = ObjectKVStore::get($consumer, 'conf');
            if (isset($conf['group.id'])) {
                $tags[] = 'group:' . $conf['group.id'];
            }
            $tags[] = 'topic:' . $topic;
            $tags[] = 'type:kafka';
            $byTopic[$topic] = $tags;
            if ($consumeTags) {
                $consumeTags[$consumer] = $byTopic;
            } else {
                ObjectKVStore::put($consumer, 'dsm_consume_tags', $byTopic);
            }
        }
        $edgeTags = $byTopic[$topic];
        if ($clusterId !== null) {
            $edgeTags[] = 'kafka_cluster_id:' . $clusterId;
        }

        \DDTrace\Internal\dsm_set_checkpoint(
            $edgeTags,
            $message->headers[self::DSM_CONTEXT_HEADER] ?? null,
            strlen($message->payload ?? '') + strlen($message->key ?? '') + self::headersSize($message->headers ?? [])
        );
    }

    // Bytes of the headers' names and values, as the Java tracer counts them.
    private static function headersSize($headers): int
    {
        $headers = (array) $headers;
        return strlen(implode('', array_keys($headers))) + strlen(implode('', $headers));
    }

    /**
     * librdkafka reports the offset a message was produced at only to a delivery report
     * callback, and the offsets a consumer group commits - automatically or not - only to an
     * offset commit callback. The integration wraps the application's callbacks, and installs
     * its own where there are none, to record these as Data Streams Monitoring backlogs.
     *
     * Known limit: this happens only if DSM is on when the Conf is set up. When Remote Config
     * turns DSM on later, checkpoints work at once, but clients created before that have no
     * backlog offsets until they are recreated.
     */
    private static function installDataStreamsCallbackHooks()
    {
        $wrapCallback = static function ($wrap) {
            return static function (HookData $hook) use ($wrap) {
                if (KafkaIntegration::$installingDataStreamsCallback
                        || !\dd_trace_env_config('DD_DATA_STREAMS_ENABLED')
                        || !isset($hook->args[0])) {
                    return;
                }
                ObjectKVStore::put($hook->instance, $wrap, true);
                $hook->args[0] = KafkaIntegration::$wrap($hook->args[0]);
                $hook->overrideArguments($hook->args);
            };
        };
        \DDTrace\install_hook('RdKafka\Conf::setDrMsgCb', $wrapCallback('trackProduceOffsets'));
        \DDTrace\install_hook('RdKafka\Conf::setOffsetCommitCb', $wrapCallback('trackCommitOffsets'));
    }

    /**
     * Give `$conf` the integration's own `$wrap` callback, unless the application has set one,
     * which is already wrapped.
     */
    public static function installDataStreamsCallback($conf, string $setter, string $wrap)
    {
        if (!$conf instanceof \RdKafka\Conf
                || !\dd_trace_env_config('DD_DATA_STREAMS_ENABLED')
                || ObjectKVStore::get($conf, $wrap, false)) {
            return;
        }
        ObjectKVStore::put($conf, $wrap, true);
        self::$installingDataStreamsCallback = true;
        try {
            $conf->$setter(self::$wrap(null));
        } finally {
            self::$installingDataStreamsCallback = false;
        }
    }

    /** A delivery report callback recording produce offsets, then calling `$callback`. */
    public static function trackProduceOffsets($callback)
    {
        return static function ($kafka = null, $message = null) use ($callback) {
            if ($message instanceof \RdKafka\Message && $message->err === RD_KAFKA_RESP_ERR_NO_ERROR) {
                try {
                    \DDTrace\Internal\dsm_track_backlog(array_merge([
                        'topic:' . $message->topic_name,
                        'type:kafka_produce',
                        'partition:' . $message->partition,
                    ], self::clusterIdTags($kafka)), $message->offset);
                } catch (\Throwable $e) {
                }
            }
            if ($callback !== null) {
                return $callback($kafka, $message);
            }
        };
    }

    /** An offset commit callback recording committed offsets, then calling `$callback`. */
    public static function trackCommitOffsets($callback)
    {
        return static function ($kafka = null, $err = null, $partitions = null) use ($callback) {
            if ($err === RD_KAFKA_RESP_ERR_NO_ERROR && is_array($partitions)) {
                try {
                    $conf = $kafka ? ObjectKVStore::get($kafka, 'conf') : null;
                    $group = 'consumer_group:' . ($conf['group.id'] ?? '');
                    $cluster = self::clusterIdTags($kafka);
                    foreach ($partitions as $partition) {
                        if (!$partition instanceof \RdKafka\TopicPartition
                                || (method_exists($partition, 'getErr') && $partition->getErr())) {
                            continue;
                        }
                        \DDTrace\Internal\dsm_track_backlog(array_merge([
                            'topic:' . $partition->getTopic(),
                            'type:kafka_commit',
                            $group,
                            'partition:' . $partition->getPartition(),
                        ], $cluster), $partition->getOffset());
                    }
                } catch (\Throwable $e) {
                }
            }
            if ($callback !== null) {
                return $callback($kafka, $err, $partitions);
            }
        };
    }

    /**
     * The tag naming the cluster `$kafka` is connected to. librdkafka has its id from the client's
     * last metadata response, and delivery reports, commits and consumed messages only come after
     * one. A producer too new to have had one gets the id another client with the same bootstrap
     * servers read, in this process or another one of the sidecar's, or waits up to `$waitMs` for
     * its own. Anything but a client has none: kafka_cluster_id() would throw, losing the
     * checkpoint or backlog with it.
     */
    private static function clusterIdTags($kafka, int $waitMs = 0): array
    {
        return self::clusterIdEdgeTags(self::clusterId($kafka, $waitMs));
    }

    private static function clusterIdEdgeTags($clusterId): array
    {
        return $clusterId === null ? [] : ['kafka_cluster_id:' . $clusterId];
    }

    /** The id of the cluster `$kafka` is connected to, cached per client, or null. */
    public static function clusterId($kafka, int $waitMs = 0)
    {
        return self::readClusterId($kafka, false, $waitMs);
    }

    private static function readClusterId($kafka, bool $dsmProduce, int $waitMs)
    {
        if (!$kafka instanceof \RdKafka && !$kafka instanceof \RdKafka\KafkaConsumer) {
            return null;
        }
        $clusterIds = self::$clusterIds;
        $entry = $clusterIds ? ($clusterIds[$kafka] ?? null) : ObjectKVStore::get($kafka, 'dsm_cluster_id');
        $now = \PHP_VERSION_ID >= 70300 ? \hrtime(true) : \microtime(true) * 1e9;
        // Before PHP 7.3 microtime may step back; expire entries too far ahead.
        if ($entry !== null && $now < $entry[1] && $entry[1] - $now <= self::DSM_CLUSTER_ID_CACHE_NS) {
            return $entry[0];
        }

        $waited = $entry !== null && $entry[2];
        if ($dsmProduce && !$waited) {
            $waitMs = self::DSM_CLUSTER_ID_WAIT_MS;
        }
        $clusterId = \DDTrace\Internal\kafka_cluster_id($kafka, self::bootstrapServers($kafka), $waitMs);
        $waited = $waited || $dsmProduce;
        $entry = $clusterId === null
            ? [null, 0, $waited]
            : [$clusterId, $now + self::DSM_CLUSTER_ID_CACHE_NS, $waited];
        if ($clusterIds) {
            $clusterIds[$kafka] = $entry;
        } else {
            ObjectKVStore::put($kafka, 'dsm_cluster_id', $entry);
        }
        return $clusterId;
    }

    /**
     * The bootstrap servers of `$kafka`: those of its Conf and the ones added with addBrokers(),
     * without duplicates, or null if it has none. They are the key the cluster id is shared under.
     */
    private static function bootstrapServers($kafka)
    {
        $brokers = ObjectKVStore::get($kafka, 'bootstrap_servers');
        if ($brokers === null) {
            $conf = ObjectKVStore::get($kafka, 'conf');
            $brokers = $conf['metadata.broker.list'] ?? null;
        }
        return $brokers === '' ? null : $brokers;
    }

    /**
     * Tag `$span` with what the client `$kafka` knows beyond its Conf: the brokers added with
     * addBrokers(), and the id of the cluster it is connected to. A span never waits for the id:
     * it has it if the client has had a metadata response, or another client with the same
     * bootstrap servers has shared it, and goes without it otherwise.
     */
    private static function addClientMetadataToSpan($span, $kafka, $clusterId)
    {
        if (!$kafka instanceof \RdKafka && !$kafka instanceof \RdKafka\KafkaConsumer) {
            return;
        }
        // Set when brokers were added with addBrokers(); the Conf's are tagged otherwise
        $brokers = ObjectKVStore::get($kafka, 'bootstrap_servers');
        if ($brokers !== null) {
            $span->attributes[Tag::KAFKA_HOST_LIST] = $brokers;
        }
        if ($clusterId !== null) {
            $span->attributes[Tag::KAFKA_CLUSTER_ID] = $clusterId;
        }
    }

    private static function addMetadataToSpan($span, $conf)
    {
        foreach (self::METADATA_MAPPING as $configKey => $tagKey) {
            if (isset($conf[$configKey])) {
                $span->attributes[$tagKey] = $conf[$configKey];
            }
        }
    }

    public static function setupCommonSpanMetadata($span, string $name, int $spanKind, string $operation)
    {
        $span->name = $name;
        $span->type = Type::QUEUE;
        $span->spanKind = $spanKind;
        $span->component = self::NAME;
        $span->attributes[Tag::MQ_SYSTEM] = self::NAME;
        $span->attributes[Tag::MQ_OPERATION] = $operation;
    }

    private static function installConfigurationHooks()
    {
        $configurationHooks = [
            'RdKafka\KafkaConsumer' => ['__construct'],
            'RdKafka\Producer' => ['__construct', 'newTopic', 'addBrokers', 'flush'],
            'RdKafka\Consumer' => ['__construct', 'newQueue', 'addBrokers']
        ];

        foreach ($configurationHooks as $class => $methods) {
            foreach ($methods as $method) {
                self::installConfigurationHook($class, $method);
            }
        }
    }

    private static function installConfigurationHook(string $class, string $method)
    {
        \DDTrace\install_hook(
            "$class::$method",
            static function (HookData $hook) use ($class, $method) {
                if ($method === '__construct') {
                    $conf = $hook->args[0] ?? null;
                    // A Producer or Consumer constructed without a Conf gets librdkafka's
                    // defaults, which an empty Conf has too. Pass one, for the integration to
                    // read and to put its callbacks on. A KafkaConsumer requires a Conf: passing
                    // one would replace the error about the missing Conf with one about group.id.
                    if ($conf === null && $class !== 'RdKafka\KafkaConsumer') {
                        $conf = new \RdKafka\Conf();
                        $hook->overrideArguments([$conf]);
                    }
                    ObjectKVStore::put($hook->instance, 'conf', $conf->dump());
                    // The constructor copies the Conf, so callbacks must be on it beforehand. A
                    // low-level Consumer gets none of its own: it serves commit results only
                    // when the application polls it, which it need not do.
                    if ($class === 'RdKafka\Producer') {
                        KafkaIntegration::installDataStreamsCallback($conf, 'setDrMsgCb', 'trackProduceOffsets');
                    } elseif ($class === 'RdKafka\KafkaConsumer') {
                        KafkaIntegration::installDataStreamsCallback($conf, 'setOffsetCommitCb', 'trackCommitOffsets');
                    }
                }
            },
            static function (HookData $hook) use ($method) {
                if (in_array($method, ['newTopic', 'newQueue'])) {
                    $conf = ObjectKVStore::get($hook->instance, 'conf');
                    ObjectKVStore::put($hook->returned, 'conf', $conf);
                    // The client, for its cluster id
                    ObjectKVStore::put($hook->returned, 'kafka', $hook->instance);
                } elseif ($method === 'addBrokers' && $hook->returned > 0 && is_string($hook->args[0] ?? null)) {
                    // librdkafka counts a broker it already knows as added, so keep each once
                    $conf = ObjectKVStore::get($hook->instance, 'conf');
                    $known = ObjectKVStore::get($hook->instance, 'bootstrap_servers', $conf['metadata.broker.list'] ?? '');
                    $all = preg_split('/[\s,]+/', "$known,{$hook->args[0]}", -1, PREG_SPLIT_NO_EMPTY);
                    ObjectKVStore::put($hook->instance, 'bootstrap_servers', implode(',', array_unique($all)));
                } elseif ($method === 'flush' && !ObjectKVStore::get($hook->instance, 'cluster_id_read', false)) {
                    // A producer has its brokers' answer once a flush has delivered its messages.
                    // Reading the id then shares it, so that producers created later, such as in
                    // later requests, have it for their first produce. Until a read has it, each
                    // flush reads again.
                    if (KafkaIntegration::clusterId($hook->instance) !== null) {
                        ObjectKVStore::put($hook->instance, 'cluster_id_read', true);
                    }
                }
            }
        );
    }
}
