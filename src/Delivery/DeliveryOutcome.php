<?php

namespace Elcreator\aFina\Delivery;

/** What a subscriber reports for one delivery. */
final readonly class DeliveryOutcome
{
    public const SUCCEEDED = 'succeeded';
    public const RETRY = 'retry';
    public const PERMANENT = 'permanent';

    /** Wait codes: the service is not taking events now; see wait(). */
    public const INACTIVE = 'inactive';
    public const DEFERRED = 'deferred';
    public const NO_RECEIPT = 'no_receipt';

    /**
     * @param array<string, mixed>|null $receipt
     * @param string $code short machine code for logs, never free text
     * @param bool $waits a retry that costs no attempt
     */
    private function __construct(
        public string $kind,
        public string $error = '',
        public ?int $retryAfterSeconds = null,
        public string $remedy = '',
        public ?array $receipt = null,
        public ?int $ledgerIndex = null,
        public ?string $entryHash = null,
        public string $code = '',
        public bool $waits = false,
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

    /**
     * A retry that does not use up an attempt: the delivery stays pending however long the service
     * is `inactive`; deferred and no-receipt waits only up to the delivery's wait limit
     * (`delivery.wait_limit`, see DeliveryWorker).
     * Repeated waits pause the consumer (see ConsumerPauses).
     *
     * @param string $code self::INACTIVE, self::DEFERRED or self::NO_RECEIPT
     * @param int|null $retryAfterSeconds a remote hint such as Retry-After; null waits one probe interval
     */
    public static function wait(string $code, string $reason, ?int $retryAfterSeconds = null): self
    {
        if (!in_array($code, [self::INACTIVE, self::DEFERRED, self::NO_RECEIPT], true)) {
            throw new \InvalidArgumentException('A wait code is inactive, deferred or no_receipt.');
        }

        return new self(self::RETRY, $reason, $retryAfterSeconds, code: $code, waits: true);
    }

    /** @param string $code short machine code for logs, such as `rejected` */
    public static function permanent(string $reason, string $remedy = '', string $code = self::PERMANENT): self
    {
        return new self(self::PERMANENT, $reason, remedy: $remedy, code: $code);
    }
}
