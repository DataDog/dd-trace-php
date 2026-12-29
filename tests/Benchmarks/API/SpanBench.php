<?php

declare(strict_types=1);

namespace Benchmarks\API;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\SDK\Trace\TracerProvider;

class SpanBench
{
    public $otelTracer;

    /**
     * @Revs(1000)
     * @Iterations(10)
     * @OutputTimeUnit("microseconds")
     * @RetryThreshold(10.0)
     * @Warmup(1)
     */
    public function benchDatadogAPI()
    {
        $span = \DDTrace\start_trace_span();
        $span->name = 'bench.basic_scenario';
        $span->meta['foo'] = 'bar';
        $span->metrics['bar'] = 1;

        for ($i = 0; $i < 6; $i++) {
            $childSpan = \DDTrace\start_span();
            $childSpan->name = 'bench.basic_scenario.child';
            $childSpan->meta['foo'] = 'bar';
            $childSpan->metrics['bar'] = 1;
        }

        for ($i = 0; $i < 6; $i++) {
            \DDTrace\close_span();
        }

        \DDTrace\close_span();
    }

    /**
     * @Revs(1000)
     * @Iterations(10)
     * @OutputTimeUnit("microseconds")
     * @RetryThreshold(10.0)
     * @BeforeMethods("setUpOpenTelemetry")
     * @Warmup(1)
     */
    public function benchOpenTelemetryAPI()
    {
        $span = $this->otelTracer->spanBuilder('bench.basic_scenario')->setParent(false)->startSpan();
        $span->setAttribute('foo', 'bar');
        $span->setAttribute('bar', 1);

        $spans = [];
        for ($i = 0; $i < 6; $i++) {
            $childSpan = $this->otelTracer->spanBuilder('bench.basic_scenario.child')->startSpan();
            $childSpan->setAttribute('foo', 'bar');
            $childSpan->setAttribute('bar', 1);
            $spans[] = $childSpan;
        }

        for ($i = 5; $i >= 0; $i--) {
            $spans[$i]->end();
        }

        $span->end();
    }

    /**
     * @Revs(1000)
     * @Iterations(10)
     * @OutputTimeUnit("microseconds")
     * @RetryThreshold(10.0)
     * @BeforeMethods("setUpOpenTelemetry")
     * @Warmup(1)
     */
    public function benchOpenTelemetryInteroperability()
    {
        $span = \DDTrace\start_trace_span();
        $span->name = 'bench.basic_scenario';
        $span->meta['foo'] = 'bar';
        $span->metrics['bar'] = 1;

        for ($i = 0; $i < 6; $i++) {
            $childSpan = \DDTrace\start_span();
            $childSpan->name = 'bench.basic_scenario.child';
            $childSpan->meta['foo'] = 'bar';
            $childSpan->metrics['bar'] = 1;
        }

        Span::getCurrent(); // Triggers OpenTelemetry span creation

        for ($i = 0; $i < 6; $i++) {
            \DDTrace\close_span();
        }

        \DDTrace\close_span();
    }

    public function setUpOpenTelemetry()
    {
        $this->otelTracer = (new TracerProvider())->getTracer('benchmarks');
    }

    /** @var \OpenTelemetry\API\Trace\TracerInterface|null */
    public $otelEngineTracer = null;

    /** @var \OpenTelemetry\API\Trace\TracerInterface|null */
    public $otelEngineV1Tracer = null;

    public function setUpOtelEngine()
    {
        if (
            \PHP_VERSION_ID < 80200
            || !\interface_exists(\OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface::class)
        ) {
            $this->otelEngineTracer = null;
            return;
        }
        $exporter = new \DDTrace\OtelEngine\NoopSpanExporter();
        $registry = new \DDTrace\OtelEngine\TraceRegistry('benchmarks', 'bench');
        $provider = \DDTrace\OtelEngine\Bootstrap::createTracerProvider(
            $exporter,
            \OpenTelemetry\SDK\Resource\ResourceInfoFactory::emptyResource(),
            $registry
        );
        $this->otelEngineTracer = $provider->getTracer('benchmarks');
    }

    public function setUpOtelEngineV1Export()
    {
        if (
            \PHP_VERSION_ID < 80200
            || !\interface_exists(\OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface::class)
            || !\function_exists('DDTrace\\Internal\\export_otel_chunk')
        ) {
            $this->otelEngineV1Tracer = null;
            return;
        }
        $registry = new \DDTrace\OtelEngine\TraceRegistry('benchmarks', 'bench');
        $exporter = new \DDTrace\OtelEngine\DatadogExporter($registry, false, false);
        $provider = \DDTrace\OtelEngine\Bootstrap::createTracerProvider(
            $exporter,
            \OpenTelemetry\SDK\Resource\ResourceInfoFactory::emptyResource(),
            $registry
        );
        $this->otelEngineV1Tracer = $provider->getTracer('benchmarks');
    }

    /**
     * @Revs(1000)
     * @Iterations(10)
     * @OutputTimeUnit("microseconds")
     * @RetryThreshold(10.0)
     * @BeforeMethods("setUpOtelEngine")
     * @Warmup(1)
     */
    public function benchOtelEngineStartEndAndAttributes()
    {
        if ($this->otelEngineTracer === null) {
            return;
        }
        $span = $this->otelEngineTracer->spanBuilder('bench.basic_scenario')->setParent(false)->startSpan();
        $span->setAttribute('foo', 'bar');
        $span->setAttribute('bar', 1);

        $spans = [];
        for ($i = 0; $i < 6; $i++) {
            $childSpan = $this->otelEngineTracer->spanBuilder('bench.basic_scenario.child')->startSpan();
            $childSpan->setAttribute('foo', 'bar');
            $childSpan->setAttribute('bar', 1);
            $spans[] = $childSpan;
        }

        for ($i = 5; $i >= 0; $i--) {
            $spans[$i]->end();
        }

        $span->end();
    }

    /**
     * @Revs(500)
     * @Iterations(10)
     * @OutputTimeUnit("microseconds")
     * @RetryThreshold(10.0)
     * @BeforeMethods("setUpOtelEngine")
     * @Warmup(1)
     */
    public function benchOtelEngineTwentySpanChunk()
    {
        if ($this->otelEngineTracer === null) {
            return;
        }
        $root = $this->otelEngineTracer->spanBuilder('bench.chunk.root')
            ->setParent(false)
            ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', 'GET')
            ->setAttribute('http.route', '/items')
            ->startSpan();
        $scope = $root->activate();

        for ($i = 0; $i < 19; $i++) {
            $child = $this->otelEngineTracer->spanBuilder('bench.chunk.child')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->setAttribute('db.system', 'mysql')
                ->setAttribute('db.statement', 'SELECT * FROM items WHERE id = ?')
                ->setAttribute('item.index', $i)
                ->startSpan();
            $child->end();
        }

        $scope->detach();
        $root->end();
    }

    /**
     * @Revs(200)
     * @Iterations(10)
     * @OutputTimeUnit("microseconds")
     * @RetryThreshold(10.0)
     * @BeforeMethods("setUpOtelEngineV1Export")
     * @Warmup(1)
     */
    public function benchOtelEngineTwentySpanChunkV1Export()
    {
        if ($this->otelEngineV1Tracer === null) {
            return;
        }
        $root = $this->otelEngineV1Tracer->spanBuilder('bench.chunk.root')
            ->setParent(false)
            ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', 'GET')
            ->setAttribute('http.route', '/items')
            ->startSpan();
        $scope = $root->activate();

        for ($i = 0; $i < 19; $i++) {
            $child = $this->otelEngineV1Tracer->spanBuilder('bench.chunk.child')
                ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
                ->setAttribute('db.system', 'mysql')
                ->setAttribute('db.statement', 'SELECT * FROM items WHERE id = ?')
                ->setAttribute('item.index', $i)
                ->startSpan();
            $child->end();
        }

        $scope->detach();
        $root->end();
    }
}
