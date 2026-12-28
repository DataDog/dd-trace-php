<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use Fiber;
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

    public function __construct()
    {
        $this->heads = new WeakMap();
        $this->mainHead = self::createHead();
        $this->activeHead = $this->mainHead;
        $this->heads[$this] = $this->mainHead;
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

        $key = Fiber::getCurrent() ?? $this;
        if (isset($this->heads[$key])) {
            return $this->heads[$key];
        }

        if (!$create) {
            return $this->mainHead;
        }

        return $this->heads[$key] = self::createHead();
    }

    private static function createHead(): object
    {
        return new class {
            public ?DatadogContextScope $node = null;
        };
    }
}
