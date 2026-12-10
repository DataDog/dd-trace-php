<?php

namespace DDTrace\Integrations\AwsSdk;

use DDTrace\HookData;
use DDTrace\Integrations\Integration;

class AwsSdkIntegration extends Integration
{
    const NAME = 'aws_sdk';

    const DSM_ATTRIBUTE = '_datadog';
    const DSM_CONTEXT_KEY = 'dd-pathway-ctx-base64';
    const SQS_MAX_MESSAGE_ATTRIBUTES = 10;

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
                    $attributes = self::produceAttributes($queue, $command->toArray());
                    if ($attributes !== null) {
                        $command['MessageAttributes'] = $attributes;
                    }
                    break;
                case 'SendMessageBatch':
                    $entries = $command['Entries'] ?? null;
                    if (!is_array($entries)) {
                        break;
                    }
                    foreach ($entries as $i => $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $attributes = self::produceAttributes($queue, $entry);
                        if ($attributes !== null) {
                            $entries[$i]['MessageAttributes'] = $attributes;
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

    private static function produceAttributes(string $queue, array $message)
    {
        $attributes = $message['MessageAttributes'] ?? [];
        if (!is_array($attributes)) {
            return null;
        }

        $carrier = [];
        $existing = $attributes[self::DSM_ATTRIBUTE] ?? null;
        if (is_array($existing) && strncmp((string)($existing['DataType'] ?? ''), 'String', 6) === 0) {
            $decoded = json_decode((string)($existing['StringValue'] ?? ''), true);
            $carrier = is_array($decoded) ? $decoded : [];
        } elseif ($existing !== null) {
            return null;
        } elseif (count($attributes) >= self::SQS_MAX_MESSAGE_ATTRIBUTES) {
            return null;
        }

        $attributes[self::DSM_ATTRIBUTE] = ['DataType' => 'String'];
        $sizeWithoutContext = self::messageSize(
            is_scalar($message['MessageBody'] ?? null) ? (string)$message['MessageBody'] : '',
            $attributes,
            [$message['MessageGroupId'] ?? null, $message['MessageDeduplicationId'] ?? null]
        );
        $carrier[self::DSM_CONTEXT_KEY] = '';
        $placeholder = strlen('StringValue') + strlen(json_encode($carrier));

        $context = \DDTrace\Internal\dsm_set_checkpoint(
            ['direction:out', 'topic:' . $queue, 'type:sqs'],
            null,
            $sizeWithoutContext + $placeholder
        );
        if ($context === null) {
            return null;
        }

        $carrier[self::DSM_CONTEXT_KEY] = $context;
        $attributes[self::DSM_ATTRIBUTE]['StringValue'] = json_encode($carrier);
        return $attributes;
    }
}
