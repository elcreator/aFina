<?php

namespace Elcreator\aFina\Finance\Internal;

use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Finance\FinanceException;

/**
 * How an internal payment source treats the money of a capture, as it decided it: `PaymentCaptured.treatment`.
 * aFina checks the values and carries them; it decides no treatment (docs/payment-events.md#treatment).
 */
final readonly class CaptureTreatment
{
    public const PAYMENT = 'payment';
    public const DISCOUNT = 'discount';
    public const REVIEW = 'review';

    public const UNKNOWN = 'unknown';

    /**
     * @param string $role payment, discount, or review exactly when the voucher treatment is unknown
     * @param string $voucherTreatment single_purpose, multi_purpose, promotional, customer_credit or unknown
     * @param string $movementRef the source's id of the movement behind the capture, 1 to 191 characters
     */
    public function __construct(
        public string $role,
        public string $voucherTreatment,
        public string $movementRef,
    ) {
        if (!in_array($role, PaymentContract::TREATMENT_ROLES, true)) {
            throw new FinanceException('A capture treatment has the role ' . implode(', ', PaymentContract::TREATMENT_ROLES) . '.');
        }

        if (!in_array($voucherTreatment, PaymentContract::VOUCHER_TREATMENTS, true)) {
            throw new FinanceException('A voucher treatment is one of ' . implode(', ', PaymentContract::VOUCHER_TREATMENTS) . '.');
        }

        if (($voucherTreatment === self::UNKNOWN) !== ($role === self::REVIEW)) {
            throw new FinanceException('A capture whose voucher treatment is unknown has the role review, and only such a capture.');
        }

        if (!EventValidator::boundedString($movementRef, 1, 191)) {
            throw new FinanceException('A capture treatment names its movement in 1 to 191 characters.');
        }
    }

    /** @return array{role: string, voucher_treatment: string, movement_ref: string} in payload order */
    public function toArray(): array
    {
        return ['role' => $this->role, 'voucher_treatment' => $this->voucherTreatment, 'movement_ref' => $this->movementRef];
    }

    /** From a stored or published treatment; null for none or one that is not valid. */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value) || !is_string($value['role'] ?? null) || !is_string($value['voucher_treatment'] ?? null) || !is_string($value['movement_ref'] ?? null)) {
            return null;
        }

        try {
            return new self($value['role'], $value['voucher_treatment'], $value['movement_ref']);
        } catch (FinanceException) {
            return null;
        }
    }
}
