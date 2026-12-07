<?php

namespace Elcreator\aFina\Jobs;

/** What a handler reports for one attempt. */
final readonly class JobOutcome
{
    public const SUCCEEDED = 'succeeded';
    public const RETRY = 'retry';
    public const PERMANENT = 'permanent';

    /** @param array<string, mixed>|null $result */
    private function __construct(
        public string $kind,
        public string $error = '',
        public ?int $retryAfterSeconds = null,
        public string $remedy = '',
        public ?array $result = null,
    ) {
    }

    /** @param array<string, mixed>|null $result small summary kept with the job; no secrets */
    public static function succeeded(?array $result = null): self
    {
        return new self(self::SUCCEEDED, result: $result);
    }

    public static function retry(string $reason, ?int $retryAfterSeconds = null): self
    {
        return new self(self::RETRY, $reason, $retryAfterSeconds);
    }

    public static function permanent(string $reason, string $remedy = ''): self
    {
        return new self(self::PERMANENT, $reason, remedy: $remedy);
    }
}
