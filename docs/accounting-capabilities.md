# Accounting capabilities

A connection that works can still lack a part of the accounting work, such as credit notes for refunds. A package can
therefore declare what it does for each accounting record, and aFina answers for a connection as it is set up now. The
declaration is optional. Without one everything about the package is **unverified**.

These lines describe software. They do not say that a shop meets any law; that is for you and your accountant to
decide.

## Levels

| Level | Meaning |
| --- | --- |
| `automated` | The package does it by itself. |
| `assisted` | The package does a part and a person does the rest. |
| `external_only` | It is done in the connected service or by the accountant, not by the package. |
| `unsupported` | The package does not do it, or not as this connection is set up. |
| `unverified` | Nobody has shown what happens. It never counts as supported. |

Every level but `unverified` is a claim. aFina refuses a claim without a source, a reproducible test, the versions and
the day it was tested, and the first day it holds.

## What aFina itself does

Only aFina's own lines are here, without any connector. Each connector publishes its own. The evidence is simulated:
it comes from aFina's test suite and from no outside service. No accountant has reviewed these lines yet, and no
jurisdiction other than those named has been tested.

<!-- matrix:start -->

Format 1. Declarations: `afina` of elcreator/afina, revision 3, `afina_finance` of elcreator/afina, revision 1.

| Area | Transaction | Jurisdiction | Legal entity | API edition | Level | Holds | Limits and what a person does | Evidence | Reviewed |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| invoice | sale | not country-specific | - | - | **external only** | from 2026-12-19 | aFina keeps what the issuing service reported. It builds, numbers and validates no invoice. *Manual:* Connect a package that issues invoices, or issue them in your accounting service. | Source: docs/legal-documents.md#legal-documents. Test: tests/Unit/DocumentRegistryTest.php::refuses other content for an issued document and changes nothing (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| invoice | advance | not country-specific | - | - | **unverified** | - | No test covers the documents of an advance. *Manual:* Issue and settle advance documents in your accounting service. | - | not yet |
| receipt | sale | not country-specific | - | - | **unverified** | - | A fiscal receipt can be recorded like an invoice; no test covers it. *Manual:* Issue receipts with your cash register or fiscal service. | - | not yet |
| e_invoice | sale | not country-specific | - | - | **external only** | from 2026-12-19 | aFina keeps the statuses a package reports. It sends nothing to Peppol or a tax authority, and the reports of the test are simulated. *Manual:* Connect a package that sends e-invoices, or send them from your accounting service. | Source: docs/legal-documents.md#legal-documents. Test: tests/Unit/DocumentRegistryTest.php::walks an efaktura.sk invoice from issue through Peppol to delivery, rejection or a missing registration (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| tax | sale | not country-specific | - | - | **unverified** | - | aFina decides no tax treatment. It keeps the totals it is given. *Manual:* Let your accountant decide the treatment and set it in the accounting service or its package. | - | not yet |
| adjustment | correction | not country-specific | - | - | **external only** | from 2026-12-19 | aFina links a reported correction to its original. It issues none. *Manual:* Issue the correction in the service that issued the document. | Source: docs/legal-documents.md#legal-documents. Test: tests/Unit/DocumentRegistryTest.php::records a credit note as a new document linked to the invoice it corrects, and cancels the invoice only when told (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| adjustment | cancellation | not country-specific | - | - | **external only** | from 2026-12-20 | aFina keeps what was issued and records a void, an edit or a deletion that a package reports. It reads no service itself and voids nothing; the reports of the test are simulated. *Manual:* Void the document in the service that issued it, and check there what became of it. | Source: docs/legal-documents.md#after-issue. Test: tests/Unit/DocumentObservationsTest.php::keeps the issued invoice through an external edit, another file, a void and a deletion, each recorded beside it (simulated, 2026-12-20; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| adjustment | refund | not country-specific | - | - | **unverified** | - | A refund by itself corrects no document in aFina. *Manual:* Check in the accounting service that the refund has its credit note. | - | not yet |
| payment | sale | not country-specific | - | - | **automated** | from 2026-12-19 | Records the payment and publishes it once. It posts nothing to any books. Shown with a simulated payment provider. Each provider package declares what its service does. | Source: docs/finance.md#webhook-receipts. Test: tests/Unit/FinanceWebhookTest.php::records one capture and one PaymentCaptured for repeated and out-of-order notifications (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| payment | subscription | not country-specific | - | - | **automated** | from 2026-12-19 | The payment is published once it is allocated to an order. Shown with a simulated payment provider. Each provider package declares what its service does. | Source: docs/finance.md#recurring-payments. Test: tests/Unit/FinanceSubscriptionsTest.php::opens one payment per paid invoice, publishes SubscriptionInvoicePaid and holds PaymentCaptured until allocated (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| payment | refund | not country-specific | - | - | **assisted** | from 2026-12-19 | Shown with a simulated payment provider. Each provider package declares what its service does. *Manual:* A manager makes or approves the refund. Where the provider takes none from aFina, refund in its dashboard. | Source: docs/finance.md#refunds. Test: tests/Unit/FinanceRefundsTest.php::refunds a whole capture once: one refund row in the journal, refunded_minor and one PaymentRefunded (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| settlement | payout | not country-specific | - | - | **unverified** | - | Fees a provider reports are kept with the payment. Payouts are not matched to the bank. *Manual:* Reconcile payouts with the reports of the payment provider. | - | not yet |
| fx | any | not country-specific | - | - | **unverified** | - | A document keeps the exchange rate its issuer supplied. aFina values nothing. *Manual:* Let your accountant post exchange differences. | - | not yet |
| service_period | subscription | not country-specific | - | - | **assisted** | from 2026-12-19 | aFina keeps and exports the service periods a package records. It spreads no amount over accounting periods, and no test shows a service period arriving in an accounting service. An empty export means that no package recorded anything. *Manual:* Export the service periods and let your accountant enter them in the books. Enter those that no package recorded on the invoice or in the books. | Source: docs/service-periods.md#export-for-the-accountant. Test: tests/Unit/ServicePeriodsTest.php::exports an annual plan across the year end with its upgrade, cancellation and credit, and spreads nothing (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| voucher | any | not country-specific | - | - | **unverified** | - | aFina does not classify vouchers. *Manual:* Let your accountant decide how each kind of voucher is treated. | - | not yet |
| retention | any | not country-specific | - | - | **assisted** | from 2026-12-19 | Without a setting for the country a document has no end date. aFina deletes no document. *Manual:* Check the period with your accountant and set documents.retention. Keep the documents of other systems there. | Source: docs/legal-documents.md#legal-documents. Test: tests/Unit/DocumentRegistryTest.php::computes the end of retention from the legal dates in the issuer zone, never from UTC (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| retention | any | SK | - | - | **assisted** | from 2026-12-19 | aFina records the last day and deletes no document. It counts from the year of the supply, tax point or service period the package reported, else from the year of issue. Check it when the package reported none of them. *Manual:* Check the period with your accountant and set documents.retention. Keep the documents of other systems there. | Source: docs/legal-documents.md#legal-documents. Test: tests/Unit/DocumentRegistryTest.php::counts retention from the year a document relates to, not from the year of issue (simulated, 2026-12-29; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| retention | any | CZ | - | - | **assisted** | from 2026-12-19 | aFina records the last day and deletes no document. It counts from the year of the supply, tax point or service period the package reported, else from the year of issue. Check it when the package reported none of them. *Manual:* Check the period with your accountant and set documents.retention. Keep the documents of other systems there. | Source: docs/legal-documents.md#legal-documents. Test: tests/Unit/DocumentRegistryTest.php::counts retention from the year a document relates to, not from the year of issue (simulated, 2026-12-29; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| deadline | any | not country-specific | - | - | **assisted** | from 2026-12-19 | aFina watches the deadlines packages record. It computes none and does not say that a date is legally right. *Manual:* Act on the warning, and keep a calendar for every duty no package records. | Source: docs/legal-documents.md#deadlines. Test: tests/Unit/DocumentDeadlinesTest.php::warns once within the warning time and marks the deadline missed once its last day ended in its own zone (simulated, 2026-12-19; aFina after 0.1.80, Evolution CMS 3.5.12, PHP 8.3, SQLite) | not yet |
| read_back | any | not country-specific | - | - | **unverified** | - | Reading back and comparing is up to each connector. *Manual:* Compare the accounting service with the shop regularly. | - | not yet |

What the law asks for, whatever a package does:

| Entry | Jurisdiction | Legal entity | Area | Summary | Provision | Checked |
| --- | --- | --- | --- | --- | --- | --- |
| LB-SK-VAT-76 | SK | vat_payer | retention | A VAT payer keeps copies of issued invoices for ten years following the year they relate to. | 222/2004 Z. z. § 76 ods. 1 písm. a) | 2026-12-19 |
| LB-SK-VAT-72 | SK | vat_payer | invoice | A VAT payer makes out an invoice for a domestic supply to another taxable person or to a legal person. | 222/2004 Z. z. § 72 ods. 1 písm. a) | 2026-12-19 |
| LB-SK-VAT-73-1A | SK | vat_payer | invoice | The invoice is made out within 15 days from the day of supply. | 222/2004 Z. z. § 73 ods. 1 písm. a) | 2026-12-19 |
| LB-SK-VAT-73-1A-2030 | SK | vat_payer | invoice | The invoice is made out within ten days from the day of supply. | 222/2004 Z. z. § 73 ods. 1 písm. a) | 2026-12-19 |
| LB-SK-VAT-85O-6 | SK | vat_payer | invoice | A mandatory e-invoice is made out within 15 days from the day of supply. | 222/2004 Z. z. § 85o ods. 6 písm. a) | 2026-12-19 |
| LB-SK-VAT-25-1 | SK | vat_payer | adjustment | The tax base is corrected when a supply is cancelled, goods are returned or the price changes. | 222/2004 Z. z. § 25 ods. 1 | 2026-12-19 |
| LB-SK-VAT-73-1E | SK | vat_payer | adjustment | The corrective invoice is made out within 15 days from the end of the month of the event that decides the correction. | 222/2004 Z. z. § 73 ods. 1 písm. e) | 2026-12-19 |
| LB-SK-VAT-73-1E-2030 | SK | vat_payer | adjustment | The corrective invoice is made out within ten days from the day of the event that decides the correction. | 222/2004 Z. z. § 73 ods. 1 písm. e) | 2026-12-19 |
| LB-SK-VAT-85O-6 | SK | vat_payer | adjustment | The correction of a mandatory e-invoice is made out within 15 days from the end of the month of the event that decides it. | 222/2004 Z. z. § 85o ods. 6 písm. c) | 2026-12-19 |
| LB-CZ-VAT-35 | CZ | - | retention | Tax documents are kept for 10 years from the end of the tax period in which the supply took place. | 235/2004 Sb. § 35 odst. 2 | 2026-12-19 |
| LB-CZ-VAT-28-1 | CZ | vat_payer | invoice | A VAT payer makes out a tax document for a supply to a taxable person or to a legal person. | 235/2004 Sb. § 28 odst. 1 písm. a) | 2026-12-19 |
| LB-CZ-VAT-28-8 | CZ | vat_payer | invoice | The tax document is made out within 15 days from the day on which the duty to declare the tax or the supply arose. | 235/2004 Sb. § 28 odst. 8 | 2026-12-19 |
| LB-CZ-VAT-21 | CZ | vat_payer | invoice | The duty to declare the tax arises on the day of supply, with a day of its own for goods and for services. | 235/2004 Sb. § 20a odst. 1, § 21 odst. 1 písm. a) and odst. 3 | 2026-12-19 |
| LB-CZ-VAT-42 | CZ | vat_payer | adjustment | A VAT payer corrects the tax base when something that changes it happens after the supply. | 235/2004 Sb. § 42 odst. 1 písm. a) | 2026-12-19 |
| LB-CZ-VAT-42-5 | CZ | vat_payer | adjustment | The corrective tax document is made out within 15 days from the day of the facts that decide the correction. | 235/2004 Sb. § 42 odst. 3 písm. a), odst. 4 and odst. 5 | 2026-12-19 |

<!-- matrix:end -->

The table is written from `KernelCapabilities` and `FinanceCapabilities`, and a test compares the two. After a change,
run `tests/Unit/AccountingCapabilitiesTest.php` with `AFINA_WRITE_DOCS=1` and raise the revision of the declaration.

Where an installed package without a connection declares an area (see
[A package without a connection](#a-package-without-a-connection)), `siteOverview()` shows its lines for that area in
place of these, e.g. a voucher package's instead of "aFina does not classify vouchers".

## Declaring the capabilities of a package

Register the declaration under the provider id of your connections. It works for connectors, payment providers and
packages with their own connection kinds alike.

```php
<?php

use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityEvidence;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\LiveCapabilities;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Connections\Connection;

// In your service provider's register(); an older aFina has no registry and never calls this.
$this->app->afterResolving(CapabilityRegistry::class, static fn (CapabilityRegistry $registry) => $registry->register(
    'example_books',
    static fn () => new CapabilityDeclaration(provider: 'example_books', package: 'example/books', revision: 1, capabilities: [
        new Capability(
            area: CapabilityArea::ADJUSTMENT,
            transaction: TransactionType::REFUND,
            level: CapabilityLevel::AUTOMATED,
            jurisdiction: 'SK',
            edition: 'v3',
            evidence: new CapabilityEvidence(
                source: 'docs/refunds.md#credit-notes',
                test: 'tests/Unit/RefundsTest.php::turns a refund into one credit note',
                testedVersions: ['Example Books API v3'],
                testedOn: '2026-12-01',
                against: CapabilityEvidence::SANDBOX,
            ),
            effectiveFrom: '2026-12-01',
            limits: ['One VAT rate per refund.'],
            manualRoute: 'Create the credit note in Example Books.',
            needs: [
                CapabilityNeed::setting('refund_export', 'Switch on the refund export of the connection.'),
                CapabilityNeed::permission('creditnotes.create', 'Connect again and allow credit notes.'),
            ],
        ),
        new Capability(CapabilityArea::ADJUSTMENT, TransactionType::REFUND, CapabilityLevel::UNVERIFIED, jurisdiction: 'CZ', edition: 'v3'),
    ]),
    static fn (Connection $c) => new LiveCapabilities(
        settings: ['refund_export' => ($c->config()['refund_export'] ?? false) === true],
        permissions: ['creditnotes.create' => ExampleGrant::allows($c, 'creditnotes.create')],
        edition: 'v3',
        permissionsCheckedAt: ExampleGrant::checkedAt($c),
    ),
));
```

- **One line, one case.** A line answers for exactly its area, transaction type, jurisdiction, kind of legal entity and
  API edition. `TransactionType::ANY` is for records not tied to a transaction, such as retention; it does not stand for
  the other types. Leave the jurisdiction empty only for behaviour that does not look at the country.
- **Say what is untested.** List a country or edition you know is untested as `unverified`.
- **Legal entity.** If your package behaves differently for, say, a VAT payer and a non-payer, name the kind on each line
  (`entity: 'vat_payer'`) and report the account's kind in `LiveCapabilities`. Leave it empty everywhere if you do not
  tell them apart, and say so in the limits.
- **Dates.** Two lines of one case may follow each other with `effectiveFrom` and `effectiveUntil`; their days may not
  overlap. Keep the old line, so that a question about an earlier day still finds it.
- **Needs.** The second closure answers for the needs from stored data: the connection's settings, your package's
  settings, the granted scopes or the last check. It must not call the service. `null`, a missing key or an exception
  means unknown.
- **Evidence.** `against` tells a simulated test from one against a sandbox or the live service. In your test suite,
  `Testing\EvidenceCheck` lists sources and tests that no longer exist, and `CapabilityMatrix` writes your table.
- **Reviewer.** The person who answers for the line, with the day. Leave it empty until someone has.
- A refused declaration never breaks the site. The provider stays unverified and `CapabilityRegistry::error()` says why.

A shop with several companies has a connection for each. Ask about the connection of the company concerned.

## A package without a connection

A package that has no connection, such as a gift card package, declares the areas it answers for the whole site with
`registerPackage()`. Its lines for those areas then replace the kernel's in `siteOverview()`.

```php
<?php

use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityRegistry;

$this->app->afterResolving(CapabilityRegistry::class, static function (CapabilityRegistry $registry) {
    // An older aFina has the registry without this call; it keeps its own line.
    if (method_exists($registry, 'registerPackage')) {
        $registry->registerPackage('example_vouchers', [CapabilityArea::VOUCHER], static fn () => new CapabilityDeclaration(
            provider: 'example_vouchers', package: 'example/vouchers', revision: 1, capabilities: [/* voucher lines only */]));
    }
});
```

- **Its areas only.** A line of an area the package did not name refuses the whole declaration. A package never
  replaces what the kernel says about another area.
- **Refused or silent.** Where the declaration is refused, registered twice, or has no line for the area, the kernel's
  line stays and `error()` says why.
- **Two packages of one area** are shown side by side, sorted by provider id; neither hides the other.
- The declaration has no connection, so it has no live state: `siteOverview()` and `declared()` give its declared levels.

## Asking about a connection

```php
<?php

use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\TransactionType;

$registry = app(CapabilityRegistry::class);
$query = new CapabilityQuery(CapabilityArea::ADJUSTMENT, TransactionType::REFUND, jurisdiction: 'SK');

$answer = $registry->forConnection($connection, $query);
$answer->level;       // safe to read alone
$answer->reason;      // why it is not the declared level, such as setting_off
$answer->unmet;       // what to switch on or grant, each with its remedy
$answer->manualRoute; // what a person does meanwhile

$registry->overview($connection, 'SK'); // every declared case and every gap
$registry->siteOverview('SK');          // what the kernel and packages without a connection do, area by area
$registry->requirements($query);        // what the law asks for, from docs/legal-basis.md of the packages
```

- An answer is never better than the declared level. A setting that is off, a missing permission or a connection that
  is not active makes it `unsupported`. Anything unknown makes it `unverified`.
- The jurisdiction is the one the owner stated, and so is the kind of legal entity where the package does not know it. Do not take it from a currency, a language or a customer's address. A
  line that is not country-specific does not answer for a country, with one exception: what a package does nowhere, it
  does not do there either. An answer for an untested country still carries the needs and the manual route of that line.
- `declared()` gives the package's claim without any connection, for documentation and for choosing a package.
- Asking calls no service and stores nothing.

How other parts of aFina and packages use it:

| Reader | Uses |
| --- | --- |
| Setup check | `overview()` of each connection. `unmet` gives the next action, `unknown` a check that could not be completed, `permissionsCheckedAt` its freshness. Where `unmet` is empty, `unsupported` and `external_only` need the manual route, not a setting. |
| [Guidance per jurisdiction](guidance.md) | The same question selects the guidance: area, transaction type, jurisdiction, legal entity and day. Its law is named by the same `StatutoryRequirement` objects, apart from what the product does. |
| Validation status | The level and its evidence belong to the technical side. `reviewer` is who answers for the package's line; it is no adviser's confirmation of this shop. `CapabilityAnswer::toArray()` keeps an answer with its revision. |

## Law and behaviour apart

A `StatutoryRequirement` records what a law asks for, with its entry in [Legal basis](legal-basis.md). It has no level,
and an answer never mentions it. An empty list means that no requirement is recorded, not that there is none.
