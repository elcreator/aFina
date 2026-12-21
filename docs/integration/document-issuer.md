# Issuing documents for orders

## Who this is for

Developers of packages that issue invoices, proformas or drafts for shop orders, such as aFinaFakturoid, aFinaEfaktura or
aZoho. A shop may have several of them; aFina gives each order to one. What the shop owner sees and sets is in
[One invoicing service per order](../document-issuers.md).

## Steps

1. Implement `DocumentIssuer` and register it: [The issuer](#the-issuer).
2. Claim the order before you create a document: [The claim](#the-claim).
3. Return the decision's outcome when the order is not yours: [The answer](#the-answer).
4. Leave everything that concerns your own existing documents as it is: [What needs no claim](#what-needs-no-claim).
5. Test the list at the end: [Checklist](#checklist).

A package that does not do this keeps issuing as before, beside the others. Require the aFina release that has
`IssuerRegistry`.

## The issuer

```php
<?php

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Issuers\DocumentIssuer;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;

final class ExampleIssuer implements DocumentIssuer
{
    public function __construct(private ExampleConnections $connections, private ExampleInvoices $invoices)
    {
    }

    public function provider(): string
    {
        return 'example'; // the provider of your connections and of your DocumentChange
    }

    public function label(): string
    {
        return 'Example Invoices';
    }

    public function issuesIn(string $environment): bool
    {
        return $this->connections->notDisabled($environment) !== [];
    }

    public function accepts(OrderSnapshot $order): IssuerAnswer
    {
        return match (true) {
            $order->customer === null => IssuerAnswer::unclear('the order does not say who buys'),
            $order->customer->companyId === null => IssuerAnswer::no('only companies get an e-invoice'),
            default => IssuerAnswer::yes(),
        };
    }

    public function holds(OrderIdentity $order): ?IssuerHolding
    {
        $invoice = $this->invoices->liveOrUnfinished($order->environment, $order->source, $order->localId);

        return match (true) {
            $invoice === null => null,
            $invoice->finished => IssuerHolding::document($invoice->connectionId),
            default => IssuerHolding::unfinished($invoice->connectionId),
        };
    }
}
```

Every method reads local data only: no request to the service and no write. They run inside another package's claim too,
so keep them quick. An exception leaves the order undecided (`ISSUER_CHECK_FAILED`) for every package until you answer;
its class goes to the log, its message does not.

- **`provider()`** is the same id as in your `DocumentChange` and your connections. aFina matches your recorded documents
  by it.
- **`issuesIn($environment)`** is true when there is a connection that issues documents there, whatever its state:
  pending, failing, throttled, paused, needing a new login. Its orders wait for it. False only for no connection, a
  `disabled` one, or one your settings exclude from issuing. A trigger set to "by hand" is still true.
- **`accepts($order)`** is asked for every order without an owner and without a document as long as `issuesIn()` is true,
  also when no rule picks your service and when it is the only one. See [A legal duty](#a-legal-duty) for the two answers
  that go before the rules. The other three count only when a rule picks you. `no` means never for such an order: the
  next rule is tried. `unclear` means the local data does not say: a person decides. "Cannot right now" is neither; answer `yes`
  and let your delivery wait. Never ask here what only the issuing step needs, such as a missing mapping: that stays your own
  error.
- **`holds($order)`** is what keeps old orders and reassignments safe. Report, for any connection, also a disabled one:
  - a document that is not cancelled, from your external references or own tables. aFina itself sees invoices, advance
    invoices and tax documents recorded with `DocumentRegistry`; report the ones it cannot see, such as invoices from
    before your package recorded documents, and proformas recorded under another kind;
  - a creation that started and is not settled: an operation still running, or one whose answer was lost. Not one the
    service refused for certain, and not a route or a number you only reserved locally.

  For a creation that goes through `OperationRunner`, `OperationQueries` tells where it stands, by the idempotency keys
  you use for this order, one per connection. `RUNNING` and `UNKNOWN` are unfinished. `SUCCEEDED` without a document in
  your own records is a document too: the process ended before it could store it.

  ```php
  use Elcreator\aFina\Operations\OperationQueries;
  use Elcreator\aFina\Operations\OperationState;

  $key = "example/{$connectionId}/invoice/create/{$order->localId}";
  $state = app(OperationQueries::class)->states([$key])[$key] ?? null; // null: never started
  $unfinished = in_array($state, [OperationState::RUNNING, OperationState::UNKNOWN], true);
  ```

### A legal duty

| Answer of `accepts()` | Meaning | Effect |
| --- | --- | --- |
| `IssuerAnswer::required($reason)` | By law your service has to issue for this order, and local data settles it. | The order is yours, whatever the rules say, also without a country or with wrong rules. `$decision->rule` is `required`. |
| `IssuerAnswer::mayBeRequired($reason)` | The duty may hold, but data is missing or contradicts itself. | A person decides (`ISSUER_MAY_BE_REQUIRED`), also when a rule picks another service, another service answers `required`, or yours is the only one. |
| `IssuerAnswer::yes()` | You can issue. | The rules decide. |
| `IssuerAnswer::unclear($reason)` | You cannot tell whether you can issue; no duty is in question. | Only when a rule picks you: a person decides (`ISSUER_UNCLEAR`). |
| `IssuerAnswer::no($reason)` | You never issue for such an order, and you are sure that no duty applies. | Only when a rule picks you: the next rule. |

- Most packages have no such duty and never use the first two. A preference, a better fit or a setting of the shop is not
  a duty: it belongs in the rules.
- Two services that answer `required` leave the order to a person (`ISSUER_SEVERAL_REQUIRED`).
- The law lives in your package: the dates it applies from, the seller's registration, the place of supply, the buyer's
  status, with your sources. aFina knows no duty and does not check yours. The payer's country alone seldom settles one.
- Answer for the order, not for today's state of your service. Being down or out of quota does not end a duty.
- Write `$reason` for the operator: which duty, and for `mayBeRequired` what to complete in the order. It is stored with
  the decision (500 bytes, secrets masked) and shown in the review, `$decision->message`, `preview()` and
  `afina:documents:issuer`. No customer data.
- An order that has a document or an owner is not asked again, so a duty you learn about later moves nothing.
- An operator can still give the order to another service. Your claim then answers `other`, as for any order.

```php
public function accepts(OrderSnapshot $order): IssuerAnswer
{
    return match ($this->duty->of($order)) { // local data only
        Duty::HOLDS => IssuerAnswer::required('e-invoice duty: the buyer is a domestic company'),
        Duty::UNKNOWN => IssuerAnswer::mayBeRequired('e-invoice duty: the order has no tax number of the company'),
        Duty::NONE => IssuerAnswer::yes(),
    };
}
```

Require the aFina release that has `IssuerAnswer::required()`.

Register it in `register()`, through the `whenResolved()` helper of the
[package skeleton](../integration.md#service-provider):

```php
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;

$this->whenResolved(IssuerRegistry::class, static fn (IssuerRegistry $issuers, $app) => $issuers->register($app->make(ExampleIssuer::class)));
```

Registering the same class again is harmless. Another class under a taken id is refused.

## The claim

Ask when your trigger has fired and you are about to create a document, and before every later attempt:

```php
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;

// Your own checks first: is it your event, has the trigger fired, which connection of yours takes the order.
$decision = app(DocumentIssuers::class)->claim($order, 'example', $connection->id());

if (($outcome = $decision->outcome()) !== null) {
    return $outcome; // another service's order, or undecided
}

// Yours: create the document through OperationRunner, as before.
```

- **Claim first, then write.** The claim is stored and committed before it returns, so it must not run in a database
  transaction; it throws `IssuerException` there. Nothing may reach the service before it, contacts and items included.
- **Claim at the trigger, not earlier.** The first claim fixes the owner for good, for whichever package asks, with the
  address the order has at that moment. Do not claim for an unpaid order when you issue on payment.
- **Do not skip the claim because the order looks foreign.** Do not end a delivery on your own reading of the rules or on
  `preview()`: the owner would not be fixed, and after a change of the rules nobody might issue.
- **Every attempt.** A retry claims again. This also tells aFina that a write may be under way, and an operator cannot
  give the order away for the next 15 minutes (or twice the lease, if that is longer).
- **Claim in the delivery,** also when a background job does the writing: aFina runs a delivery again that was told
  "another service" if the order later becomes yours, and it can only do that for a delivery. Then claim again in
  the job right before the write. A claim inside a batch subscriber is not remembered for this. A job that starts from a
  schedule and not from a delivery hands the wait to one: [Background jobs](#background-jobs).
- **By hand too.** A button or an agent tool that issues makes the same claim with `actor: 'manager:5'`. Without an
  outcome to return, show `$decision->message` when `$decision->isMine()` is false. Do not offer to issue anyway; the
  operator changes the owner in aFina.
- **The final invoice after a proforma** is a new document: claim. The order is yours already, unless it is a conflict.
- **Your own orders' type.** The order is identified by environment, shop, type and id, as in `DocumentLink::order()`.
  Orders of other types pass `orderType:`; leave it out for shop orders.

`$decision->connectionId` is the connection recorded at your first claim. aFina chooses between services, your router
between your connections: keep your own pin of the connection, and go on using it for the order.

## The answer

| `$decision->status` | Meaning | `outcome()` |
| --- | --- | --- |
| `IssuerDecision::MINE` | The order is yours. | `null`: issue. |
| `IssuerDecision::OTHER` | `$decision->owner` issues, or `nobody` by an operator's decision. | `succeeded(['skipped' => 'other_issuer', 'issuer' => ...])` |
| `IssuerDecision::UNRESOLVED` | Nobody is chosen; `$decision->code` and `$decision->message` say why. | `park($decision->code, ...)` with a remedy text |

`$decision->rulesRevision` is the version of the rules (settings history, kind `document_issuers`) the decision was made
by: `0` when the environment had no rules, `null` when the rules did not decide it (a document, a duty, an operator) or it
was decided before versions were kept. A package does not need it to issue; keep it beside the document if you explain
the decision later.

Return `outcome()` as it is. The park wakes when the order changes, when the rules or services change and when an
operator decides. aFina keeps the review for an undecided order: do not create one in your package.

**One event, several orders** (a payment allocated to two orders): claim each order on its own. Handle yours, put the
skipped ones in your receipt, and when one is undecided park the delivery with its code and
`$decision->wakeOn()` merged into your own subjects. The orders already done are found again by your references.

An order without the payer's country is not given to a service, also when yours is the only one, and neither is one
without a complete address once the [address rule](../scommerce-adapter.md#the-address-every-order-needs) is on
(`ISSUER_NO_COUNTRY`, `ISSUER_NO_ADDRESS`). An order that has a document keeps its service: corrections and credit notes go on.
Park these like the other codes; the delivery wakes when a person writes the address.

Two more codes are not reviews: `ISSUER_NONE` (no service issues in the environment, yours included) and
`ISSUER_NOT_READY` (the aFina migrations have not run). Both park and wake like the rest.

## Background jobs

Only a delivery can wait on subjects and run again after a reassignment; a `JobOutcome` cannot. When a job meets an order
that is not yours, let it publish an event of your own and end. Your subscriber for that event claims, so the delivery
parks with aFina's code or is remembered as skipped, and queues the job once the order is yours:

```php
use Carbon\Carbon;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Jobs\JobOutcome;

// In the job, right before the write:
if (!app(DocumentIssuers::class)->claim($order, 'example', $connectionId)->isMine()) {
    $now = Timestamp::format(Carbon::now());

    app(EventPublisher::class)->publish(new IntegrationEvent(
        event_id: IntegrationEvent::newId(),
        event_type: 'ExampleFinalInvoiceDue',
        schema_version: 1,
        source: 'example',
        source_entity_type: 'final_invoice',
        source_entity_id: $order->environment . ':' . $order->localId,
        connection_id: $connectionId,
        occurred_at: $now,
        recorded_at: $now,
        correlation_id: IntegrationEvent::newId(),
        causation_id: null,
        payload: ['environment' => $order->environment, 'order_id' => $order->localId],
    ));

    return JobOutcome::succeeded(['waits_in' => 'delivery']);
}
```

- The subscriber takes `ExampleFinalInvoiceDue`, reads the order, claims, returns `outcome()` when there is one, and else
  enqueues the job with a deduplication key of the order, so two such events still make one job.
- Note in your own table that the event is out, and let the schedule skip such an order. Without that every run of the
  schedule adds a delivery.
- Do not use `JobOutcome::deferred()` for this: it would ask again for as long as nobody decides.

## What needs no claim

Work on documents you already issued: recording a payment on your invoice, sending it, a credit note, a correction, a
cancellation, deadlines, PDF files, inbound status changes. Look for your own document first, and do this work whatever
the owner is: in a conflict each service looks after its own documents.

One case does need it: a refund or a cancellation of an order you have no document for, and that another service has.
Before you end that delivery, call `claim()`. aFina then remembers the delivery and runs it again when an operator gives
the order to you; without the claim the refund would be lost.

A refund or a deposit that comes before anybody claimed the order waits with your own code. Add
`OrderIdentity::of($order)->issuerSubject()->toArray()` to the subjects you park it on: it wakes when the first claim, of any
package, stores who issues. The delivery that made that claim is not woken by it.

Do not cancel your document because the order belongs to another service.

## After a change on your side

When a setting changes what `accepts()` answers, tell aFina, so undecided orders are looked at again:

```php
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;

app(DocumentIssuers::class)->rulesChanged('live');
```

Connections that appear, disappear or are disabled are noticed within a minute by `afina:documents:issuers`.

For a page of your own, `assignment(new OrderIdentity('live', 'scommerce', '42'))` returns the stored decision or null, and
`preview($order, 'example')` what a claim would answer now, without storing it.

## Checklist

- Only your package installed, no rules: every order is issued exactly as before.
- Another service's order: no request to your service at all, the delivery succeeds with `other_issuer`.
- Undecided: the delivery is parked with aFina's code, and issues after the decision.
- With a legal duty: `required` gets the order against the rules, `mayBeRequired` parks it, also with only your package.
- A retry after a lost answer claims again and recovers the same document.
- `holds()` finds an invoice from before the update, an operation without an answer and a document of a disabled
  connection, and answers null after the document was cancelled.
- A payment, a refund and a cancellation of your own document work while the order is a conflict.
- Issuing by hand is refused for another service's order.

## Video

Coming soon: two invoicing packages on one shop, one invoice per order.
