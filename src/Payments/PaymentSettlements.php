<?php

namespace Elcreator\aFina\Payments;

/**
 * What a person finds out about a payment that cannot be canceled yet (Finance binds it when installed). Only the
 * provider's proof ends a payment here, never the person's word.
 */
interface PaymentSettlements
{
    /** failure_code of a payment whose create, by proof, never reached the provider. */
    public const NEVER_ARRIVED = 'create_never_arrived';

    /** Outcomes of settle(): the provider knows the payment, and its state is recorded. */
    public const FOUND = 'found';
    /** The create never reached the provider: the payment ended. */
    public const ENDED = 'ended';
    /** The provider refused the create, or what it opened can no longer be paid: that failure is recorded. */
    public const FAILED = 'failed';
    /** The provider could not prove anything: nothing changed. */
    public const UNCLEAR = 'unclear';

    /**
     * Looks up the create of a `created` or `unknown` payment under its own operation, never sending it.
     *
     * @throws PaymentSettlementException when nothing could be asked; nothing changed then
     */
    public function settle(string $paymentId): string;
}
