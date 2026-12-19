<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Elcreator\aFina\Support\WordingCheck;

/** @return list<string> the rules a text breaks */
function afinaWordingRules(string $text, string $format = WordingCheck::MARKDOWN): array
{
    return array_map(static fn (string $hit): string => preg_replace('/^\d+ \[([a-z-]+)\].*$/s', '$1', $hit), WordingCheck::text($text, $format));
}

it('finds no unsupported claim in the published files of aFina', function () {
    expect(WordingCheck::package(afinaPath()))->toBe([])
        ->and(WordingCheck::files(afinaPath()))->toHaveKeys(['README.md', 'docs/wording.md', 'docs/integration/operator.md', 'lang/en/global.php', 'config/aFina.php', 'skills/afina/SKILL.md', 'views/manager/tabs/documents.blade.php']);
});

it('finds no unsupported claim in a rendered manager page', function () {
    afinaDocumentsWire(afinaManagerBoot());
    afinaDocRegistry()->record(afinaDocInvoice());
    $page = (string) afinaManagerGet(['tab' => 'documents', 'order' => '42'])->getContent();

    expect($page)->toContain('FA-2027-0001')
        ->and(WordingCheck::text($page, WordingCheck::HTML))->toBe([])
        ->and(afinaWordingRules(str_replace('FA-2027-0001', 'legally <b>compliant</b>', $page), WordingCheck::HTML))->toContain('compliance');
});

it('refuses a claim the software cannot support', function (string $text, string $rule) {
    expect(afinaWordingRules($text))->toBe([$rule]);
})->with([
    'certification' => ['This module is certified by the tax office.', 'certification'],
    'approval' => ['Approved by the Slovak Financial Administration.', 'certification'],
    'compliance' => ['Creates legally compliant invoices.', 'compliance'],
    'compliance, wrapped and emphasised' => ["Creates legally\n**compliant** invoices.", 'compliance'],
    'compliance with a citation' => ['Fully compliant under § 76.', 'compliance'],
    'ensured compliance' => ['Ensures full compliance for every order.', 'compliance'],
    'VAT' => ['Every order gets the correct VAT rate.', 'tax'],
    'cross-border' => ['Applies the right tax treatment to cross-border sales.', 'tax'],
    'refund' => ['Refunds are guaranteed accurate.', 'accuracy'],
    'voucher' => ['Tax on a voucher is required by law only when it is spent.', 'obligation'],
    'adviser' => ['No accountant needed.', 'adviser'],
    'quoted' => ['Our invoices are "legally compliant".', 'compliance'],
    'a "not only" is no denial' => ['Not only fast but legally compliant.', 'compliance'],
    'a "never miss" is no denial' => ['Never miss a deadline with fully compliant invoices.', 'compliance'],
    'a denial of something else' => ['Never open a spreadsheet again: guaranteed accurate books.', 'accuracy'],
    'a denied quality beside the claim' => ['Not slow and legally compliant.', 'compliance'],
    'a denied quality before the claim' => ['Not a slow tool for legally compliant invoices.', 'compliance'],
    'a claim after a denial' => ['aFina does not certify anything and is legally compliant.', 'compliance'],
    'a reason after a denial' => ['Does not promise discounts because prices have the correct tax.', 'tax'],
    'a claim after a dash' => ["Doesn't guarantee speed \u{2013} guaranteed accurate books.", 'accuracy'],
    'a claim after a hyphen' => ["Doesn't guarantee speed - guaranteed accurate books.", 'accuracy'],
]);

it('accepts facts, API requirements, sourced obligations, denials and questions', function (string $text) {
    expect(WordingCheck::text($text))->toBe([]);
})->with([
    'API requirement' => ['The invoice API requires a tax code.'],
    'sourced API requirement' => ['The API accepts only these VAT rates: 0, 5, 19, 23 ([reference](https://example.com/api)).'],
    'technical error' => ['The VAT rate 21 is not one the account allows (`tax.allowed_rates`). Map the tax rate and retry.'],
    'sourced obligation' => ['The invoice is legally required within 15 days (SK 222/2004 § 73).'],
    'sourced certification' => ['The access point is certified by OpenPeppol: https://example.com/register'],
    'denial' => ["aFina does **not** certify or guarantee compliance with any\nlaw, and never says a deadline is legally right."],
    'denied result' => ['The module is not certified, nor is it legally binding. A PDF is not yet legally valid.'],
    'denied object' => ['It does not certify an invoice as legally valid. No promise that a rate is the correct tax rate.'],
    'denied tax' => ["aFina doesn't decide the correct tax rate."],
    'question to an adviser' => ['Ask your accountant for the correct tax rate on digital goods.'],
    'question' => ['Which is the right VAT rate for a voucher?'],
    'condition' => ['Cancel the original only when the law says so.'],
    'VAT' => ['Orders to Austria use the rate mapped for AT.'],
    'voucher' => ['Ask your accountant when tax should be recorded and which account holds unused balances.'],
    'refund' => ['The refund is recorded; the credit note waits for your accountant.'],
    'cross-border' => ['Sends the order as reverse charge when the buyer has a VAT ID and you mapped that treatment.'],
    'technical guarantee' => ['The order of events is guaranteed, and the transaction guarantees a correct balance.'],
    'profile id' => ['profile: urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0'],
    'profession' => ['A certified accountant signs the report. The TLS certificate is valid.'],
]);

it('tells the bad examples of the guide from a claim', function () {
    $guide = (string) file_get_contents(afinaPath('docs/wording.md'));
    $unmarked = preg_replace('~<!-- /?wording:examples -->~', '', $guide);

    expect(WordingCheck::text($guide))->toBe([])
        ->and(array_values(array_unique(afinaWordingRules($unmarked))))->toEqualCanonicalizing(['tax', 'compliance', 'accuracy', 'certification'])
        ->and(afinaWordingRules($guide . "\nThis module is certified by the tax office.\n"))->toBe(['certification'])
        ->and(afinaWordingRules("<!-- wording:examples -->\nLegally compliant, with an end marker missing.\n"))->toBe(['compliance']);
});

it('reads language files, comments and views, and names the line', function () {
    $php = "<?php\n\n// Off by default. Keeps the shop\n// compliant with tax law.\nreturn [\n    'a' => 'The tax rate of :country',\n    'b' => 'Invoices are guaranteed '\n        . 'accurate.',\n];\n";
    $view = "<p class=\"x\">{{ \$ui->t('a') }}</p>\n<a href=\"{{ \$ui->url() }}\"\n   title=\"Legally valid\">Open</a>\n{{-- legally valid --}}\n<td>Legally</td><td>valid</td>\n"
        . "<p>Legally required: <a href=\"https://example.com/act\">the act</a></p>";

    expect(WordingCheck::text($php, WordingCheck::PHP))->toHaveCount(2)
        ->and(WordingCheck::text($php, WordingCheck::PHP)[0])->toStartWith('3 [compliance]')
        ->and(WordingCheck::text($php, WordingCheck::PHP)[1])->toStartWith('7 [accuracy] "guaranteed accurate"')
        ->and(WordingCheck::text($view, WordingCheck::HTML))->toHaveCount(1)
        ->and(WordingCheck::text($view, WordingCheck::HTML)[0])->toStartWith('3 [legal-result] "Legally valid"');
});

it('names the line of a claim that follows long links and emphasis', function () {
    $text = "See [the reference](https://example.com/a/very/long/address/that/is/no/prose), **read** `it`\nand note this:\ninvoices are legally\ncompliant.\n";
    $view = "<p>See <a href=\"https://example.com/a/very/long/address/that/is/no/prose\">it</a>\nand note this:\ninvoices are legally compliant.</p>";

    expect(WordingCheck::text($text)[0])->toStartWith('3 [compliance] "legally compliant"')
        ->and(WordingCheck::text($view, WordingCheck::HTML)[0])->toStartWith('3 [compliance]');
});

it('checks another package by its folder', function () {
    $root = sys_get_temp_dir() . '/afina-wording-' . getmypid();
    $files = [
        'README.md' => "# Example\r\n\r\nFully compliant.\r\n",
        'lang/en/global.php' => "<?php\n\nreturn ['a' => 'The API requires a tax code.'];\n",
        'docs/legal-basis.md' => <<<'MD'
            # Legal basis

            **unverified** marks an entry that was not checked. The law requires it.

            ## LB-EX-1: sourced

            - § 1 of the act
            - The law requires a number.
            - Certified by the tax office.

            ## Country

            ### LB-EX-2: legally required, no source

            - The law requires a date (§ to be found), see LB-EX-1 in docs/legal-basis.md.

            ### LB-EX-3: no source either (**unverified**)

            - The law requires a name.

            ### LB-EX-4: a link

            - The law requires an address.
            - **Source:** https://example.com/act

            ## Owner questions

            - The law requires a stamp.
            MD,
        'composer.json' => '{"description": "Audit-proof invoices"}',
    ];

    try {
        foreach ($files as $file => $content) {
            is_dir(dirname($root . '/' . $file)) || mkdir(dirname($root . '/' . $file), 0775, true);
            file_put_contents($root . '/' . $file, $content);
        }

        $found = WordingCheck::package($root);
    } finally {
        foreach (array_keys($files) as $file) {
            @unlink($root . '/' . $file);
        }

        array_map('rmdir', array_filter([$root . '/lang/en', $root . '/lang', $root . '/docs', $root], 'is_dir'));
    }

    $places = array_map(static fn (string $hit): string => preg_replace('/\].*$/s', ']', $hit), $found);

    expect($places)->toBe([
        'README.md:3 [compliance]',
        'docs/legal-basis.md:3 [obligation]',
        'docs/legal-basis.md:9 [certification]',
        'docs/legal-basis.md:13 [obligation]',
        'docs/legal-basis.md:15 [obligation]',
        'docs/legal-basis.md:28 [obligation]',
        'composer.json description:1 [accuracy]',
    ]);
});
