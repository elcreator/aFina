# sCommerce adapter

`Elcreator\aFina\SCommerce` is loaded only on PHP 8.4+ when sCommerce is installed (`cms.settings.aFina.scommerce.enabled`
can switch it off); otherwise no class of it is touched and the kernel boots as before. It reads orders as
`OrderSnapshot` (stable `line_key`, effective and base SKU, `Money` in minor units), plus minimal customer, guest and
SKU lookups for ERP connectors.

Packages that read orders resolve `Elcreator\aFina\Commerce\OrderProviderInterface` from the container, not
`SCommerceAdapter`. With sCommerce the kernel binds the interface to the adapter, unless another order source bound
it first; the kernel does not replace that binding. Without an order source the interface is not bound, and a package
reports its own "order source missing" error.

Changes reach the outbox as `OrderCreated` and `OrderUpdated`. The main source is the sCommerce domain events
(`order-events`: `sCommerce.OrderCreated`, `OrderUpdated`, `OrderStatusChanged`, `OrderPaymentStatusChanged`,
`OrderCancelled`, `OrderDeleted`, `PaymentRecorded`, `PaymentStatusChanged`). They are dispatched after commit,
once per operation, with the committed order. Fallbacks are the model events of `sOrder` and `sOrderPayment`, the
legacy `sCommerceAfterOrderSave` hook, and `OrderScanner` (query-builder and bulk writes), which
`php artisan afina:scommerce:scan` (`--limit`, default 200) runs every minute from the CMS scheduler. It finds a
change by `updated_at`, so a write that does not move `updated_at` is seen only on the order's next change.
Its first run publishes nothing: it starts at the orders that exist at that moment (see "Existing orders"). Every path re-reads or passes the order row to `OrderIngest`. A change has one mutation identity
(`scommerce:<environment>:order:<id>:<revision>`, the unique `afina_source_journal.mutation_key`), so an event is
published once however many paths see it. The scan cannot see intermediate transitions or hard deletions. Source
state and the journal live in kernel tables. Packages read the status changes in the journal through
`Commerce\OrderStatusHistoryInterface`: see [What an event did to the order status](integration/accounting-erp.md#what-an-event-did-to-the-order-status).

## Existing orders

Orders that were in the shop before aFina are not sent by default. The first `afina:scommerce:scan` records a
baseline in its cursor (`baseline_at`, the time, and `baseline_id`, the highest order id then) and moves the cursor
to the newest order, publishing nothing; orders written in that same second are remembered by content, so a later
write in the same second still counts as a change. Orders created or changed after that are sent as usual; an old order that
changes later is sent then, as `OrderCreated` (aFina has not seen it before). A scan cursor saved before this version
has no baseline and keeps working as before.

To send the history, load it explicitly. `OrderBackfill` publishes `OrderCreated` for every order up to
`baseline_id` that has no revision in aFina (without a baseline: up to the highest id when the run starts);
soft-deleted orders are left out. Filters: creation period (`from`/`to`, whole days), status codes and order ids.
A dry run only counts the orders and lists the consumers that would get them (by the environments of those orders). A run is one background job
(`afina.scommerce.backfill.run`, run by `afina:jobs:drain`) that works in batches of 200 with its progress stored; it
continues in the next drain run after about 50 seconds. Only one run at a time: a second start is refused until
the first ends or is cancelled. A cancel stops it between two batches. An order already sent has a revision and is
skipped, so a repeated run sends nothing twice; an order that fails is counted as an error and left for the next run.

- **Manager**: **Modules → aFina → sCommerce**, "Load existing orders…": period, status codes, "Count" (the number
  and the consumers), then the reason and a confirmation; progress, the result and "Cancel backfill" are shown there.
  `afina_manage` only, through the same `Admin\Operations` write path as the other actions.
- **CLI**: `php artisan afina:scommerce:backfill --from=2025-01-01 --to=2025-12-31 --status=1 --status=2 --dry-run`;
  without `--dry-run` it asks and starts (`--force` skips the question, `--reason` is kept with the run), `--show`
  reports progress, `--cancel` stops it, `--id=` limits it to order ids.
- **AI agents**: `afina.scommerce.backfill.run` (destructive: `dry_run=true` counts; a start needs `reason` and
  `confirm=true`; `cancel=true` stops) and `afina.scommerce.backfill.get`.

What a consumer gets: one `OrderCreated` per order, with the usual snapshot payload plus `"backfill": true` at the
top level of the payload, so it can treat history apart (an ERP connector may skip customer emails or stock moves,
for example). It reaches every consumer subscribed to `OrderCreated` in the order's environment, on the live lane.
The observe-only view keeps `backfill`; a consumer with an `allowlist` policy needs `/backfill` in its list to see it.
Later changes of such an order are ordinary `OrderUpdated` events without the marker.

## Order queries

For backfill and reconcile the adapter also implements `Commerce\OrderQueryProviderInterface`, which extends
`OrderProviderInterface`. It is a separate interface so an order provider that implements only `get()` keeps
working. Check `instanceof OrderQueryProviderInterface` before using it. The kernel binds `OrderQueryProviderInterface`
to the adapter too, by the same rule: an order source bound to it first keeps it. All three methods return snapshots with
their stored revisions. Pages hold at most 200 orders (`limit`, default 50). Cursors are opaque. A `changes` cursor
and a `list`/`openOrders` cursor are not interchangeable: each is refused by the other.

- `list(OrderQuery)`: every order, deleted and cancelled ones included, by id. `OrderQuery` filters by `environment`
  (`live`/`test`, as the snapshot tells them), a creation period `[createdFrom, createdBefore)`, order `statuses`,
  `paymentStatuses` and `ids`. An empty list means no filter. The period follows
  `createdAt` of the snapshot, also after a change of the website's time zone. The shop stores the creation time in the website's
  local time, so in the hour the clocks repeat in autumn two adjoining periods may both give an order; neither leaves it out.
  An order whose creation time was edited in the shop tells the edited time and is found by it, and the edit is published as a
  change of the order. `OrderPage::$nextCursor` is `null` on the last page.
- `openOrders(OrderQuery)`: like `list`, without soft-deleted orders. It keeps payment statuses of an order not paid in
  full (`SCommerceAdapter::OPEN_PAYMENT_STATUSES`: pending, awaiting confirmation, partially paid, failed, cancelled,
  rejected, authorized, pending verification, expired) and leaves out the order statuses deleted, cancelled, returned
  and failed (`CLOSED_ORDER_STATUSES`).
- `changes(ChangeQuery)`: orders changed after the cursor, by `(updated_at, id)`, which is the scan's keyset. Orders
  with equal `updated_at` are neither skipped nor repeated. `ChangePage::$nextCursor` always holds the position to
  continue from, also when nothing changed, and `hasMore` tells that more changes are already waiting. Like the
  scan, it sees only the current state. A write that does not move `updated_at` is not seen, and neither is a
  transaction that commits after a later change was read. Reconcile such cases with `list` over a period. Unlike the
  scan, it has no baseline: without a cursor it starts at the oldest change and walks every order, history included
  (revision 0 for orders aFina never sent).

## Order snapshot fields

Besides identity, contact, shipping, statuses, `total` and `lines`, a snapshot carries what the shop stored about
numbers and taxes. aFina computes no tax. A value the shop did not store, or stored in a wrong type, is `null`.
Amounts are `{amount_minor, currency}` in the order currency. Rates are percents as decimal strings, such as `"21"`
or `"8.5"`.

- `shipping`: the flat fields of `s_orders.delivery_info` (`method`, `cost`, ...), plus the address fields sCommerce
  nests under `delivery_info.address` or under the delivery method's own key (`delivery_info.courier`), also as
  `recipient_<key>`: `address`, `street`, `house`, `build`, `flat`, `room`, `city`, `region`, `zip`, `postcode`,
  `country` and `warehouse`. A flat field wins over a nested one. A nested street without a flat `address` also gives
  `address` (street and house or building number), the line consumers such as aDolibarr print. Recipient names, phones
  and carrier refs in the nested data are left out. An order whose nested address was not in its snapshot before gets
  it in one `OrderUpdated` on its next ingest (any save); orders with flat fields only keep their fingerprint.
- `reference`: the shop's business order number (`s_orders.reference`, without the integration prefix), or `null`.
  The pay link `identifier` is never sent.
- `totals` (`s_orders.totals`, written by `sCommerce.ResolveOrderTaxes` listeners), or `null`: `subtotal_net`,
  `subtotal_gross`, `shipping_net`, `shipping_gross`, `shipping_tax_rate`, `discount_gross`, `tax_total`,
  `grand_total`, `prices_include_tax` and `discount_net`. `discount_gross` and `discount_net` are the order-level
  discount, positive. Whether the shop already put it into the lines' prices is the shop's; a consumer reconciles
  with the totals and does not subtract it again. `discount_net` is `null` when `totals.discount_net` is not stored.
- On each line: `tax_rate`, `tax_code`, `tax_amount` (tax of the whole line), `prices_include_tax` and
  `discount_amount`. `unit_price` is the price of one unit before any discount, and `discount_amount` is positive,
  in the line's price mode (`prices_include_tax`), not yet subtracted from `unit_price` or `line_total`.
  sCommerce keeps no per-line discount, so `discount_amount` is `null` for it.
- `tax_components` on a line and in `totals`, and in `totals` also `shipping_tax_components`, `withheld_total`,
  `payable_total` and `tax_rounding`: several taxes per line, in the shape of `TaxComponent::toArray()` ([Taxes](taxes.md)).
  They are in the snapshot only when the order stores them. sCommerce does not keep them yet: its tax event drops keys
  it does not know. A stored component that cannot be read stays in the list as an unknown tax.
- `service_periods` on a line: the time its service is supplied in, in the shape of `ServicePeriod::toArray()` ([Service
  periods](service-periods.md)). They are in the snapshot only when the order stores them, and are not made up from other
  keys such as `period_start`. One that cannot be read stays in the list as an unknown period. The package that writes the
  order puts them on the line: sCommerce's tax event keeps them there, but takes none from a listener.
- On each line `gtin`: the product's `gtin` (or `ean`) with spaces and hyphens removed, kept only as 8, 12, 13 or 14
  digits, else `null`.
- `shipping_method`: `{code, name, tax_code}` from `delivery_info` (`method` is the code; `method_name` or `title`
  the name; `tax_code`), or `null` without a method. `shipping` keeps the flat fields as before.
- `electronic_delivery`, and `electronic_reason` on a line: only for what is delivered electronically. See [Electronic
  delivery](#electronic-delivery).
- Order sources: `Commerce\OrderSources::names()` lists the sources installed on the site; the sCommerce adapter
  registers `scommerce`. The manager and `afina.mapping.save` refuse a mapping `source` outside a non-empty list.
  An order whose snapshot carries none of line `gtin`, `totals.discount_net` and `shipping_method` takes the new
  fingerprint on its next ingest (`priorFingerprints()`) without an event. An order that carries any of them publishes
  exactly one `OrderUpdated` the next time it is mapped (see **Upgrading** below).
  `requires_shipping` and `tracks_inventory` are `true` on lines stored without these keys (orders created by an sCommerce older than 1.4.2).

None of these fields is personal data, except that an `exemption` of a tax component has a free `reason` and an
`evidence` reference: a consumer in `full` mode, or with an allowlist that names them, gets both, so the shop must write no
buyer name or id there. Consumer minimisation policies are not widened automatically. The content
fingerprint now covers these fields. An order stored before them, whose content is otherwise unchanged, takes the new
fingerprint on its next ingest without a revision or an event, unless it has a payment method (see **Payment
method** below) or carries line `gtin`, `totals.discount_net` or `shipping_method`.

**Upgrading to the release with `gtin`, `discount_net` and `shipping_method`:** every existing order whose snapshot
now carries one of them emits exactly one `OrderUpdated` the next time it is mapped (its next save or re-ingest). In
practice that is nearly every sCommerce order, because `shipping_method` is filled from the delivery method. The
upgrade itself publishes nothing; the events follow order activity. Subscribers must already treat `OrderUpdated`
idempotently.

These fields are read from what sCommerce stores. A key sCommerce core never writes is read only when a site's
checkout adds it (through `sCommerce.CheckoutValidationRules`), and stays `null` otherwise.

| Field | sCommerce source |
|---|---|
| `customer.type` | `company` when `company`, `company_id` or `vat_id` is present, else `person`. A hint only (see below) |
| `customer.name` | `user_info.first_name`, `middle_name`, `last_name` (or a legacy `user_info.name`) |
| `customer.company` | `user_info.company`. Core does not store it, so it is `null` unless the checkout adds it |
| `customer.company_id` | The registration number (IČO, NIP or REGON, ЄДРПОУ, SIREN): the first non-empty of `user_info.company_id`, `ico`, `company_code`, `registration_number` |
| `customer.tax_id` | The tax number that is not the VAT id (Slovak DIČ): the first non-empty of `user_info.tax_id`, `dic` |
| `customer.vat_id` | The VAT id (IČ DPH, NIP-VAT, EU VAT): the first non-empty of `user_info.vat` (checkout field `user.vat`), `vat_id`, `ic_dph`, `vat_number` |
| `customer.vat_validated` | `user_info.vat_validated`, only a stored boolean. Core never writes it, and aFina validates nothing. Trust it only if the site sets it on the server, not from customer input |
| `customer.email`, `customer.phone` | `user_info.email` (lowercased), `user_info.phone` |
| `billing_address.name`, `.company` | the customer's name and company |
| `billing_address.line1`, `.city`, `.postcode`, `.region` | `user_info.address.street`, `city`, `zip`, `state` |
| `billing_address.line2` | `null`: not stored |
| `billing_address.country` | `user_info.address.country` when it is two letters (uppercased), else `null` |
| `billing_address.country_text` | `user_info.address.country` as entered (free text), for consumers that map country names |
| `delivery_required` | `delivery_info.required` when stored (`false` for a cart without shipped lines), else `true` with a delivery method, else whether a line requires shipping; `null` without lines |
| `payment_schedule` | `payment_info.schedule` (`payment-schedule`): `{id, kind, amount, due, label}` per item |
| `payment_method` | `payment_info.method`: `{code, kind, provider, label}`, or `null` when the order stored no method (payments switched off). See **Payment method** below. Besides `schedule` and `method`, no `payment_info` key is read: gateway replies merged into it at checkout stay out |
| `meta` | only `s_orders.meta.integration.source` (the checkout path, such as `storefront`). Test recipients, actor ids, resolver references and inventory state stay out |
| `lang`, `domain` | `s_orders.lang` and `s_orders.domain` (the site key) as stored, `null` where the column is missing |
| line `variant_sku` | the effective `sku` when it differs from `product_sku` |
| line `unit_price_net`, `unit_price_gross` | the line's `unit_price_net` and `unit_price_gross` (`line-tax-data`) |
| line `tax_net`, `tax_gross` | `null`: sCommerce stores unit prices, not line amounts, and aFina computes none |

**Company ids.** sCommerce core stores only `user.vat`; the other ids are read when a site's checkout adds them.
`commerce.customer_fields` in `config/aFina.php` names the `user_info` keys per id, tried in order, and the first
non-empty one wins. An id the setting leaves out keeps its default list, and without the setting the defaults above
apply. All three are written alike in the snapshot: trimmed, without whitespace inside, and the VAT id with its
two-letter country prefix in upper case (`sk 2020 123 456` becomes `SK2020123456`). aFina validates none of them,
as with `vat_validated`. `OrderCustomer::identifier()` and `vatIdentifier()` apply the same rules for other shop
adapters.

- `type` = `company` is a hint, not proof of VAT status, of a business purchase or of a legal person: a sole trader
  is a natural person with a company id. Never decide e-invoice duty on it alone, and never treat one national id
  as another: the Slovak DIČ, the routing identifier of eFaktúra, is not the IČO.
- An order stored before these fields whose content is otherwise unchanged takes the new fingerprint on its next
  ingest without an event. A VAT id with spaces or a lowercase prefix is now written differently, so such an order
  gets one `OrderUpdated` on its next ingest, as does an order whose checkout stored a company id or a payment
  method.

**Payment method.** `payment_method` (`Commerce\PaymentMethod`) tells which method the buyer chose, so a package
can tell "bank transfer, waiting for the money" from "card, waiting for the webhook":

- `code`: the checkout key sCommerce stores in `payment_info.method`, as is: the method name followed by the row
  identifier of `s_payment_methods` (`bank_invoice`, `cash`, `bank_invoice2` for a second row). An aFina method is
  `afina_<connection public id>_<method code>`.
- `kind`: one of the closed list below, from `commerce.payment_kinds` in `config/aFina.php` (code => kind). An aFina
  method is looked up by its whole code, then by its method code (`card`). A code that is not listed has no kind
  (`null`). aFina never guesses one.
- `provider`: for an aFina method, the provider of its connection (`stripe`, `mock`, ...); `null` for other methods
  and once the connection is deleted.
- `label`: `null` for sCommerce, which keeps no method title on the order. Reading the title from
  `s_payment_methods` would change the snapshot of every old order when an admin renames the method. Other shop
  adapters may fill it with a display name, never with personal data.

| `kind` | Meaning | Default codes |
|---|---|---|
| `bank_transfer` | the buyer pays to a bank account after ordering | `bank_invoice` (sCommerce), `bank_transfer` |
| `card` | a card payment through a gateway | `card` |
| `cash_on_delivery` | cash or card paid to the courier | none; map `cash` to it where that is how cash is paid |
| `cash` | cash in person | `cash` (sCommerce) |
| `wallet` | a wallet such as PayPal, Apple Pay or Google Pay | `paypal`, `apple_pay`, `google_pay` |
| `other` | any other known method (vouchers, direct debit, ...) | none |

```php
// config/aFina.php: entries replace the defaults one by one; null clears a kind.
'commerce' => [
    'payment_kinds' => [
        'cash' => 'cash_on_delivery',
        'bank_invoice2' => 'bank_transfer',
        'sepa_debit' => 'other',
    ],
],
```

A kind outside the list is read as `null`. `payment_method` is not personal data: the observe and analytics views
keep it (only the four keys, as strings), and an allowlist consumer lists `/payment_method`. An order stored before
it whose content is otherwise unchanged and that has no method takes the new fingerprint without an event. An order
that has a method gets one `OrderUpdated` on its next ingest (any save), since its method is news to consumers. The
deploy itself publishes nothing: unchanged orders are not read again. A changed method or kind (also by a change of
`payment_kinds`) is an `OrderUpdated` on the order's next ingest.

`customer` and `billing_address` are personal data, like `contact`. An observe-only consumer never gets them. An
allowlist consumer gets only the JSON Pointers it lists, such as `/customer/vat_id`. Erasure and subject export
cover them with the rest of the stored snapshot. The fingerprint covers the new fields, so a changed billing address
is an `OrderUpdated`. An order stored before them (`OrderSnapshot::priorFingerprints()`) whose content is otherwise
unchanged takes the new fingerprint on its next ingest without a revision or an event. So for such an order, a first
change after the deploy that touches only the new fields (billing address, schedule, `lang`, `domain`) is taken
without an event too. It reaches consumers with the order's next change. An order with a payment method is the
exception: it matches no earlier fingerprint and comes as `OrderUpdated`.

## Electronic delivery

sCommerce stores an empty delivery method for a cart with nothing to ship. aFina fills it just before the order is saved
(`sCommerce.BeforeOrderCreate`, so a full checkout and a quick order alike): `s_orders.delivery_info` becomes
`{method: "electronic", title: "Electronically", required: false, cost: 0}`, with the title in the order's language. A
method the buyer chose is never replaced, no line changes its `requires_shipping`, and no price or tax changes. If the
marking fails, the order is placed as before and the failure is logged. sCommerce itself needs no change; 1.4.2 and the
version after it work the same.

Which lines are electronic, of those that are not shipped:

| Line | Reason | Who says so |
|---|---|---|
| a gift card whose code goes out by e-mail | `gift_card` | the gift card package (aVoucher) |
| access for a paid period | `subscription` | the subscription package (aFinaSubscriptions) |
| any other product of the type **Virtual** | `digital` | aFina |
| a product of the type **Service** | none: it is done on site | `digital` with `scommerce.electronic_services` on |

The order gets the method when no line is shipped and at least one is electronic. In a mixed order the method of the
shipped part stays, and the electronic lines still carry their reasons. The reason is stored on the order line in
`s_orders.products` as `electronic_reason`. Without aVoucher and aFinaSubscriptions everything works with `digital`.

`scommerce.electronic_delivery` = `off` in `config/aFina.php` leaves new orders as sCommerce stores them and stops the
reading of older ones described below. What an order already stores, its method or the reason on a line, is still read.
The names are the translations
`aFina::global.delivery_electronic` and `aFina::global.delivery_reason_*`; a site changes them by overriding these keys.

### In the snapshot

- `OrderSnapshot::$shippingMethod` is `electronic`, `deliveryRequired` is `false`, and `OrderLine::$electronicReason` is
  one of `ElectronicReason::ALL`, or `null`.
- `electronic_delivery` in the payload, present only when something is delivered electronically:
  `{method: {code, name} | null, country, lines: [{line_key, reason}]}`. `country` is the payer's, or `null`. `method` is `null` when another part of the order is
  shipped, or when the order stores none and electronic delivery is off. It is not personal data, but an observe-only consumer does not get it; an allowlist names
  `/electronic_delivery`.
- `OrderSnapshot::electronicCountry()`: the delivery country of the electronic lines is the payer's
  (`billing_address.country`), also in a mixed order. `null` when the order has no such country. aFina decides no VAT.

Orders stored before this release, and orders another path created without the mark, are read by the same rule from
today's product types; nothing is written to them. Such a value is derived (`ShippingMethod::$derived`,
`OrderLine::$reasonDerived`): the typed properties and `electronic_delivery` show it, while `shipping_method` and `lines`
in the payload keep what the order stores, so `shipping_method` stays `null` there. The fingerprint leaves `electronic_delivery` out. So an unchanged order is not
sent again, and a consumer that hashes `shipping_method` or `lines` does not take it for changed. Compare those, not
`electronic_delivery`, which may follow a product's type or a translation.

An order repeated in the manager keeps the method, and the snapshot still says that nothing is shipped. When a shipped
line is added to an electronic order, the snapshot has no shipping method and `deliveryRequired` is `true`; the flat
`shipping` then has `required: true` and no `method` or `title`.

A delivery method of the shop's own that happens to have the code `electronic` stays as stored, as long as aFina did not
mark the order.

### Declaring the reason from a package

Declare your lines at boot, in `boot()` of the service provider. The registry exists with or without sCommerce, and the
order in which packages boot does not matter:

```php
<?php

use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\Commerce\ElectronicReasons;
use Elcreator\aFina\Commerce\OrderLine;

$this->app->make(ElectronicReasons::class)->declare('aVoucher',
    fn (OrderLine $line): ?string => $this->settings()->isGiftCard($line) ? ElectronicReason::GIFT_CARD : null);
```

- Return `null` for a line that is not yours. Other values than `ElectronicReason::ALL` are ignored.
- You are asked only about lines that are not shipped, also for carts and older orders, so answer from settings already
  read, without a request or a query per line. A declared line is electronic whatever the type of its product, also a
  Service.
- An exception skips your package for that line and is logged once.

A package that creates orders itself bypasses the checkout hook. It writes the reason on its line and marks the order
before the first save:

```php
<?php

use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\SCommerce\ElectronicDelivery;

$line['requires_shipping'] = false;
$line[ElectronicDelivery::LINE_KEY] = ElectronicReason::SUBSCRIPTION;

$order->forceFill(['products' => [$line], 'delivery_info' => [], 'currency' => 'EUR', 'lang' => $lang]);
app(ElectronicDelivery::class)->applyTo($order);
$order->save();
```

Set `lang` and `currency` before the call. `applyTo()` does nothing when the shop switched electronic delivery off.

### In a shop template

`ElectronicDelivery` gives one line of text, such as "Electronically: gift card code by e-mail", or an empty string when
nothing is electronic. In a mixed cart it speaks of the electronic lines only, so show it next to the chosen method.

```blade
{{-- cart or checkout --}}
@php($cart = sCart::getMiniCart())
@php($electronic = app(\Elcreator\aFina\SCommerce\ElectronicDelivery::class)->cartLabel($cart['items'], sCommerce::currentCurrency()))
@if($electronic !== '')
    <p>Delivery: {{ $electronic }}</p>
@endif

{{-- order page or e-mail, in the language of the order --}}
@php($electronic = app(\Elcreator\aFina\SCommerce\ElectronicDelivery::class)->orderLabel($order))
@if($electronic !== '')
    <p>Delivery: {{ $electronic }}</p>
@endif
```

sCommerce's own order list shows the stored title. Its order page still says "Delivery not required", since the method is
not one of its own.

## "Your invoice" on the order page and in e-mails

Some services give each invoice a page of its own that opens without a login. When the package of the service reports it
([for package authors](integration/accounting-erp.md#recording-legal-documents)), `BuyerDocuments` lists the documents of an order with
that address:

> **Whoever has the link can open the document.** There is no login behind it. Show it only to the buyer of that order: on
> an order page only after the shop checked that the visitor is that buyer, and in an e-mail only to the buyer's own
> address. Never put it into a page that is cached for everybody, into analytics or into a log.

```blade
{{-- order page, after the shop checked whose order it is --}}
@foreach(app(\Elcreator\aFina\SCommerce\BuyerDocuments::class)->of($order) as $document)
    <p>
        <a href="{{ $document['url'] }}" target="_blank" rel="noopener noreferrer">
            {{ $document['kind'] === 'credit_note' ? 'Your credit note' : 'Your invoice' }} {{ $document['number'] }}
        </a>
        @if($document['issue_date'] !== null) ({{ $document['issue_date'] }}) @endif
    </p>
@endforeach

{{-- e-mail to the buyer of the order --}}
@php($documents = app(\Elcreator\aFina\SCommerce\BuyerDocuments::class)->of($order))
@if($documents !== [])
    <p>Your documents:</p>
    <ul>
        @foreach($documents as $document)
            <li><a href="{{ $document['url'] }}">{{ $document['number'] ?? $document['kind'] }}</a></li>
        @endforeach
    </ul>
@endif
```

- Each entry has `kind` (`invoice`, `credit_note`, `advance_invoice`, `tax_invoice`, `fiscal_receipt`, `other`), `number`,
  `issue_date` (the legal date, `Y-m-d`) and `url`. A correction comes right after the document it corrects.
- Only issued documents linked to this order, in its own environment (live or test), and only those with a link. Drafts,
  cancelled documents, those last seen void or deleted in their service, received ones and those restricted by an erasure are left out.
- The list is empty when there is nothing to show, and also when something fails, so the page always opens. An e-mail
  sent before the invoice is issued has no link in it.
- aFina sends no e-mail itself, and has no page of its own for the document.

## The address every order needs

Without the payer's address an order cannot be invoiced, and nobody can tell where a digital product was sold
([legal basis](legal-basis.md)). So every order needs, also when nothing is shipped:

- the **country**, as an ISO 3166-1 two-letter code;
- the **street** with the number, and the **city**;
- the **postal code**, unless the country has none (Hong Kong, the United Arab Emirates and others).

There is no default country, and aFina takes none from the language, the currency, the IP address or the domain.

| Where | Without a complete address |
| --- | --- |
| checkout | a message at each missing field; no order |
| quick order | "Please place the order through the regular checkout"; no order, no stock change |
| new online payment | refused (`AFINA_ADDRESS_REQUIRED`); the order stays and waits for a person |
| first document of an order | not issued (`ISSUER_NO_COUNTRY`, `ISSUER_NO_ADDRESS`); see [Orders that wait for you](document-issuers.md#orders-that-wait-for-you) |
| order made in the manager, by an import, an API or another package | accepted, and one item in **Reviews** asks for the address |
| money received, a payment already open, a refund, a credit note | never asks for an address |

In **Modules > aFina > Reviews** the item *Address of an order* has the fields to fill in. **Save the address** writes them
into the order (`user_info.address`) with a note, and the payment and the invoice can then go on. Dismiss the item when the order is
cancelled. Repeating an order in the manager does not copy the address, so a repeated order asks for it.

### On a site that already runs

A new installation has the rule from the start. After an update of a running site nothing is refused: Reviews shows
*Your checkout may take orders without an address*, with how many of the newest orders lack which field.

1. Check that the checkout template has the four fields below.
2. Place a test order.
3. Press **Require the address**, or run `php artisan afina:orders:address-rule --on --actor=jana`.

The rule comes on by itself when, after the update, you set live rules for
[who issues documents](document-issuers.md) or connect a service that issues them. It cannot be switched off.

### In the checkout template

sCommerce reads the address from these names, for every order, not only when something is shipped:

| Field | Name | Error key |
| --- | --- | --- |
| Country | `user[address][country]` | `user.address.country` |
| Street and number | `user[address][street]` | `user.address.street` |
| City | `user[address][city]` | `user.address.city` |
| Postal code | `user[address][zip]` | `user.address.zip` |

```blade
@php($address = (array) ($checkout['user']['address'] ?? []))
@php($country = \Elcreator\aFina\Addresses\Countries::fromProfile((string) ($address['country'] ?? '')))
<select name="user[address][country]" required>
    <option value="">Choose a country</option>
    @foreach(\Elcreator\aFina\Addresses\Countries::names(app()->getLocale()) as $code => $name)
        <option value="{{ $code }}" @selected($code === $country)>{{ $name }}</option>
    @endforeach
</select>
<input name="user[address][street]" value="{{ $address['street'] ?? '' }}" autocomplete="billing street-address" required>
<input name="user[address][city]" value="{{ $address['city'] ?? '' }}" autocomplete="billing address-level2" required>
<input name="user[address][zip]" value="{{ $address['zip'] ?? '' }}" autocomplete="billing postal-code">
```

`$checkout` stands for the checkout data your template already has. Leave the first option empty: a preselected country is a guess that ends up on the
invoice. Do not mark the postal code `required`, since not every country has one. The goods of a mixed order go to the
delivery address; the electronic part belongs to the payer's country.

A country stored earlier as a name (`Slovakia`) or as the country number of an Evolution user profile is read as its code when exactly one
country matches, and a new order stores the code. Anything else counts as missing.

### For packages that place orders

Copy the payer's address into `user_info.address` (`country`, `street`, `city`, `zip`) of the order you create, for example
from the first order of a subscription. aFina never refuses your order. Without the address it waits for a person, and so
do its payment and its invoice. Only the sources `storefront` and `storefront_quick` of `sCommerce.BeforeOrderCreate`, and an order with no source, are refused.

## Payment methods

When Finance is registered as well, each aFina payment connection can back sCommerce payment methods, one
`s_payment_methods` row per connection and method code (`card`, `paypal`, ... as the provider's manifest lists them).
The classes live in `Elcreator\aFina\SCommerce\Payments` and load only behind the same guard.

- **Adding.** `php artisan afina:scommerce-payment-method <connection id or public id> <method> [--inactive]
  [--position=N] [--title="Card"]`, or `PaymentMethodCatalog::add()` from code. A method is never added on its own.
  Repeating the command changes nothing: an existing row keeps its switch, position, title and settings. Only a live
  connection is accepted; a test order is paid through the test connection of the same provider.
- **Switching off.** The administrator turns a method on and off, orders it and names it in the sCommerce manager
  (`active`, `position`, `title`, `description`). A method that is off is not offered and takes no payment. Its row
  and its payments stay. The method is also unavailable while its aFina connection cannot take payments: the
  connection is not `active` (disabled, paused, degraded, ...), it has no credentials, or its provider is not
  installed. The reason is logged once per process. Unlike a method the admin switched off, which sCommerce leaves
  out by itself, such a method stays in `getPayments()` with `available: false` (sCommerce 1.4.2 lists every active
  row and does not ask `isActive()`). Checkout refuses it; themes should filter it out, as the partial below does.
  A method whose provider declares it for other currencies only (`methodCurrencies`, e.g. SEPA in euro) is
  unavailable for the storefront's current currency (reason `currency_not_supported`), refused at checkout for an
  order in another currency (`AFINA_CURRENCY_NOT_SUPPORTED`) before any payment is opened, and shows no pay button.
- **Styling the list.** Besides `id`, `key`, `name`, `title` and `description`, each entry of `sCheckout::getPayments()`
  carries `provider`, `method_code`, `icon`, `css_class`, `brand` and `available`. The administrator can override
  `icon`, `css_class` and `brand` in the method settings. A theme partial, for example:

  ```blade
  @foreach(sCheckout::getPayments() as $payment)
      @continue(($payment['available'] ?? true) === false)
      <label class="{{ $payment['css_class'] ?? 'payment' }}">
          <input type="radio" name="payment[method]" value="{{ $payment['key'] }}">
          @if(!empty($payment['icon']))<span class="payment-icon payment-icon--{{ $payment['icon'] }}"></span>@endif
          <span>{{ $payment['title'] }}</span>
          @if(!empty($payment['description']))<small>{{ $payment['description'] }}</small>@endif
      </label>
  @endforeach
  ```

- **Paying.** The method implements the installment marker, so it charges only the amount sCommerce computes on
  the server (`payment_request`: deposit or final). At checkout without a schedule, sCommerce passes none, and the
  same request is computed from the stored order. Client fields never set the amount. The order is found by its
  identifier. `PaymentInitiator::initiate()` runs with the intent
  `scommerce:<order>:<kind>:<installment>:<method key>:<amount minor><currency>`: the same method and amount reach the
  same payment, while another method or a changed total opens a new one, and so does the same method after the
  payment failed or expired. The answer is `{success: true, afina_payment_id, redirectTo?}`, or
  `{success: false, message, error_code}`; sCommerce stores it in `payment_info`. The provider gets an opaque order
  reference (the order uuid). It gets the buyer's email, name or phone from the order only when it declares
  `NeedsPayerContact` for the method, and only the fields it names (see [privacy](privacy.md#payer-contact-for-payment-providers)). `payButton()` renders a form that posts the order identifier to
  the sCommerce pay link and shows the server-side amount.
- **Return URLs.** Hosted payment pages (Stripe Checkout and the like) need to know where to send the customer
  back. The provider gets `success_url` and `cancel_url` in the payment metadata: absolute URLs on this site from
  `scommerce.return_urls` in `config/aFina.php`, a path or an absolute URL on the site's host where `{identifier}`
  becomes the order identifier. sCommerce has no storefront order page of its own (its pay link takes only POST), so
  point `success` at the theme's thank-you page and `cancel` at a page that shows the order's pay button. Empty
  values use the start page with `?order=<identifier>&payment=success` (or `cancel`). Paths are resolved against
  `scommerce.site_url`, else the `site_url` of Evolution CMS. A URL on another host is ignored with a warning; without
  an absolute site URL no return URLs are sent, and a provider that needs them refuses the payment.
- **Thank-you page.** `CheckoutPayments::orderPayment($identifier)` gives the theme the latest aFina payment of the
  order with that identifier (the one the return URL carries): `payment_id`, `method`, `kind`, `status` and
  `pending_stage`, without amounts or customer data, or null. With it the page can tell a paid order (`captured`)
  from one whose SEPA debit is on its way (`pending`, `processing`) and from a payment page left before the end
  (`pending`, `awaiting_customer`):

  ```blade
  @php
      $payments = \Elcreator\aFina\SCommerce\Payments\CheckoutPayments::class;
      $payment = app()->bound($payments) ? app($payments)->orderPayment((string) request('order')) : null;
  @endphp
  @if(($payment['pending_stage'] ?? null) === 'processing')<p>Your payment is on its way.</p>@endif
  ```

- **Order list filter.** The sCommerce order list offers one payment method filter entry per method `name` and
  compares it with `payment_info.method`, which stores the method key (`name` + `identifier`, e.g.
  `afina_<connection>_card`). So every aFina row (one `name`, `afina`, many identifiers) appears as a single entry
  under the title of the last row, and that entry matches no order. Another `name` per method code would only split
  the titles: the stored key still carries the identifier, existing rows and orders would need a migration, and the
  payment intent key would change. sCommerce after 1.4.2 lists the methods by `key`; with 1.4.2 filter by order or
  use aFina's Payments tab.
- **Test mode.** The environment comes from the order's stored checkout context (`meta.integration`). A test order is
  paid only through an active test connection of the same provider, never a live one. Guest test orders and
  providers without a test connection are refused with a message.
- **Ledger.** Opening a payment writes nothing to the sCommerce payments ledger: sCommerce counts a `pending` row as
  allocated money, so an abandoned attempt would stop the customer from paying with another method. The consumer
  `afina/scommerce/ledger.v1` takes `PaymentCaptured` of every environment. It records each capture allocated to a
  sCommerce order as a `captured` row through `PaymentFlow` (provider `<aFina provider>-<environment>`, amount from
  minor units by the currency exponent, reference = the provider fact id, metadata without personal data), and
  sCommerce derives the order payment status from it. A replayed event adds no row. A late capture of an abandoned
  attempt, after another method paid the order, is recorded as well, because the money arrived: the ledger shows the
  overpayment and a warning with the code `AFINA_SCOMMERCE_OVERPAID` is logged, so a manager can refund it. Another currency than the order's, another environment and a ledger conflict fail permanently;
  an order not found yet is retried. The consumer installs an allowlist minimisation policy unless one is configured
  for its id.
- **Refunds.** The order screen offers *Refund* on a captured aFina row when the
  provider declares `refund`; capture and cancel are not offered. sCommerce checks `scommerce_payment_refund`,
  aFina checks `afina_refund`. The refund goes through `PaymentRefunder` against that capture. A confirmed refund is
  written to the ledger at once as a `refund` row (provider `<aFina provider>-<environment>`, reference = the
  provider refund id, parent = the capture row), and sCommerce sets the order to partially refunded (7) or refunded
  (6). The ledger consumer takes `PaymentRefunded` too, so a refund from a notification or the provider dashboard
  gets the same row, and a row already written is not repeated. An unclear outcome answers *pending* and keeps the
  amount reserved until it is resolved (see **Refunds** under Finance). A refund recorded on an aFina row in the shop
  without aFina (sCommerce's "record external refund", after 1.4.2: money returned in the provider's dashboard) is taken
  off what aFina lets refund of that capture until the provider reports the same refund id, so it is never returned
  twice through aFina; aFina calls no provider for it. Rows aFina did not write, such as a gift
  card, are refused. Known limit of sCommerce 1.4.2: it picks the
  order's method from the order, so on an order paid with a gift card and a card, the card row shows no *Refund*
  button.
- **The method of a payment.** sCommerce after 1.4.2 finds the method by the ledger row. aFina records each capture with
  the aFina row it was paid by: of the same connection and method code, else the order's own row of that provider, else
  another row of it. It only opens the refund form; the account to refund is always the one the payment was taken by.
  Payments recorded earlier get their method from `afina:scommerce:scan`, 200 rows a run, each row once. A payment of a
  method whose row was deleted has none and shows no *Refund* button, so switch such a row off instead of deleting it.
  Before a refund sCommerce asks aFina what other refunds of the order hold that the ledger does not show yet. The
  request key and the reason typed on the order page are stored in the refund row, which is how sCommerce recognises a
  form sent again; the reason of a refund started elsewhere stays in aFina.
- **Closed orders.** sCommerce after 1.4.2 collects nothing for a cancelled, returned or deleted order: no pay button, no
  pay link and no receipt. Refunds stay possible.
- **Paying with another method later.** The pay link of sCommerce after 1.4.2 takes only the method saved in the order
  and answers a form for another one with "nothing due". There `payButton()` of any other aFina method, and of every
  method on an order without a saved one, is empty; with 1.4.2 a customer can pay a placed order with any method and
  every button shows. A package may offer a link of its own for this: with aVoucher installed the customer can pay the
  rest of an order with a gift card or another online method through its pay page, see that package's documentation.

## Payments the shop takes itself

sCommerce has payment methods of its own, such as cash, bank transfer or its own gateways, and they work without aFina.
aFina turns the money they bring into the same `PaymentCaptured` a payment through aFina makes, so accounting and ERP
connectors see every paid order. It needs no setup; `scommerce.shop_payments` in `config/aFina.php` switches it off.

**What counts.** Every captured row of the sCommerce payments ledger that aFina did not write:

| In sCommerce | The ledger row |
| --- | --- |
| The order's payment status set to Paid, or "Paid" for several orders | provider `manual`, or the row it turned captured; see [A paid status](#a-paid-status) |
| "Record payment" on the order, also for a part of the total | provider is the method's name |
| A method that settles the order on a status (`settle_on_statuses`) | provider is the method's name |
| A gateway of sCommerce | provider is the gateway's key |

It is an [internal payment](finance.md#internal-payment-sources) of the source `scommerce` with the reference
`ledger:<row id>`. The sCommerce ledger gets no second row. A payment marked unpaid again and returned packaging
(`container_deposit`) make no event; the order's new payment status still arrives as `OrderUpdated`. A refund of such
a payment is counted, see [Refunds of shop payments](#refunds-of-shop-payments).

**How it was paid.** `method_code` is the checkout key sCommerce has, the same as `payment_method.code` of the order
snapshot, so one mapping serves both:

- An order marked paid has the method the person chose when they confirmed it (see [A paid status](#a-paid-status)).
  When a customer who chose a transfer paid in cash, record the money with the form below instead of setting the status.
- A row of another sCommerce method than the order's has that method.
- An order without a method, or with an aFina method but paid past aFina, has the code `manual`. Map it, or the
  connectors that need a mapping wait for it.
- A sale on credit is not a payment: the order stays unpaid and nothing is sent until the money arrives. A connector
  may act on the order itself, as aZoho does with the trigger `on_order` for the method.

**Choosing how it was paid.** On an order with something left to pay (with sCommerce after 1.4.2 never a closed one), aFina adds the form *How was it paid?* below the
payments: an amount (the balance due at first), *Paid with*, *Received on* (today at first, never later), a reference
(the bank statement line, terminal receipt or cash slip number, optional) and a note. The ledger row keeps the day, the
reference, the manager and the time zone the day was told in (`paid_on`, `transaction_ref`, `recorded_by`, `paid_on_zone`).
The capture's time is always on that day in that zone, also when the website's zone changes before aFina counts it: the time of
recording when that is the same day, else noon UTC, else (far east of UTC) the start of that day in UTC. The manager is its actor, and aFina keeps the receipt in `afina_shop_manual_money` so an
accounting service's copy of it can be matched. It is for managers with sCommerce's permission
`scommerce_payment_record`. The list has the order's own method first, then the other active methods of the shop, then
`scommerce.manual_methods` from `config/aFina.php` (`cash`, `card`, `cheque`). aFina's methods and gift cards are not in
it, because they record their money themselves. The payment gets the chosen code as `method_code`; map `cheque` and the
others in your connectors like any method. The money becomes a normal row of the sCommerce ledger, with the method's name
as its provider. Known limits: how money already recorded was paid cannot be changed, and sCommerce's own
"Record return" counts only money received by the order's own method.

### A paid status

A payment status set to Paid by hand, on the order or for several orders, says nothing of how, when or whether the money
came. sCommerce marks such a row with `admin_override` or `source: manager_bulk_paid`. aFina does not count it as money:
it waits in the Reviews tab under *Money recorded by hand in the shop* (`shop_manual_money`, code
`SHOP_PAID_WITHOUT_RECEIPT`) and nothing reaches the connectors until someone decides:

- *Money received* asks how it was paid, the day and an optional reference, needs `afina_capture` and a confirmation,
  and records one capture (`ledger:<row id>`, as before) with that method and day and the person as its actor.
- *No money* keeps it out for good. Set the status back in the shop as well.

*Money received* is refused when aFina counts other money for the order since, such as the same transfer adopted from
the accounting service, and the total would be more than the order costs. It is refused as well when the shop changed
the payment's amount or currency since the review was shown: the review then shows the new amount to decide on. Resolve and Dismiss are refused. The review id carries a revision, so a page shown before a decision is refused. When the
shop takes the status back, the review closes by itself (sCommerce's event or the next scan) and nothing was counted. `scommerce.paid_status` set to
`capture` in `config/aFina.php` counts a paid status at once with the order's method, as earlier versions did. Captures
made from a paid status before this change stay as they were; `php artisan afina:scommerce:paid-status` lists them,
oldest first, a page of up to 200 at a time (`--after` takes the cursor it prints), so an accountant can compare them
with the bank. The time is told in the time zone kept with the payment. It changes nothing; a person decides on each
in the Reviews tab, see [Checking earlier captures](#checking-earlier-captures).

Earlier versions compared the day with the UTC day of the recording: money of 31 December entered at 00:30 on 1 January in
Bratislava was counted on 1 January. `php artisan afina:scommerce:manual-days` lists money recorded by hand that is counted
on another day than the one entered (`--limit`, `--after`; `--json` prints `rows` and `next`), in the time zone kept with it;
`zone_from` is `assumed` where that zone is a guess: the website's at the update, or, for a receipt of an earlier form
counted later, at the counting. It changes nothing: the event is published and may be booked, so a person corrects it.

### Checking earlier captures

The Reviews tab lists the payments counted from a paid status that nobody decided on, under *Payments counted from a paid
status*: order, amount, method, when it was counted, what is not refunded. A person with `afina_manage` and
`afina_capture` decides on one payment at a time. There is no action for several, nothing changes by itself and a decision
cannot be undone. An agent reads the list (`earlier_captures` of `afina.review.list` with `source` `shop_manual_money`) and can
neither confirm nor reverse.

- **It is right** (confirm): it agrees with the bank. It asks for a reason or a reference and a confirmation. aFina keeps who, when
  and why in `afina_shop_manual_money` (state `confirmed`). Nothing in Finance changes and no connector is told.
- **Reverse**: the money did not come, or came on another day or another way. It asks for a reason and a confirmation of the
  order and the amount; when either changed since the page was shown, nothing happens. Finance records one
  [internal refund](finance.md#refunds-of-internal-payments) (`reversal:<payment id>`, reason `paid_status_reversed`) of what
  the payment still holds, dated now, so nothing is written to a past period. The capture and its day stay as they were. The
  person's words stay in aFina.

**Before you reverse: documents.** Connectors get the ordinary `PaymentRefunded` and cannot tell this reversal from money given
back for a sale taken back:

| Connector | What it does by itself |
| --- | --- |
| aFinaFakturoid | issues a correction of the order's invoice; for a non-VAT payer it cancels an invoice refunded in full |
| aFinaEfaktura | issues a credit note for the order's invoice |
| aZoho | nothing while `refund.export` is `off` (the default); a task for the accountant with `accountant`; a credit note with `auto` |
| aDolibarr | does not listen to it; it goes by the status of the order |

If the sale stands and only the day, the method or the payment was wrong, that document is wrong, and an issued one cannot be
deleted from here. With [e-mails to buyers](integration/buyer-mail.md) on for corrections, the buyer gets it too. aFina's Documents tab shows a `correction_due` as after any refund. Ask your accountant first when the order has
an invoice.

**Entering the true payment.** The shop still shows the order as Paid, and its row is not counted again, also when the order is marked Paid once
more. Reverse here first. Then set the payment status of the order to *Canceled* in the shop: *Pending* keeps the amount
reserved, so the form does not appear. Then record the money with *How was it paid?* and its true day. It is a new payment and counts once.
sCommerce's status form changes the latest row of the order. When that is a refund recorded in the shop, not the payment, the
status form does not free the amount.

Not listed are payments whose shop row is gone and a row of another provider that a manager had set to Paid and later took back:
nothing tells any more that a paid status made them.

### Refunds of shop payments

Money of a shop payment that a person gives back and records in the shop is counted in Finance as well, cash and
transfers alike, also in parts. sCommerce writes it as a `refund` row: "Record return" on the order names no payment,
only the order's method; "record external refund" (its PHP API) names the payment's row as the parent.

- Each refund row of a payment counted here becomes one [internal refund](finance.md#refunds-of-internal-payments) of
  its capture, with the reference `ledger:<refund row id>`, the row's time and the reason the API stored (cut to 255
  bytes; a return's note stays in the shop). A return goes against the oldest payment of the order with the same
  method that still holds all of it (oldest by its ledger row, whichever Finance counted first), chosen under the order's lock, so two returns at once never pick the same
  payment from one stale balance. Finance lowers what the order holds at once (`ExternalMoneyLedger::position()`, the connectors), and consumers
  get one `PaymentRefunded` of the source `scommerce`. The sCommerce ledger gets no second row. A repeat of the scan or
  of sCommerce's event changes nothing.
- The scan reads refund rows in the same pass and checkpoint as captures. A refund met before its capture is recorded
  right after the capture, also when a person counts a paid status as received later: then in the same transaction,
  so a refund that cannot be recorded leaves the review open and nothing counted; the person tries again.
- A refund row from before the first scan, or written while the import was off, is left alone, as payments are.
- A refund of a row aFina wrote (a gateway payment) is not a refund of a shop payment: it is still only taken off what
  aFina lets refund of that capture, see **Refunds** above.
- A refund above what the payment still holds in Finance, or a return no single payment of the method holds (money
  paid in two parts), is not recorded and Finance stays as it is. It waits in the
  Reviews tab under *Money recorded by hand in the shop*, code `SHOP_REFUND_ABOVE_CAPTURE`, with the ledger row, the
  refund, what was captured, what was refunded and what the payment still holds; the scan goes on. If the money
  really went back, the accountant records it in the accounting service; *Dealt with outside aFina* closes the review
  and records nothing. When the shop takes the refund back, the review closes by itself, through sCommerce's event or
  the next scan.
- A return waits for another payment of its method only while the scan will count that payment by itself. It does not
  wait for one in another currency, nor for a paid status waiting for a person's decision or decided not to be money:
  it opens the review at once, and stays there if that paid status is counted later.

Known limit: a payment row a manager sets to Refunded as a whole, instead of recording a return, is not taken back in
Finance.

**When.** Right after sCommerce stored the payment. `afina:scommerce:scan` finds rows no event reported. Its first
run marks where to start: payments from before it are never sent. Run the command once after updating aFina, so a
payment made in the first minute is not taken for an old one. What is paid while the option is off is not sent later.

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [Switch a payment method off](videos.md#switch-a-payment-method-off)
- [Rename a payment method](videos.md#rename-a-payment-method)
- [Site without sCommerce](videos.md#site-without-scommerce)
