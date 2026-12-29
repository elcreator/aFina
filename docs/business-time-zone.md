# The time zone of the business

A shop in the EU, its business in California, the bank in Texas: one moment can have three days. The setting *Time zone of the
business* names the time zone the books are kept in, for packages that take a day for the books from a moment.
[The time zone a service works in](provider-time-zones.md) explains the other two.

## The setting

- It is in **Setting history** in the aFina module, one for the site, not one per connection or environment. The owner chooses an
  IANA name from a list; an offset such as `-08:00` is refused. It is saved after a preview, can be planned for a day, and
  its versions are in the [setting history](settings-history.md) (`business_zone`, setting `time_zone`).
- Only a person changes it. An agent may preview a value and tell the owner; applying, planning and taking back are refused.
- Not set, the website's time zone counts, as before, and the form and the setup check `business_zone` say so. Set it also
  when it is the same: the check then passes, and a later change of the website's time zone
  does not move the days of packages that use the setting.
- No configuration file sets it.

aFina itself takes two days with it: the day of money received by hand, proposed, latest and kept with new entries, and whether a review
with a bare deadline day is overdue. Everything else is for packages that ask for it; which places use which zone is listed [below](#which-zone-each-day-is-taken-in).

## Taking a day with it

`Elcreator\aFina\Support\BusinessZone` is the way to read it:

```php
use Elcreator\aFina\Support\BusinessZone;

$books = BusinessZone::current();
$books->zone;          // America/Los_Angeles; the website's zone while it is not set
$books->isSet;         // false: say so where you show the zone
$books->dayOf($paid);  // 2026-12-31 for 2027-01-01 07:30 UTC
```

Ask **once per record** and keep the zone and the day with the record. The setting may change between two attempts, and what is
booked or sent keeps its day:

```php
// The first attempt decides. A retry reads the row and asks for nothing.
$row = DB::table('example_entries')->where('order_id', $id)->first();

if ($row === null) {
    $books = BusinessZone::current();
    DB::table('example_entries')->insertOrIgnore(['order_id' => $id, 'booked_on' => $books->dayOf($paid)] + EventTime::zone($books->zone));
    $row = DB::table('example_entries')->where('order_id', $id)->first(); // another worker may have been first
}

$service->book($id, $row->booked_on);
```

An entry of 31 December that failed on 1 January is sent again on 3 January as 31 December, also when the owner chose another time zone
on 2 January. A new entry of 3 January takes its day in the new one.

- A change applies to days taken afterwards. Nothing is converted, and no [accounting date](accounting-periods.md) changes.
- A day that a service or a person told is stored as that day. Do not take it again in this zone.
- The zone and the day a package kept go into no event payload and no hash of aFina.
- An older aFina does not have the class: check `class_exists(BusinessZone::class)` and use `SiteDay::zone()` without it.

## A connection with a zone of its own

Some services date the books in their own time zone: Zoho in that of the organization, Fakturoid in the one set for the package.
They keep it. Name it, so that the owner sees when it differs:

```php
$checks->describe('example_books', fn (Connection $connection): PackageSetup => new PackageSetup(
    booksZone: ProviderZone::of($connection->config()), // or a setting of your own; null says nothing
));
```

- The setup check `business_zone` then has a line for the connection. It needs attention when the days of the two zones can
  differ, and passes when they cannot: Europe/Prague and Europe/Bratislava have the same days. Without a time zone of the business
  there is nothing to compare.
- Name only a zone in which you take days **for the books**. The time zone of a bank may differ from that of the business and is
  no mistake, so aFina does not compare the field `time_zone` by itself.
- The check informs. aFina changes neither zone and holds back nothing.
- An older aFina refuses the argument: pass it only when `property_exists(PackageSetup::class, 'booksZone')`.

## Which zone each day is taken in

Read from the code on 2026-12-28; the packages at the commits named. "Website" is `site_timezone`.

### aFina

| Day | Where | Zone |
| --- | --- | --- |
| Day of money received by hand, proposed and default | `SCommerce/Payments/ManualReceipts::form()`, `record()` | Business, kept with the money |
| Day of money an operator accepts for an order marked as paid, and the latest day allowed | `SCommerce/Payments/ManualMoney` | Business when the person tells it, kept with the money; website where the shop only marked it as paid |
| Time of a payment the shop records | `SCommerce/Payments/SCommerceLedger` | Website |
| Day of a payment or refund evidenced by hand | `Finance/External/ManualEvidence`, `ExternalMoneyLedger` | Told by the person; its zone is the website's |
| Day of a payment from an accounting service or bank | `Finance/External/ExternalMoneyLedger` | The zone the package reports, else the website's; kept |
| Zone kept with payments, refunds and transactions | `Support/EventTime::zone()` | The source's when it names one, else the website's |
| First day of a settlement in a review | `Settlement/SettlementReviews` | The zone of the reading, else of the connection, else the one kept |
| Accounting dates, and the day a person enters for an adjustment | `Periods/AccountingDate`, `Periods/PeriodRegistry` | The zone the package gives the posting; that of the ledger when it has none |
| Dates of legal documents, their deadlines and how long they are kept | `Documents/DocumentDates`, `DocumentDeadline`, `DocumentRetention` | The zone the package gives |
| Days of a service period | `ServicePeriods/ServicePeriod` | The zone of the source, or the one the caller names |
| Zone kept with a settlement period whose reading named none | `Settlement/SettlementRequest::dayZone()` | UTC for a period from midnight UTC, else the website's |
| Whether a duty without a time zone is overdue | `Obligations/ObligationScope::today()` | Business |
| First day of a change of settings | `Settings/EffectiveDate` | Named by the person each time, never filled in |

Days that are not for the books: the last day of a request to an accountant, the days of advice, the latest approval day of a
settings profile and the overdue mark of a review are UTC days (`Advice/Questionnaires`, `Advice/AdviceNotes`,
`Profiles/SettingProfiles`, `Admin/Operations`), and guidance and capabilities are judged by the server's day.

### aDolibarr (after 0.1.14)

| Day | Where | Zone |
| --- | --- | --- |
| Order date sent | `Orders/OrderDays::keep()`, `Orders/OrderLineBuilder` | Business, kept with the order (`day_zone`) and sent again as it was |
| How that day is written for Dolibarr | `Support/DolibarrDay::timeFor()` | The connection's `time_zone`, so that Dolibarr shows the same day |
| Dates of invoices, payments and credit notes read back | `Support/DolibarrDay::told()`, `Invoices/MoneyReporter` | The connection's `time_zone`, kept with new payments in aFina; the website's while the field is empty |

### aZoho (`16cad64`)

| Day | Where | Zone |
| --- | --- | --- |
| Date and due date of an invoice | `Invoices/InvoiceBuilder::date()`, `compose()` | The organization's, told by Zoho; UTC while it is not known |
| Date of a payment sent | `Payments/PaymentExporter::date()` | The organization's |
| Date of a payment read | `Payments/PaymentImporter` | Told by Zoho; whether it has begun is asked at the website |
| Dates of credit notes in the document register | `Refunds/CreditNoteDocuments`, `CorrectionBackfill` | The organization's |

### aFinaFakturoid (after 0.1.27)

| Day | Where | Zone |
| --- | --- | --- |
| Issue date and date of supply | `Invoice/InvoiceBuilder::header()` | `fakturoid.timezone` (default Europe/Prague) |
| Date of a payment sent | `Payments/PaymentPoster::post()` | `fakturoid.timezone` |
| Issue date of a correction, day of a refund, day of a cancellation | `Refunds/Corrections::issue()`, `Refunds/Refund::day()`, `Refunds/Cancellations::ask()` | `fakturoid.timezone` |
| Deadlines of advances and corrections | `Advances/AdvanceDeadlines`, `Refunds/RefundDeadlines` | `fakturoid.timezone` |
| Payments read from the service | `Advances/CaptureRecorder` | The day told, in `fakturoid.timezone`, kept with new payments in aFina; a day counts as begun by the later of that zone and the website |

### aFinaEfaktura (`2e8c560`)

| Day | Where | Zone |
| --- | --- | --- |
| Issue date and date of delivery | `Invoice/InvoiceBuilder::header()` | `timezone` (default Europe/Bratislava) |
| Date of a payment sent | `Payments/PaymentPoster::post()` | `timezone` |
| Day of a refund on a credit note | `Refunds/CreditNoteIssuer::refundedOn()` | `timezone` |
| Deadlines, and from when Peppol is a duty | `Deadlines/DeadlineWatcher`, `Peppol/Eligibility` | `timezone` |
| Latest issue date of a credit note recorded by hand | `Refunds/RefundReviewActions::record()` | UTC |

### aVoucher (`16e6f2d`)

| Day | Where | Zone |
| --- | --- | --- |
| Day of a change of what is owed on gift cards | `Accounting/LiabilityLedger` | The website's local time; an expiry in the zone kept with the card |
| Day a gift card is issued, which decides its accounting treatment | `Accounting/Treatments::stampIssued()` | The website's local time |
| Last day of a card | `Codes/CodeExpiry` | Website, kept with the card (`day_zone`) |
