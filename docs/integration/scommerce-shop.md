# Taking payments in an sCommerce shop

## Who this is for

Shop owners and developers whose shop runs on sCommerce and who take card, SEPA or gift card payments through aFina, then refund them from the order screen.

## Steps

1. Install aFina and the [sCommerce adapter](../scommerce-adapter.md); the kernel itself does not require sCommerce.
2. Install a payment provider package and create its connection under [Connections](../connections.md#creating-connections) (see [Payment provider](payment-provider.md)).
3. Bring in the orders placed before aFina: [Orders from before aFina](#orders-from-before-afina).
4. Let your package act on the payment method of an order: [Acting on the payment method](#acting-on-the-payment-method).
5. Refund from the order: [Refunds](../finance.md#refunds) and [Refund recovery](../finance.md#refund-recovery).

## sCommerce orders

Never read `s_orders` or other shop tables yourself. When sCommerce is installed (PHP 8.4), aFina's adapter reads
orders as `Commerce\OrderSnapshot` through `OrderProviderInterface::get($localId)`, with stable line keys, SKUs, money
in minor units and the tax fields the shop stored.

When sCommerce is present, aFina binds `OrderProviderInterface` to its adapter, unless another shop engine bound it
first. Without an order source the interface is not bound. The example packages look for the interface first, then
for the adapter (aFina versions before the interface binding), and fail clearly when neither exists:

```php
<?php

use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;

$shop = match (true) {
    $app->bound(OrderProviderInterface::class) => $app->make(OrderProviderInterface::class),
    $app->bound('Elcreator\aFina\SCommerce\SCommerceAdapter') => $app->make('Elcreator\aFina\SCommerce\SCommerceAdapter'),
    default => throw new PermanentIntegrationException('ORDER_SOURCE_MISSING: no order source is installed.', 'aExample::global.remedy_order_source'),
};

$order = $shop->get($orderId);
```

Name the adapter as a string: it is never loaded on a site without sCommerce. Order changes reach consumers as
`OrderCreated` and `OrderUpdated` events. See [sCommerce adapter](../scommerce-adapter.md#scommerce-adapter) and [Order snapshot
fields](../scommerce-adapter.md#order-snapshot-fields).

### Orders from before aFina

aFina does not flood consumers with the shop's history. The first run of its order scan records a baseline and
publishes nothing; orders created or changed after that are sent as usual. An old order is sent when it changes,
as `OrderCreated`, because aFina has not seen it before. The rest of the history goes out only when the owner loads
it: the sCommerce tab of the manager module, `php artisan afina:scommerce:backfill` or the
`afina.scommerce.backfill.run` tool, with a dry run that counts the orders and lists the consumers that would get them.

Your consumer gets one `OrderCreated` per old order, with the usual snapshot and `"backfill": true` at the top level
of the payload, on the live lane, if it takes `OrderCreated` in that order's environment. Orders aFina already sent
are skipped, so a repeated run sends nothing twice. Treat history apart where it matters:

```php
<?php

// In handle() for an OrderCreated.
$history = ($event->payload['backfill'] ?? false) === true;

if ($history) {
    // Book the order, but send no customer email and move no stock: it happened long ago.
}
```

Later changes of such an order are ordinary `OrderUpdated` events without the marker. Ask for `/backfill` in an
allowlist policy; the observe and analytics views keep it. See [Existing orders](../scommerce-adapter.md#existing-orders).


## Acting on the payment method

An invoicing package can issue a proforma (an advance invoice with the bank details) for an order paid by bank
transfer, and leave card and wallet orders to their gateway. The kernel only says which method was chosen. Issuing
the document, and remembering that it was issued, is the package's work. Ask for `/payment_method` in the allowlist
and take both `OrderCreated` and `OrderUpdated`: the method of an older order may arrive in an update.

```php
<?php

use Elcreator\aFina\Commerce\OrderQuery;
use Elcreator\aFina\Commerce\OrderQueryProviderInterface;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Delivery\DeliveryOutcome;

// In handle() for an OrderCreated or OrderUpdated.
if (($event->payload['payment_method']['kind'] ?? null) !== PaymentMethod::BANK_TRANSFER) {
    // A card or wallet order is paid through its gateway.
    return DeliveryOutcome::succeeded(['skipped' => 'not_bank_transfer']);
}

$orderId = $event->source_entity_id;

// Not paid in full and not cancelled, by the source's own status codes.
$unpaid = $shop instanceof OrderQueryProviderInterface
    && $shop->openOrders(new OrderQuery(ids: [$orderId], limit: 1))->items !== [];

// The event may be late: the buyer can have switched to a card since. Decide on the current order.
$current = $shop->get($orderId);

if ($unpaid && $current->paymentMethod?->kind === PaymentMethod::BANK_TRANSFER && !$this->proformas->issued($orderId)) {
    $this->proformas->issue($current);
}

return DeliveryOutcome::succeeded();
```

A paid or cancelled order, or one whose current method is no longer a bank transfer, gets no proforma. Your own record of issued proformas makes a repeated or late event
harmless. Record the proforma with `DocumentRegistry` (see [Recording legal documents](accounting-erp.md#recording-legal-documents))
so the shop and the manager see it.

## Reference

- [sCommerce adapter](../scommerce-adapter.md)
- [Finance](../finance.md)
- [Payment events and facts](../payment-events.md#payment-events)

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](../videos.md):

- [Payment methods at checkout](../videos.md#payment-methods-at-checkout)
- [Card payment](../videos.md#card-payment)
- [SEPA Direct Debit](../videos.md#sepa-direct-debit)
- [The order's payments ledger](../videos.md#the-orders-payments-ledger)
- [Two payments, one order](../videos.md#two-payments-one-order)
- [Switch a payment method off](../videos.md#switch-a-payment-method-off)
- [Rename a payment method](../videos.md#rename-a-payment-method)
- [Site without sCommerce](../videos.md#site-without-scommerce)
- [Payment methods (MCP)](../videos.md#payment-methods-mcp)

Coming soon: Refund from the sCommerce order screen; Gateway down hides the method; Partial refund of a two-payment order.
