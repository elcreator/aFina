# Wording

How to write about tax, law and money in labels, help, errors, docs, emails and exports. The reader is a shop owner who
will act on the text. They need to know what a setting does and which question to take to an adviser. The software knows
its settings and what a service answered; it does not know which law applies to a sale.

## Say which kind of statement it is

| Kind | What it is | Write it like this |
| --- | --- | --- |
| Observed fact | Something the software read or did | "Zoho reports this invoice as paid on 14 January." |
| Configured rule | What a setting makes the software do | "Orders to Austria use the rate mapped for AT." |
| Connector requirement | A limit of the service, verified in its documentation or by its answer | "The invoice API requires a tax code." |
| Illustrative calculation | Numbers made up to explain something | "Example with a made-up rate of 10 %: 50.00 + 5.00 tax." |
| Decision needing advice | What the software cannot know | "Ask your accountant which rate applies to digital goods sold to Austria." |

## Before and after

<!-- wording:examples -->

| Topic | Instead of | Write |
| --- | --- | --- |
| VAT | Applies the correct VAT rate for every country. | Uses the rate you mapped for the buyer's country. An order without a mapped rate stops and says so. |
| Invoice | Creates legally compliant invoices. | Creates the invoice in the connected service with the buyer, lines and tax codes of the order. |
| Voucher | Gift cards are tax-free until they are used. | Records the sale of a gift card with the tax code you mapped for it. Ask your accountant when tax should be recorded and which account holds the unused balances. |
| Refund | Automatically corrects your VAT after a refund. | Records the refund. The credit note is a draft until your accountant issues it. |
| Cross-border | Reverse charge is handled for you. | Sends the order as reverse charge when the buyer has a VAT ID and you mapped that treatment. Ask your tax adviser which sales qualify. |
| Reconciliation | Your books are guaranteed accurate. | Compared 120 invoices with the service on 14 January: 118 match, 2 differ. |
| Certification | Certified by the tax office. | Remove it, or name who certified what and link the register. |
| Obligation | You are legally required to keep invoices. | Invoices are kept for 10 years (SK 222/2004 § 76). |

<!-- /wording:examples -->

## Rules

- **Keep specific errors specific.** "The service refused the tax code `V23`" is better than a general remark about tax.
  Verified API limits need no disclaimer.
- **Keep obligations and deadlines, with their source.** Cite the act and section, a link, or the entry of the package's
  `docs/legal-basis.md`, in the same paragraph. Without a source, write the question instead.
- **An open decision says three things:** the question, whom to ask, and what goes on meanwhile. "Ask your accountant
  which account holds unused gift card balances. Cards can be sold and spent meanwhile; only the export of their sales
  waits."
- **Name a fitting adviser:** the accountant for booking, periods and documents, a tax adviser for rates, exemptions and
  cross-border sales, a data-protection adviser for personal data, the provider's support for its API.
- **Label made-up numbers**, and never turn one into a default. A setting without a verified value stays empty and says
  what happens until it is set.
- **A simulated result is not an outcome.** Say "the test service accepted it", not "the invoice was issued".

## Checklist

For every new label, help text, email, export or page of docs:

1. Can the reader tell which of the five kinds each statement is?
2. Does each obligation or deadline have a source next to it?
3. Is each example rate or amount labelled, and is none of them a default?
4. Does each open decision have a concrete question, an adviser and what can continue?
5. Does the check below pass?

## The check

`Support\WordingCheck` finds the common claim phrases: promised compliance or accuracy, certification, a "correct" tax,
obligations without a source and texts that make the accountant unnecessary. It works on phrases and in English only, so it cannot replace
the checklist. It accepts:

- a denial of the claim itself: "is not certified", "does not certify compliance with any law". A denial of something
  else, or one before "and" or "but", does not count: repeat it beside the claim or write two sentences;
- an obligation, a legal result or a certification with a provision or a link in the same paragraph;
- an obligation or a legal result in an `LB-` entry of `docs/legal-basis.md` that has a provision or a link anywhere in
  the entry, or is marked **unverified**. The ID of an entry is no source inside that file;
- a tax or legal question, or one sent to an adviser;
- a limit of an API, which matches no phrase.

Wording shown as a bad example, as in the table above, goes between `<!-- wording:examples -->` and
`<!-- /wording:examples -->`. Quotation marks alone do not exempt a phrase. Do not use the markers to silence a claim.

The check does not open a source: whoever reviews the text reads whether it supports the statement beside it.

A package built on aFina adds the check to its own suite. `package()` reads the README, CHANGELOG, SECURITY, `docs/`,
`skills/`, `lang/en/`, `config/`, the views and the Composer description; `text()` reads one generated page, email or
export:

```php
<?php

use Elcreator\aFina\Support\WordingCheck;

it('makes no unsupported legal or tax claim', function () {
    expect(WordingCheck::package(dirname(__DIR__, 2)))->toBe([])
        ->and(WordingCheck::text($renderedPage, WordingCheck::HTML))->toBe([])
        ->and(WordingCheck::text($mailText))->toBe([]);
});
```

To try it on any package without a suite, run `php tests/wording.php /path/to/package` in the aFina checkout.
