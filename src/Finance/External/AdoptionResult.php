<?php

namespace Elcreator\aFina\Finance\External;

/** What aFina did with an external movement or a later change of it. */
final readonly class AdoptionResult
{
    /** Counted for the order now; a payment was recorded in Finance once. */
    public const ADOPTED = 'adopted';
    /** The payment Finance has already, such as a receipt recorded in the shop: linked to it, no new money. */
    public const MATCHED = 'matched';
    /** Seen before with the same amount: nothing changed. */
    public const UNCHANGED = 'unchanged';
    /** Waits for a person: see $code. */
    public const REVIEW = 'review';
    /** aFina exported it to the service itself: never adopted back. */
    public const OWN_EXPORT = 'own_export';
    /** A person decided it does not count. */
    public const DECLINED = 'declined';
    /** A later change was recorded as a linked event. */
    public const CHANGED = 'changed';
    /** Nothing is known of this movement. */
    public const UNKNOWN = 'unknown';
    /** ExternalMoneyLedger::adoptExisting() did not record it: see $code for why; nothing changed. */
    public const REFUSED = 'refused';

    /**
     * @param string $movementId the uuid of aFina's row of the movement
     * @param string|null $code the open review's code, such as ExternalMoneyLedger::AMBIGUOUS
     * @param string|null $paymentId the Finance payment uuid of an adopted payment
     * @param string|null $ledgerKind the ledger kind of that payment (InternalCapture::LEDGER_KINDS), also of one linked to; null without a payment
     */
    public function __construct(
        public string $status,
        public string $movementId,
        public string $state,
        public ?string $code = null,
        public ?string $paymentId = null,
        public ?string $ledgerKind = null,
    ) {
    }
}
