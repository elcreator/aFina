<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\TransactionType;

/** What a setting decides, in the terms of the capabilities: `invoice/sale`, `adjustment/refund`. */
final readonly class GuidanceTopic implements \Stringable
{
    public function __construct(public CapabilityArea $area, public TransactionType $transaction)
    {
    }

    public static function parse(string $topic): self
    {
        [$area, $transaction] = array_pad(explode('/', $topic, 2), 2, '');
        $area = CapabilityArea::tryFrom($area);
        $transaction = TransactionType::tryFrom($transaction);

        if ($area === null || $transaction === null) {
            throw new GuidanceException('A topic is an accounting area and a transaction type, such as invoice/sale.');
        }

        return new self($area, $transaction);
    }

    public function __toString(): string
    {
        return $this->area->value . '/' . $this->transaction->value;
    }
}
