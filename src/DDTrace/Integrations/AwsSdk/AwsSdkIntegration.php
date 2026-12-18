<?php

namespace DDTrace\Integrations\AwsSdk;

use DDTrace\HookData;
use DDTrace\Integrations\Integration;

class AwsSdkIntegration extends Integration
{
    const NAME = 'awssdk';

    const DSM_ATTRIBUTE = '_datadog';
    const DSM_CONTEXT_KEY = 'dd-pathway-ctx-base64';
    const SQS_MAX_MESSAGE_ATTRIBUTES = 10;
    // Queues created before Aug 2025 keep 256 KiB even though SQS now allows up to 1 MiB.
    const SQS_LEGACY_QUEUE_MAX_PAYLOAD_BYTES = 262144;

    private static $checkpointRecorded = false;

    public static function init(): int
    {
        \DDTrace\install_hook(
            'Aws\Sqs\SqsClient::__construct',
            null,
            static function (HookData $hook) {
                $hook->instance->getHandlerList()->appendInit(
                    \Aws\Middleware::mapCommand(static function ($command) {
                        return AwsSdkIntegration::setSqsProduceCheckpoints($command);
                    }),
                    'datadog_data_streams'
                );
            }
        );

        return Integration::LOADED;
    }

    public static function setSqsProduceCheckpoints($command)
    {
        if (!\dd_trace_env_config('DD_DATA_STREAMS_ENABLED')) {
            return $command;
        }

        try {
            $queueUrl = $command['QueueUrl'] ?? null;
            if (!is_string($queueUrl)) {
                return $command;
            }
            $queue = self::queueName($queueUrl);

            switch ($command->getName()) {
                case 'SendMessage':
                    $attributes = self::produceAttributes(
                        $queue,
                        $command->toArray(),
                        self::SQS_LEGACY_QUEUE_MAX_PAYLOAD_BYTES
                    );
                    if ($attributes !== null) {
                        $command['MessageAttributes'] = $attributes;
                    }
                    break;
                case 'SendMessageBatch':
                    $entries = $command['Entries'] ?? null;
                    if (!is_array($entries)) {
                        break;
                    }
                    $batchSize = 0;
                    $batchSizeKnown = true;
                    foreach ($entries as $entry) {
                        if (is_array($entry)) {
                            $batchSize += self::sqsSize($entry);
                            $batchSizeKnown = $batchSizeKnown && self::sizeIsKnown($entry);
                        }
                    }
                    foreach ($entries as $i => $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $entrySize = self::sqsSize($entry);
                        $budget = $batchSizeKnown
                            ? min(
                                self::SQS_LEGACY_QUEUE_MAX_PAYLOAD_BYTES,
                                self::SQS_LEGACY_QUEUE_MAX_PAYLOAD_BYTES - $batchSize + $entrySize
                            )
                            : 0;
                        $attributes = self::produceAttributes($queue, $entry, $budget);
                        if ($attributes !== null) {
                            $entries[$i]['MessageAttributes'] = $attributes;
                            $entry['MessageAttributes'] = $attributes;
                            $batchSize += self::sqsSize($entry) - $entrySize;
                        }
                    }
                    $command['Entries'] = $entries;
                    break;
            }
        } catch (\Throwable $e) {
        }

        return $command;
    }

    public static function queueName(string $queueUrl): string
    {
        return self::lastSegment(rtrim($queueUrl, '/'), '/');
    }

    public static function lastSegment(string $value, string $separator): string
    {
        $position = strrpos($value, $separator);
        return $position === false ? $value : substr($value, $position + 1);
    }

    public static function messageSize(string $body, array $attributes, array $extra = []): int
    {
        $size = strlen($body);
        foreach ($attributes as $name => $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $size += strlen((string)$name);
            foreach (['DataType', 'StringValue', 'BinaryValue'] as $key) {
                if (isset($attribute[$key]) && is_scalar($attribute[$key])) {
                    $size += strlen($key) + strlen((string)$attribute[$key]);
                }
            }
        }
        foreach ($extra as $value) {
            if (is_scalar($value)) {
                $size += strlen((string)$value);
            }
        }
        return $size;
    }

    public static function dataStreamsContext(array $attribute)
    {
        $dataType = (string)($attribute['DataType'] ?? 'String');
        if (strncmp($dataType, 'Binary', 6) === 0) {
            $carrier = $attribute['BinaryValue'] ?? null;
        } else {
            $carrier = $attribute['StringValue'] ?? null;
        }
        if (!is_string($carrier)) {
            return null;
        }
        $decoded = json_decode($carrier, true);
        $context = is_array($decoded) ? ($decoded[self::DSM_CONTEXT_KEY] ?? null) : null;
        return is_string($context) && $context !== '' ? $context : null;
    }

    private static function sqsSize(array $message): int
    {
        $attributes = $message['MessageAttributes'] ?? [];
        return self::messageSize(
            is_scalar($message['MessageBody'] ?? null) ? (string)$message['MessageBody'] : '',
            is_array($attributes) ? $attributes : [],
            [$message['MessageGroupId'] ?? null, $message['MessageDeduplicationId'] ?? null]
        );
    }

    private static function sizeIsKnown(array $message): bool
    {
        $attributes = $message['MessageAttributes'] ?? [];
        if (!is_array($attributes)) {
            return false;
        }
        foreach ($attributes as $attribute) {
            if (!is_array($attribute)) {
                return false;
            }
            foreach (['StringValue', 'BinaryValue'] as $key) {
                if (isset($attribute[$key]) && !is_scalar($attribute[$key])) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function produceAttributes(string $queue, array $message, int $budget)
    {
        $attributes = $message['MessageAttributes'] ?? [];
        if (!is_array($attributes)) {
            return null;
        }

        $existing = $attributes[self::DSM_ATTRIBUTE] ?? null;
        $existingIsString = is_array($existing) && strncmp((string)($existing['DataType'] ?? ''), 'String', 6) === 0;
        $hasRoom = $existing === null ? count($attributes) < self::SQS_MAX_MESSAGE_ATTRIBUTES : $existingIsString;
        if (!$hasRoom || !self::sizeIsKnown($message)) {
            self::setCheckpointWithoutContext($queue, $message);
            return null;
        }

        $carrier = [];
        if ($existingIsString) {
            $decoded = json_decode((string)($existing['StringValue'] ?? ''), true);
            $carrier = is_array($decoded) ? $decoded : [];
        }

        $attributes[self::DSM_ATTRIBUTE] = ['DataType' => 'String'];
        $sizeWithoutContext = self::messageSize(
            is_scalar($message['MessageBody'] ?? null) ? (string)$message['MessageBody'] : '',
            $attributes,
            [$message['MessageGroupId'] ?? null, $message['MessageDeduplicationId'] ?? null]
        );
        $carrier[self::DSM_CONTEXT_KEY] = self::pathwayContextPlaceholder();
        $sizeWithContext = $sizeWithoutContext + strlen('StringValue') + strlen(json_encode($carrier, JSON_UNESCAPED_SLASHES));
        if ($sizeWithContext > $budget) {
            self::setCheckpointWithoutContext($queue, $message);
            return null;
        }

        $context = self::setCheckpoint(
            ['direction:out', 'topic:' . $queue, 'type:sqs'],
            null,
            $sizeWithContext
        );
        if ($context === null) {
            return null;
        }

        $carrier[self::DSM_CONTEXT_KEY] = $context;
        $attributes[self::DSM_ATTRIBUTE]['StringValue'] = json_encode($carrier, JSON_UNESCAPED_SLASHES);
        $message['MessageAttributes'] = $attributes;
        if (self::sqsSize($message) > $budget) {
            return null;
        }
        return $attributes;
    }

    public static function setCheckpoint(array $edgeTags, ?string $context, int $payloadSize)
    {
        $result = \DDTrace\Internal\dsm_set_checkpoint($edgeTags, $context, $payloadSize);
        if ($result !== null) {
            self::$checkpointRecorded = true;
        }
        return $result;
    }

    public static function takeCheckpointRecorded(): bool
    {
        $recorded = self::$checkpointRecorded;
        self::$checkpointRecorded = false;
        return $recorded;
    }

    private static function setCheckpointWithoutContext(string $queue, array $message)
    {
        self::setCheckpoint(
            ['direction:out', 'topic:' . $queue, 'type:sqs'],
            null,
            self::sqsSize($message)
        );
    }

    private static function pathwayContextPlaceholder(): string
    {
        $zigzagNowMs = self::varint(2 * (int)(microtime(true) * 1000));
        return base64_encode(str_repeat("\0", 8) . $zigzagNowMs . $zigzagNowMs);
    }

    private static function varint(int $value): string
    {
        $bytes = '';
        while ($value >= 0x80) {
            $bytes .= chr(($value & 0x7f) | 0x80);
            $value >>= 7;
        }
        return $bytes . chr($value);
    }
}
