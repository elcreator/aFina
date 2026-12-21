<?php

namespace Elcreator\aFina\Jobs;

/** What a handler reports for one attempt. */
final readonly class JobOutcome
{
    public const SUCCEEDED = 'succeeded';
    public const RETRY = 'retry';
    public const PERMANENT = 'permanent';
    public const DEFERRED = 'deferred';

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

    /**
     * Runs the job again after $seconds without spending an attempt: for a handler that is waiting on someone else
     * (e.g. a lock held under its own lease), not for a failure, so its wait must be bounded. A wait for a record or a
     * person's decision belongs in a delivery, which parks on subjects (docs/integration/document-issuer.md).
     */
    public static function deferred(string $reason, int $seconds): self
    {
        return new self(self::DEFERRED, $reason, max(1, $seconds));
    }

    public static function permanent(string $reason, string $remedy = ''): self
    {
        return new self(self::PERMANENT, $reason, remedy: $remedy);
    }
}
