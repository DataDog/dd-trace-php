<?php

declare(strict_types=1);

namespace DDTrace\Tests\OpenTelemetry\Unit\OtelEngine;

use DDTrace\OtelEngine\Bootstrap;
use DDTrace\OtelEngine\DatadogContextStorage;
use DDTrace\OtelEngine\DatadogExporter;
use DDTrace\OtelEngine\DatadogPropagator;
use DDTrace\OtelEngine\DatadogSampler;
use DDTrace\OtelEngine\DatadogTraceProcessor;
use DDTrace\OtelEngine\NoopSpanExporter;
use DDTrace\OtelEngine\TraceRegistry;
use Fiber;
use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\SamplingResult;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the four Datadog OTel-SDK engine components and TraceRegistry.
 *
 * @requires PHP >= 8.2
 */
final class OtelEngineComponentsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(\OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface::class)) {
            $this->markTestSkipped('Requires open-telemetry/sdk >= 1.16');
        }
    }

    public function test_datadog_sampler_always_returns_record_only_and_preserves_tracestate(): void
    {
        $sampler = new DatadogSampler();
        $this->assertSame('DatadogSampler', $sampler->getDescription());

        $emptyResult = $sampler->shouldSample(
            Context::getRoot(),
            '0123456789abcdef0123456789abcdef',
            'test.span',
            SpanKind::KIND_INTERNAL,
            Attributes::create([]),
            [],
        );
        $this->assertSame(SamplingResult::RECORD_ONLY, $emptyResult->getDecision());
        $this->assertNull($emptyResult->getTraceState());

        // Reuses cached SamplingResult when no parent TraceState exists
        $secondEmpty = $sampler->shouldSample(
            Context::getRoot(),
            'fedcba9876543210fedcba9876543210',
            'test.span.2',
            SpanKind::KIND_SERVER,
            Attributes::create([]),
            [],
        );
        $this->assertSame($emptyResult, $secondEmpty);

        // Preserves parent TraceState when present
        $ts = new TraceState('dd=s:1;t.dm:-0');
        $parentSc = SpanContext::createFromRemoteParent(
            '0123456789abcdef0123456789abcdef',
            '0123456789abcdef',
            TraceFlags::SAMPLED,
            $ts,
        );
        $parentCtx = Context::getRoot()->withContextValue(Span::wrap($parentSc));
        $withTs = $sampler->shouldSample(
            $parentCtx,
            '0123456789abcdef0123456789abcdef',
            'child.span',
            SpanKind::KIND_CLIENT,
            Attributes::create([]),
            [],
        );
        $this->assertSame(SamplingResult::RECORD_ONLY, $withTs->getDecision());
        $this->assertSame($ts, $withTs->getTraceState());
    }

    public function test_context_storage_supports_nested_scopes_fibers_and_forks(): void
    {
        $storage = new DatadogContextStorage();
        $key = Context::createKey('test.key');

        $ctxA = Context::getRoot()->with($key, 'A');
        $ctxB = $ctxA->with($key, 'B');

        $scopeA = $storage->attach($ctxA);
        $this->assertSame('A', $storage->current()->get($key));

        $scopeB = $storage->attach($ctxB);
        $this->assertSame('B', $storage->current()->get($key));

        // Out-of-order detach returns MISMATCH and preserves B as top
        $flags = $scopeA->detach();
        $this->assertNotSame(0, $flags & ScopeInterface::MISMATCH);
        $this->assertSame('B', $storage->current()->get($key));

        // Double detach returns DETACHED
        $this->assertSame(ScopeInterface::DETACHED, $scopeA->detach());

        // Fiber isolation
        $observed = [];
        $f1 = new Fiber(function () use ($storage, $key, &$observed): void {
            $s = $storage->attach(Context::getRoot()->with($key, 'F1'));
            Fiber::suspend();
            $observed['f1'] = $storage->current()->get($key);
            $s->detach();
        });
        $f2 = new Fiber(function () use ($storage, $key, &$observed): void {
            $s = $storage->attach(Context::getRoot()->with($key, 'F2'));
            Fiber::suspend();
            $observed['f2'] = $storage->current()->get($key);
            $s->detach();
        });

        $f1->start();
        $f2->start();
        $this->assertSame('B', $storage->current()->get($key));
        $f1->resume();
        $f2->resume();

        $this->assertSame(['f1' => 'F1', 'f2' => 'F2'], $observed);
        $this->assertSame(0, $scopeB->detach());
        $this->assertNull($storage->current()->get($key));

        // ExecutionContextAwareInterface fork / switch / destroy
        $sMain = $storage->attach($ctxA);
        $storage->fork('worker-1');
        $storage->switch('worker-1');
        $this->assertSame('A', $storage->current()->get($key));
        $sWorker = $storage->attach($ctxB);
        $this->assertSame('B', $storage->current()->get($key));

        $storage->switch('main');
        $this->assertSame('A', $storage->current()->get($key));

        $storage->switch('worker-1');
        $this->assertSame('B', $storage->current()->get($key));
        $sWorker->detach();
        $storage->switch('main');
        $storage->destroy('worker-1');
        $sMain->detach();
    }

    public function test_processor_finishes_on_ending_and_exports_chunk_once_on_root_end(): void
    {
        $exportedChunks = [];
        $capturingExporter = new class($exportedChunks) implements SpanExporterInterface {
            /** @var list<list<SpanDataInterface>> */
            public array $chunks;
            public function __construct(array &$chunks)
            {
                $this->chunks = &$chunks;
            }
            public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
            {
                $this->chunks[] = is_array($batch) ? array_values($batch) : iterator_to_array($batch, false);
                return new CompletedFuture(true);
            }
            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }
            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }
        };

        $registry = new TraceRegistry('checkout-svc', 'prod');
        $processor = new DatadogTraceProcessor($capturingExporter, $registry, 'checkout-svc');
        $provider = TracerProvider::builder()
            ->setSampler(new DatadogSampler())
            ->addSpanProcessor($processor)
            ->setResource(ResourceInfoFactory::emptyResource())
            ->build();

        $tracer = $provider->getTracer('test');
        $root = $tracer->spanBuilder('GET /orders')
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', 'GET')
            ->setAttribute('http.route', '/orders/{id}')
            ->startSpan();
        $rootScope = $root->activate();

        $child = $tracer->spanBuilder('SELECT orders')
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('db.system', 'mysql')
            ->setAttribute('db.statement', 'SELECT * FROM orders WHERE id = ?')
            ->startSpan();
        $child->end();

        // Child ended, but local root is still open -> nothing exported yet
        $this->assertCount(0, $exportedChunks);

        $rootScope->detach();
        $root->end();

        // Root ended -> entire 2-span chunk exported in a single call
        $this->assertCount(1, $exportedChunks);
        $this->assertCount(2, $exportedChunks[0]);

        $spansByName = [];
        foreach ($exportedChunks[0] as $sd) {
            $spansByName[$sd->getName()] = $sd;
        }

        $childAttrs = $spansByName['SELECT orders']->getAttributes()->toArray();
        $this->assertSame('mysql.query', $childAttrs['operation.name']);
        $this->assertSame('SELECT orders', $spansByName['SELECT orders']->getName());

        $rootAttrs = $spansByName['GET /orders']->getAttributes()->toArray();
        $this->assertSame('http.server.request', $rootAttrs['operation.name']);
        $this->assertSame('otel', $rootAttrs['_dd.engine']);

        // Registry cleaned up after root end
        $this->assertSame(0, $registry->activeTraceCount());
    }

    public function test_datadog_exporter_invokes_single_native_call_per_chunk_and_captures_v1_view(): void
    {
        if (!function_exists('DDTrace\\Internal\\export_otel_chunk')) {
            $this->markTestSkipped('Requires ddtrace extension with export_otel_chunk');
        }

        $registry = new TraceRegistry('checkout-svc', 'prod');
        $exporter = new DatadogExporter($registry, send: false, captureViews: true);
        $provider = Bootstrap::createTracerProvider($exporter, ResourceInfoFactory::emptyResource(), $registry);

        $tracer = $provider->getTracer('test');
        $root = $tracer->spanBuilder('GET /orders')
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', 'GET')
            ->setAttribute('http.response.status_code', 201)
            ->setAttribute('component', 'slim')
            ->startSpan();
        $scope = $root->activate();

        $child = $tracer->spanBuilder('SELECT orders')
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('db.system', 'mysql')
            ->setAttribute('service.name', 'orders-db')
            ->startSpan();
        $child->recordException(new \RuntimeException('db timeout'));
        $child->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, 'db timeout');
        $child->end();

        $scope->detach();
        $root->end();

        // Protocol invariant: <= 1 native export call per chunk
        $this->assertSame(1, $exporter->getExportedChunks());
        $this->assertSame(2, $exporter->getExportedSpans());
        $this->assertSame(1, $exporter->getNativeExportCalls());

        $chunks = $exporter->drainCapturedChunks();
        $this->assertCount(1, $chunks);
        $this->assertCount(2, $chunks[0]['spans']);

        $byRes = [];
        foreach ($chunks[0]['spans'] as $sp) {
            $byRes[$sp['resource']] = $sp;
        }

        $this->assertSame('http.server.request', $byRes['GET /orders']['name']);
        $this->assertSame('201', $byRes['GET /orders']['attributes']['http.status_code']);
        $this->assertArrayNotHasKey('http.response.status_code', $byRes['GET /orders']['attributes']);
        $this->assertSame('slim', $byRes['GET /orders']['component']);
        $this->assertSame(2, $byRes['GET /orders']['span_kind']); // DDTRACE_SPAN_KIND_SERVER

        $this->assertSame('mysql.query', $byRes['SELECT orders']['name']);
        $this->assertSame('orders-db', $byRes['SELECT orders']['service']);
        $this->assertSame(3, $byRes['SELECT orders']['span_kind']); // DDTRACE_SPAN_KIND_CLIENT
        $this->assertTrue($byRes['SELECT orders']['error']);
        $this->assertSame('db timeout', $byRes['SELECT orders']['attributes']['error.message']);
        $this->assertArrayHasKey('error.stack', $byRes['SELECT orders']['attributes']);
        $this->assertSame('exception', $byRes['SELECT orders']['span_events'][0]['name']);
    }

    public function test_noop_exporter_counts_chunks_and_spans(): void
    {
        $registry = new TraceRegistry('bench-svc', 'test');
        $exporter = new NoopSpanExporter();
        $provider = Bootstrap::createTracerProvider($exporter, ResourceInfoFactory::emptyResource(), $registry);

        $tracer = $provider->getTracer('bench');
        $root = $tracer->spanBuilder('root')->startSpan();
        $scope = $root->activate();
        for ($i = 0; $i < 5; $i++) {
            $tracer->spanBuilder("child.$i")->startSpan()->end();
        }
        $scope->detach();
        $root->end();

        $this->assertSame(1, $exporter->getExportedChunks());
        $this->assertSame(6, $exporter->getExportedSpans());
    }

    public function test_datadog_propagator_inject_and_extract_roundtrip(): void
    {
        $registry = new TraceRegistry('api-svc', 'prod');
        $propagator = new DatadogPropagator(
            $registry,
            ['datadog', 'tracecontext', 'b3', 'baggage'],
            ['datadog', 'tracecontext', 'baggage'],
        );

        $traceId = '6543210fedcba9878000000000000001'; // high bit set in low 64 bits
        $spanId = 'fedcba9876543210';
        $registry->onSpanStart($traceId, $spanId, true, false, null);

        $sc = SpanContext::create($traceId, $spanId, TraceFlags::DEFAULT);
        $baggage = Baggage::getBuilder()->set('user.id', '42')->build();
        $ctx = Context::getRoot()
            ->withContextValue(Span::wrap($sc))
            ->withContextValue($baggage);

        $carrier = [];
        $propagator->inject($carrier, null, $ctx);

        $this->assertArrayHasKey('x-datadog-trace-id', $carrier);
        $this->assertArrayHasKey('x-datadog-parent-id', $carrier);
        $this->assertArrayHasKey('x-datadog-sampling-priority', $carrier);
        $this->assertArrayHasKey('x-datadog-tags', $carrier);
        $this->assertStringContainsString('_dd.p.tid=6543210fedcba987', $carrier['x-datadog-tags']);
        $this->assertArrayHasKey('traceparent', $carrier);
        $this->assertArrayHasKey('tracestate', $carrier);
        $this->assertStringContainsString('dd=s:', $carrier['tracestate']);
        $this->assertSame('user.id=42', $carrier['baggage']);

        // Extract via Datadog headers
        $extracted = $propagator->extract($carrier);
        $extractedSc = Span::fromContext($extracted)->getContext();
        $this->assertTrue($extractedSc->isValid());
        $this->assertTrue($extractedSc->isRemote());
        $this->assertSame($traceId, $extractedSc->getTraceId());
        $this->assertSame($spanId, $extractedSc->getSpanId());
        $this->assertSame('42', Baggage::fromContext($extracted)->getValue('user.id'));
        $this->assertSame((int) $carrier['x-datadog-sampling-priority'], $extracted->get(DatadogPropagator::propagatedPriorityKey()));

        // Extract via W3C only
        $w3cOnly = [
            'traceparent' => $carrier['traceparent'],
            'tracestate' => $carrier['tracestate'],
        ];
        $extractedW3c = $propagator->extract($w3cOnly);
        $w3cSc = Span::fromContext($extractedW3c)->getContext();
        $this->assertSame($traceId, $w3cSc->getTraceId());
        $this->assertSame($spanId, $w3cSc->getSpanId());
    }
}
