<?php

namespace Elcreator\aFina\Delivery;

/**
 * Capped exponential backoff with equal jitter: the delay after attempt n is
 * drawn from [c/2, c] where c = min(max, base * 2^(n-1)), so retries of many
 * deliveries that failed together spread out but never wait longer than c.
 */
final class Backoff
{
    /** @var \Closure(int, int): int */
    private \Closure $random;

    /** @param (callable(int, int): int)|null $random inclusive range; random_int by default */
    public function __construct(
        public readonly int $maxAttempts = 8,
        public readonly int $baseSeconds = 30,
        public readonly int $maxSeconds = 21600,
        ?callable $random = null,
    ) {
        if ($maxAttempts < 1 || $baseSeconds < 1 || $maxSeconds < $baseSeconds) {
            throw new \InvalidArgumentException('Backoff needs maxAttempts >= 1 and 1 <= baseSeconds <= maxSeconds.');
        }

        $this->random = \Closure::fromCallable($random ?? 'random_int');
    }

    /** @param array<string, mixed> $config the `delivery` settings */
    public static function fromConfig(array $config): self
    {
        return new self(
            (int) ($config['max_attempts'] ?? 8),
            (int) ($config['backoff_base_seconds'] ?? 30),
            (int) ($config['backoff_max_seconds'] ?? 21600),
        );
    }

    /** @return array{0: int, 1: int} inclusive delay range in seconds after the given attempt */
    public function bounds(int $attempt): array
    {
        $exponent = min(max($attempt, 1) - 1, 30);
        $ceiling = (int) min($this->maxSeconds, $this->baseSeconds * 2 ** $exponent);

        return [max(1, intdiv($ceiling + 1, 2)), $ceiling];
    }

    /** @param int|null $retryAfter a remote hint, honoured up to maxSeconds */
    public function delay(int $attempt, ?int $retryAfter = null): int
    {
        if ($retryAfter !== null) {
            return max(1, min($retryAfter, $this->maxSeconds));
        }

        [$min, $max] = $this->bounds($attempt);

        return ($this->random)($min, $max);
    }

    public function exhausted(int $attempts): bool
    {
        return $attempts >= $this->maxAttempts;
    }
}
