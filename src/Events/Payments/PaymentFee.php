<?php

namespace Elcreator\aFina\Events\Payments;

use Elcreator\aFina\Events\Money;

/**
 * A fee the provider reported for a money movement: `{amount_minor, currency, kind}`. The currency may
 * differ from the payment's, e.g. a fee charged in the payout currency.
 */
final readonly class PaymentFee
{
    /** The provider's own processing fee. */
    public const PROCESSING = 'processing';

    /** A fee a platform or marketplace takes on top, e.g. an application fee. */
    public const PLATFORM = 'platform';

    /** @param string $kind lowercase code: processing, platform or another the provider names */
    public function __construct(public Money $money, public string $kind = self::PROCESSING)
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

        return new self(new Money($data['amount_minor'], $data['currency']), $data['kind']);
    }

    /** @return array{amount_minor: int, currency: string, kind: string} */
    public function toArray(): array
    {
        return ['amount_minor' => $this->money->amount_minor, 'currency' => $this->money->currency, 'kind' => $this->kind];
    }
}
