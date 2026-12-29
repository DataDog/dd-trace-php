<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Integration\OtelEngine;

use PHPUnit\Framework\TestCase;

/**
 * Integration tests verifying DD_TRACE_ENGINE=otel end-to-end in isolated PHP
 * subprocesses: no class swap, stock OTel SDK owns span lifecycle, Datadog
 * components plug in behind the 4 public interfaces, and missing SDK falls back
 * cleanly to native with a single warning.
 *
 * @requires PHP >= 8.2
 */
final class OtelEngineAutoloadTest extends TestCase
{
    private function findVendorAutoload(): string
    {
        $candidates = [
            __DIR__ . '/../../vendor/autoload.php',
        ];
        foreach (glob(__DIR__ . '/../../vendor-sdk-*/autoload.php') ?: [] as $candidate) {
            $candidates[] = $candidate;
        }
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return realpath($path) ?: $path;
            }
        }
        $this->markTestSkipped('No OpenTelemetry SDK Composer autoloader found');
    }

    /**
     * @param array<string, string> $env
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runSubprocess(string $phpCode, array $env): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $mergedEnv = array_merge($_ENV, getenv(), $env);
        $sourcesPath = ini_get('datadog.trace.sources_path');
        if (!is_string($sourcesPath) || $sourcesPath === '') {
            $sourcesPath = realpath(__DIR__ . '/../../../../src') ?: '';
        }
        $cmd = [PHP_BINARY, '-d', 'datadog.trace.sources_path=' . $sourcesPath, '-r', $phpCode];
        $proc = proc_open($cmd, $descriptors, $pipes, null, $mergedEnv);
        $this->assertIsResource($proc);

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout === false ? '' : $stdout,
            'stderr' => $stderr === false ? '' : $stderr,
        ];
    }

    public function test_otel_engine_uses_stock_sdk_without_class_swap(): void
    {
        $autoload = $this->findVendorAutoload();
        $code = sprintf(
            <<<'PHP'
            require %s;
            $tp = \OpenTelemetry\API\Globals::tracerProvider();
            $tracer = $tp->getTracer('integration-test');
            $root = $tracer->spanBuilder('root')->startSpan();
            $scope = $root->activate();
            $child = $tracer->spanBuilder('child')->startSpan();
            $child->end();
            $scope->detach();
            $root->end();

            $spanFile = (new \ReflectionClass(\OpenTelemetry\SDK\Trace\Span::class))->getFileName();
            $ctxFile = (new \ReflectionClass(\OpenTelemetry\Context\Context::class))->getFileName();
            $exporter = \DDTrace\OtelEngine\Bootstrap::getExporter();

            echo json_encode([
                'engine' => dd_trace_env_config('DD_TRACE_ENGINE'),
                'activated' => \DDTrace\OtelEngine\Bootstrap::isActivated(),
                'span_file' => $spanFile,
                'ctx_file' => $ctxFile,
                'provider_class' => get_class($tp),
                'sampler_class' => get_class($tp->getSampler()),
                'propagator_class' => get_class(\OpenTelemetry\API\Globals::propagator()),
                'storage_class' => get_class(\OpenTelemetry\Context\Context::storage()),
                'exporter_class' => is_object($exporter) ? get_class($exporter) : null,
                'chunks' => $exporter instanceof \DDTrace\OtelEngine\DatadogExporter ? $exporter->getExportedChunks() : -1,
                'spans' => $exporter instanceof \DDTrace\OtelEngine\DatadogExporter ? $exporter->getExportedSpans() : -1,
                'native_calls' => $exporter instanceof \DDTrace\OtelEngine\DatadogExporter ? $exporter->getNativeExportCalls() : -1,
            ]);
            PHP,
            var_export($autoload, true)
        );

        $res = $this->runSubprocess($code, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_OTEL_ENABLED' => '1',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_TRACE_SIDECAR_TRACE_SENDER' => '0',
            'DD_TRACE_AGENT_URL' => 'http://127.0.0.1:1',
            'DD_TRACE_BGS_CONNECT_TIMEOUT' => '1',
            'DD_TRACE_BGS_TIMEOUT' => '1',
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
        ]);

        $this->assertSame(0, $res['exitCode'], 'Subprocess failed: ' . $res['stderr']);
        $data = json_decode(trim($res['stdout']), true);
        $this->assertIsArray($data, 'Invalid JSON output: ' . $res['stdout'] . ' stderr: ' . $res['stderr']);

        $this->assertSame(1, $data['engine']);
        $this->assertTrue($data['activated']);
        // Stock SDK classes loaded from vendor, NOT swapped with DDTrace/OpenTelemetry bridge
        $this->assertStringNotContainsString('DDTrace/OpenTelemetry', $data['span_file']);
        $this->assertStringNotContainsString('_generated_opentelemetry', $data['span_file']);
        $this->assertStringNotContainsString('DDTrace/OpenTelemetry', $data['ctx_file']);
        $this->assertStringNotContainsString('_generated_opentelemetry', $data['ctx_file']);

        $this->assertSame(\OpenTelemetry\SDK\Trace\TracerProvider::class, $data['provider_class']);
        $this->assertSame(\DDTrace\OtelEngine\DatadogSampler::class, $data['sampler_class']);
        $this->assertSame(\DDTrace\OtelEngine\DatadogPropagator::class, $data['propagator_class']);
        $this->assertSame(\DDTrace\OtelEngine\DatadogContextStorage::class, $data['storage_class']);
        $this->assertSame(\DDTrace\OtelEngine\DatadogExporter::class, $data['exporter_class']);
        $this->assertSame(1, $data['chunks']);
        $this->assertSame(2, $data['spans']);
        $this->assertSame(1, $data['native_calls']);
    }

    public function test_otel_engine_falls_back_when_sdk_is_not_installed(): void
    {
        $code = <<<'PHP'
            $activated = \DDTrace\OtelEngine\Bootstrap::activate();
            $reason = \DDTrace\OtelEngine\Bootstrap::checkCompatibility();
            echo json_encode([
                'activated' => $activated,
                'reason' => $reason,
            ]);
            PHP;

        $res = $this->runSubprocess($code, [
            'DD_TRACE_ENGINE' => 'otel',
            'DD_TRACE_GENERATE_ROOT_SPAN' => '0',
            'DD_TRACE_DEBUG' => '1',
        ]);

        $this->assertSame(0, $res['exitCode'], 'Subprocess failed: ' . $res['stderr']);
        $data = json_decode(trim($res['stdout']), true);
        $this->assertIsArray($data, 'Invalid JSON output: ' . $res['stdout'] . ' stderr: ' . $res['stderr']);

        $this->assertFalse($data['activated']);
        $this->assertNotNull($data['reason']);
        $this->assertStringContainsString('not installed', $data['reason']);
    }
}
