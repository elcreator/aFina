<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\PayerContact;

/**
 * A request to open a payment for an order. `intent` names the business intent
 * (e.g. "checkout:813:attempt-1"); the same intent maps to the same payment and
 * the same operation key, so a retry never opens a second payment. Only once that
 * payment has failed does the same intent open a new one (the next attempt).
 * `payer` is the order's contact; Finance hands a provider only the fields it
 * declares through Contracts\NeedsPayerContact and never stores it.
 */
final readonly class PaymentInitiation
{
    /** @param array<string, scalar> $metadata no personal data; the payer goes in $payer */
    public function __construct(
        public ExecutionContext $context,
        public Money $money,
        public string $commerceSource,
        public string $orderLocalType,
        public string $orderLocalId,
        public string $intent,
        public string $ledgerKind = 'final',
        public string $methodCode = '',
        public array $metadata = [],
        public ?PayerContact $payer = null,
    ) {
    }
}
