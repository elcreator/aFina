# The time zone a service works in

Many services tell a bare day (`2027-01-01`) or a time without an offset: the day of a bank payment, a column of an export.
Such a day belongs to the place where the service works. A business in California may have its bank in Texas, and a
payment of 1 January at the bank is one of 1 January, also when it was still 31 December in California.

Three time zones can differ at once, and none is taken for another:

| Zone | Where it is set | What it is for |
| --- | --- | --- |
| The website's | *Site timezone* in the EVO settings, `SiteDay::zone()` | What customers see |
| The books' | [*Time zone of the business*](business-time-zone.md), `BusinessZone::current()`; an [accounting period](accounting-periods.md) keeps its own | Days a package takes for the books |
| The service's | The field `time_zone` of its connection | The days the service tells |

## The field of the connection

Add it when the service tells days or times without a zone and the package uses them. Leave it out when the service always
sends an offset, `Z` or a Unix time, or tells its time zone by its API. `Elcreator\aFina\Connections\ProviderZone` has the field for each kind of
declaration:

```php
publicSettings: [/* ... */ ProviderZone::connectorSetting()],     // ConnectorManifest
configSchema: [/* ... */ ProviderZone::providerSetting()],        // ProviderManifest
new ConnectionSchema('bank', 'bank', ['live'], [ProviderZone::field()]); // ConnectionSource

$zone = ProviderZone::of($connection->config()); // America/Chicago, or null while it is not set
```

- The owner chooses an IANA name from a list. It is not required and has no default; an offset such as `-06:00` is refused.
  Each function takes a help text of your own, such as where the service shows its time zone.
- While it is not set, the setup check `time_zone` says so. Do not put the website's zone or a guess in its place without
  telling: go on as before the field existed.
- The check asks only about the field declared here. A field of your own under the key `time_zone`, with a label and a check of
  its own, stays as it is. aDolibarr has one.
- One connection with accounts in several time zones needs a zone per account. Keep those in settings of your own.

## Using it

- **Money from outside**: pass it as `ExternalMovement(occurredOn: '2027-01-01', dayZone: $zone)`. A new movement and its payment
  keep it. One recorded before keeps the zone it has, and no day of it changes. See [Days and time zones](external-money.md#days-and-time-zones).
- **A day that has not begun**: `SiteDay::hasBegun($day, $zone)` and `SiteDay::at($day, $zone)`, both with the zone you
  report. With the website's zone in one of them a payment could be held back, or refused as ahead of now.
- **A capture of your own**: `InternalCapture(dayZone: $zone)`.
- **Settlements**: a review names the day its period starts. When the reading named no zone, it is told in the zone of the
  connection, see [Settlements](settlements.md#the-source).
- An older aFina does not know these: check `class_exists(ProviderZone::class)` and pass `dayZone` to `ExternalMovement` only when
  `property_exists(ExternalMovement::class, 'dayZone')`.

## Which services tell bare days

Read from the code of the packages on 2026-12-28.

| Package | Bare day or time that is used | Evidence | Zone |
| --- | --- | --- | --- |
| aFinaStripe | No | Unix times (`created`, `available_on`, `arrival_date`) in `StripeProvider`, `Settlement/StripeMovement`, `StripeSettlementSource`; settlement days are UTC days by its command | Not needed |
| aFinaPayPal | No | `PayPalWebhookEvents::time()` and `PayPalProvider` take only times with `Z` or an offset | Not needed |
| aFinaKofi | Webhooks no; the CSV export yes | `timestamp` ends in `Z` (`tests/Fixtures/*.json`); `Payments/PaymentFactHandler::occurredAt()` would read one without an offset in the server's zone. `Reconciliation/ExportReader` reads a time without an offset as UTC, also from a column named `DateTime` or `Date` that does not say so; the column in the fixture is `DateTime (UTC)` | UTC assumed. The field is worth adding only if a real export has a column without `(UTC)` |
| aFinaBuymeacoffee | No | Unix times in `tests/Fixtures/donation-created.json`. `Payments/PaymentFactHandler::occurredAt()` would read a text without an offset in the server's zone; none is known | Not needed |
| aFinaFakturoid | Yes | `paid_on` of a payment, `Advances/CaptureRecorder` | Its setting `fakturoid.timezone` (default Europe/Prague); movements keep the website's zone so far |
| aFinaEfaktura | Yes, dates of documents only | `issue_date`, `delivery_date` and `due_date` in `Invoice/IssuedInvoice`; payments are listed only to find the package's own again. Times of webhooks need an offset (`Inbound/ProviderTime`). `created_at` is read with `strtotime()`, in the server's zone if it had no offset: whether it has one is `unverified` | Its setting `timezone` (default Europe/Bratislava) |
| aZoho | Yes | `date` of a payment, `Payments/PaymentImporter` | Told by the API (`organization.time_zone`), so no field; movements keep the website's zone so far |
| aDolibarr | Yes | Days of orders, payments and credit notes, `Support/DolibarrDay` | Its own field `time_zone` and check; movements keep the website's zone so far |
| aSync | No | It moves aFina's events, whose times are UTC. HTTP dates in `Transport/ServiceClient` and `HostedEventTransport`, and `expires` of a key in `Agent/ServiceKeys`, are technical times | Not needed |
| Exchange rates in aFina | A day, but no moment | `Fx/ExchangeRate::$date` is the day the source gives the rate for. aFina downloads no rates | Not needed: the day is stored and compared as it is |
| Money reported by a person in aFina | Yes | `occurredOn` in `Finance/External/ManualEvidence` | The website's zone so far |
