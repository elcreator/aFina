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
- **`accepts($order)`** is asked only when a rule picks your service. `no` means never for such an order: the next rule
  is tried. `unclear` means the local data does not say: a person decides. "Cannot right now" is neither; answer `yes`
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
  the job right before the write. A claim inside a batch subscriber is not remembered for this.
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

## What needs no claim

Work on documents you already issued: recording a payment on your invoice, sending it, a credit note, a correction, a
cancellation, deadlines, PDF files, inbound status changes. Look for your own document first, and do this work whatever
the owner is: in a conflict each service looks after its own documents.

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
- A retry after a lost answer claims again and recovers the same document.
- `holds()` finds an invoice from before the update, an operation without an answer and a document of a disabled
  connection, and answers null after the document was cancelled.
- A payment, a refund and a cancellation of your own document work while the order is a conflict.
- Issuing by hand is refused for another service's order.

## Video

Coming soon: two invoicing packages on one shop, one invoice per order.
