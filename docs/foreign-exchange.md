# Foreign exchange

An invoice in USD can have four rates: the one it was booked with, the one its VAT was reported with, the one on the
day the customer paid and the one the payment provider paid out with. Packages record each of them in aFina with
`Fx\FxRegistry`, so the value of every event, the realized difference, the fee and the rounding can be told apart
later. See [Recording exchange rates](integration/accounting-erp.md#recording-exchange-rates) for the calls.

aFina fetches no rates and applies no country's rule about which rate is right: the package that knows the rule or
the source reports the rate, or an operator approves one.

- **An entry is one event for one purpose.** `document` (its accounting value), `tax` (VAT in the reporting currency),
  `payment`, `settlement` (a provider's conversion or payout) and `correction`. It is found again by provider,
  connection, environment, purpose and the package's own event key, so a retry changes nothing. It keeps the original
  amount, the value as booked, the rate, its source and date, fees, rounding and the net amount, all in minor units or
  decimal strings. What the source did not say is unknown, never zero.
- **A rate is kept as quoted.** `Fx\ExchangeRate` says how many units of `quote` the given units of `base` cost: "1 EUR
  = 1.1111 USD" and "100 JPY = 15.23 CZK" are stored like that, and both directions are calculated from the one
  quotation, exactly and rounded once. No inverse is ever rounded and stored. Minor units follow the currency (JPY 0,
  EUR 2, KWD 3).
- **A wrong direction is refused** when the booked value fits the inverse of the rate and not the rate. Near parity
  both fit, so nothing can be told there.
- **The realized difference** is the value of a payment or settlement against the value of what it settles: USD 100
  booked at EUR 90 and settled at EUR 92 is a gain of EUR 2, whatever the fee was. A partial settlement releases its share of
  the booked value, cut from the running total, so the shares add up to the whole to the cent. Money paid out turns the sign.
  A refund or chargeback that settles the invoice itself takes its share back, so a payment after it settles anew.
  A refund may become known before its payment. For a credit note, money out settles and money in takes back.
- **One party posts it.** An entry says whether the accounting system calculates and posts the difference itself
  (`erp`) or the connector does (`connector`). For `erp`, and while nobody said, aFina gives the inputs and never an
  amount to post.
- **A correction keeps the historic rate.** A credit note without a rate of its own takes the one of the entry it
  corrects; another rate goes to review.

## Nothing is overwritten

Each report that says something new is a new revision. What it leaves out stays known, an operator's rate included,
and a rate once required stays required. One that contradicts a recorded amount, rate, fee or net waits as a proposal:
the recorded revision stays in effect until an operator decides or a later report takes the change back; a report that
only adds to the proposal does not. A report older than the newest one is history only, except that a rate it requires
is required from then on. The replaced, refused and late revisions stay in the history with who decided and
why.
Entries have no automatic deletion, and rolling the migration back leaves them.

## Reviews

Open questions appear in the **Reviews** tab, the daily digest and `afina.review.list` as the source *Exchange rates*
(`fx`). They close with a named decision only, never with Resolve or Dismiss.

| Code | Meaning | Decisions |
| --- | --- | --- |
| `FX_RATE_MISSING` | neither value nor rate is known, or a required rate is missing | enter the rate, or the accountant handles it |
| `FX_RATE_CHANGED` | a report contradicts the recorded one | accept the change, or keep what is recorded |
| `FX_VALUE_VARIANCE` | the value does not match its rate | explain it, or the accountant handles it |
| `FX_CORRECTION_RATE` | a correction uses another rate than what it corrects | the same |
| `FX_RATE_SUSPECT` | a settlement is valued more than `fx.max_drift_percent` away from what it settles | the same |
| `FX_OVERSETTLED` | more was settled than the original amount, or more paid back than was settled; also the part that brings such a total back | the same |
| `FX_SETTLED_CURRENCY` | what it settles was changed to another currency, so the part it covers is not known any more; a new report that says it closes the review | the accountant handles it |
| `FX_NET_VARIANCE` | value less fees (for money paid out, plus fees) is not the net amount, by any cent, or the fees are unknown | the same |
| `FX_DIFFERENCE_VARIANCE` | the reported difference is not the calculated one | the same |

An explanation holds as long as its numbers do: when they change, the review opens again. An entry handed to the
accountant stays with the accountant: a rate that arrives later is kept in the history, but no package posts the entry.
A decision also wakes the parked
deliveries of the orders the entry names. Reasons are kept, so write no customer names in them.

## Documents recorded before

The exchange rate of [legal documents](legal-documents.md) is unchanged: the same member, the same shape, the same
content hash. `ExchangeRate::ofDocument()` reads it. It means units of the tax currency per unit of the document
currency; which currency that is, only a document with its VAT in the tax currency says, so for others the caller has
to name it. Nothing is converted or copied automatically.
