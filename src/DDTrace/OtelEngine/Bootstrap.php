<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextStorageInterface;
use OpenTelemetry\Context\ExecutionContextAwareInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Util\ShutdownHandler;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;

/**
 * Bootstrap and lifecycle wiring for DD_TRACE_ENGINE=otel.
 *
 * Verifies PHP >= 8.2 and open-telemetry/sdk >= 1.16, falls back to the native
 * engine with a single telemetry warning when unsupported, and wires Datadog's
 * components behind the four public OTel SDK interfaces without swapping any
 * OpenTelemetry\* classes.
 */
final class Bootstrap
{
    private static bool $hooksInstalled = false;
    private static bool $activated = false;
    private static bool $fallbackLogged = false;
    private static bool $initializerRegistered = false;
    private static bool $sdkAutoloaderActive = false;

    private static ?TraceRegistry $registry = null;
    private static ?DatadogSampler $sampler = null;
    private static ?DatadogPropagator $propagator = null;
    private static ?DatadogContextStorage $contextStorage = null;
    private static ?SpanExporterInterface $exporter = null;
    private static ?DatadogTraceProcessor $processor = null;

    /**
     * Installs lightweight hooks on OTel SDK entry points when DD_TRACE_ENGINE=otel.
     * Invoked once per request from autoload_php_files.c before any OpenTelemetry\*
     * class is loaded by Composer.
     */
    public static function init(): void
    {
        if (self::$hooksInstalled) {
            return;
        }
        self::$hooksInstalled = true;

        if (!\function_exists('DDTrace\\install_hook')) {
            return;
        }

        // Track when SdkAutoloader registers its own Globals initializer so we
        // intercept it in-place rather than building a second TracerProvider.
        \DDTrace\install_hook(
            'OpenTelemetry\\SDK\\SdkAutoloader::autoload',
            static function (): void {
                if (
                    \class_exists(\OpenTelemetry\SDK\SdkAutoloader::class)
                    && \OpenTelemetry\SDK\SdkAutoloader::isEnabled()
                    && self::activate(registerInitializer: false)
                ) {
                    self::$sdkAutoloaderActive = true;
                }
            }
        );

        // Intercept SdkAutoloader::environmentBasedInitializer so we build the stock
        // TracerProvider exactly once with Datadog's Sampler, Processor, Exporter, and
        // Propagator — never constructing an OTLP HTTP exporter or BatchSpanProcessor.
        \DDTrace\install_hook(
            'OpenTelemetry\\SDK\\SdkAutoloader::environmentBasedInitializer',
            static function (\DDTrace\HookData $hook): void {
                $hook->disableJitInlining();
                if (self::activate(registerInitializer: false)) {
                    $hook->suppressCall();
                }
            },
            static function (\DDTrace\HookData $hook): void {
                if (!self::isActivated()) {
                    return;
                }
                $configurator = $hook->args[0] ?? null;
                if ($configurator instanceof Configurator) {
                    $hook->overrideReturnValue(self::configureGlobals($configurator));
                }
            }
        );

        // Register Datadog's Globals initializer when an app accesses Globals directly
        // without running SdkAutoloader::autoload() (e.g. OTEL_PHP_AUTOLOAD_ENABLED unset).
        \DDTrace\install_hook(
            'OpenTelemetry\\API\\Globals::globals',
            static function (): void {
                self::activate(registerInitializer: !self::$sdkAutoloaderActive);
            }
        );
    }

    /**
     * Verifies PHP + SDK compatibility without mutating global state.
     *
     * @return ?string Null when compatible, or a human-readable incompatibility reason.
     */
    public static function checkCompatibility(): ?string
    {
        if (\PHP_VERSION_ID < 80200) {
            return 'PHP 8.2 or later is required (running PHP ' . \PHP_VERSION . ')';
        }

        if (!\class_exists(Context::class)) {
            return 'open-telemetry/context is not installed';
        }

        if (!\class_exists(TracerProvider::class)) {
            return 'open-telemetry/sdk is not installed';
        }

        // ExtendedSpanProcessorInterface was introduced in open-telemetry/sdk 1.16.0
        if (!\interface_exists(ExtendedSpanProcessorInterface::class)) {
            return 'open-telemetry/sdk >= 1.16.0 is required (ExtendedSpanProcessorInterface missing)';
        }

        if (
            !\interface_exists(SamplerInterface::class)
            || !\interface_exists(SpanExporterInterface::class)
            || !\interface_exists(TextMapPropagatorInterface::class)
            || !\interface_exists(ContextStorageInterface::class)
            || !\interface_exists(ExecutionContextAwareInterface::class)
        ) {
            return 'required OpenTelemetry SDK interfaces are missing';
        }

        return null;
    }

    /**
     * Activates the OTel-SDK engine if compatible; otherwise logs a single fallback
     * warning and returns false so the native engine remains active.
     */
    public static function activate(?SpanExporterInterface $exporter = null, bool $registerInitializer = true): bool
    {
        if (self::$activated) {
            if ($registerInitializer) {
                self::registerGlobalsInitializer();
            }
            return true;
        }

        $reason = self::checkCompatibility();
        if ($reason !== null) {
            self::logFallbackOnce($reason);
            return false;
        }

        self::$activated = true;
        self::$registry = new TraceRegistry();
        self::$contextStorage = new DatadogContextStorage(self::$registry);
        Context::setStorage(self::$contextStorage);

        self::$sampler = new DatadogSampler();
        self::$exporter = $exporter ?? new DatadogExporter(self::$registry);
        self::$processor = new DatadogTraceProcessor(self::$exporter, self::$registry);
        self::$propagator = new DatadogPropagator(self::$registry);

        if ($registerInitializer) {
            self::registerGlobalsInitializer();
        }

        SpanDataBridge::enable();

        return true;
    }

    /**
     * Builds a stock OpenTelemetry\SDK\Trace\TracerProvider wired with Datadog's
     * Sampler, ExtendedSpanProcessor, and Exporter (DatadogExporter by default).
     */
    public static function createTracerProvider(
        ?SpanExporterInterface $exporter = null,
        ?ResourceInfo $resource = null,
        ?TraceRegistry $registry = null,
    ): TracerProviderInterface {
        $reg = $registry ?? (self::$registry ??= new TraceRegistry());
        $exp = $exporter ?? (self::$exporter ??= new DatadogExporter($reg));
        $sampler = self::$sampler ??= new DatadogSampler();
        $processor = new DatadogTraceProcessor($exp, $reg);

        $tp = TracerProvider::builder()
            ->setSampler($sampler)
            ->addSpanProcessor($processor)
            ->setResource($resource ?? self::buildDefaultResource())
            ->build();

        if (SpanDataBridge::isEnabled()) {
            SpanDataBridge::setTracerProvider($tp);
        }

        return $tp;
    }

    public static function isActivated(): bool
    {
        return self::$activated;
    }

    public static function getRegistry(): ?TraceRegistry
    {
        return self::$registry;
    }

    public static function getContextStorage(): ?DatadogContextStorage
    {
        return self::$contextStorage;
    }

    public static function getPropagator(): ?DatadogPropagator
    {
        return self::$propagator;
    }

    public static function getExporter(): ?SpanExporterInterface
    {
        return self::$exporter;
    }

    /**
     * Resets static state (intended for tests and benchmarks).
     */
    public static function reset(): void
    {
        SpanDataBridge::reset();
        self::$activated = false;
        self::$fallbackLogged = false;
        self::$initializerRegistered = false;
        self::$sdkAutoloaderActive = false;
        self::$registry = null;
        self::$sampler = null;
        self::$propagator = null;
        self::$contextStorage = null;
        self::$exporter = null;
        self::$processor = null;
    }

    private static function configureGlobals(Configurator $configurator): Configurator
    {
        $registry = self::$registry ??= new TraceRegistry();
        $exporter = self::$exporter ??= new DatadogExporter($registry);
        $tracerProvider = TracerProvider::builder()
            ->setSampler(self::$sampler ?? new DatadogSampler())
            ->addSpanProcessor(self::$processor ?? new DatadogTraceProcessor($exporter, $registry))
            ->setResource(self::buildDefaultResource())
            ->build();

        if (\class_exists(ShutdownHandler::class)) {
            ShutdownHandler::register($tracerProvider->shutdown(...));
        }

        SpanDataBridge::setTracerProvider($tracerProvider);

        return $configurator
            ->withTracerProvider($tracerProvider)
            ->withPropagator(self::$propagator ?? new DatadogPropagator($registry));
    }

    private static function buildDefaultResource(): ResourceInfo
    {
        $hasEnvConfig = \function_exists('dd_trace_env_config');
        $hasResourceCache = \function_exists('DDTrace\\Internal\\otel_resource_cache');

        $reportHostname = $hasEnvConfig && (bool) \dd_trace_env_config('DD_TRACE_REPORT_HOSTNAME');
        $ddHostname = $reportHostname ? \dd_trace_env_config('DD_HOSTNAME') : '';
        $ddService = $hasEnvConfig ? \dd_trace_env_config('DD_SERVICE') : '';
        $ddEnv = $hasEnvConfig ? \dd_trace_env_config('DD_ENV') : '';
        $ddVersion = $hasEnvConfig ? \dd_trace_env_config('DD_VERSION') : '';
        $ddTags = $hasEnvConfig ? \dd_trace_env_config('DD_TAGS') : null;

        $cacheKey = null;
        if ($hasResourceCache) {
            $otelDetectors = (string) ($_SERVER['OTEL_PHP_DETECTORS'] ?? \getenv('OTEL_PHP_DETECTORS') ?: '');
            $otelResAttrs = (string) ($_SERVER['OTEL_RESOURCE_ATTRIBUTES'] ?? \getenv('OTEL_RESOURCE_ATTRIBUTES') ?: '');
            $otelSvcName = (string) ($_SERVER['OTEL_SERVICE_NAME'] ?? \getenv('OTEL_SERVICE_NAME') ?: '');
            $tagsKey = \is_array($ddTags) && $ddTags !== [] ? \json_encode($ddTags) : '';
            $cacheKey = ($reportHostname ? '1' : '0')
                . '|' . (\is_string($ddHostname) ? $ddHostname : '')
                . '|' . (\is_string($ddService) ? $ddService : '')
                . '|' . (\is_string($ddEnv) ? $ddEnv : '')
                . '|' . (\is_string($ddVersion) ? $ddVersion : '')
                . '|' . $tagsKey
                . '|' . $otelDetectors
                . '|' . $otelResAttrs
                . '|' . $otelSvcName;

            $cached = \DDTrace\Internal\otel_resource_cache($cacheKey);
            if ($cached !== null) {
                $decoded = \json_decode($cached, true);
                if (\is_array($decoded) && isset($decoded['a']) && \is_array($decoded['a'])) {
                    return ResourceInfo::create(
                        Attributes::create($decoded['a']),
                        \is_string($decoded['s'] ?? null) ? $decoded['s'] : null,
                    );
                }
            }
        }

        SpanDataBridge::pause();
        try {
            $resource = ResourceInfoFactory::defaultResource();
        } finally {
            SpanDataBridge::resume();
        }
        if (!$hasEnvConfig) {
            return $resource;
        }

        // Mirror src/DDTrace/OpenTelemetry/Detectors/Host.php: strip auto-detected
        // host.name unless DD_TRACE_REPORT_HOSTNAME is enabled.
        $baseAttrs = $resource->getAttributes()->toArray();
        if (!$reportHostname) {
            unset($baseAttrs['host.name']);
        } elseif (\is_string($ddHostname) && $ddHostname !== '') {
            $baseAttrs['host.name'] = $ddHostname;
        }

        // Mirror src/DDTrace/OpenTelemetry/Detectors/{Service,Environment}.php
        if (\is_string($ddService) && $ddService !== '') {
            $baseAttrs['service.name'] = $ddService;
        }
        if (\is_string($ddEnv) && $ddEnv !== '') {
            $baseAttrs['deployment.environment.name'] = $ddEnv;
        }
        if (\is_string($ddVersion) && $ddVersion !== '') {
            $baseAttrs['service.version'] = $ddVersion;
        }
        if (\is_array($ddTags)) {
            foreach ($ddTags as $tk => $tv) {
                if (\is_string($tk) && $tk !== '') {
                    $baseAttrs[$tk] = $tv;
                }
            }
        }

        $schemaUrl = $resource->getSchemaUrl();
        if ($cacheKey !== null) {
            $encoded = \json_encode(['a' => $baseAttrs, 's' => $schemaUrl]);
            if (\is_string($encoded)) {
                \DDTrace\Internal\otel_resource_cache($cacheKey, $encoded);
            }
        }

        return ResourceInfo::create(Attributes::create($baseAttrs), $schemaUrl);
    }

    private static function registerGlobalsInitializer(): void
    {
        if (self::$initializerRegistered || !\class_exists(Globals::class)) {
            return;
        }
        self::$initializerRegistered = true;

        Globals::registerInitializer(static function (Configurator $configurator): Configurator {
            return self::configureGlobals($configurator);
        });
    }

    private static function logFallbackOnce(string $reason): void
    {
        if (self::$fallbackLogged) {
            return;
        }
        self::$fallbackLogged = true;

        if (\function_exists('dd_trace_internal_fn')) {
            \dd_trace_internal_fn('otel_engine_fallback_log', $reason);
        }
    }
}
