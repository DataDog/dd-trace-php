<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use Fiber;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextStorageInterface;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use OpenTelemetry\Context\ExecutionContextAwareInterface;
use OpenTelemetry\Context\ScopeInterface;
use WeakMap;

/**
 * Fiber-aware ContextStorage for the OTel-SDK engine mode.
 *
 * Maintains one context stack per Fiber (and one for {main}), plus supports
 * ExecutionContextAwareInterface fork/switch/destroy for event-loop runtimes,
 * without depending on any @internal OpenTelemetry\Context classes.
 */
final class DatadogContextStorage implements ContextStorageInterface, ExecutionContextAwareInterface
{
    /** @var WeakMap<object, object> Maps Fiber (or $this for main) -> head object { ?DatadogContextScope $node } */
    private WeakMap $heads;
    private object $mainHead;
    private object $activeHead;
    private bool $usingForks = false;
    /** @var array<int|string, object> */
    private array $forks = [];
    private ?TraceRegistry $registry;
    private bool $syncNativeContext;

    public function __construct(?TraceRegistry $registry = null, ?bool $syncNativeContext = null)
    {
        $this->heads = new WeakMap();
        $this->mainHead = self::createHead();
        $this->activeHead = $this->mainHead;
        $this->heads[$this] = $this->mainHead;
        $this->registry = $registry;
        if ($syncNativeContext !== null) {
            $this->syncNativeContext = $syncNativeContext;
        } else {
            $this->syncNativeContext = \function_exists('dd_trace_env_config')
                && (bool) \dd_trace_env_config('DD_PROFILING_ENABLED');
        }
    }

    public function setRegistry(?TraceRegistry $registry): void
    {
        $this->registry = $registry;
    }

    public function enableNativeContextSync(bool $enabled): void
    {
        $this->syncNativeContext = $enabled;
        if ($enabled) {
            $this->publishActiveContext($this->currentHead());
        } elseif (\function_exists('DDTrace\\Internal\\set_otel_profiling_context')) {
            \DDTrace\Internal\set_otel_profiling_context(null, null);
        }
    }

    public function scope(): ?ContextStorageScopeInterface
    {
        $head = $this->currentHead();
        return $head->node;
    }

    public function current(): ContextInterface
    {
        $head = $this->currentHead();
        if ($head->node !== null) {
            return $head->node->context();
        }

        // Fall back to main fiber context if current fiber has not attached a context yet
        if (!$this->usingForks && Fiber::getCurrent() !== null && $this->mainHead->node !== null) {
            return $this->mainHead->node->context();
        }

        return Context::getRoot();
    }

    public function attach(ContextInterface $context): ContextStorageScopeInterface
    {
        $head = $this->currentHead(true);
        $scope = new DatadogContextScope($context, $this, $head, $head->node);
        $head->node = $scope;

        if ($this->syncNativeContext) {
            $this->publishActiveContext($head);
        }

        return $scope;
    }

    public function fork(int|string $id): void
    {
        $this->usingForks = true;
        $forkHead = self::createHead();
        $forkHead->node = $this->activeHead->node;
        $this->forks[$id] = $forkHead;
    }

    public function switch(int|string $id): void
    {
        $this->usingForks = true;
        $this->activeHead = $this->forks[$id] ?? $this->mainHead;
        if ($this->syncNativeContext) {
            $this->publishActiveContext($this->activeHead);
        }
    }

    public function destroy(int|string $id): void
    {
        unset($this->forks[$id]);
    }

    /**
     * @internal Called by DatadogContextScope::detach()
     */
    public function detachScope(DatadogContextScope $scope, object $head): int
    {
        $flags = 0;
        if ($head !== $this->currentHead()) {
            $flags |= ScopeInterface::INACTIVE;
        }

        if ($head->node === $scope) {
            $head->node = $scope->previous;
            $scope->previous = null;
            if ($this->syncNativeContext && ($flags & ScopeInterface::INACTIVE) === 0) {
                $this->publishActiveContext($head);
            }
            return $flags;
        }

        $depth = 1;
        $cursor = $head->node;
        while ($cursor !== null && $cursor->previous !== $scope) {
            $cursor = $cursor->previous;
            $depth++;
        }

        if ($cursor === null) {
            return $flags | ScopeInterface::DETACHED;
        }

        $cursor->previous = $scope->previous;
        $scope->previous = null;
        return $flags | ScopeInterface::MISMATCH | $depth;
    }

    private function currentHead(bool $create = false): object
    {
        if ($this->usingForks) {
            return $this->activeHead;
        }

        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            return $this->mainHead;
        }

        if (isset($this->heads[$fiber])) {
            return $this->heads[$fiber];
        }

        if (!$create) {
            return $this->mainHead;
        }

        return $this->heads[$fiber] = self::createHead();
    }

    private function publishActiveContext(object $head): void
    {
        if (!\function_exists('DDTrace\\Internal\\set_otel_profiling_context')) {
            return;
        }

        $node = $head->node;
        if ($node === null && !$this->usingForks && Fiber::getCurrent() !== null) {
            $node = $this->mainHead->node;
        }
        if ($node === null) {
            \DDTrace\Internal\set_otel_profiling_context(null, null);
            return;
        }

        $spanCtx = Span::fromContext($node->context())->getContext();
        if (!$spanCtx->isValid()) {
            \DDTrace\Internal\set_otel_profiling_context(null, null);
            return;
        }

        $spanId = $spanCtx->getSpanId();
        $localRootId = $this->registry !== null
            ? ($this->registry->getLocalRootSpanId($spanCtx->getTraceId()) ?? $spanId)
            : $spanId;
        \DDTrace\Internal\set_otel_profiling_context($spanId, $localRootId);
    }

    private static function createHead(): object
    {
        return new class {
            public ?DatadogContextScope $node = null;
        };
    }
}
