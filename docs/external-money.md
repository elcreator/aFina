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
  owes in total (`dueMinor`, `null` when unknown) and the service's invoice the movement was applied to (`binding`).

- **Reference** (optional): the payer's or bank's reference the service shows, such as a statement line or a variable
  symbol. It recognises a payment a person recorded in the shop before (see [Recorded in the shop first](#recorded-in-the-shop-first)).

A payment's `source` is the package's internal payment source (`ProviderRegistry::registerInternalSource()`), so the
captured payment shows where it came from.

## Adopted once

aFina adopts a movement by itself only when all of this holds:

1. aFina did not export it there (see [Origins](#origins)), and no export to that connection for one of the candidate
   orders, in the same amount and currency, still has an unknown outcome.
2. Exactly one candidate is in the same environment, organization and currency.
3. aFina's references bind the invoice it was applied to to that order.
4. It is exactly what the order still owes: the total less the payments of the order in Finance (captured less
   refunded), the credits and write-offs adopted, and payments the customer submitted that are on their way. A
   package that lets customers pay in parts says `partialAllowed`, and then a smaller amount is adopted too.

A payment is then recorded with `InternalPayments` as one capture and one `PaymentCaptured`, inside the same
transaction and under the lock of the order's money. A credit or a write-off is recorded only here. Reported again, the
same movement is nothing; with another amount it is a correction (see [Later changes](#later-changes)).

## Recorded in the shop first

A cashier can record a transfer or cash in the shop, and the accountant can book the same money in the service later.
Before anything else is decided for a payment, also a part of what the order owes, aFina looks for the payments of the
order that captured that very amount (a refund since is a movement of its own) that a package recognises as recorded by a person (a receipt of the shop), which no
movement of the connection stands for yet and which never crossed to or from it:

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

## Bindings

The binding of condition 3 is an [external reference](integration/accounting-erp.md#external-references) of the
invoice to the order, attached by the package that exported the order or found the invoice. Only a live binding
counts. When the service unlinks the invoice from the order, the package calls
`ExternalReferenceRepository::detach()`:

- a movement adopted before stays adopted; reported again it is unchanged;
- a movement still in review is classified again on its next report, so one that lost its only binding becomes
  *unmatched*, with a new revision of the review;
- new money on that invoice goes to review as *unmatched*.

Attaching the invoice to the order again binds it again, in the same row. The ledger reads the binding with a shared
lock inside the transaction that adopts, so a detach running at the same time waits: it lands either before the
read, and the money goes to review, or after the adoption, which stays.

## Later changes

The service can change money after it was adopted. A package reports a removed or voided record, or an allocation taken
off the invoice, with `ExternalMoneyLedger::withdraw()` as `reversed` or `deallocated`, and a changed amount by reporting
the movement again. Call it only on what the service said about this movement, never on a timeout or a page that came
back short.

Each change is an event linked to the one before it, with the amount after it and what it changes for the order:

- A **credit or write-off** stops counting when it is withdrawn, counts again when it is applied again, and follows a
  new amount.
- An adopted **payment** is never rewritten here: Finance keeps the capture. A reversal, a deallocation or another
  amount opens `EXTERNAL_MONEY_CASH_REVERSED`, `EXTERNAL_MONEY_CASH_DEALLOCATED` or `EXTERNAL_MONEY_CASH_CHANGED`. The
  accountant records the refund or correction where it belongs and the decision *Settled by the accountant* closes it. A
  payment that comes back on its invoice counts again; back at another amount than Finance captured, it opens
  `EXTERNAL_MONEY_CASH_CHANGED`.

## What an order has received

`ExternalMoneyLedger::position()` gives a `MoneyPosition` of an order in one currency, with each part apart:

- `cashMinor`: captured less refunded by every Finance payment of the order, adopted ones included;
- `pendingMinor`: payments submitted and not captured yet, `null` when unknown;
- `cashWithdrawnMinor`: adopted payments the service reversed or took off the invoice since, less what Finance has
  refunded of them (a refund already left `cashMinor`);
- `creditMinor` and `writeOffMinor`: what the service applied;
- `openMinor`: what the order still owes, `null` when its total is unknown.

Money received, credit applied and written off are never added into one paid figure.

## Origins

`ExternalOrigins` records where money that crosses between aFina and a service came from:

- An exporter calls `exporting()` before it sends a payment, then `exported()` with the service's id, or `failed()`
  when the service made nothing, each with the organization it sends to. A movement aFina exported is never adopted back,
  also when its webhook comes late, and one that may be an export with an open outcome waits. An export counts as its
  own only in its organization: another organization of the same connection may use the same ids.
- A payment adopted from a connection is recorded as coming from there. Before an exporter sends a captured payment, it
  asks `mayExport()` with its connection and the payment's id: a payment adopted from that connection is not sent back.
  `adoptedFrom()` names the connection.

## What is not covered

- Each accounting package reads its own service and reports the movements; until it does, nothing is adopted. The
  packages for Zoho Books, Dolibarr, Fakturoid and efaktura.sk do not call it yet.
- The correcting document of a credit note is recorded with the [corrections](legal-documents.md#corrections); here only
  its effect on what the order owes is counted.
- A reversed or changed payment is not taken out of Finance: an internal payment source has no refund fact yet. The
  position shows it as withdrawn, and a person settles it.
- The manager has no form yet to report a movement with evidence for a service no package reads; a package or a tool
  calls `observe()` with the evidence basis.
