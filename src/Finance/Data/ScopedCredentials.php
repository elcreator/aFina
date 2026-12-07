<?php

namespace Elcreator\aFina\Finance\Data;

/**
 * Lazy access to one connection's decrypted credentials. DTOs hold this
 * reference instead of the values, so dumping or serializing them leaks nothing.
 */
final class ScopedCredentials
{
    /** @var \Closure(): array<string, string> */
    private \Closure $resolve;

    /** @param callable(): array<string, string> $resolve */
    public function __construct(callable $resolve)
    {
        $this->resolve = \Closure::fromCallable($resolve);
    }

    public static function none(): self
    {
        return new self(static fn () => []);
    }

    public function get(string $key): ?string
    {
        return ($this->resolve)()[$key] ?? null;
    }

    public function __debugInfo(): array
    {
        return [];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Credentials are never serialized.');
    }
}
