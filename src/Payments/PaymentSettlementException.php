<?php

namespace Elcreator\aFina\Payments;

/** A lookup of a payment that was not made; `$reason` is one of the constants. Nothing changed. */
final class PaymentSettlementException extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';
    /** Its state is known, or aFina did not open it. */
    public const NOT_UNCLEAR = 'not_unclear';
    /** The buyer's checkout, or another lookup, works on the create now; see $retryAt. */
    public const IN_PROGRESS = 'in_progress';
    /** The provider cannot tell what became of a create, or aFina has no record of the one it sent. */
    public const NO_LOOKUP = 'no_lookup';
    /** Only a pending payment is checked. */
    public const NOT_PENDING = 'not_pending';
    /** The provider cannot report the state of a payment. */
    public const NO_STATUS = 'no_status';
    /** Its provider was asked less than a minute ago. */
    public const JUST_ASKED = 'just_asked';
    /** The connection the payment was opened with is no longer the active one. */
    public const CONNECTION_UNAVAILABLE = 'connection_unavailable';

    public function __construct(public readonly string $reason, string $message, public readonly ?\DateTimeInterface $retryAt = null)
    {
        parent::__construct($message);
    }
}
