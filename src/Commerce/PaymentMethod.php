<?php

namespace Elcreator\aFina\Commerce;

/** The payment method the buyer chose for an order. Not personal data. */
final readonly class PaymentMethod
{
    public const BANK_TRANSFER = 'bank_transfer';
    public const CARD = 'card';
    public const CASH_ON_DELIVERY = 'cash_on_delivery';
    public const CASH = 'cash';
    public const WALLET = 'wallet';
    public const OTHER = 'other';

    /** The closed list of kinds. */
    public const KINDS = [self::BANK_TRANSFER, self::CARD, self::CASH_ON_DELIVERY, self::CASH, self::WALLET, self::OTHER];

    /**
     * @param string $code the shop's stable code of the method, as stored on the order
     * @param string|null $kind one of KINDS; null when it cannot be told
     * @param string|null $provider the aFina provider of the connection behind the method, e.g. stripe
     * @param string|null $label a display name, without personal data
     */
    public function __construct(
        public string $code,
        public ?string $kind = null,
        public ?string $provider = null,
        public ?string $label = null,
    ) {
        if (trim($code) === '') {
            throw new \InvalidArgumentException('A payment method has a code.');
        }

        if ($kind !== null && !in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('A payment method kind is one of ' . implode(', ', self::KINDS) . '.');
        }
    }

    /** @return array{code: string, kind: ?string, provider: ?string, label: ?string} */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'kind' => $this->kind,
            'provider' => $this->provider,
            'label' => $this->label,
        ];
    }
}
