<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Events\Money;

/** One item of an order's stored payment schedule (deposit and final payment). */
final readonly class PaymentInstallment
{
    /**
     * @param string $kind the source's kind, e.g. deposit or final
     * @param string $due the source's due rule, e.g. checkout, manual or on_status:<code>
     */
    public function __construct(
        public string $id,
        public string $kind,
        public Money $amount,
        public string $due,
        public ?string $label = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'amount' => $this->amount->toArray(),
            'due' => $this->due,
            'label' => $this->label,
        ];
    }
}
