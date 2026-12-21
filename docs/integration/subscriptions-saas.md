# Subscriptions and SaaS

## Who this is for

Developers of packages that sell subscriptions (for example aFinaSubscriptions and aPaywall) on top of a provider that bills by period.

## Steps

1. Build the provider first: [Payment provider](payment-provider.md).
2. Add the recurring capability and open one order per period: [Recurring payments and one order per period](#recurring-payments-and-one-order-per-period).
3. Refund a period as its order: [Refunds](../finance.md#refunds).
4. Mark the order of a period as delivered electronically, reason `subscription`: [Declaring the reason from a
   package](../scommerce-adapter.md#declaring-the-reason-from-a-package).
5. Let customers ask for a refund (withdrawal, a trial that did not suit) and a manager decide: [Refund requests](#refund-requests).

## Recurring payments and one order per period

A provider that bills subscriptions declares `ProviderManifest::CAPABILITY_RECURRING` (with `webhooks`) and implements
`RecurringProvider`: `checkout()`, `changePriceNow()`, `schedulePriceChange()`, `cancel()`, `resume()` and
`subscription()`. Its `normalize()` returns `SubscriptionState`s next to money facts in `ProviderFacts`, and marks
invoice facts with `ProviderFact::$invoice` (a `SubscriptionInvoice`): a paid invoice is a `FactKind::CAPTURE`, a
failed attempt a `FactKind::FAILURE`. Map provider statuses onto `incomplete`, `trialing`, `active`, `past_due` and
`canceled` (Stripe `unpaid` to past_due, `incomplete_expired` to canceled), and report a trial as `trialing` with
`SubscriptionState::$trialEndsAt`, never as `active` yourself: Finance decides what consumers see. Let the provider apply a price change at the period end itself, never a timer of the site. When the provider has a
counter it raises with every change of the subscription (an object version), pass it as `SubscriptionState::$sequence`:
two states observed at the same instant are ordered by it, and with the same sequence the stored state stays. Without it, a fresh answer to a call through
`RecurringPayments` wins such a tie; a notification wins it only with a status further in the lifecycle, and with the
same status the stored state stays. Leave `SubscriptionState::$origin` at its default: Finance sets it, to
`SubscriptionState::ORIGIN_CALL` for answers and reads it receives and to `SubscriptionState::ORIGIN_WEBHOOK` for
`normalize()` and replayed answers.

`SubscriptionCheckoutRequest::$billingAddress` is the payer's address when the caller gave one: use it to prefill the page
or to work out tax, and never log or store it. `country` may be null with only `countryText` filled.

A subscriptions package calls the provider through `RecurringPayments` and never directly. Pass the payer's address as the
last argument of `checkout()` and catch `AddressRequiredException`, whose `$missing` names the fields to ask for. It consumes
`SubscriptionChanged` by `revision`, and turns each `SubscriptionInvoicePaid` into an order of its own, so a refund
covers one period only:

```php
<?php

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;

public function eventTypes(): array
{
    return [SubscriptionContract::INVOICE_PAID];
}

public function handle(IntegrationEvent $event): DeliveryOutcome
{
    $invoice = $event->payload;
    $orderId = $this->periods->orderFor($invoice['invoice_id'], $invoice['local_ref'] ?? null);   // your package: idempotent

    // Publishes the held PaymentCaptured of this invoice with an allocation to the order; a repeat is a duplicate.
    app(SubscriptionInvoices::class)->allocate($event->connection_id, $invoice['invoice_id'], 'scommerce', 'order', $orderId);

    return DeliveryOutcome::succeeded();
}
```

Record for which time the paid period is supplied, in the transaction that records the period. The key has to be the
same with and without a shop, so take the id of your own period, and repeat it on the order line:

```php
<?php

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Elcreator\aFina\ServicePeriods\ServicePeriodRegistry;

$period = new ServicePeriod(
    source: 'subscriptions',
    id: $periodId,
    start: $invoice['period_start'] ?? null,   // unknown stays null
    end: $invoice['period_end'] ?? null,
    endIncluded: isset($invoice['period_end']) ? false : null,
    timeZone: $siteTimeZone,                   // the zone your terms count the days in; null when they name none
    subscriptionId: $subscriptionId,
    billingPeriodId: $periodId,
    reason: 'renewal',
    amount: new Money($invoice['amount_minor'], $invoice['currency']),
    amountIncludesTax: true,
);

app(ServicePeriodRegistry::class)->record($invoice['environment'], [$period], Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => $orderId]));
$orderLine['service_periods'] = [$period->toArray()];
```

Use `period_start` and `period_end` only where the billing period is the time of the service. After a plan change it is
not: take the intervals of `service_periods` in the event, record them under your own keys, never under those of the
provider as well, and record an `ended` entry against the original. A
cancellation and a refund are entries of their own too ([Service periods](../service-periods.md#changes)).

A provider package fills `SubscriptionInvoice::$servicePeriods` from the lines of the provider's invoice, with the ids
the provider gives them. A line it cannot read is `ServicePeriod::unknown()`, not left out.

The default observe view lacks `invoice_id`, `local_ref` and `revision`: install `SubscriptionContract::MINIMISATION`
for your consumer id, as in [Minimisation](analytics-edge.md#minimisation-what-your-consumer-sees). Register the consumer for every
environment you handle; a test connection's events reach only consumers that declared `test`.

For the shop ledger to record the payment and for the order screen to refund it, the order of the period carries:

- the invoice currency;
- the checkout context `meta.integration.environment` of the connection (`test` for a test connection; an order
  without it counts as live);
- as its payment method the aFina method of that connection (`payment_info.method`), so the Refund button reaches
  `PaymentRefunder`.

Refunding that order then refunds that period only. Without sCommerce, call
`allocateToSubscriptions($connectionId, $invoiceRef, $periodId)` instead. See
[Recurring payments](../finance.md#recurring-payments).

`PaymentRefunded` of such a payment carries `invoice_ref`, and `RefundQueries::forInvoice($invoiceRef)` lists its
refunds, a dashboard refund included. `RefundRecord::$idempotencyKey` is the key you gave `PaymentRefunder`, so after a
crash you find your own refund in aFina instead of keeping the intent in a table of your own.
`SubscriptionInvoices::held($limit, $afterId)` pages the paid invoices still waiting for an order; pass the last `id`
as `$afterId`, so invoices you cannot place never fill the page for good.

### Optional provider capabilities

A provider adds them by implementing an interface; `RecurringPayments` asks before it calls, so a provider built
without them keeps working.

- `ExpiresCheckout::expireCheckout(CheckoutExpiryRequest)` closes a hosted checkout early (Stripe
  `checkout.sessions.expire`): CONFIRMED when closed, REJECTED `checkout_completed` when the customer finished it.
  Packages check `RecurringPayments::canExpireCheckout()`; without it, keep one open checkout per subscriber until
  `SubscriptionCheckout::$expiresAt` (report it whenever the provider names one).
- `ChangesPriceWhenPaid::changePriceWhenPaid(SubscriptionRequest)` invoices the prorated top-up and moves the price
  only once it is paid (Stripe `payment_behavior=pending_if_incomplete`): answer PENDING with a state that keeps the old
  `priceRef` and names the unpaid invoice as `SubscriptionState::$pendingUpdate`. Report the new price by notification
  once the invoice is paid. A package raises a level on `SubscriptionChanged` with the new `price_ref` and no
  `pending_update`, never on the call's answer; `changePriceNow(whenPaid: true)` is refused for a provider without it.

### Trials

A subscription in its trial is kept as `trialing`. With `subscriptions.trialing_as_active` on (the default),
consumers see it as `active`, as before the status existed; `SubscriptionChanged` always carries `trial` and, when
known, `trial_ends_at`, so a package that treats trials differently reads `trial`, and the first payment (trialing to
active) is an ordinary change with `trial` false. Turn the setting off to see `trialing` itself. A Stripe adapter maps
Stripe `trialing` to `trialing` and leaves the rest to this setting.

### Required pattern: cancel at the provider after a refund

aFina has no single "cancel and refund" operation: a refund (`PaymentRefunder`) and a cancel (`RecurringPayments::cancel()`)
are two calls, and the cancel can fail or stay unclear after the money went back. Until it succeeds the provider may
bill the next period. A package that refunds a period and then ends the subscription must:

1. **Remember** the pending cancel with the refund it follows (e.g. by the refund uuid) before calling `cancel()`, and
   revoke access at once.
2. **Retry with a new key** after `rejected` or `unknown`: `<package>:refund_cancel:<refund uuid>:<attempt>`; a
   `confirmed` or `pending` attempt ends the retries. Reusing the key only replays the recorded outcome.
3. **Never refund twice**: the retry calls `cancel()` only. The refund stays as recorded; read it back with
   `RefundQueries::forInvoice()` or by its `idempotencyKey`, never by sending another refund.
4. **Alert the operator** (e.g. `cancel_failed` in the package's screen or log) while the cancel is not confirmed.
5. **Retry** on a schedule and on the operator's button until it is confirmed. A period the provider bills meanwhile
   is still allocated (`allocate()`) so its money is booked, but it grants no access or credit; refund it the same way.

### Refund requests

A customer's withdrawal or "not for me" after a trial is not refunded by the package itself: `PaymentRefunder` acts only
for a manager with `afina_refund`. The package records a request with `RefundRequests::create()` (reason `withdrawal` or
`trial`, requester `customer`, its own package id and a stable key such as `withdrawal:<subscription>:<period>`, and as
evidence what the customer confirmed, such as an acknowledged waiver), and a manager approves or rejects it in the
Payments tab or over MCP ([Refund requests](../finance.md#refund-requests)). The package then:

- emails the customer that the request was received on `RefundRequested`, and the decision on `RefundRequestDecided`:
  for `rejected` the manager's `reason`; for `approved` the amount and `bank_days` (the text
  `aFina::global.refund_bank_delay`) only when `refund_status` is not `failed` (an approval is announced only once its
  refund was sent or failed, never while it is only reserved), or once `PaymentRefunded` of that
  `refund_id` arrives. A refund that fails later (pending, then failed) publishes no second decision: watch the refund;
- ends access or credit of an approved request from the refund itself (`PaymentRefunded` with the `invoice_ref`), and
  cancels at the provider as below;
- cancels its own waiting request with `RefundRequests::cancel()` when the customer takes it back.

A refund made in the provider's dashboard creates no request: aFina records it as before, and the package sees it in
`PaymentRefunded` and `RefundQueries::forInvoice()`. The package does not revoke credit or access for such a refund on
its own: it proposes a revocation proportional to the refunded share of the period, rounded in the customer's favour,
and a manager confirms it in the package's screen.

## Reference

- [Recurring payments](../finance.md#recurring-payments)
- [Payment events and facts](../payment-events.md#payment-events)

## Video

Coming soon: Upgrade to Silver by card; Renewal webhook, new credit; Failed renewal and grace period; Cancel and scheduled downgrade; Paywall: ads, course lock, article tease; Refund of the last invoice.
