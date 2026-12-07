<?php

namespace Elcreator\aFina\Transport;

/**
 * What the service reports for one pushed event. accepted and duplicate are durable
 * service receipts, not downstream completion; deferred is retried later; rejected is final.
 */
final readonly class EventReceipt
{
    public const ACCEPTED = 'accepted';
    public const DUPLICATE = 'duplicate';
    public const DEFERRED = 'deferred';
    public const REJECTED = 'rejected';

    /**
     * @param string $reason service text for deferred or rejected, no secrets
     * @param int|null $retryAfterSeconds a deferral hint; null uses the kernel backoff
     */
    public function __construct(
        public string $eventId,
        public string $status,
        public string $reason = '',
        public ?int $ledgerIndex = null,
        public ?string $entryHash = null,
        public ?int $retryAfterSeconds = null,
    ) {
        if (!in_array($status, [self::ACCEPTED, self::DUPLICATE, self::DEFERRED, self::REJECTED], true)) {
            throw new \InvalidArgumentException('A receipt status is accepted, duplicate, deferred or rejected.');
        }
    }

    public function durable(): bool
    {
        return $this->status === self::ACCEPTED || $this->status === self::DUPLICATE;
    }

    /** @return array<string, int|string> what the delivery row keeps as its remote receipt */
    public function toArray(): array
    {
        return array_filter([
            'status' => $this->status,
            'ledger_index' => $this->ledgerIndex,
            'entry_hash' => $this->entryHash,
        ], static fn ($v) => $v !== null);
    }
}
