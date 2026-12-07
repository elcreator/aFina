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
     * @param string|null $receivedAt when the service durably received the event, as it reports it
     * @param string|null $remoteIdentity the service's own id for the event or receipt
     * @param string|null $protocolVersion the protocol version the receipt was issued under
     */
    public function __construct(
        public string $eventId,
        public string $status,
        public string $reason = '',
        public ?int $ledgerIndex = null,
        public ?string $entryHash = null,
        public ?int $retryAfterSeconds = null,
        public ?string $receivedAt = null,
        public ?string $remoteIdentity = null,
        public ?string $protocolVersion = null,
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
            'received_at' => $this->receivedAt,
            'remote_identity' => $this->remoteIdentity,
            'protocol_version' => $this->protocolVersion,
        ], static fn ($v) => $v !== null);
    }
}
