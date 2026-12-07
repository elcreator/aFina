<?php

namespace Elcreator\aFina\Delivery;

/** What a subscriber reports for one delivery. */
final readonly class DeliveryOutcome
{
    public const SUCCEEDED = 'succeeded';
    public const RETRY = 'retry';
    public const PERMANENT = 'permanent';

    /** @param array<string, mixed>|null $receipt */
    private function __construct(
        public string $kind,
        public string $error = '',
        public ?int $retryAfterSeconds = null,
        public string $remedy = '',
        public ?array $receipt = null,
    ) {
    }

    /** @param array<string, mixed>|null $receipt remote reference to keep with the delivery; no secrets */
    public static function succeeded(?array $receipt = null): self
    {
        return new self(self::SUCCEEDED, receipt: $receipt);
    }

    /** @param int|null $retryAfterSeconds a remote hint such as Retry-After; null uses the backoff */
    public static function retry(string $reason, ?int $retryAfterSeconds = null): self
    {
        return new self(self::RETRY, $reason, $retryAfterSeconds);
    }

    public static function permanent(string $reason, string $remedy = ''): self
    {
        return new self(self::PERMANENT, $reason, remedy: $remedy);
    }
}
