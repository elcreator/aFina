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

    /** Outcomes of check(): what the provider proved is recorded. */
    public const CHANGED = 'changed';
    /** Nothing new, or the provider did not answer. */
    public const UNCHANGED = 'unchanged';

    /**
     * Asks the provider about a pending payment now, as the scheduled lookup does, at most once a minute.
     *
     * @throws PaymentSettlementException when it was not asked
     */
    public function check(string $paymentId): string;

    /** Why a payment cannot be ended now. Stable codes of describe(). */
    public const NO_CANCEL = 'provider_cannot_cancel';
    public const BANK_PROCESSING = 'bank_processing';
    public const CAPTURE_IN_PROGRESS = 'capture_in_progress';
    public const CONNECTION_UNAVAILABLE = 'connection_unavailable';
    public const NOT_AFINA = 'not_afina';
    /** The provider's package is not installed or does not load, so nothing is known of what it can do. */
    public const PROVIDER_MISSING = 'provider_missing';
    /** The create has no known outcome: it can be looked up, is being worked on, or can never be looked up. */
    public const CREATE_UNCLEAR = 'create_unclear';
    public const CREATE_IN_PROGRESS = 'create_in_progress';
    public const CREATE_NO_LOOKUP = 'create_no_lookup';

    /**
     * What can be done about each payment that is not settled yet, by uuid; read without the network, with one query for
     * the operations of all of them.
     *
     * @param list<object> $payments afina_payments rows
     * @return array<string, array{blocked: ?string, look_up: bool, look_up_after: ?\DateTimeInterface, check: bool, payable_until: ?\DateTimeInterface}>
     */
    public function describe(array $payments): array;
}
