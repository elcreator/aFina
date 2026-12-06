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
        public ?int $ledgerIndex = null,
        public ?string $entryHash = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $receipt remote reference to keep with the delivery; no secrets
     * @param int|null $ledgerIndex the remote ledger position, kept in its own column
     * @param string|null $entryHash the remote ledger entry hash, such as `sha256:<hex>`, kept in its own column
     */
    public static function succeeded(?array $receipt = null, ?int $ledgerIndex = null, ?string $entryHash = null): self
    {
        return new self(self::SUCCEEDED, receipt: $receipt, ledgerIndex: $ledgerIndex, entryHash: $entryHash);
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
