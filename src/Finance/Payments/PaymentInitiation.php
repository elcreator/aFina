<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Commerce\PostalAddress;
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
 * `billingAddress` is the payer's address of the order, checked while every order needs one (Addresses\AddressRule) and
 * never stored or sent; without it the order is read from the site's order source.
 */
final readonly class PaymentInitiation
{
    /**
     * @param array<string, scalar> $metadata no personal data; the payer goes in $payer
     * @param PostalAddress|(\Closure(): ?PostalAddress)|null $billingAddress a closure is called only when the address is needed
     */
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
        public PostalAddress|\Closure|null $billingAddress = null,
    ) {
    }
}
