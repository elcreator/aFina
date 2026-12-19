<?php

namespace Elcreator\aFina\Events\Payments;

use Elcreator\aFina\Events\Money;

/**
 * A fee the provider reported for a money movement: `{amount_minor, currency, kind, direction?}`. The currency
 * may differ from the payment's, e.g. a fee charged in the payout currency. The amount is never negative: a fee
 * the provider gives back, e.g. on a refund, has the direction RETURNED.
 */
final readonly class PaymentFee
{
    /** The provider's own processing fee. */
    public const PROCESSING = 'processing';

    /** A fee a platform or marketplace takes on top, e.g. an application fee. */
    public const PLATFORM = 'platform';

    /** The provider kept the fee. */
    public const CHARGED = 'charged';

    /** The provider gave back a fee charged earlier. */
    public const RETURNED = 'returned';

    /**
     * @param string $kind lowercase code: processing, platform or another the provider names
     * @param string $direction CHARGED or RETURNED
     */
    public function __construct(public Money $money, public string $kind = self::PROCESSING, public string $direction = self::CHARGED)
    {
        $errors = PaymentContract::feeErrors($this->toArray());

        if ($errors !== []) {
            throw PaymentContract::exception('PaymentFee', $errors);
        }
    }

    public static function fromArray(mixed $data): self
    {
        $errors = PaymentContract::feeErrors($data);

        if ($errors !== []) {
            throw PaymentContract::exception('PaymentFee', $errors);
        }

        $data = PaymentContract::object($data);

        return new self(new Money($data['amount_minor'], $data['currency']), $data['kind'], $data['direction'] ?? self::CHARGED);
    }

    /**
     * A charged fee has no `direction`, so events and journal metadata keep the bytes they had before it existed.
     *
     * @return array{amount_minor: int, currency: string, kind: string, direction?: string}
     */
    public function toArray(): array
    {
        return ['amount_minor' => $this->money->amount_minor, 'currency' => $this->money->currency, 'kind' => $this->kind]
            + ($this->direction === self::CHARGED ? [] : ['direction' => $this->direction]);
    }
}
