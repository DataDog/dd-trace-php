<?php

declare(strict_types=1);

namespace DDTrace\OtelEngine;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use OpenTelemetry\Context\ScopeInterface;

/**
 * Scope handle returned by DatadogContextStorage::attach().
 */
final class DatadogContextScope implements ContextStorageScopeInterface
{
    /** @var array<string, mixed> */
    private array $localStorage = [];
    private bool $detached = false;

    public function __construct(
        private readonly ContextInterface $context,
        private readonly DatadogContextStorage $storage,
        private readonly object $head,
        public ?self $previous = null,
    ) {
    }

    public function context(): ContextInterface
    {
        return $this->context;
    }

    public function detach(): int
    {
        if ($this->detached) {
            return ScopeInterface::DETACHED;
        }

        $this->detached = true;
        return $this->storage->detachScope($this, $this->head);
    }

    public function offsetExists(mixed $offset): bool
    {
        return \array_key_exists((string) $offset, $this->localStorage);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->localStorage[(string) $offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->localStorage[(string) $offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->localStorage[(string) $offset]);
    }
}
