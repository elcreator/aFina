# Provider settlements

A shop sells for €120 and the bank gets €116.22, often together with the money of other sales and weeks later. The payment
provider keeps the account in between: fees, refunds, chargebacks, reserves and conversions move its balance, and a payout
empties it. aFina records these movements and checks, per balance and currency:

    opening balance + movements = closing balance

There is no tolerance. A cent nobody explains is shown for review.

It is optional. A payment package registers a `SettlementSource`; without one everything works as before. aFina has no
source of its own yet, see [What is not covered](#what-is-not-covered).

aFina only reads here. No movement becomes a payment, a sale or an event: a payout is money that was sold already.

## Movements

A `SettlementEntry` is one movement of one balance, found again by provider, connection, environment, account and the
provider's id.

- **Amounts** are `Money` in minor units, signed: into the balance is positive, out of it negative. `amount` is gross,
  `net` is by how much the balance moved, when the provider says so.
- **Fees** are a list of `PaymentFee`, as for payments. `[]` says that there are none. A fee nobody told is
  `Unavailable`, and no total is made of it. A fee given back has the direction `returned`. A fee that is a movement by
  itself has the kind `fee`.
- **Dates.** `postedAt` is the moment the balance moved and says which period it belongs to. `date` is the calendar day of
  the event and `availableOn` the day the money can be paid out.
- **Kinds**: `charge`, `refund`, `charge_failure`, `refund_reversal`, `dispute`, `dispute_reversal`, `fee`, `reserve_hold`,
  `reserve_release`, `conversion`, `payout`, `payout_reversal`, `topup`, `adjustment`, `other`. `providerType` keeps the
  provider's own code. What has no kind is `other`: it counts, and the accountant says what it is.
- **A failed charge** (`charge_failure`) is a charge that failed after it was booked, such as a bank debit returned
  unpaid. It is negative and names the charge with `reverses`. It adds up by itself in the statement, as money that
  left the balance, and is no refund to a customer.
- **Payout.** An id says which payout carried the movement, `null` that none did yet, `Unavailable` that the provider does
  not tell. A payout is checked against its movements only when it is `itemized`, so that all of them are reported.
- **Transfers.** Both sides of a conversion have one `transfer` key and their own currency, and each currency adds up by
  itself. The same goes for a reserve that is a balance of its own; give it a `balance` code. When the provider shows
  one balance only, its holds and releases are movements without a key.
- **Reversals** name what they take back with `reverses`, in whatever order both arrive.
- **References** are ids such as `charge`, `refund` or `dispute`. No names, addresses or texts of customers.

For the value of a conversion in the books, record it with `Fx\FxRegistry` too, with the movement's id as its event key;
see [Foreign exchange](foreign-exchange.md). Here `original` and `rate` are kept as the provider quoted them and not
compared. A `rate` may come without `original` when the provider tells the rate only; one side of its pair is then the
currency of the balance. A rate is always a pair: when the provider gives a number and does not say which currency it
converted from, leave `rate` out and give the number as `conversionNumber`. The other currency is never guessed.

`conversionNumber` is a `ConversionNumber`: the number as a decimal string, exactly as the provider wrote it, and whether it
applies to `MINOR_UNITS` or `MAJOR_UNITS`, or `null` when that is not known. Zero, negative and malformed numbers are refused.

- It may stand alone or beside `original` and `rate`. It is evidence only: nothing is calculated or compared with it.
- A later report that knows the currency adds the `rate` as something new, not as a correction, and the number stays.
- Another number alone is recorded as a new revision and asks nobody. A new amount, fee, net or rate that contradicts the old
  one drops the old number too.
- A review that names such a movement shows the number as *number given by the provider, currency not named*, never as a rate.
- A movement without it has the same content and hash as before the field existed.

```php
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Settlement\SettlementEntry;

$entry = new SettlementEntry(
    sourceId: 'txn_1',
    kind: SettlementEntry::CHARGE,
    amount: new Money(12000, 'EUR'),
    postedAt: '2027-01-05T12:00:00.000Z',
    fees: [new PaymentFee(new Money(378, 'EUR'))],
    net: new Money(11622, 'EUR'),
    payout: 'po_1',
    references: ['charge' => 'ch_1'],
);
```

## The source

```php
use Elcreator\aFina\Settlement\SettlementSources;

$this->app->afterResolving(SettlementSources::class, static fn (SettlementSources $sources) => $sources->get('example') === null
    && $sources->add(new ExampleSettlementSource()));
```

`movements(SettlementRequest $request)` answers with a `SettlementPage`: the movements, `asOf`, the cursor of the next page
and, on any page, a `SettlementBalance` per balance and currency. The package uses its own connection and credentials.

- Report every movement posted in the period, whatever its kind. One of another period may be reported too, such as one a
  payout carried.
- `asOf` is up to when the provider's data was complete. A reading from before the end of the period is partial.
- Set `complete: false` when a row or an amount cannot be read. None of the page's movements is recorded then, not even
  the readable ones: they are when the page is read again complete. Throw when the provider cannot be asked.
- An incomplete page may say why with `reason`, one of `SettlementPage::REASONS`: `permission_missing`,
  `report_not_ready`, `unreadable_movement` or `other`, and a short `note`. Secrets in the note are masked and it is cut
  to 200 bytes, but it is shown to the operator as it is: no names, addresses or other data of customers. Keep it the
  same for the same cause, since a new reason or note is a new question in the review.
- A balance the provider does not tell is `Unavailable`. Do not calculate it from the movements: it would always fit.

```php
use Elcreator\aFina\Settlement\SettlementImporter;
use Elcreator\aFina\Settlement\SettlementScope;

$statement = $this->app->make(SettlementImporter::class)->import(
    new SettlementScope('example', 'live', $connectionId, $merchantId), '2027-01-01T00:00:00.000Z', '2027-02-01T00:00:00.000Z');

$statement->line('EUR')?->state; // balanced, difference or unknown
```

Run it from a task of the package, outside a database transaction. Choose periods that follow each other, such as days or
months in the time zone of the provider's statement, and read each one again for a while. Every distinct period is a statement with its own
reviews, so a window that moves every day makes many.

A review names the day its period starts. Where that day is not the UTC one, pass the start as a `DateTime` in the named
zone it is a day of, such as `new DateTimeImmutable('2027-01-01 00:00', new DateTimeZone('America/Chicago'))`. The zone is
kept with the period. Without one, the title takes the [time zone of the connection](provider-time-zones.md) where it is set, also for a
start at midnight UTC and for periods read before it was; the period and its movements do not change. Else a start at midnight UTC
is a UTC day, and any other is told in the website's zone of the first reading.

## Resuming a reading

Each stored page records the cursor to go on from: the next page's, or its own when it was incomplete. With
`import(..., resume: true)` a reading carries on the newest one of the period when that one stopped before its last
page: the source threw, a page was incomplete, or the process was killed. It asks the source from that cursor, and
takes over the pages, movements, balances and `asOf` of the complete pages read before, so a complete resumed reading
counts every page once and lacks none of the earlier movements. An incomplete page counts for nothing: what it listed or
told is taken from it when it is read again, so a movement it no longer lists then is not counted. The stopped reading stays recorded as it was. A period whose newest reading is
complete, went round in circles or stopped before its first page is read from the start, as without `resume`.

`maxPages` counts the pages of one call, and a reading it stopped can be resumed, so a long period can be read in
parts. The cursors of its complete pages go on with it, so a page that leads back to one read by an earlier call ends
it as `endless`, and the next resume reads the period from the start. A killed reading cannot be told from one still running: resuming
one that still runs reads the rest of the period twice, which changes nothing recorded. Before the migration
`2027_01_12_000001_add_afina_settlement_import_resume` a reading is never resumed and keeps no reason.

## Reading again

- The same movement again changes nothing, in a repeated page as in another period.
- What was unknown and is told now is added. What a report leaves out stays known.
- A report that contradicts what is recorded takes effect at once, since the provider keeps its own balance. The old values
  stay in the history and a person is told. Amount, fees and net go together: a new amount never keeps the old fee.
- A report older than the newest one is kept as evidence only.
- A movement that a newer complete reading lacks is not deleted. It counts until a person says that the provider took it
  back.
- Each reading is recorded with its balances. The newest complete one applies, and a partial one after it does not undo it.
- The statement's `problem` says why the newest reading is partial, and `reason` and `note` what the source said of the
  page that cut it short.

`SettlementQueries` reads statements, movements, payouts, reversals and the history. A statement is calculated from the
recorded movements every time.

## Reviews

Open questions are in the **Reviews** tab as *Settlements of payment providers* (`settlement`), one per balance and
currency of a period. They close by themselves once nothing is open, or by a decision.

| Code | Meaning | Decisions |
| --- | --- | --- |
| `SETTLEMENT_PARTIAL` | no reading got the whole period; with the source's reason and note, when it gave one | the accountant handles it |
| `SETTLEMENT_BALANCE_UNKNOWN` | the opening or closing balance was not told | the same |
| `SETTLEMENT_MOVEMENT_UNKNOWN` | neither fees nor net of a movement are known | the same |
| `SETTLEMENT_DIFFERENCE` | the closing balance is not what the movements make | explain it, or the accountant handles it |
| `SETTLEMENT_OPENING_GAP` | the period does not begin where the one before ended | the same |
| `SETTLEMENT_NET_VARIANCE` | gross less fees is not the net | the same |
| `SETTLEMENT_FEE_UNKNOWN` | the fees of a movement are not known, its net is | the accountant handles it |
| `SETTLEMENT_PAYOUT_VARIANCE` | an itemized payout is not what it carried | explain it, or the accountant handles it |
| `SETTLEMENT_TRANSFER_OPEN` | a conversion or move lacks a side, has more than two, or a move within one currency does not add up | the same |
| `SETTLEMENT_NOT_LISTED` | the newest complete reading lacks a movement an older reading had | the same, or the provider took it back |
| `SETTLEMENT_CORRECTED` | a movement was reported with other values | explain it, or the accountant handles it |

A decision changes no amount: an explained difference stays a difference in the statement. It holds as long as the numbers
do. Only *The provider took them back* makes movements count no more, until they are reported again; the other periods
of the account that this changes, such as the one of a payout, are checked at once. A reading that was killed
is reported with the next reading of the account.

## What the providers document

Read on 2026-12-20. The Stripe and PayPal packages read none of these reports yet. The PayPal package keeps the fee of a
capture or refund when PayPal tells it; the Stripe package keeps none.

**Stripe**

- A [balance transaction](https://docs.stripe.com/api/balance_transactions/object) has `amount`, `fee`, `fee_details` and
  `net` in minor units of the balance's currency, with `net` = `amount` - `fee`. `created`, `available_on`, `source`,
  `exchange_rate`, `type` and `reporting_category` fit `postedAt`, `availableOn`, `references`, `rate`, `kind` and
  `providerType`; `balance_type` fits `balance`. `exchange_rate` applies to minor units, so it has to be quoted anew for
  currencies with different decimals; as given it fits `conversionNumber` with `MINOR_UNITS`.
- The [type](https://docs.stripe.com/reports/balance-transaction-types) `adjustment` covers disputes, dispute reversals and
  failed refunds, so the [reporting category](https://docs.stripe.com/reports/reporting-categories) decides the kind.
  A reserve is a debit (`reserved_funds`) and a credit of the reserve balance (`reserve_hold`).
- The [list](https://docs.stripe.com/api/balance_transactions/list) names what a payout carried for automatic payouts only.
  `reconciliation_status` of a [payout](https://docs.stripe.com/api/payouts/object) says when: `completed` is
  `itemized: true`. For manual payouts Stripe [cannot tell](https://docs.stripe.com/payouts/reconciliation).
- Opening and closing balances are in the [balance summary report](https://docs.stripe.com/reports/balance), per currency
  and including pending and reserved funds. A day is complete there by noon of the next one.
- A [restricted key](https://docs.stripe.com/payouts/reconciliation) needs the permission `balance_read` for these lists on
  connected accounts. What it needs for the account itself and for the reports was not checked.

**PayPal**

- [Transaction search](https://developer.paypal.com/docs/api/transaction-search/v1/) lists up to 31 days per request. A
  transaction can take three hours to appear, so `last_refreshed_datetime` fits `asOf`.
- `transaction_id` is not unique there: one that moves the balance and one that does not can share it. Ask for
  balance-affecting records only.
- `fee_amount` has a value only when a fee was applied and processed. Whether a missing one means no fee is for the package to
  decide from the [event code](https://developer.paypal.com/docs/reports/reference/tcodes/); where it cannot, the fee is
  unknown.
- The event codes name conversions (T02xx), withdrawals (T04xx), chargebacks and their reversals (T12xx) and reserves
  (T2103, T2104). `paypal_reference_id` names the related transaction.
- The balances call tells the total, available and withheld balance at a moment, which can be up to three hours late too.
  The [settlement report](https://developer.paypal.com/docs/reports/sftp-reports/settlement-report/) has beginning and
  ending balances per currency, for merchants PayPal approved for it.
- The pages above name no list of what a withdrawal carried, so membership is `Unavailable`.
- The app needs the scope `https://uri.paypal.com/services/reporting/search/read`. Whether the apps shops use today have it
  was not checked.

## What is not covered

- No package reports settlements yet, and no real account was read. The tests use a made-up report.
- Nothing reads periods on a schedule, and the manager shows the reviews but no statement.
- A movement is not linked to the payment or refund aFina recorded. It only keeps the provider's ids of them.
- A payout is not matched with the deposit at the bank or in the accounting system.
- A conversion is not compared with its rate, and the amounts of a movement and its reversal are not compared.
- Nothing is posted to any books, and which account a fee or a reserve belongs to is for the accountant.
- Records have no automatic deletion, and rolling the migration back leaves them. They hold ids and amounts only, and erasing a
  customer leaves them as they are.
