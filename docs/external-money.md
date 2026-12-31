# Money recorded in an accounting service

An accountant can book a bank transfer, apply a credit note or write off a small rest in the accounting service before
the shop knows of it. When the shop later exports its own payment for the same order, the money is there twice. aFina
lets a package adopt such money once, keeps what happens to it in the service afterwards, and never sends it back
there.

It is optional and lives in Finance. A package that never calls it works as before, and no event or payload of an
existing payment changes.

## What a package reports

A package reads the service's own record of a payment, a credit or a write-off and reports it with
`ExternalMoneyLedger::observe()` as an `ExternalMovement`:

- **Kind**: `payment` (money received), `credit` (a credit note or customer balance applied to the invoice) or
  `write_off`. Only a payment becomes money in Finance. A credit or a write-off counts against what the order owes and
  never becomes a payment.
- **Identity**: environment, connection, organization, kind, the service's id of the movement and, when the service has
  one, the id of its allocation to one invoice. The same id in another organization or environment is another movement.
  A payment split over two invoices is two allocations, each adopted for its own order.
- **Basis**: `remote`, read from the service's record, or `evidence`, reported by a person for a service the package
  cannot read, with where the proof is (a bank statement line). A paid status or a lower balance is no movement: without
  the service's id of the payment there is nothing to adopt.
- **Candidates**: the orders it may belong to, each an `AdoptionTarget` with its organization, currency, what the order
  owes in total (`dueMinor`, before promotional vouchers used on it, `null` when unknown) and the service's invoice the movement was applied to (`binding`).

- **Reference** (optional): the payer's or bank's reference the service shows, such as a statement line or a variable
  symbol. It recognises a payment a person recorded in the shop before (see [Recorded in the shop first](#recorded-in-the-shop-first)).

A payment's `source` is the package's internal payment source (`ProviderRegistry::registerInternalSource()`), so the
captured payment shows where it came from.

The `AdoptionResult` names the movement's row, its state, the open review's code, the Finance payment it was adopted as
or linked to, and that payment's `ledgerKind` (`deposit`, `final` or `manual`; `null` without a payment). A linked
payment, such as a receipt of the shop, keeps its own kind.

## Reading a movement

`ExternalMoneyLedger::find($environment, $connectionId, $organization, $kind, $remoteId, $allocationId)` returns a
`MovementState` with the movement's state, the code of its open review (`null` when nothing waits), the order it counts
for (`null` while it never counted), the payment, its ledger kind, the amount and `dayZone`, the time zone kept with it
(`null`: the website's), or `null` for a movement the ledger never saw. A day reported for a movement aFina has must have begun in that zone. It reads only and takes no lock, so a package can check whether a person is deciding on the money before it
holds the money back itself; the answer may be stale by the time it acts.

It also tells:

| Property | What it says |
|---|---|
| `countedDay` | the day it was counted with; `null` while it counts for no order or has no day. A withdrawn payment keeps it until a person takes the payment out; a withdrawn credit or write-off has none |
| `shownDay` | the day the service told last |
| `takenOut` | whether a person took it out of Finance (a credit or write-off: off its order) and it was not counted since, also while it waits as new money. It comes from the event of that decision, so money the service withdrew before it ever counted is `false`. `null`: aFina has no events to tell from |
| `waitingCode` | the question that opens after the open one about an [unlinked invoice](#an-unlinked-invoice), such as `EXTERNAL_MONEY_CASH_REDATED` |

`tracksDays()` tells whether the ledger watches the day of an adopted payment and asks a person about another one. It is
false until the migrations ran and never throws.

## Payments the package captured before

A package that captured a payment itself before it reported money here must not report it with `observe()`: a
payment of the package's own source is never matched to one Finance has already, so it could be counted twice. It
calls `ExternalMoneyLedger::adoptExisting($movement, $paymentUuid)` with the movement and the Finance payment instead.
The movement is then adopted for that payment with the event `existing`: no new capture, no event of Finance, and the
payment is recorded as coming from the connection, so `mayExport()` is false for it. A repeat is unchanged, also after the invoice was
detached, a later `observe()` of the same movement too, and an open review of the movement is closed. A later change
of the amount, a reversal or a deallocation goes through `observe()` and `withdraw()` as for any adopted payment.

The payment must be a capture of the movement's source in its environment, currency and amount, for one of its
candidate orders in the same organization and currency, bound to the invoice (see [Bindings](#bindings)). Otherwise
nothing is written and the result is `AdoptionResult::REFUSED` with the reason in `code`:

| Code | Why |
|---|---|
| `EXTERNAL_MONEY_EXISTING_UNKNOWN` | no Finance payment has this uuid |
| `EXTERNAL_MONEY_EXISTING_DIFFERS` | another source, environment, currency or amount than the movement |
| `EXTERNAL_MONEY_EXISTING_ORDER` | the payment's order is no candidate of the organization and currency, or not bound to the invoice |
| `EXTERNAL_MONEY_EXISTING_LINKED` | another movement stands for the payment, or aFina exported it to the connection |
| `EXTERNAL_MONEY_EXISTING_TAKEN` | the movement counts for another payment already, a person declined it, or the service withdrew it |

A movement aFina exported there is closed as its own, as `observe()` does. `adoptExisting()` takes the same locks as
`observe()`, so the two calls for one movement run one after the other. When `observe()` comes first, the payment
captured before counts against the order, so the movement usually waits as an excess and `adoptExisting()` closes that
review. Only when the order still owes that money on top of the earlier capture can `observe()` adopt it as a new
capture first; `adoptExisting()` then refuses it as `EXTERNAL_MONEY_EXISTING_TAKEN`. A package reports its earlier
captures with `adoptExisting()` before it reports new money with `observe()`.

## Adopted once

aFina adopts a movement by itself only when all of this holds:

1. aFina did not export it there (see [Origins](#origins)), and no export to that connection for one of the candidate
   orders, in the same amount and currency, still has an unknown outcome.
2. Exactly one candidate is in the same environment, organization and currency.
3. aFina's references bind the invoice it was applied to to that order.
4. It is exactly what the order still owes: the total less the promotional vouchers used on it, the payments of the order in Finance (captured less
   refunded), the credits and write-offs adopted, and payments the customer submitted that are on their way. A
   package that lets customers pay in parts says `partialAllowed`, and then a smaller amount is adopted too.

A payment is then recorded with `InternalPayments` as one capture and one `PaymentCaptured`, inside the same
transaction and under the lock of the order's money. A credit or a write-off is recorded only here. Reported again, the
same movement is nothing; with another amount it is a correction (see [Later changes](#later-changes)).

Each change of a movement is an event in `afina_finance_external_money_events`, numbered 1, 2, ... per movement, and
each event names the one it follows. The movement's row keeps the number and id of its last event
(`last_event_seq`, `last_event_id`). The next event takes them from that row while it is locked, so writing an event
never reads the events table. On InnoDB, two people deciding two held movements at once never wait for each other.
A movement whose row the migration has not filled yet (`last_event_seq` is null) is numbered from its last event, and
its row is filled then.

## Recorded in the shop first

A cashier can record a transfer or cash in the shop, and the accountant can book the same money in the service later.
Before anything else is decided for a payment, also a part of what the order owes, aFina looks for the payments of the
order that captured that very amount (a refund since is a movement of its own) that a package recognises as recorded by a person (a receipt of the shop), which no
movement of the connection stands for yet and which did not cross to or from it (an export that failed did not cross, one with an open outcome
may have):

- when exactly one of them has the same reference (spaces and case ignored) it is that payment: it is linked to it with the event `matched`, no
  money is added (`AdoptionResult::MATCHED`), and the payment is recorded as coming from the connection, so an exporter
  does not send it there again;
- otherwise, also when two such payments were recorded, it waits as `EXTERNAL_MONEY_RECORDED`, where a person can say
  *Same as the recorded payment* (with two of them, the earliest not linked yet stands for it), count it as another
  payment, or decline it. It is never counted as new money by itself while such a payment exists.

A package recognises such payments with `ExternalMoneyLedger::recognise()`, which answers the reference a person entered
(`''` for none, `null` for a payment that is not one); the sCommerce adapter does so for the receipts of its form and
for paid statuses a person confirmed (see [Choosing how it was paid](scommerce-adapter.md#payments-the-shop-takes-itself)).
A gateway payment or a gift card of the same amount is not such a payment. Two recorded payments of the amount are never
matched by guess.

## Reported by a person

When no package reads the service, or the package cannot read its payments (efaktura.sk may show only a paid status),
a manager with `afina_capture` reports what they see there: Payments tab, *Report money recorded in an accounting
service*, or the MCP tool `afina.external_money.report`. They name:

- the aFina connection of the service, or the service's name when aFina has none (the movement's connection is then
  `service:<name>`, lowercase);
- the organization in the service (optional), the kind (payment, credit or write-off), the service's id of it, the
  amount and currency, the day the service shows;
- the evidence, where the proof is, such as the bank statement and its line (needed);
- the payer's or bank's reference (optional) and the shop order it belongs to.

aFina reports it with `observe()` on the evidence basis, from its own internal source `manual_evidence`
(`ManualEvidence::SOURCE`), with that order as the only candidate. The order's environment, currency and total come
from the shop; a connection of another environment is refused. The rules above decide, as for a package: the order is
bound when aFina's references bind it on the named connection (`ExternalReferenceRepository::ofLocal()`), so money of
exactly what it still owes is adopted, and a payment becomes one capture of `manual_evidence` in Finance. Anything else
opens the review below, such as more than the order owes (`EXTERNAL_MONEY_EXCESS`) or an order the connection does not
bind (`EXTERNAL_MONEY_UNMATCHED`). The form never forces an adoption.

The form first checks the values and asks to confirm the amount and the order; the tool needs `confirm=true` and names
both in its refusal without it. The reason may be skipped and is then stored as none. The person and the reason are kept
with every event the report writes, starting with a `reported` event of a new movement. The same id reported again
changes nothing; another amount or day follows the rules of [Later changes](#later-changes). A package passes the person to
`observe($movement, $actor, $reason)` the same way.

## Chosen by a person

Everything else waits in the Reviews tab under *Money recorded in an accounting service* (`external_money`) and does not
count for any order until someone decides:

| Code | What it means |
|---|---|
| `EXTERNAL_MONEY_UNMATCHED` | no candidate fits, or the only one is not bound to the invoice |
| `EXTERNAL_MONEY_AMBIGUOUS` | more than one order fits, such as two equal payments for two orders |
| `EXTERNAL_MONEY_PARTIAL` | less than the order still owes |
| `EXTERNAL_MONEY_EXCESS` | more than the order still owes: paid on the site and in the bank, or the same payment twice |
| `EXTERNAL_MONEY_OPEN_UNKNOWN` | what the order owes, or a payment on its way, is not known |
| `EXTERNAL_MONEY_EXPORT_UNCLEAR` | it may be a payment aFina sent there itself, whose outcome is not known yet |
| `EXTERNAL_MONEY_RECORDED` | the order has a payment recorded in the shop of the same amount, without the same reference |

The decisions are *Count it for the order*, which names one of the listed orders and needs the `afina_capture`
permission and a confirmation, and *Does not count*. Resolve and Dismiss are refused: a generic close never records
money. The reason is optional. The actor, the decision and the reason are kept with the movement's events.

The review shows what each candidate order still has open (less payments the customer submitted) next to its total.
The review id carries a revision. A recheck that changes the code, the candidates, what they have open or the amount
raises it, so a page shown before and a form sent twice are refused. When the chosen order's open amount changed since
the review was shown (the order was paid meanwhile), *Count it* is refused once and the review shows the new numbers,
also when the kind of review stays the same or the money now fits exactly. A recheck that finds the binding
adopts the movement by itself and closes the review.

## Telling the package

When a person's decision is committed, aFina fires one event for listeners in the same site, so the package that
reported the movement need not wait for its next sync. The name ends with the movement's source, and only listeners of
that source are called:

```php
app('events')->listen('afina.ExternalMoneyDecided.zoho', function (array $decided) { /* queue a look at the movement */ });
```

| Field | What it holds |
|---|---|
| `source`, `connection_id`, `environment`, `organization`, `kind`, `remote_id`, `allocation_id` | the identity the package reported; `organization` and `allocation_id` are `''` when it has none |
| `movement_id` | the uuid of aFina's row of the movement |
| `decision` | `adopt`, `same`, `decline`, `settled` (also *Keep it on the order*), `take_out` or `take_difference` (the movement stays adopted for its order) |
| `state` | the state after the decision: `adopted`, `declined`, `reversed` or `deallocated` |
| `commerce_source`, `order_local_type`, `order_local_id` | the order it counts for; `null` when it counts for none, also after `take_out` |
| `payment_id`, `ledger_kind` | the Finance payment and its ledger kind; `null` without one, also after `take_out` |
| `at` | when the event was fired, UTC |

The person and their reason stay in the ledger. Amounts are not in the event either.

The event is a hint, not the truth. It is not stored or repeated, and it is lost when the process stops right after the
commit. A listener reads the state with `ExternalMoneyLedger::find()`, and the package keeps its regular sync, so a lost
event delays the package but never breaks it. A listener does no slow work and sends no request to the service: it runs
in the manager's request, so it queues that. One that throws is skipped, and the decision stays.

- A refused decision and one that is rolled back fire nothing. A decision made inside a caller's transaction fires when
  that transaction commits.
- What the ledger decides by itself (an adoption, a match, a review closed by a recheck) fires nothing: the package
  has it in the result of its own call. When *Count it* is refused because aFina exported the payment itself, the
  movement closes as `own_export` without an event; the package sees that at its next read.
- Money [reported by a person](#reported-by-a-person) has the source `manual_evidence`, whatever service it names.

## Bindings

The binding of condition 3 is an [external reference](integration/accounting-erp.md#external-references) of the
invoice to the order, attached by the package that exported the order or found the invoice. Only a live binding
counts. The reference names the order with its id and either its local type (`order`) or that type prefixed with the
order's source (`scommerce.order`); its source is the order's or empty. A type prefixed with another source
(`shopify.order`) never binds an order of `scommerce`. When the service unlinks the invoice from the order, the package calls
`ExternalReferenceRepository::detach()`:

- a movement adopted before stays adopted; reported again it is unchanged. `detach()` does not look at it: the package
  calls `unbound()` for that, see [An unlinked invoice](#an-unlinked-invoice);
- a movement still in review is classified again on its next report, so one that lost its only binding becomes
  *unmatched*, with a new revision of the review;
- new money on that invoice goes to review as *unmatched*.

Attaching the invoice to the order again binds it again, in the same row. The ledger reads the binding with a shared
lock inside the transaction that adopts, so a detach running at the same time waits: it lands either before the
read, and the money goes to review, or after the adoption, which stays.

## An unlinked invoice

Money adopted through an invoice keeps counting for the order after the invoice is unlinked from it. When the service
unlinks an invoice, the package tells the ledger in the same transaction, just before `detach()`:

```php
DB::transaction(function () use ($ledger, $references, $invoice, $order, $binding) {
    $results = $ledger->unbound($invoice, $order, 'unlinked_in_service'); // ExternalIdentity, OrderIdentity
    $references->detach($binding, 'unlinked_in_service');
});
```

Keep this order: a report of money locks the order's money and then reads the reference, so `detach()` first could
deadlock with it. `$invoice` is the binding the package names in its `AdoptionTarget`; its role does not matter. The
reason has at most 64 characters and is kept with the events. When `detach()` answers that the binding is still live, the
next report of the movement sets it right.

When the invoice is linked to the order again, the package calls `bound()` the same way, just before `attach()`:

```php
DB::transaction(function () use ($ledger, $references, $invoice, $order, $binding) {
    $results = $ledger->bound($invoice, $order);
    $references->attach($binding);

    // A current read: an unlink may have committed while bound() waited for it.
    $live = array_filter($references->reverse($invoice, true), static fn ($r) => $r->local->localId === $order->localId);

    if ($live === []) {
        throw new RuntimeException('The invoice was unlinked meanwhile; try again.');
    }
});
```

It does at once what the next unchanged report of each movement would do. A package that does not report the money again
needs it: otherwise the review stays open and a credit stays off.

| Movement adopted for the order through this invoice | What happens | Result |
|---|---|---|
| payment whose review `EXTERNAL_MONEY_UNBOUND` is open | the review closes, or the question behind it opens | `ADOPTED` or `REVIEW` |
| money a person kept on the order | stays; a later unlink asks again | `ADOPTED`, or `REVIEW` while another question is open |
| credit or write-off `unbound()` took off | counts again with the amount shown last. What the order owes by now is not checked, as with a report: it was the order's before | `ADOPTED` |
| withdrawn by the service, before or after the unlink | nothing; a report brings it back | `UNCHANGED` |
| adopted through an invoice aFina does not know | nothing: only a report tells its invoice, or a person decides | `UNCHANGED` |
| done before | nothing | `UNCHANGED` |

Money a person took out or off is no longer the order's and is not looked at. `bound()` comes before `attach()` for the
same reason as `unbound()` before `detach()`, so it cannot see the binding and trusts the package: let an exception of
`attach()` roll both back. `unbound()`, `bound()` and reports of one order run one after the other, and in the ledger the
last of an unlink and a link to commit wins. Keep the check after `attach()`: on MySQL `attach()` may still see the binding
that an unlink ended while `bound()` waited, and then writes nothing. The money would count for an order without its
invoice, and no later report would take it off.

`bound()` moves no money. When the invoice is linked to another order instead, only a report counts it there.

`unbound()` looks at every movement of the invoice's connection that was adopted for that order through that invoice,
and answers one `AdoptionResult` for each:

| Movement | What happens | Result |
|---|---|---|
| payment | stays `adopted`, Finance is unchanged, the review `EXTERNAL_MONEY_UNBOUND` opens | `REVIEW` |
| credit or write-off | taken off the order (event `unbound`, state `deallocated`) | `CHANGED` |
| any kind, adopted through an invoice aFina does not know | may be of this invoice: it keeps counting and `EXTERNAL_MONEY_UNBOUND` opens | `REVIEW` |
| withdrawn by the service before | only remembered, for its return | `CHANGED` |
| done before | nothing, also after a person decided | `UNCHANGED` |

aFina keeps the invoice with each movement it adopts since migration `2027_01_14_000001`; for older ones it is unknown.
With an unknown invoice, a person is asked once about each invoice unlinked from the order. Invoices unlinked before the
review is decided wait their turn: the review names the oldest one first, and keeping the money opens the next as a new
revision. Money a person counted for an
order that was not bound to its invoice is not looked at: they chose the order without it.

A person closes the review with one of these decisions:

| Decision | When it is offered | What it does |
|---|---|---|
| *Take it out of Finance* (`take_out`) | a payment that is a capture of the movement's source, while Finance still holds some of it | refunds it as under [Later changes](#later-changes), with the reason `external_money_unbound` |
| *Take it off the order* (`take_out`) | a credit or write-off | it stops counting for the order; Finance has nothing of it |
| *Keep it on the order* (`settled`) | always | decides the invoice shown, then closes the review or asks about the next one; the money keeps counting |

`take_out` needs the `afina_capture` permission and a confirmation, and ends the questions about every invoice. When the
amount or day changed too, that question waits behind these and opens after the last *Keep it on the order*.

What the next reports do:

- While the invoice stays unlinked, a report changes nothing about it: what was taken off stays off, and a kept payment
  is not asked about again. Another amount or day is recorded as usual.
- Once the invoice is bound to the order again without `bound()`, the next `observe()` of the movement closes the review, or counts the
  credit or write-off again, once.
- Once it is bound to another order, a credit or write-off, and anything a person took off, is classified as new money
  for that order. A payment still on the first order waits for the person: take it out there first.
- A payment the service withdraws opens the review of the withdrawal instead. When it returns while the invoice is
  still unlinked, `EXTERNAL_MONEY_UNBOUND` opens again.

For package authors: check `method_exists(ExternalMoneyLedger::class, 'unbound')` and `tracksBindings()`, which is false
until the migration ran; `unbound()` and `bound()` throw a `FinanceException` then, so that no money is left behind
unseen. They also throw when the environment of the invoice is not the order's, and answer an empty list without the
ledger's table.

## Later changes

The service can change money after it was adopted. A package reports a removed or voided record, or an allocation taken
off the invoice, with `ExternalMoneyLedger::withdraw()` as `reversed` or `deallocated`, and a changed amount or day by
reporting the movement again. Call it only on what the service said about this movement, never on a timeout or a page that came
back short.

Each change is an event linked to the one before it, with the amount and day after it and what it changes for the
order:

- A **credit or write-off** stops counting when it is withdrawn, counts again when it is applied again, and follows a
  new amount.
- An adopted **payment** is not rewritten by the report itself: Finance keeps the capture. A reversal, a deallocation or
  another amount opens `EXTERNAL_MONEY_CASH_REVERSED`, `EXTERNAL_MONEY_CASH_DEALLOCATED` or
  `EXTERNAL_MONEY_CASH_CHANGED`. A payment that comes back on its invoice counts again; back at another amount than
  Finance captured, it opens `EXTERNAL_MONEY_CASH_CHANGED`.
- **Another day** of an adopted payment opens `EXTERNAL_MONEY_CASH_REDATED`, see [Another day](#another-day). A new day
  of a credit or write-off is only recorded (event `redated`).

A person closes such a review with one of these decisions:

| Decision | When it is offered | What it does |
|---|---|---|
| *Take it out of Finance* (`take_out`) | `EXTERNAL_MONEY_CASH_REVERSED` and `_DEALLOCATED`, when the payment is a capture of the movement's source and Finance still holds some of it | refunds what Finance still holds of the capture (at most what was adopted) through [`InternalPayments::refund()`](finance.md#refunds-of-internal-payments), once |
| *Take out the difference* (`take_difference`) | `EXTERNAL_MONEY_CASH_CHANGED` of a lowered payment, when it is a capture of the movement's source and Finance holds more of it than the service shows; for a person only | refunds what Finance holds above the amount shown now, once; the payment stays on the order at that amount, see [The difference of a lowered payment](#the-difference-of-a-lowered-payment) |
| *Settled by the accountant* (`settled`) | every `EXTERNAL_MONEY_CASH_*` review | closes the review; Finance keeps the payment as recorded |

*Take it out of Finance* needs the `afina_capture` permission and a confirmation; the reason is optional and stays with
the movement's events (event `taken_out`), as do the actor and the time. The refund is one `PaymentRefunded` with the
source as provider, no connection, the capture as parent and the reason `external_money_reversed` or
`external_money_deallocated`, so the sCommerce ledger and connectors map it like a gateway refund. Afterwards
`cashMinor` no longer has the money and `cashWithdrawnMinor` no longer counts it, so `openMinor` is what the order still
owes. The movement then counts for no order: a second withdrawal opens nothing, a decision on the old review is refused,
and when the service applies the money to an invoice again, it is classified as new money with a capture of its own.
The refunded capture is never counted again. A payment linked to a receipt of the shop (*Same as the recorded payment*)
is not offered for take-out: record the return in the shop, see
[Refunds of shop payments](scommerce-adapter.md#refunds-of-shop-payments).

aFina asks for no correcting document of a refund the ledger made: it only follows money the service took away and does not
tell that a supply was cancelled or its price lowered. If one was, record the correction of the document as usual. The event names its refund (`refund_uuid`), and `Documents\Corrections\MirroredRefunds::follows($event)` tells a package
that a `PaymentRefunded` is such a one, so it issues no credit note for it (check `class_exists()`; false until migration
`2027_02_07_000001` ran). It also works when a minimisation policy hides `refund_id` from the package; `has($refundId)`
asks by the id of the refund. The reason of a refund does not tell it: anyone
who records a refund can write the same. See the note in [Corrections](legal-documents.md#corrections).

Two people deciding the same review at once wait for each other on the order's money; the second decision is refused
because the review has closed or changed.

### The difference of a lowered payment

*Take out the difference* changes only the books of aFina, never anything at a payment provider or in the accounting service.

- The amount is what Finance still holds of the payment (at most what counts for the order) less what the service shows
  now. A refund Finance has already counts against it, so the same lowering is never taken twice.
- The person confirms the exact amount (input `amount`). It is computed again under the locks; when a refund or a new
  report changed it meanwhile, the decision is refused and nothing is written.
- It needs the `afina_capture` permission. An agent sees the question and can neither decide nor propose it.
- The refund has the reason `external_money_changed` and the time of the decision; the event is `lowered`. The payment
  then counts with the lower amount, and a later change is compared with that: another lowering asks again.
- Only the amount is decided. When the day changed too, `EXTERNAL_MONEY_CASH_REDATED` opens next.
- A lowering *Settled by the accountant* before is part of the next difference, as Finance still holds that money: check the
  amount before you confirm it.
- A payment the service raised is not offered it: that is only settled.
- It is offered once migration `2027_02_07_000001` ran.

### Another day

The day matters for tax periods, so aFina watches it as it watches the amount. The movement keeps the day it was adopted
with and the day the service showed last. The day is taken in the time zone the package names for the service,
else at the website (the EVO setting *Site timezone*), when the
movement is recorded, and stays, see [the policy](#days-and-time-zones); another
hour of the same day is no change. When they differ, the payment stays adopted, `EXTERNAL_MONEY_CASH_REDATED` opens and
names both days. Nothing moves the day in Finance and no event of Finance is sent; the only decision is *Settled by the accountant*.

- Amount and day changed: `EXTERNAL_MONEY_CASH_CHANGED` opens, and its details name both days. Settling it settles both.
  When only the amount goes back, the day is asked about on its own.
- The day back at the adopted one closes the review by itself. The same changed day again changes nothing.
- A settled day stays quiet while the service shows it; yet another day asks again. Settling a reversal or a
  deallocation does not settle the day.
- A movement without a day opens nothing: the first day reported for it is taken as the adopted one, without an
  event, and a report without a day says nothing about it.
- Money that still waits for its order follows the day the service shows, so it is adopted with the latest one. Another
  day, the first one too, makes the open review a new one: a decision made on the page shown before is refused.

For package authors: aFina does this when the constant `ExternalMoneyLedger::CASH_REDATED` is defined
(`defined(ExternalMoneyLedger::class . '::CASH_REDATED')`); a package then needs no check of the day of its own. Report
the same day for as long as the service shows the same day: a day derived from the current time looks like a change on
every new day.

#### Days and time zones

The accounting date of outside money is fixed once:

1. Four facts are kept apart: the time the service told, or that it told only a day; the time zone kept when the
   movement was recorded: the one [the service works in](provider-time-zones.md) where the package names it (`dayZone`), else the website's; the day it is counted with; and the day the service shows now.
2. The day is set once, when the money is counted. No setting, upgrade or time zone change moves it. A person who settles a
   review adds another day beside it and does not replace it.
3. A reported day is compared with it as it is, in no time zone.
4. A reported time becomes a day in the time zone kept with the movement, never in the website's of today. Movements
   recorded before migration `2027_01_15_000001` have none and use UTC. One recorded without a day by aFina 0.1.87 or older
   takes the website's time zone with its first day.
5. The very time the service told before is never a change.
6. Any other difference opens the review; nothing is close enough.
7. A new time zone of the website applies only to movements recorded after it.
8. The payment in Finance keeps the time zone of its movement (`afina_transactions.day_zone`), so both name the same day;
   for a movement without one, the website's present zone, marked `assumed`. West of UTC such a payment can show the day
   before its movement; no accounting date changes.
9. The review of money that waits to be counted shows the day it would be counted with now (`day_to_count`): of a payment,
   the day the payment in Finance gets. Without a day of the service there is none to show; the payment then gets the
   time of the decision.

Money that still waits for its order is not counted yet: it follows the day the service shows, in the zone it was recorded
in, until it is.

What this means for a package:

- **A service that tells only a day**: report it as `ExternalMovement(occurredOn: '2027-01-31')` and leave `occurredAt`
  null. The day is compared as it is, in no time zone. Finance records the payment at `SiteDay::at()` of that day in
  the time zone kept with the movement, so both name the same day.
- **A service that tells the time**: report `occurredAt` (UTC). Its day is the one in the time zone kept with the
  movement: the one named as `dayZone`, else the website's when it was recorded.
- `Elcreator\aFina\Support\SiteDay` has the website's days for a package: `zone()`, `today()`, `of($time)`,
  `hasBegun($day, $zone)` and `at($day, $zone)`; the last two take the website's zone when none is given. It gives a time on that day at the website, never ahead of now once the day has
  begun there: midnight UTC where that fits, else the first moment of the day at the website. Hold back a payment dated
  on a day that has not begun: Finance refuses a time more than five minutes ahead. After the website moved east, a movement
  recorded before is refused until the day begins in the zone kept with it; report it again then. Check `class_exists(SiteDay::class)` for an older aFina,
  which has no `occurredOn` either.
- **Whose time it is**: of a service that tells only a day, the time kept is one aFina made. The columns `occurred_from` and
  `reported_from` of `afina_finance_external_money`, and `occurred_from` of its events, say so (migration
  `2027_01_17_000003`): `time` (`ExternalMoneyLedger::FROM_TIME`), the service told it; `day` (`FROM_DAY`), aFina made it, so
  use only the day; NULL, there is no time or it is not known, as for all times from before the migration.
  `settled_occurred_at` is a copy of the time shown last.
- A package that turns a day into a time itself, such as noon in the organization's time zone, may name the next or the
  previous day on a website many hours away, and another made-up time for the same day can be one question to the
  accountant. Report the day instead.
- Accounting dates of [periods](accounting-periods.md) have a time zone of their own and do not follow the website.

## What an order has received

`ExternalMoneyLedger::position()` gives a `MoneyPosition` of an order in one currency, with each part apart:

- `cashMinor`: captured less refunded by every Finance payment of the order, adopted ones included, those of `discountMinor` left out;
- `pendingMinor`: payments submitted and not captured yet, `null` when unknown;
- `cashWithdrawnMinor`: adopted payments the service reversed or took off the invoice since, less what Finance has
  refunded of them (a refund already left `cashMinor`);
- `creditMinor` and `writeOffMinor`: what the service applied;
- `discountMinor`: captured less refunded by the payments with the role `discount` (a promotional voucher, see
  [Treatment](payment-events.md#treatment)), also when a person decided that later. It is not money of the order: it
  lowers what the order owes. A payment whose treatment nobody decided yet counts as `cashMinor`;
- `openMinor`: what the order still owes, `null` when its total is unknown.

Money received, discounts, credit applied and written off are never added into one paid figure.

## Origins

`ExternalOrigins` records where money that crosses between aFina and a service came from:

- An exporter calls `exporting()` before it sends a payment, then `exported()` with the service's id, or `failed()`
  when the service made nothing, each with the organization it sends to. A payment the service applies to several
  invoices names its parts, a list of `OriginAllocation` (order and amount each), instead of one order and amount:
  money of the service for any of those orders waits while the outcome is open, and `exported()` or `failed()` settles
  every part. A retry of a failed attempt replaces the list; a repeat while it is open changes nothing. A movement aFina exported is never adopted back,
  also when its webhook comes late, and one that may be an export with an open outcome waits. An export counts as its
  own only in its organization: another organization of the same connection may use the same ids.
- A payment adopted from a connection is recorded as coming from there. Before an exporter sends a captured payment, it
  asks `mayExport()` with its connection and the payment's id: a payment adopted from that connection is not sent back.
  `adoptedFrom()` names the connection.
- `remotesOf()` names the payments of the services a Finance payment stands for, as a list of `RemotePayment`
  (environment, connection, organization, kind, remote id, allocation): adopted as new money, linked by a person or by
  its reference, or reported with `adoptExisting()`. A receipt of the shop can stand for one in each of several
  connections, so check how many there are. A payment aFina exported itself gives an empty list; ask `exportedTo()`. After
  a take-out the origin is still named, with `allocationId` `null`: not known any more. Where a minimisation policy
  removes `payment_id` from an event, its `source_entity_id` is the same id.
- `crossed()` tells whether a payment went either way or may have: adopted from the connection, exported there, or
  exported with an open outcome. A failed export does not count. When the service refused a receipt because the invoice
  was paid already, the bank payment that paid it is therefore linked to the receipt or waits as
  `EXTERNAL_MONEY_RECORDED`, and is not held as an excess.
- Before the migration made the origins table, `exporting()`, `exported()` and an adoption by the ledger throw a
  `FinanceException`: without its origin, the service's copy of an export could be adopted as new money. A package calls
  `exporting()` before it sends, so nothing is sent. An export to several orders also needs the allocations table.
  `failed()` does nothing then, and the questions answer as if nothing crossed.

## What is not covered

- Each accounting package reads its own service and reports the movements; until it does, nothing is adopted. The
  packages for Zoho Books and Fakturoid report them; Dolibarr and efaktura.sk do not yet.
- The correcting document of a credit note is recorded with the [corrections](legal-documents.md#corrections); here only
  its effect on what the order owes is counted.
- A payment that was raised or whose day changed (`EXTERNAL_MONEY_CASH_CHANGED`, `EXTERNAL_MONEY_CASH_REDATED`) is not
  corrected in Finance: a person settles it. Of a lowered one a person can take out the difference.
- A payment linked to a receipt of the shop that the service reversed is only settled here; a return is recorded in the
  shop ([Refunds of shop payments](scommerce-adapter.md#refunds-of-shop-payments)).
- Money a person reports from a service without an aFina connection always waits for a person once more: nothing
  binds the order there.
