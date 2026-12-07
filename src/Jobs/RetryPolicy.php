<?php

namespace Elcreator\aFina\Jobs;

use Elcreator\aFina\Delivery\Backoff;

/** Attempt budget and backoff of a job; the same capped exponential backoff with jitter as deliveries. */
final readonly class RetryPolicy
{
    public function __construct(
        public int $maxAttempts = 5,
        public int $baseSeconds = 30,
        public int $maxSeconds = 3600,
    ) {
        if ($maxAttempts < 1 || $maxAttempts > 100 || $baseSeconds < 1 || $maxSeconds < $baseSeconds) {
            throw new JobException('A retry policy needs 1 to 100 attempts and 1 <= base seconds <= max seconds.');
        }
    }

    /** @param (callable(int, int): int)|null $random jitter source, random_int by default */
    public function backoff(?callable $random = null): Backoff
    {
        return new Backoff($this->maxAttempts, $this->baseSeconds, $this->maxSeconds, $random);
    }

    /** @return array{max_attempts: int, base_seconds: int, max_seconds: int} */
    public function toArray(): array
    {
        return ['max_attempts' => $this->maxAttempts, 'base_seconds' => $this->baseSeconds, 'max_seconds' => $this->maxSeconds];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self((int) ($data['max_attempts'] ?? 5), (int) ($data['base_seconds'] ?? 30), (int) ($data['max_seconds'] ?? 3600));
    }
}
