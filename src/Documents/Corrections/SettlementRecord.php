<?php

namespace Elcreator\aFina\Documents\Corrections;

/**
 * A settlement as aFina holds it. `status` is `settled`, or for a refund through aFina the refund's own state:
 * `pending` while it is requested, pending or unknown, `settled` once confirmed, `void` once it failed.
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
    ) {
    }
}
