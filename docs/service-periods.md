# Service periods

An annual plan paid in October is supplied until the next September. The invoice, the payment and the service then
have dates of their own, and the books may need all of them. `ServicePeriods\ServicePeriod` says for which time
something was sold and what part of the money is for it. See [Passing on service
periods](integration/accounting-erp.md#passing-on-service-periods) for the calls.

It is optional. Orders, documents and events without service periods keep their payload, fingerprint and content hash.

Three periods have similar names:

| Period | Meaning |
| --- | --- |
| service period | the interval in which a service is supplied, this page |
| billing period | what one invoice of a subscription covers; it can hold several service periods after a plan change |
| accounting period | a month or year of the ledger, open or locked ([Accounting periods](accounting-periods.md)) |

## What a period says

| Member | Meaning | Unknown |
| --- | --- | --- |
| `source`, `id` | who named the interval, and its id there; together its key, `subscriptions:8f14`. The same key in every order, document, event and repeat | never |
| `kind` | `service` (sold), `ended` (not supplied after all), `credit` (money given back) | `unknown` |
| `reason` | `first`, `renewal`, `upgrade`, `downgrade`, `cancellation`, `refund`, `correction`, `other` | `null` |
| `subscription_id`, `billing_period_id` | the ids of the source; `null` also when there is none | `null` |
| `original` | the key of the period this one changes | `null` |
| `start`, `end` | both an instant in UTC, or both a calendar day. The start belongs to the service. `open`: known to have no agreed end | `null` |
| `end_included` | whether the end itself belongs to the service; `false` for "until the next one begins" | `null` |
| `time_zone` | the zone in which the source counts the days | `null` |
| `line` | the line of the order or document it belongs to | `null` |
| `amount`, `amount_includes_tax` | the part of the line for this interval, and whether the added taxes are in it | `null` |
| `proration` | how the source got the amount: method (`none`, `second`, `day`, `month`, `other`), part and whole, full price, reference to the proof | `null` |

- **Unknown is said, never filled in.** A missing start is not the payment date, a missing end is not a year later.
  `unknowns()` names the missing facts. A list that is absent means that nobody told; an empty list means that there is
  no service period.
- **Dates stay as stated.** 23:30 UTC on 31 December remains that instant. `firstDay()` and `lastDay()` give the calendar
  day in the zone of the source, or in one the caller names, and `null` when that is not certain.
- **The dates of a document stay its own.** A service period fills in no supply, tax or posting date, and none of them
  fills in a service period.
- **Proration is evidence.** aFina stores the numbers of the source and does not recalculate them.

## Changes

A period that was sold is never shortened or rewritten. What happens later is an entry of its own that names the
`original`:

| Case | Entries |
| --- | --- |
| Upgrade in the middle of the period | `ended` for the rest of the original, with the amount credited for it, and a new `service` for the new plan |
| Early cancellation | `ended` from the day the service stops; the amount is zero when nothing is given back and `null` when nobody knows yet |
| Partial refund, the service goes on | `credit` with the amount; `start` and `end` only when the source says which part it is for |
| Wrong dates recorded | `ended` for the wrong one and a new `service`, both with the reason `correction` |

Amounts are signed from the view of the service: sold is not negative, ended and credited is not positive, whatever
signs a credit note prints.

Example with made-up amounts: a plan for 120.00 from 1 October 2026 to 30 September 2027, changed on 1 February 2027 to a plan
that costs 300.00 a year.

| Key | Kind | Service | Amount | Original |
| --- | --- | --- | --- | --- |
| `subscriptions:p1` | `service` | 1 October 2026 to 30 September 2027 | 120.00 | |
| `subscriptions:p1-up` | `ended` | 1 February to 30 September 2027 | -79.56 (242 of 365 days) | `subscriptions:p1` |
| `subscriptions:p2` | `service` | 1 February to 30 September 2027 | 198.90 (242 of 365 days) | `subscriptions:p1` |

## Where they are

- **Order line:** `OrderLine::$servicePeriods`, so also in the snapshot of every order event. sCommerce orders store
  them as `service_periods` of the line ([sCommerce adapter](scommerce-adapter.md)).
- **Document:** `LegalDocument::$servicePeriods`, as the document states them. They are frozen with the rest of its
  content. Document events do not repeat them; read the document.
- **Paid invoice of a subscription:** `SubscriptionInvoicePaid` has `service_periods` when the provider states the
  intervals of the invoice lines, credits of a plan change included. `period_start` and `period_end` stay the billing period.
- **Register:** `ServicePeriodRegistry` keeps every period and change once, with a shop or without one. This is what
  connectors and the export below read.

## The register

A package records its periods together with the order they were sold with. Without a shop the order is the record
of the paid period, `subscriptions:subscription_period:<id>`, which the payment is allocated to as well. The key of the
period is the same in both cases.

- The same report again changes nothing, so a repeated webhook makes no second period.
- A report that knows more fills in what was unknown. One that contradicts a known fact, or names another order, is
  refused with `ServicePeriodException` and nothing of it is stored.
- Changes may arrive before their original. `ServicePeriodQueries::history()` gives a period with all of them, and
  `remaining()` what was sold less what was ended and credited, or `null` when an amount is unknown.
- **One package writes the periods of a subscription**, under its own keys. The intervals in `SubscriptionInvoicePaid`
  have the keys of the provider: the subscriptions package turns them into its own, the `original` too, and keeps the
  id of the provider's line as the reference of the proration. With both in the register the service would be there twice.
- It publishes no event and wakes no parked delivery. Whoever records a change tells others about it.
- `live` and `test`, and the ids of different connections, are kept apart.
- It holds no names. Use opaque ids: do not put a user name or an email address in an id, a line or a reference.

Nothing is deleted automatically, and rolling the migration back leaves the records.

## Export for the accountant

```bash
php artisan afina:service-periods:export periods-2026.csv --from=2026-01-01 --to=2026-12-31
```

The file has one row per entry: key, kind, reason, original, subscription, order, the stated start and end with time
zone, first and last day, amount, proration and the numbers of the order's documents. The days select every service
that touches them, with the changes of those, also later ones. Entries with unknown dates or without an agreed end are
always in it, and an unknown fact is written as `unknown`. `--environment=test` exports the test orders. An
existing file is not replaced.

The documents are those linked to the same order. Their dates are in the [document register](legal-documents.md), those of the
payments in the ledger: the export mixes none of them with the service.

## What aFina does not decide

aFina spreads no amount over months, posts no deferred income and makes no recognition entry. Which dates the books need,
whether income is spread, by days or by months, and what a cancellation changes are questions for your accountant. Orders and
payments go on meanwhile. No law was read for this feature, and no rule of one is built in.

No connector is shown to pass service periods on yet, see [Accounting capabilities](accounting-capabilities.md). Until one
does, the export is the way to the accountant. It has what a package recorded and nothing else: an empty export
means that nothing was recorded, not that there is nothing to enter.
