<?php

namespace Elcreator\aFina\Documents\Corrections;

/**
 * A settlement as aFina holds it. `status` is `settled`, or for a refund through aFina the refund's own state:
 * `pending` while it is requested, pending or unknown, `settled` once confirmed, `void` once it failed.
 *
 * `identifiedAs` is the aFina refund a settlement outside aFina turned out to be (CorrectionLedger::identifySettlement()).
 * `freedMinor` is the part of it that a withdrawn correction no longer holds: taken over by another correction or released.
 */
final readonly class SettlementRecord
{
    public const SETTLED = 'settled';
    public const PENDING = 'pending';
    public const VOID = 'void';

    public function __construct(
        public string $id,
        public string $kind,
        public string $ref,
        public int $amountMinor,
        public string $currency,
        public string $status,
        public ?string $settledOn,
        public ?string $evidence,
        public ?string $actor,
        public string $createdAt,
        public ?string $identifiedAs = null,
        public int $freedMinor = 0,
    ) {
    }

    /** The aFina refund it names, or was identified as; null for any other money. */
    public function refundId(): ?string
    {
        return $this->kind === Settlement::REFUND ? Settlement::refundId($this->ref) : $this->identifiedAs;
    }

    /** What the correction still holds of it; nothing once its refund failed. */
    public function heldMinor(): int
    {
        return $this->status === self::VOID ? 0 : max(0, $this->amountMinor - $this->freedMinor);
    }
}
