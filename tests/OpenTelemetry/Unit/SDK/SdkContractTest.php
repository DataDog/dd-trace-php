<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Unit\SDK;

use Composer\InstalledVersions;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextStorageInterface;
use OpenTelemetry\Context\ExecutionContextAwareInterface;
use OpenTelemetry\Context\Propagation\PropagationGetterInterface;
use OpenTelemetry\Context\Propagation\PropagationSetterInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Layer 1 (SDK contract): verifies every OpenTelemetry SDK interface that
 * Datadog's OTel-engine components implement matches the expected reflection
 * signatures across pinned SDK 1.16+ versions.
 *
 * @coversNothing
 */
final class SdkContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('OTel SDK engine contract targets PHP 8.2+');
        }

        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('open-telemetry/sdk')) {
            $version = InstalledVersions::getVersion('open-telemetry/sdk');
            if ($version !== null && version_compare($version, '1.16.0', '<')) {
                $this->markTestSkipped("OTel SDK engine contract targets open-telemetry/sdk >= 1.16.0 (installed: $version)");
            }
        }
    }

    public function test_sampler_interface_contract(): void
    {
        $ref = new ReflectionClass(SamplerInterface::class);
        $this->assertTrue($ref->isInterface());

        $shouldSample = $ref->getMethod('shouldSample');
        $params = $shouldSample->getParameters();
        $this->assertGreaterThanOrEqual(6, count($params));
        $this->assertParamType($params[0], ContextInterface::class);
        $this->assertParamType($params[1], 'string');
        $this->assertParamType($params[2], 'string');
        $this->assertParamType($params[3], 'int');
        $this->assertParamType($params[4], AttributesInterface::class);
        $this->assertParamType($params[5], 'array');
        $this->assertReturnType($shouldSample, SamplingResult::class);

        $getDescription = $ref->getMethod('getDescription');
        $this->assertCount(0, $getDescription->getParameters());
        $this->assertReturnType($getDescription, 'string');
    }

    public function test_context_storage_interface_contract(): void
    {
        $ref = new ReflectionClass(ContextStorageInterface::class);
        $this->assertTrue($ref->isInterface());

        $this->assertTrue($ref->hasMethod('scope'));
        $this->assertTrue($ref->hasMethod('current'));
        $this->assertReturnType($ref->getMethod('current'), ContextInterface::class);

        $attach = $ref->getMethod('attach');
        $this->assertCount(1, $attach->getParameters());
        $this->assertParamType($attach->getParameters()[0], ContextInterface::class);

        $execRef = new ReflectionClass(ExecutionContextAwareInterface::class);
        $this->assertTrue($execRef->isInterface());
        $this->assertTrue($execRef->hasMethod('fork'));
        $this->assertTrue($execRef->hasMethod('switch'));
        $this->assertTrue($execRef->hasMethod('destroy'));
    }

    public function test_text_map_propagator_interface_contract(): void
    {
        $ref = new ReflectionClass(TextMapPropagatorInterface::class);
        $this->assertTrue($ref->isInterface());

        $fields = $ref->getMethod('fields');
        $this->assertReturnType($fields, 'array');

        $inject = $ref->getMethod('inject');
        $injectParams = $inject->getParameters();
        $this->assertCount(3, $injectParams);
        $this->assertTrue($injectParams[0]->isPassedByReference());
        $this->assertParamType($injectParams[1], PropagationSetterInterface::class, true);
        $this->assertParamType($injectParams[2], ContextInterface::class, true);
        $this->assertReturnType($inject, 'void');

        $extract = $ref->getMethod('extract');
        $extractParams = $extract->getParameters();
        $this->assertCount(3, $extractParams);
        $this->assertParamType($extractParams[1], PropagationGetterInterface::class, true);
        $this->assertParamType($extractParams[2], ContextInterface::class, true);
        $this->assertReturnType($extract, ContextInterface::class);
    }

    public function test_extended_span_processor_interface_contract(): void
    {
        $ref = new ReflectionClass(ExtendedSpanProcessorInterface::class);
        $this->assertTrue($ref->isInterface());

        $onStart = $ref->getMethod('onStart');
        $this->assertCount(2, $onStart->getParameters());
        $this->assertParamType($onStart->getParameters()[0], ReadWriteSpanInterface::class);
        $this->assertParamType($onStart->getParameters()[1], ContextInterface::class);
        $this->assertReturnType($onStart, 'void');

        $onEnding = $ref->getMethod('onEnding');
        $this->assertCount(1, $onEnding->getParameters());
        $this->assertParamType($onEnding->getParameters()[0], ReadWriteSpanInterface::class);
        $this->assertReturnType($onEnding, 'void');

        $onEnd = $ref->getMethod('onEnd');
        $this->assertCount(1, $onEnd->getParameters());
        $this->assertParamType($onEnd->getParameters()[0], ReadableSpanInterface::class);
        $this->assertReturnType($onEnd, 'void');

        $forceFlush = $ref->getMethod('forceFlush');
        $this->assertParamType($forceFlush->getParameters()[0], CancellationInterface::class, true);
        $this->assertReturnType($forceFlush, 'bool');

        $shutdown = $ref->getMethod('shutdown');
        $this->assertParamType($shutdown->getParameters()[0], CancellationInterface::class, true);
        $this->assertReturnType($shutdown, 'bool');
    }

    public function test_span_exporter_interface_contract(): void
    {
        $ref = new ReflectionClass(SpanExporterInterface::class);
        $this->assertTrue($ref->isInterface());

        $export = $ref->getMethod('export');
        $exportParams = $export->getParameters();
        $this->assertGreaterThanOrEqual(2, count($exportParams));
        $this->assertParamType($exportParams[0], 'iterable');
        $this->assertParamType($exportParams[1], CancellationInterface::class, true);
        $this->assertReturnType($export, FutureInterface::class);

        $shutdown = $ref->getMethod('shutdown');
        $this->assertParamType($shutdown->getParameters()[0], CancellationInterface::class, true);
        $this->assertReturnType($shutdown, 'bool');

        $forceFlush = $ref->getMethod('forceFlush');
        $this->assertParamType($forceFlush->getParameters()[0], CancellationInterface::class, true);
        $this->assertReturnType($forceFlush, 'bool');
    }

    public function test_span_data_interface_contract(): void
    {
        $ref = new ReflectionClass(SpanDataInterface::class);
        $this->assertTrue($ref->isInterface());

        foreach ([
            'getName',
            'getKind',
            'getContext',
            'getParentContext',
            'getStatus',
            'getStartEpochNanos',
            'getEndEpochNanos',
            'getAttributes',
            'getEvents',
            'getLinks',
            'getResource',
            'getInstrumentationScope',
            'hasEnded',
        ] as $method) {
            $this->assertTrue($ref->hasMethod($method), "SpanDataInterface missing $method()");
        }
    }

    private function assertParamType(ReflectionParameter $param, string $expected, bool $nullable = false): void
    {
        $type = $param->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type, "Parameter \${$param->getName()} should have a named type");
        $this->assertSame($expected, $type->getName(), "Parameter \${$param->getName()} type mismatch");
        $this->assertSame($nullable, $type->allowsNull(), "Parameter \${$param->getName()} nullability mismatch");
    }

    private function assertReturnType(\ReflectionMethod $method, string $expected): void
    {
        $type = $method->getReturnType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type, "Method {$method->getName()}() should have a named return type");
        $this->assertSame($expected, $type->getName(), "Method {$method->getName()}() return type mismatch");
    }
}
