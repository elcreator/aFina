<?php

namespace Elcreator\aFina\Jobs;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Remedy;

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

    /**
     * @param array<string, mixed>|null $result
     * @param string|null $remedy as stored: a translation key or plain text; see remedyText()
     */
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
        public ?string $remedy = null,
    ) {
    }

    /** What to change before running the job again, in $locale (default: current) with English as the fallback. */
    public function remedyText(?string $locale = null): string
    {
        return Remedy::text($this->remedy, $locale);
    }

    public function isFinished(): bool
    {
        return !in_array($this->state, self::ACTIVE, true);
    }
}
