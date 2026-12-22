<?php

namespace Elcreator\aFina\Finance\Internal;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;

/**
 * Money of an internal capture that went back to its source or that the source took back (a gift card reloaded, a
 * payment the accounting service deleted), identified by the source and its own reference of the refund. The capture is
 * the one recorded under the same source and $captureReference.
 */
final readonly class InternalRefund
{
    /**
     * @param string $reference the source's id of this refund, 1 to 191 bytes; one refund per source and reference
     * @param string $captureReference the reference the capture was recorded with
     * @param string $reason why, at most 255 bytes; '' for none
     * @param string|null $occurredAt RFC 3339 UTC with milliseconds; null means now
     * @param string|null $correlationId lowercase UUID; null keeps the capture's correlation
     */
    public function __construct(
        public string $source,
        public string $reference,
        public string $captureReference,
        public Money $money,
        public string $reason = '',
        public ?string $occurredAt = null,
        public ?string $correlationId = null,
        public ?string $actorId = null,
        public ?string $causationId = null,
    ) {
        if ($reference === '' || strlen($reference) > 191 || $captureReference === '' || strlen($captureReference) > 191) {
            throw new FinanceException('An internal refund and its capture reference are 1 to 191 bytes.');
        }

        if ($money->amount_minor <= 0) {
            throw new FinanceException('An internal refund carries a positive amount.');
        }

        if (strlen($reason) > 255) {
            throw new FinanceException('An internal refund reason is at most 255 bytes.');
        }

        if ($occurredAt !== null && Timestamp::parse($occurredAt) === null) {
            throw new FinanceException('An internal refund time is RFC 3339 UTC with milliseconds.');
        }
    }
}
