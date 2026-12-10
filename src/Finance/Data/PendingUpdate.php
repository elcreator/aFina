<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Finance\FinanceException;

/**
 * A price change made with ChangesPriceWhenPaid that waits for its update invoice (the prorated top-up) to be paid,
 * like a Stripe `pending_update`: the subscription still bills its old price until then, and the provider drops the
 * change when the invoice is not paid in time.
 */
final readonly class PendingUpdate
{
    /** @param string $invoiceRef the provider's id of the unpaid update invoice */
    public function __construct(public string $priceRef, public string $invoiceRef)
    {
        if ($priceRef === '' || strlen($priceRef) > 191) {
            throw new FinanceException('A pending update names a price of 1 to 191 bytes.');
        }

        if ($invoiceRef === '' || strlen($invoiceRef) > SubscriptionContract::MAX_REF) {
            throw new FinanceException('A pending update names an invoice of 1 to ' . SubscriptionContract::MAX_REF . ' bytes.');
        }
    }

    /** @return array{invoice_id: string, price_ref: string} */
    public function toArray(): array
    {
        return ['invoice_id' => $this->invoiceRef, 'price_ref' => $this->priceRef];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['price_ref'] ?? ''), (string) ($data['invoice_id'] ?? ''));
    }
}
