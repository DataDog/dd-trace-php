<?php

declare(strict_types=1);

/**
 * Single-request worker for Stage 1 (Gate G1) cost-floor measurements.
 *
 * Captures CPU and wall time starting BEFORE Composer/OTel SDK autoload so
 * per-request SDK setup cost (opentelemetry-php#2153) is measured accurately.
 */

$ruStart = getrusage();
$t0 = hrtime(true);

$autoload = $argv[1] ?? '';
$mode = $argv[2] ?? 'baseline';
$spanCount = max(1, (int) ($argv[3] ?? 1));

$spansCreated = 0;

if ($mode === 'baseline') {
    // Minimal app work equivalent to the instrumented path without OTel/ddtrace
    $acc = 0;
    for ($i = 0; $i < $spanCount; $i++) {
        $row = ['id' => $i, 'name' => "item_$i", 'price' => $i * 1.5];
        $acc += strlen($row['name']);
    }
    if ($acc < 0) {
        echo $acc;
    }
} elseif ($mode === 'dd_native') {
    $root = \DDTrace\start_trace_span();
    $root->name = 'http.server.request';
    $root->resource = 'GET /items';
    $root->type = 'web';
    $root->meta['http.request.method'] = 'GET';
    $root->meta['http.route'] = '/items';
    $root->meta['http.response.status_code'] = '200';
    $spansCreated++;

    $children = $spanCount - 1;
    $acc = 0;
    for ($i = 0; $i < $children; $i++) {
        $child = \DDTrace\start_span();
        $child->name = 'mysql.query';
        $child->resource = 'SELECT id, name, price FROM items WHERE id = ?';
        $child->type = 'sql';
        $child->meta['db.system'] = 'mysql';
        $child->metrics['item.index'] = $i;

        $row = ['id' => $i, 'name' => "item_$i", 'price' => $i * 1.5];
        $acc += strlen($row['name']);

        \DDTrace\close_span();
        $spansCreated++;
    }

    if ($acc < 0) {
        echo $acc;
    }

    \DDTrace\close_span();
} else {
    require $autoload;

    if ($mode === 'otel_api_d0' && class_exists(\DDTrace\OtelEngine\Bootstrap::class)) {
        \DDTrace\OtelEngine\Bootstrap::reset();
        \DDTrace\OtelEngine\Bootstrap::activate(new \DDTrace\OtelEngine\NoopSpanExporter(), true);
    }

    $tracerProvider = \OpenTelemetry\API\Globals::tracerProvider();
    $tracer = $tracerProvider->getTracer('stage1.benchmark', '1.0.0');

    $root = $tracer->spanBuilder('GET /items')
        ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
        ->setAttribute('http.request.method', 'GET')
        ->setAttribute('http.route', '/items')
        ->setAttribute('http.response.status_code', 200)
        ->startSpan();
    $rootScope = $root->activate();
    $spansCreated++;

    $children = $spanCount - 1;
    $acc = 0;
    for ($i = 0; $i < $children; $i++) {
        $child = $tracer->spanBuilder('SELECT items')
            ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
            ->setAttribute('db.system', 'mysql')
            ->setAttribute('db.statement', 'SELECT id, name, price FROM items WHERE id = ?')
            ->setAttribute('item.index', $i)
            ->startSpan();

        $row = ['id' => $i, 'name' => "item_$i", 'price' => $i * 1.5];
        $acc += strlen($row['name']);

        $child->end();
        $spansCreated++;
    }

    if ($acc < 0) {
        echo $acc;
    }

    $rootScope->detach();
    $root->end();

    if ($tracerProvider instanceof \OpenTelemetry\SDK\Trace\TracerProviderInterface) {
        $tracerProvider->forceFlush();
    }
}

$t1 = hrtime(true);
$ruEnd = getrusage();

$wallMs = ($t1 - $t0) / 1e6;
$userUs = ($ruEnd['ru_utime.tv_sec'] - $ruStart['ru_utime.tv_sec']) * 1e6
    + ($ruEnd['ru_utime.tv_usec'] - $ruStart['ru_utime.tv_usec']);
$sysUs = ($ruEnd['ru_stime.tv_sec'] - $ruStart['ru_stime.tv_sec']) * 1e6
    + ($ruEnd['ru_stime.tv_usec'] - $ruStart['ru_stime.tv_usec']);
$cpuMs = ($userUs + $sysUs) / 1000.0;
$rssKb = (int) ($ruEnd['ru_maxrss'] ?? 0);
if (PHP_OS_FAMILY === 'Darwin') {
    $rssKb = (int) round($rssKb / 1024);
}

echo json_encode([
    'wall_ms' => $wallMs,
    'cpu_ms' => $cpuMs,
    'rss_kb' => $rssKb,
    'spans' => $spansCreated,
]) . "\n";
