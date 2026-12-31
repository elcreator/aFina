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
     * @param string|null $countedDay the day (`2027-01-31`) it was counted with for $order, or the first one told after when
     *        it was counted without one; null while it counts for no order (a withdrawn payment
     *        counts until a person takes it out) or has no day. No later report or decision moves it.
     * @param string|null $shownDay the day the service told last; null when it never told one
     * @param bool|null $takenOut a person took it out of Finance (a credit or write-off: off its order) and it was not
     *        counted since; also true while it waits as new money. Null: not known, aFina has no record that could tell.
     * @param string|null $waitingCode the question that opens once the open one about an unlinked invoice
     *        (ExternalMoneyLedger::UNBOUND) is decided, such as CASH_REDATED; null when none waits behind it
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
        public ?string $countedDay = null,
        public ?string $shownDay = null,
        public ?bool $takenOut = null,
        public ?string $waitingCode = null,
    ) {
    }

    public function inReview(): bool
    {
        return $this->code !== null;
    }
}
