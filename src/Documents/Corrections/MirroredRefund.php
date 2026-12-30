<?php

namespace Elcreator\aFina\Documents\Corrections;

/**
 * The note of a duty aFina closed itself: a refund that would ask for a correction, but only follows money the accounting
 * service took away. One a person settled is told by the settlement of its correction instead, never by this.
 */
final readonly class MirroredRefund
{
    /**
     * @param int|null $amountMinor the part no correction accounts for; null when not known
     * @param string $service whose money it was, such as `zoho`
     * @param string|null $refundedAt RFC 3339, UTC
     * @param string|null $closedAt when the update of aFina closed the duty (RFC 3339, UTC); null when none was ever open
     */
    public function __construct(
        public string $refundId,
        public ?int $amountMinor,
        public string $currency,
        public string $service,
        public ?string $refundedAt = null,
        public ?string $closedAt = null,
    ) {
    }
}
