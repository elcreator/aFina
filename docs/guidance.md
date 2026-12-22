# Guidance by country and registration

A rule that fits a Slovak VAT payer can mislead a shop registered elsewhere, or the same shop after the rule changed.
Guidance is therefore kept per jurisdiction, registration, topic and day, in versions, with the sources that were read.
The manager shows it in the [help beside a setting](settings-help.md), closed until opened. It comes with the installed
packages: nothing is looked up online. It fills in no setting and decides no tax treatment.

**No accountant or tax adviser has reviewed the guidance aFina ships.** The provisions were read in the official
collections of laws and are quoted in [Legal basis](legal-basis.md). The manager says so beside each text.

## Stating your registrations

Ask your accountant where your company is registered and as what, and write it in the config file:

```php
'guidance' => ['registrations' => [
    ['jurisdiction' => 'SK', 'registration' => 'vat_payer'],
    ['jurisdiction' => 'CZ', 'registration' => 'vat_payer'],
]],
```

With several registrations the texts are shown side by side. Which one a sale belongs to is a question for your tax
adviser. Without any entry, all available texts are offered by name and none is chosen. The language of the page, the
currency and the country of a customer are never used, and a country without a registration selects nothing.

The manager shows the text that covers today. Texts for earlier and later days are below it, each with its days. The day
that counts is that of the event the text names, such as the supply or the return.

## What keeps a text from being relied on

| Gap | Meaning |
| --- | --- |
| `context_missing` | The country or the registration is not stated. |
| `not_covered` | No installed package has guidance for the case. It does not mean that nothing applies. |
| `not_effective` | There is guidance, for other days only. |
| `overlapping` | Several texts cover the case. All are shown and none is preferred. |
| `unreadable` | The guidance of a package was refused, so something may be missing. `GuidanceLibrary::errors()` says why. |
| `source_unverified` | A source was never compared with the official text. |
| `unreviewed` | No accountant or tax adviser has reviewed the text. |
| `review_overdue` | The sources should have been read again by now. The law may or may not have changed. |
| `future_text` | The text starts after today. It may change before it applies. |
| `superseded` | A later version of the same id takes over on a day this one covers. |
| `withdrawn` | The package withdrew the text, with a day and a reason. |

Each is explained beside the text and points to the accountant.

## Outdated guidance

Whether a version can be relied on today is derived from what the package ships and the day of the clock, never from
an online lookup. `GuidanceLibrary::freshness()` lists what speaks against it:

| State | When |
| --- | --- |
| `withdrawn` | `withdrawnOn` is today or earlier. The version stays for the decisions that used it. |
| `superseded` | A higher version of the same id covers the day too. On a day before it takes over, the older version is as it was. |
| `unverified` | A source has no day of the check. |
| `review_overdue` | `reviewBy` is before today and the version has not ended. A missed day shows that nobody has read the sources again, not that the law changed. A version that ended before today is read for past events only and is not asked to be read again. |
| `future` | The version starts after today. |

Beside a text that has any of them the manager shows the warning, the reason of a withdrawal, the question for the
accountant or tax lawyer, and no made-up example. For every source it shows the issuing authority (`authority` of the
source, such as the legal portal that publishes the act), the official link, the jurisdiction, the version read and
the day it was read. `GuidanceAnswer::suggestions()` is empty and `questions()` has the questions while anything speaks
against relying on the text, so no package should build a suggestion from it. Nothing here changes a setting or an issued
record, and the earlier versions stay available through `GuidanceLibrary::version()` with the sources they had.

Whether a link answers is another matter. An address that does not answer says nothing about the text, and a page that
loads proves nothing about its content: only reading the source (below) verifies it.

## What aFina ships

| Version | From | Until | Sources | Read again by | Reviewed by |
| --- | --- | --- | --- | --- | --- |
| `afina.sk_vat_payer.invoice_date@1` | 2026-01-01 | 2026-12-31 | LB-SK-VAT-72, LB-SK-VAT-73-1A | 2027-06-30 | nobody |
| `afina.sk_vat_payer.invoice_date@2` | 2027-01-01 | 2030-06-30 | LB-SK-VAT-72, LB-SK-VAT-73-1A, LB-SK-VAT-85O-6 | 2027-06-30 | nobody |
| `afina.sk_vat_payer.invoice_date@3` | 2030-07-01 | - | LB-SK-VAT-72, LB-SK-VAT-73-1A-2030 | 2027-06-30 | nobody |
| `afina.sk_vat_payer.refund_correction@1` | 2026-01-01 | 2026-12-31 | LB-SK-VAT-25-1, LB-SK-VAT-73-1E | 2027-06-30 | nobody |
| `afina.sk_vat_payer.refund_correction@2` | 2027-01-01 | 2030-06-30 | LB-SK-VAT-25-1, LB-SK-VAT-73-1E, LB-SK-VAT-85O-6 | 2027-06-30 | nobody |
| `afina.sk_vat_payer.refund_correction@3` | 2030-07-01 | - | LB-SK-VAT-25-1, LB-SK-VAT-73-1E-2030 | 2027-06-30 | nobody |
| `afina.cz_vat_payer.invoice_date@1` | 2026-01-01 | - | LB-CZ-VAT-28-1, LB-CZ-VAT-28-8, LB-CZ-VAT-21 | 2027-06-30 | nobody |
| `afina.cz_vat_payer.refund_correction@1` | 2026-01-01 | - | LB-CZ-VAT-42, LB-CZ-VAT-42-5 | 2027-06-30 | nobody |

The first day is that of the oldest text that was read, not the day the rule began. Not covered are advances, sales to
consumers and to other countries, exempt sales, rates, other registrations and other countries. Each text lists its own
limits.

## Adding guidance in a package

```php
<?php

use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\StatutoryRequirement;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Guidance\GuidanceLibrary;
use Elcreator\aFina\Guidance\GuidanceRecord;
use Elcreator\aFina\Guidance\GuidanceStatement;
use Elcreator\aFina\Guidance\GuidanceTopic;

$this->callAfterResolving(GuidanceLibrary::class, static fn (GuidanceLibrary $library) => $library->register('aexample', static fn () => [
    new GuidanceRecord(
        id: 'aexample.xx_vat_payer.invoice_date',               // starts with the name registered above
        version: 1,
        topic: GuidanceTopic::parse('invoice/sale'),            // area and transaction type of the capabilities
        jurisdiction: 'XX',
        registration: 'vat_payer',
        title: 'aExample::guidance.invoice_title',
        question: 'aExample::guidance.invoice_question',        // for the accountant
        statements: [
            GuidanceStatement::law(new StatutoryRequirement(    // the entry of your docs/legal-basis.md
                id: 'LB-XX-VAT-1',
                area: CapabilityArea::INVOICE,
                jurisdiction: 'XX',
                summary: 'The invoice is made out within 10 days.',
                provision: 'Act 1/2020 § 1',
                version: 'text in force on 2026-01-01',
                source: 'https://law.example/1-2020',
                checkedOn: '2026-12-01',
                transaction: TransactionType::SALE,
                language: 'en',
            ), 'aExample::guidance.invoice_10_days'),
            GuidanceStatement::product('aExample::guidance.invoice_product'),
            GuidanceStatement::example('aExample::guidance.invoice_example'),
        ],
        limits: ['aExample::guidance.limit_advance'],
        effectiveFrom: '2026-01-01',
        reviewBy: '2027-06-30',
    ),
]));
```

- **Three kinds of statement.** `law` repeats what the source says and cites the provision in the text. `product` says what
  your software does or does not do. `example` uses made-up facts and no real customer. The manager names the kind.
- **One registration per record.** Write another record for a seller who is no VAT payer or has another country. A part of
  a country (`CA-QC`) is a jurisdiction of its own.
- **Days.** Every source covers all days of the record. Do not start earlier than the text you read.
- **Sources and translations are apart.** The provision, version, address and day of the check are in the record. The texts
  are translation keys. Without a translation the English text is shown, and the manager says so.
- **Reviewer.** Name the accountant or tax adviser who agreed to answer for the text, with the day. Whoever read the
  source for you is no reviewer. Leave both empty until then.
- Refused guidance never breaks the site: the package has none, and every answer carries `unreadable`.

Name the topic in the help of your settings with `topics`, see [Help beside settings](settings-help.md).

## Updating guidance

Do this by the day in `reviewBy`, and whenever an act is amended:

1. **Read each source** in the official collection, in the text in force and in every text already published for later days.
   A page that loads proves nothing about its content.
2. **Nothing changed:** bring `Checked` in `docs/legal-basis.md` and `checkedOn` up to date in a new version of the record
   with a later `reviewBy`. The earlier version keeps the day it was written with.
3. **A rule changes:** add an entry to `docs/legal-basis.md` and the next version of the record from the first day of the
   change, with texts under new keys. Do not edit the earlier version, also not its last day: on a day that two versions
   of an id cover, the higher one applies.
4. **A text was wrong:** add a version for the same days. It replaces the wrong one for every new question, while
   decisions made with the wrong one still show what was read.
5. **A reviewer agreed:** add `reviewer` and `reviewedOn` to the version they read. A later version starts without a
   reviewer.
6. Run the check below and add the fingerprint of the new version.

**Withdraw** a text that must no longer be relied on, such as one for a repealed provision with no replacement, by adding
`withdrawnOn` and `withdrawnReason` to that version. Neither changes its fingerprint; `GuidanceCheck` asks for an English text of the reason. Naming the `authority` of a source
does not either. **Replace** a text by the next version of the id (steps 3 and 4), which supersedes it for its days.

Never remove a released version. A decision refers to it.

## The maintainers' report

```
php artisan afina:guidance:report [--on=2026-12-19] [--locale=sk] [--links] [--json] [--strict]
```

The report reads packaged data only, so it works offline and gives the same result for the same day and the same
installation. `--on` fixes the day. It lists:

| Finding | Meaning |
| --- | --- |
| `review_overdue`, `unverified`, `withdrawn`, `superseded`, `future` | The states above. A withdrawn one is only listed as withdrawn. |
| `source_incomplete` | A source has no address, provision or authority. |
| `translation_missing` | A language has fewer of the texts of a version than English. |
| `translation_lagging` | All texts exist, but the translation was made from an older revision, or no revision is recorded. |
| `link_broken` | Only with `--links`: an official address did not answer. It is listed in its own section and never changes the state of a text. |
| `unreadable` | The guidance of a package was refused. |

`--strict` fails while a finding needs action (not `superseded`, `future` and `withdrawn`). In a package's tests,
`GuidanceReport::build()` takes the released fingerprints and the package root as well, and adds `changed` (a released
version was edited or is gone) and `legal_basis` (a source differs from `docs/legal-basis.md`), as `GuidanceCheck` finds them.

A translation records the revision it was made from beside its texts, in the same language file as the title of the
version: `'_revisions' => ['afina.sk_vat_payer.invoice_date@1' => '0123456789abcdef']`, with the value of
`GuidanceCheck::fingerprint($record, $english)` at the time. The report calls a translation lagging when the value differs
from today's. A version with a plain-text title, which has no language file, keeps its revisions in `aFina::guidance_revisions` (a title
like `group.key` without a namespace, in `group`). That shared file is a fallback for titles that exist already: give
translated guidance of a package a namespaced title (`package::file.key`), so the package ships its revisions with its
translations and its own updates or vendor overrides do not touch another package's records.

In your test suite, `GuidanceCheck` finds texts without English wording, sources that differ from
`docs/legal-basis.md`, and released versions that were changed or removed. It opens no address:

```php
<?php

use Elcreator\aFina\Guidance\Testing\GuidanceCheck;

$english = static fn (string $key): string => trans()->has($key, 'en', false) ? trans()->get($key, [], 'en') : '';

expect(GuidanceCheck::problems($records, dirname(__DIR__, 2), $english, [
    'aexample.xx_vat_payer.invoice_date@1' => '0123456789abcdef',       // GuidanceCheck::fingerprint($record, $english)
]))->toBe([]);
```

## Asking and keeping an answer

```php
<?php

use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Guidance\GuidanceLibrary;

$library = app(GuidanceLibrary::class);
$answer = $library->ask(new CapabilityQuery(CapabilityArea::ADJUSTMENT, TransactionType::REFUND, 'SK', 'vat_payer', day: '2027-01-15'));

$answer->records;    // the versions that cover the day; more than one: they overlap
$answer->gaps;       // why not to rely on it
$answer->others;     // versions for other days
$answer->toArray();  // keep it with a decision: ref, sources, days and gaps

$library->version('afina.sk_vat_payer.refund_correction@1');    // the text and sources of an earlier decision
```

aFina stores no answer itself. A package that records a decision keeps `toArray()` with it, so the version and its sources
stay known after an update.
