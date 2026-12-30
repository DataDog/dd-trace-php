<?php

namespace DDTrace\Tests\Api\Unit\FeatureFlags;

use DDTrace\FeatureFlags\EvaluationErrorCode;
use DDTrace\FeatureFlags\EvaluationType;
use DDTrace\FeatureFlags\Internal\NativeEvaluator;
use DDTrace\FeatureFlags\Internal\ResultMapper;
use PHPUnit\Framework\TestCase;

final class NativeEvaluatorTest extends TestCase
{
    public function testEvaluationFeaturesFollowTheFinalMappedOutcome()
    {
        $evaluatorClass = new \ReflectionClass(NativeEvaluator::class);
        $constructor = $evaluatorClass->getConstructor();
        $record = $evaluatorClass->getMethod('recordFlagEvaluation');
        if (PHP_VERSION_ID < 80100) {
            $constructor->setAccessible(true);
            $record->setAccessible(true);
        }

        foreach (array(false, true) as $enabled) {
            foreach (array(
                array('"blue"', null),
                array('{bad-json', EvaluationErrorCode::PARSE_ERROR),
                array('42', EvaluationErrorCode::TYPE_MISMATCH),
            ) as $case) {
                $raw = (object) array(
                    'valueJson' => $case[0],
                    'reason' => ResultMapper::BRIDGE_REASON_SPLIT,
                    'errorCode' => ResultMapper::BRIDGE_ERROR_NONE,
                    'variant' => 'blue',
                    'allocationKey' => 'allocation',
                    'observeFullEvaluationData' => true,
                    'features' => array(array(
                        'key' => 'holdout.key',
                        'value' => 'h1',
                        'destinations' => array('EVALUATION'),
                    )),
                );
                $details = (new ResultMapper())->map($raw, EvaluationType::STRING, 'fallback', $enabled);
                $calls = array();
                $evaluator = $evaluatorClass->newInstanceWithoutConstructor();
                $constructor->invoke($evaluator, null, true, function ($observation) use (&$calls) {
                    $calls[] = $observation;
                });
                $record->invoke($evaluator, 'flag', 'subject', array(), $raw, $details, 1234, false);

                $this->assertCount(1, $calls);
                $observation = $calls[0];
                $isError = $case[1] !== null;
                $this->assertSame($case[1], $observation[5]);
                $this->assertSame($isError, $observation[6]);
                $this->assertTrue($observation[7]);
                $this->assertSame(1234, $observation[8]);
                $this->assertSame($isError ? null : 'blue', $observation[1]);
                $this->assertSame($isError ? null : 'allocation', $observation[2]);
                $this->assertSame($isError ? array() : array('holdout.key' => 'h1'), $observation[10]);
                $this->assertSame(array('__dd_evaluation_feature.holdout.key' => 'h1'), $details->getFlagMetadata());
            }
        }
    }
}
