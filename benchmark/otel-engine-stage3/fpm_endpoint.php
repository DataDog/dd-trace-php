<?php

declare(strict_types=1);

/**
 * PHP-FPM + OPcache request endpoint for Gate G1 / G3 benchmarking.
 *
 * Query / FastCGI params:
 *   MODE         : baseline | dd_native | otel_api | otel_api_d0
 *   SPANS        : number of spans (e.g. 1 or 100)
 *   APP_WORK_ITERS : CPU loop iterations simulating realistic PHP app work
 *   OTEL_AUTOLOAD  : path to vendor/autoload.php
 */

$mode = $_SERVER['BENCH_MODE'] ?? 'baseline';
$spanCount = max(1, (int) ($_SERVER['BENCH_SPANS'] ?? 1));
$appWorkIters = max(0, (int) ($_SERVER['BENCH_APP_WORK'] ?? 0));
$autoload = $_SERVER['BENCH_OTEL_AUTOLOAD'] ?? '';

/**
 * Deterministic pure-PHP app work proxy (array hydration, string formatting,
 * hashing — similar to framework routing/template/Eloquent model hydration).
 */
$doAppWork = static function (int $iters): int {
    $acc = 0;
    for ($k = 0; $k < $iters; $k++) {
        $model = [
            'id' => $k,
            'slug' => 'item-' . $k,
            'title' => strtoupper('Product #' . $k),
            'price' => ($k % 97) * 1.25,
            'tags' => ['featured', 'cat-' . ($k % 7)],
        ];
        $acc += strlen(json_encode($model));
    }
    return $acc;
};

$spansCreated = 0;
$acc = 0;

if ($mode === 'baseline') {
    $acc = $doAppWork($appWorkIters);
} elseif ($mode === 'dd_native' || $mode === 'dd_facade') {
    if ($mode === 'dd_facade') {
        require $autoload;
        // Ensure Globals::tracerProvider() is initialized for the request
        \OpenTelemetry\API\Globals::tracerProvider();
    }
    $root = \DDTrace\start_trace_span();
    $root->name = 'http.server.request';
    $root->resource = 'GET /items';
    $root->type = 'web';
    $root->meta['http.request.method'] = 'GET';
    $root->meta['http.route'] = '/items';
    $root->meta['http.response.status_code'] = '200';
    $spansCreated++;

    $children = $spanCount - 1;
    $perSpanWork = $children > 0 ? intdiv($appWorkIters, $children) : 0;
    $remWork = $children > 0 ? ($appWorkIters % $children) : $appWorkIters;

    if ($remWork > 0) {
        $acc += $doAppWork($remWork);
    }

    for ($i = 0; $i < $children; $i++) {
        $child = \DDTrace\start_span();
        $child->name = 'mysql.query';
        $child->resource = 'SELECT id, name, price FROM items WHERE id = ?';
        $child->type = 'sql';
        $child->meta['db.system'] = 'mysql';
        $child->metrics['item.index'] = $i;

        if ($perSpanWork > 0) {
            $acc += $doAppWork($perSpanWork);
        }

        \DDTrace\close_span();
        $spansCreated++;
    }

    \DDTrace\close_span();
} else {
    require $autoload;

    if ($mode === 'otel_api_d0' && class_exists(\DDTrace\OtelEngine\Bootstrap::class)) {
        \DDTrace\OtelEngine\Bootstrap::reset();
        \DDTrace\OtelEngine\Bootstrap::activate(new \DDTrace\OtelEngine\NoopSpanExporter(), true);
    }

    $tracerProvider = \OpenTelemetry\API\Globals::tracerProvider();
    $tracer = $tracerProvider->getTracer('fpm.benchmark', '1.0.0');

    $root = $tracer->spanBuilder('GET /items')
        ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
        ->setAttribute('http.request.method', 'GET')
        ->setAttribute('http.route', '/items')
        ->setAttribute('http.response.status_code', 200)
        ->startSpan();
    $rootScope = $root->activate();
    $spansCreated++;

    $children = $spanCount - 1;
    $perSpanWork = $children > 0 ? intdiv($appWorkIters, $children) : 0;
    $remWork = $children > 0 ? ($appWorkIters % $children) : $appWorkIters;

    if ($remWork > 0) {
        $acc += $doAppWork($remWork);
    }

    for ($i = 0; $i < $children; $i++) {
        $child = $tracer->spanBuilder('SELECT items')
            ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
            ->setAttribute('db.system', 'mysql')
            ->setAttribute('db.statement', 'SELECT id, name, price FROM items WHERE id = ?')
            ->setAttribute('item.index', $i)
            ->startSpan();

        if ($perSpanWork > 0) {
            $acc += $doAppWork($perSpanWork);
        }

        $child->end();
        $spansCreated++;
    }

    $rootScope->detach();
    $root->end();

    if ($tracerProvider instanceof \OpenTelemetry\SDK\Trace\TracerProviderInterface) {
        $tracerProvider->forceFlush();
    }
}

header('Content-Type: application/json');
echo json_encode([
    'pid' => getmypid(),
    'spans' => $spansCreated,
    'acc' => $acc,
    'opcache' => function_exists('opcache_get_status') ? (bool) (opcache_get_status(false)['opcache_enabled'] ?? false) : false,
]);
