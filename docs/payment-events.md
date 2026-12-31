# Payment events and facts

## Payment events

`PaymentCaptured`, `PaymentRefunded` and `PaymentFailed` share one payload contract, version 1, whatever their
`source`: Finance, a donation connector or any other package. The JSON Schema is
[resources/schemas/payment-events.v1.json](../resources/schemas/payment-events.v1.json); the PHP side is
`Events\Payments\PaymentContract`. The outbox refuses such an event that breaks the contract before it writes
anything, with an `InvalidEventException` that names every offending member (`/payload/fees is required`).

| Member | Type | Notes |
| --- | --- | --- |
| `amount_minor` | integer ≥ 1 | Minor units of `currency`. Required. |
| `currency` | ISO 4217 code | Required. |
| `ledger_kind` | `deposit`, `final` or `manual` | Required. A refund keeps the kind of its capture. |
| `provider` | lowercase id | Required. The provider or internal source, e.g. `stripe`, `giftcard`. |
| `provider_ref` | string | Required. The provider's id of this money movement; null only in a `PaymentFailed` whose create the provider refused or never got (`reason` `create_never_arrived`). |
| `environment` | `live` or `test` | Required. Fan-out follows it. |
| `allocations` | list | Required, empty when the money pays no order (a donation). Items: `commerce_source`, `order_local_id`, optional `amount_minor` and `allocation_id`; together never more than `amount_minor`. |
| `fees` | list | Required, empty when the provider reported none. Items: `amount_minor`, `currency` (may differ from the payment's), `kind` (`processing`, `platform` or another lowercase code) and optional `direction`: `returned` for a fee the provider gave back, absent (or `charged`) for one it charged. Amounts are never negative, so do not add up items without looking at `direction`. |
| `method_code` | string | Optional. |
| `fact_id` | string | Optional. The canonical fact of this money movement. |
| `refund_of` | object | `PaymentRefunded` only: the capture by `fact_id`, `provider_ref` or both. |
| `lines` | list | `PaymentRefunded` only: `line_key`, `amount_minor`, optional `quantity` (decimal string). |
| `treatment` | object | `PaymentCaptured` only, optional: how an internal payment source treats this money, see [Treatment](#treatment). |
| `backfill` | `true` | Optional history marker. |
| `extras` | object | Optional, omitted when empty: everything only one source knows. |

The other members are named by the schema per type and are optional: `payment_id`, `provider_account` and, Finance's,
`transaction_id`, `context`, `captured_at` (`PaymentCaptured`, which also keeps `parent_fact_id: null`),
`refund_id`, `parent_fact_id`, `parent_provider_ref`, `refunded_at`, `reason` (`PaymentRefunded`), and `status`
(`failed`), `outcome`, `reason`, `failed_at` (`PaymentFailed`). Any other member is refused: source-specific data
goes into `extras`.

- **Consumers** (aDolibarr, aZoho, aAnalytics) read the common members only, and `extras` only for a source they
  know. Minimisation keeps `extras` away from them: observe and analytics drop it with `fees`, and an allowlist keeps
  it only when a pointer names `/extras` (a `*` in an allowlist never matches it; masks such as `/*/email` still
  apply inside an allowed `extras`).
- **Orders without a commerce source.** A Finance payment stored before initiation required a commerce source
  may name an order without one. Its money is still recorded, but the events carry no allocation for it: the order
  id is in `extras.unallocated_order` (`order_local_id`, `reason: no_commerce_source`), so no consumer acts on an
  order of an unknown system.
- **Typed reading.** `PaymentFact::fromEvent()` returns the typed payload (`money()`, `allocations`, `fees`,
  `feesIn()`, `chargedFeesIn()`, `returnedFeesIn()`, `refundOf`, `lines`, `extras`, and the type's other members in
  `details`) and refuses a payload that breaks the contract. With `lenient: true` it never throws: use it for a
  minimised view and for history stored before the contract. Missing members get neutral defaults (no `environment` reads as live), unreadable items are
  skipped, unknown members land in `extras` under their own name and every problem is listed in `violations`.

  ```php
  use Elcreator\aFina\Events\Payments\PaymentFact;

  $fact = PaymentFact::fromEvent($event, lenient: true);
  $fee = $fact->feesIn($fact->currency);  // net cost in the payment's currency: charged minus returned, may be negative
  $orders = array_map(static fn ($a) => $a->orderLocalId, $fact->allocations);
  ```

- **Treatment.** Read it with `CaptureTreatment::fromArray($fact->details['treatment'] ?? null)` (null: none given).

- **Publishing.** Build the event with `PaymentEvents::captured()`, `refunded()` or `failed()`, which throw at once
  for a payload that breaks the contract (see
  [Publishing payment events](integration/payment-provider.md#publishing-payment-events)).

## Treatment

An internal payment source, such as a gift card package, may say how it treats the money of a capture. aFina checks the
values and carries them; it decides none. A capture without a treatment has no `treatment` member, and its payload and
hash are what they were before the member existed. The event of a capture never gains or changes its treatment later: a
decision made afterwards is [an event of its own](#a-treatment-decided-later).

| Member | Values |
| --- | --- |
| `role` | `payment`, `discount` or `review` |
| `voucher_treatment` | `single_purpose`, `multi_purpose`, `promotional`, `customer_credit` or `unknown` |
| `movement_ref` | The source's id of the movement behind the capture, such as a liability movement; 1 to 191 characters |

`role` is `review` exactly when `voucher_treatment` is `unknown`; the contract refuses anything else.

What a consumer does with each value:

- **`role: payment`** the money pays the order, like a card payment, but its counter-account is the source's liability
  (gift cards outstanding), not a bank.
- **`role: discount`** the money lowers the price of the order: book a price reduction, not a payment. How the reduction
  changes the order's tax is the accountant's call. Finance and the shop ledger still count it as captured money of the
  order.
- **`role: review`** book nothing. The source does not know the treatment yet: ask the accountant, and book the capture
  once the treatment is decided ([how you learn it](#a-treatment-decided-later)). `unknown` is never a default
  for another value, and a consumer never picks one.
- **`single_purpose`** the voucher was taxed when it was sold
  ([LB-VOUCHER-SPV](legal-basis.md#lb-voucher-spv-single-purpose-voucher)): the part of the order it pays carries no
  tax again.
- **`multi_purpose`** the voucher is taxed now ([LB-VOUCHER-MPV](legal-basis.md#lb-voucher-mpv-multi-purpose-voucher)):
  the order's own tax applies to the part it pays.
- **`promotional`** nothing was paid for the voucher; its use comes with `role: discount`.
- **`customer_credit`** money owed to the customer, such as a refund kept as credit: a payment against that debt.
- **`unknown`** see `role: review`.

The treatment names EU VAT notions only. aFina derives no rate, tax code or country from it. Consumers with an allowlist
policy see it only when the policy names `/treatment` or its members. `PaymentRefunded` carries no treatment: read it
from the capture the refund names.

### A treatment decided later

A capture with the role `review` opens one question per payment in the Reviews tab (source `voucher_treatment`, code
`VOUCHER_TREATMENT_UNKNOWN`), for all connectors together, so a package opens no review of its own. A person chooses one of the
four treatments; the review cannot be resolved or dismissed without one. The choice cannot be changed later, so an agent
never makes it: an actor `mcp:<id>` is refused on every way into the kernel (`TreatmentNeedsPerson`). An agent may propose a
treatment with `afina.review.propose`. The review shows the latest proposal with its reason and who made it; nothing is
published or booked, and the question stays open. When the payment source learns the treatment first, it
answers the question in the transaction that stores it:

```php
app(InternalPayments::class)->decideTreatment('giftcard', $redemption->uuid, 'multi_purpose', actor: $actor, reason: $reason);
```

The first decision stays, as a consumer may have booked the payment by it: the same treatment again returns a duplicate, another
one throws `TreatmentAlreadyDecided`, which names the one in force. The role follows from the treatment: `discount` for
`promotional`, `payment` for the others. The shop's ledger row keeps what the capture said.

#### Handing over an earlier decision

A connector that asked its own question before may hold a person's answer in its own mapping. It hands that over, so nobody
is asked again:

```php
app(TreatmentDecisions::class)->handOver($paymentId, 'multi_purpose', actor: 'manager:5', from: 'aexample voucher_treatment:813', reason: $reason);
```

- The same treatment again is a duplicate; another one in force throws `TreatmentAlreadyDecided`. Nothing changes in either
  case, so of two connectors that disagree the first counts. Show the refusal to a person.
- `actor` is the person who decided then, and `from` where (no customer data). aFina keeps both; `decided_at` is the time of the
  handover. A decision of an agent, or of somebody nobody knows, is refused with `TreatmentNeedsPerson`: the question stays for
  a person.
- Hand over only a value that matches one of the four treatments without doubt.
- It publishes `PaymentTreatmentDecided` like any decision of a person, to the connector that handed it over too. **A connector
  that has booked the payment by its own mapping must not book it again on that event.** Check your own record of the booking
  first, and finish the delivery without a write when there is one.

A decision publishes `PaymentTreatmentDecided` (v1), source `afina`, entity type `payment_treatment`, entity id the payment's
id, no connection:

| Member | Meaning |
| --- | --- |
| `payment_id` | The payment, the entity id of its `PaymentCaptured` |
| `capture_fact_id`, `provider`, `provider_ref` | The capture, as in its own event |
| `environment` | `live` or `test`; the event reaches consumers of that environment only |
| `amount_minor`, `currency`, `method_code` | Of the capture. No money moves with this event, and refunds are not taken off |
| `order` | `commerce_source`, `order_local_type`, `order_local_id`; empty strings for a payment without an order |
| `treatment` | The [treatment](#treatment) now in force, with the `movement_ref` of the capture |
| `decided_by`, `decided_at` | `person` or `source`, and when. Who and why stay in aFina |

It is no payment event of the contract above: `PaymentContract` and `PaymentFact` do not read it.

What a consumer does:

- **Reads the treatment from the payment, not from the capture event.** `PaymentRecord::$treatment` of
  `PaymentQueries::forOrder()` is the one in force; `$treatmentDecidedAt` is set when it was decided later. This also covers a
  payment taken before the connection existed, for which the consumer got no event.
- **Parks a capture it cannot book yet**, and wakes on the decision:

  ```php
  return DeliveryOutcome::park('AWAITING_VOUCHER_TREATMENT', "The treatment of payment {$paymentId} is not decided yet.",
      ['source' => PaymentTreatmentDecided::SOURCE, 'entity_type' => PaymentTreatmentDecided::ENTITY, 'entity_id' => $paymentId]);
  ```

- **Subscribes to `PaymentTreatmentDecided`** when it finished the capture without booking it, and books nothing for a payment
  it has booked already. The event is an entity of its own,
  because events of one entity wait for each other and it would never pass a parked capture. So it may also come before the
  capture is handled: then there is nothing to do, as the capture finds the decision in the payment.

## Facts and connector webhooks

- **Facts.** `CanonicalFactRegistry::record(FactCandidate)` answers `created`, `existing` or `quarantined`. Identity is
  provider + account + environment + kind + receipt id. The same identity with a different amount, currency or account,
  or an alias claimed by another fact, is quarantined (stored as its own `quarantined` row), never accepted. Aliases are
  unique per scope and are resolved under row locks. The canonical event id is allocated here; publishing it is up to
  the caller.
- **Webhooks.** `POST afina/webhooks/{connection public id}` is outside `mgr` and exempt from CSRF for that route only. A
  connector registers a `ConnectorWebhookVerifierInterface` (signature over the raw body, bound to the connection's
  environment) and a processor in `WebhookRegistry`. A bad signature answers 4xx with no receipt; a verified event gets
  a durable receipt (body hash and size, no body unless `webhooks.store_body`) before the 2xx answer. A body that is not valid UTF-8 is never stored (the text column would reject it): its receipt is recorded without a body, inline processing still gets the raw bytes, and a queued job ends `failed` as `body_unavailable`. A stored body
  lives only until the receipt is `processed` or `quarantined`; one still `received` or `failed` is dropped
  `webhooks.body_retention_hours` (default 24) after it was stored by the hourly `afina:webhooks:purge-bodies`, and a
  redelivery of that unsettled receipt stores it again, for a fresh retention period. A verifier may set `VerifiedWebhook::$storedBody` to a copy
  without secrets (a verification token, say): it is stored and handed to the processor instead of the raw body, in
  both handoffs, so it must keep what the processor reads. Dedup, `body_hash`, `body_size` and the conflict check
  stay on the raw bytes; the queued job checks the stored copy against `stored_body_hash`. Processing goes
  through `WebhookHandoff`: inline by default, or on the task queue with `webhooks.handoff = queued`, which needs
  `webhooks.store_body` and refuses to start without it. An authentic event that cannot be processed is answered 2xx
  and quarantined. If inline processing crashes, the receipt stays `failed` and the answer is 503, so the sender
  delivers again; a redelivery processes a `received` or `failed` receipt and only acknowledges a settled one. A
  redelivery that keeps its original signed timestamp is accepted past the replay window only when its receipt already
  exists; an unseen stale event is still refused. The queued handoff answers 2xx and leaves the retries to its job. A
  custom handoff reports a crash by also implementing `ReportingWebhookHandoff`; a plain `WebhookHandoff` is answered 2xx.

## Consuming payment facts for analytics

An analytics package (aAnalytics) counts conversions with their value as an ordinary outbox consumer, not by hooking
sCommerce. Delivery is at least once, ordered per payment, and survives outages. The contract:

- **Consumer** `aanalytics/conversions.v1`, subscribed to `PaymentCaptured`, `PaymentRefunded` (lowers the value of
  the conversion) and `PaymentFailed` (input for card-testing detection).
- **View.** The minimisation preset `analytics`, set for that consumer id in `minimisation.recipients`. The consumer
  gets the observe view plus the order link, with no payer, provider account or execution context:

  ```json
  {"id": "<event id>", "status": "PaymentCaptured", "amount_minor": 4990, "currency": "EUR",
   "occurred_at": "2026-12-07T10:00:00.000Z", "environment": "live", "method_code": "card",
   "allocations": [{"commerce_source": "scommerce", "order_local_id": "813"}]}
  ```

  `status` is the event type for captures and refunds and `failed` for failures. Every dropped path is listed in the
  record's `redactions`. The beacon session is joined to the order by `order_local_id`.
- **Idempotency.** The same event can arrive more than once; deduplicate by its event id (`$record->event->event_id`,
  equal to `id` in the view).
- **Environments.** Registered without an environment, the consumer gets live events only, so test payments stay out
  of the statistics. `register($subscriber, '', SubscriptionRegistry::ALL)` receives both; tell them apart by
  `environment`.
- **Soft dependency.** Declare the subscriber only when aFina is installed, register it in every process that
  publishes, and install the policy before aFina builds its `Minimiser` (in `register()`, or early in `boot()`). The
  recipients map is written whole, because consumer ids contain slashes:

  ```php
  if (interface_exists(\Elcreator\aFina\Delivery\RecordSubscriberInterface::class)) {
      $recipients = (array) config('cms.settings.aFina.minimisation.recipients', []);
      $recipients['aanalytics/conversions.v1'] ??= ['mode' => 'analytics'];
      config(['cms.settings.aFina.minimisation.recipients' => $recipients]);

      // ConversionsSubscriber implements RecordSubscriberInterface; its file is loaded only here.
      $class = \Elcreator\aFina\Events\SubscriptionRegistry::class;
      $subscribe = static fn ($registry) => $registry->register(new ConversionsSubscriber());

      if ($this->app->resolved($class)) {
          $subscribe($this->app->make($class));
      }

      $this->app->afterResolving($class, $subscribe);
  }
  ```
