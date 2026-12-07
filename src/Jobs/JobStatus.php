<?php

namespace Elcreator\aFina\Jobs;

use Carbon\Carbon;

/** State of a logical job, as seen by its caller. */
final readonly class JobStatus
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const RETRY = 'retry';
    public const SUCCEEDED = 'succeeded';
    public const DEAD = 'dead';
    public const CANCELLED = 'cancelled';

    /** States that hold the active key. */
    public const ACTIVE = [self::QUEUED, self::RUNNING, self::RETRY];

    /** @param array<string, mixed>|null $result */
    public function __construct(
        public JobId $id,
        public string $type,
        public string $state,
        public int $generation,
        public bool $pending,
        public int $attempts,
        public int $maxAttempts,
        public bool $cancelRequested,
        public ?Carbon $availableAt,
        public ?string $lastError,
        public ?array $result,
        public string $backend,
    ) {
    }

    public function isFinished(): bool
    {
        return !in_array($this->state, self::ACTIVE, true);
    }
}
