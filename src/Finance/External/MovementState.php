<?php

namespace Elcreator\aFina\Finance\External;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;

/** What the ledger holds of one movement, as ExternalMoneyLedger::find() read it without a lock. */
final readonly class MovementState
{
    /**
     * @param string $movementId the uuid of aFina's row of the movement
     * @param string $state ExternalMoneyLedger::REVIEW, ADOPTED, DECLINED, OWN_EXPORT, REVERSED or DEALLOCATED
     * @param string|null $code the open review's code; null when nothing waits for a person
     * @param OrderIdentity|null $order the order it counts or counted for; null while it never counted
     * @param string|null $paymentId the Finance payment it was adopted as or linked to
     * @param string|null $ledgerKind that payment's ledger kind
     * @param Money $money the amount the service last showed
     * @param string|null $dayZone the time zone (IANA) kept with it, in which its days are taken; null: the website's
     */
    public function __construct(
        public string $movementId,
        public string $state,
        public ?string $code,
        public ?OrderIdentity $order,
        public ?string $paymentId,
        public ?string $ledgerKind,
        public Money $money,
        public ?string $dayZone = null,
    ) {
    }

    public function inReview(): bool
    {
        return $this->code !== null;
    }
}
