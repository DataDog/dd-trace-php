<?php

namespace DDTrace\Integrations\Bref;

use DDTrace\HookData;
use DDTrace\Integrations\AwsSdk\AwsSdkIntegration;
use DDTrace\Integrations\Integration;

class BrefIntegration extends Integration
{
    const NAME = 'bref';

    public static function init(): int
    {
        \DDTrace\install_hook(
            'Bref\Runtime\Invoker::invoke',
            static function (HookData $hook) {
                if (!\dd_trace_env_config('DD_DATA_STREAMS_ENABLED')) {
                    return;
                }
                \DDTrace\Internal\dsm_push_pathway();
                $hook->data['dsm_pathway_pushed'] = true;
                try {
                    BrefIntegration::setSqsConsumeCheckpoints($hook->args[1] ?? null);
                } catch (\Throwable $e) {
                }
            },
            static function (HookData $hook) {
                if (!empty($hook->data['dsm_pathway_pushed'])) {
                    \DDTrace\Internal\dsm_pop_pathway();
                    if (AwsSdkIntegration::takeCheckpointRecorded()) {
                        \dd_trace_synchronous_flush();
                    }
                }
            }
        );

        return Integration::LOADED;
    }

    public static function setSqsConsumeCheckpoints($event)
    {
        if (!is_array($event) || !isset($event['Records']) || !is_array($event['Records'])) {
            return;
        }

        foreach ($event['Records'] as $record) {
            if (!is_array($record) || ($record['eventSource'] ?? null) !== 'aws:sqs') {
                continue;
            }
            $queue = AwsSdkIntegration::lastSegment((string)($record['eventSourceARN'] ?? ''), ':');
            $attributes = self::messageAttributes($record['messageAttributes'] ?? null);
            $carrier = $attributes[AwsSdkIntegration::DSM_ATTRIBUTE] ?? null;
            AwsSdkIntegration::setCheckpoint(
                ['direction:in', 'topic:' . $queue, 'type:sqs'],
                is_array($carrier) ? AwsSdkIntegration::dataStreamsContext($carrier) : null,
                AwsSdkIntegration::messageSize(
                    is_scalar($record['body'] ?? null) ? (string)$record['body'] : '',
                    $attributes,
                    [$record['attributes']['MessageGroupId'] ?? null, $record['attributes']['MessageDeduplicationId'] ?? null]
                )
            );
        }
    }

    private static function messageAttributes($recordAttributes): array
    {
        if (!is_array($recordAttributes)) {
            return [];
        }
        $attributes = [];
        foreach ($recordAttributes as $name => $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $attributes[$name] = ['DataType' => (string)($attribute['dataType'] ?? '')];
            if (isset($attribute['stringValue'])) {
                $attributes[$name]['StringValue'] = (string)$attribute['stringValue'];
            }
            if (isset($attribute['binaryValue'])) {
                $decoded = base64_decode((string)$attribute['binaryValue'], true);
                if ($decoded !== false) {
                    $attributes[$name]['BinaryValue'] = $decoded;
                }
            }
        }
        return $attributes;
    }
}
