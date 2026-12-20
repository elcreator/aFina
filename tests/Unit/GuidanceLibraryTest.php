<?php

require_once __DIR__ . '/../connections.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Capabilities\CapabilityArea as Area;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\InvalidCapabilityException;
use Elcreator\aFina\Capabilities\KernelRequirements;
use Elcreator\aFina\Capabilities\StatutoryRequirement;
use Elcreator\aFina\Capabilities\TransactionType as Type;
use Elcreator\aFina\Guidance\GuidanceAnswer;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\GuidanceGap as Gap;
use Elcreator\aFina\Guidance\GuidanceKind;
use Elcreator\aFina\Guidance\GuidanceLibrary;
use Elcreator\aFina\Guidance\GuidanceRecord;
use Elcreator\aFina\Guidance\GuidanceStatement as Says;
use Elcreator\aFina\Guidance\GuidanceTopic;
use Elcreator\aFina\Guidance\KernelGuidance;
use Elcreator\aFina\Guidance\SettingHelp;
use Elcreator\aFina\Guidance\Testing\GuidanceCheck;

/**
 * Every version of aFina's own guidance, as released. A failing line means that a released version was edited: add the
 * next version instead and its line here (docs/guidance.md). Only a corrected spelling may replace a value.
 */
const AFINA_RELEASED_GUIDANCE = [
    'afina.cz_vat_payer.invoice_date@1' => 'ac6446f2c07289a7',
    'afina.cz_vat_payer.refund_correction@1' => 'ab115d654d76daeb',
    'afina.sk_vat_payer.invoice_date@1' => '6dad3fb50621f92e',
    'afina.sk_vat_payer.invoice_date@2' => '8df12710307009e2',
    'afina.sk_vat_payer.invoice_date@3' => '12c6d82e0e15a9dc',
    'afina.sk_vat_payer.refund_correction@1' => 'a9f6ccb110b29044',
    'afina.sk_vat_payer.refund_correction@2' => 'f5da0660d5eb0313',
    'afina.sk_vat_payer.refund_correction@3' => 'd98cac2c0bc3c276',
];

beforeEach(function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaGuideLaw(array $override = []): StatutoryRequirement
{
    return new StatutoryRequirement(...$override + [
        'id' => 'LB-XX-1', 'area' => Area::INVOICE, 'jurisdiction' => 'SK', 'summary' => 'Invoices have a period.', 'provision' => 'Act 1/2020 § 1',
        'version' => 'text in force on 2026-01-01', 'source' => 'https://law.example/1', 'checkedOn' => '2026-12-01', 'transaction' => Type::SALE,
    ]);
}

function afinaGuide(int $version = 1, array $override = []): GuidanceRecord
{
    return new GuidanceRecord(...$override + [
        'id' => 'books.sk_vat_payer.invoice', 'version' => $version, 'topic' => GuidanceTopic::parse('invoice/sale'), 'jurisdiction' => 'SK', 'registration' => 'vat_payer',
        'title' => 'Invoices', 'question' => 'Which day counts?', 'statements' => [Says::law(afinaGuideLaw(), "Rule {$version} (§ 1).")],
        'limits' => ['Advances.'], 'effectiveFrom' => '2026-01-01', 'reviewBy' => '2027-06-30',
    ]);
}

function afinaGuideLibrary(GuidanceRecord ...$records): GuidanceLibrary
{
    $library = new GuidanceLibrary();
    $library->register('books', static fn () => array_values($records));

    return $library;
}

function afinaGuideKernel(): GuidanceLibrary
{
    $library = new GuidanceLibrary();
    $library->register(KernelGuidance::PACKAGE, KernelGuidance::records(...));

    return $library;
}

function afinaGuideAsk(GuidanceLibrary $library, string $day = '2026-12-19', string $jurisdiction = 'SK', ?string $registration = 'vat_payer', Area $area = Area::INVOICE, Type $type = Type::SALE): GuidanceAnswer
{
    return $library->ask(new CapabilityQuery($area, $type, $jurisdiction, $registration, day: $day));
}

/** @return list<string> */
function afinaGuideRefs(GuidanceAnswer $answer): array
{
    return array_map(static fn (GuidanceRecord $r) => $r->ref(), $answer->records);
}

/** The English text of a key of aFina; plain text as it is. */
function afinaGuideEnglish(string $text): string
{
    static $lines = null;
    $lines ??= require afinaPath('lang/en/guidance_records.php');

    return str_starts_with($text, 'aFina::') ? (string) ($lines[substr($text, strlen('aFina::guidance_records.'))] ?? '') : $text;
}

it('changes from one version to the next on the first day of the new rule', function (string $day, string $version, string $provision, string $text) {
    $answer = afinaGuideAsk(afinaGuideKernel(), $day, area: Area::ADJUSTMENT, type: Type::REFUND);
    $laws = array_filter($answer->records[0]->statements, static fn (Says $s) => $s->kind === GuidanceKind::LAW);

    expect(afinaGuideRefs($answer))->toBe(["afina.sk_vat_payer.refund_correction@{$version}"])
        ->and(end($laws)->source->provision)->toContain($provision)
        ->and(afinaGuideEnglish(end($laws)->text))->toContain($text)
        ->and($answer->others)->toHaveCount(2);
})->with([
    'the last day of 2026' => ['2026-12-31', '1', '§ 73 ods. 1 písm. e)', '15 days from the end of the calendar month'],
    'the first day of the e-invoice' => ['2027-01-01', '2', '§ 85o ods. 6 písm. c)', '15 days from the end of that month'],
    'the last day of the old period' => ['2030-06-30', '2', '§ 85o ods. 6 písm. c)', '15 days from the end of that month'],
    'the first day of the new period' => ['2030-07-01', '3', '§ 73 ods. 1 písm. e)', 'within ten days from the day'],
]);

it('keeps the version and the sources a decision was made with', function () {
    $kept = afinaGuideAsk(afinaGuideLibrary(afinaGuide()))->toArray();
    $changed = afinaGuide(2, ['effectiveFrom' => '2027-01-01', 'statements' => [
        Says::law(afinaGuideLaw(['provision' => 'Act 9/2026 § 2', 'version' => 'text in force on 2027-01-01', 'source' => 'https://law.example/9']), 'Rule 2 (§ 2).'),
    ]]);
    $library = afinaGuideLibrary(afinaGuide(), $changed);
    $then = $library->version($kept['guidance'][0]['ref']);

    // The old version had no last day: the newer one takes over on its first day, without an edit of the old one.
    expect(afinaGuideRefs(afinaGuideAsk($library, '2027-01-01')))->toBe(['books.sk_vat_payer.invoice@2'])
        ->and(afinaGuideAsk($library, '2026-12-31')->toArray()['guidance'])->toBe($kept['guidance'])
        ->and($then->toArray())->toBe($kept['guidance'][0])
        ->and($then->statements[0]->text)->toBe('Rule 1 (§ 1).')
        ->and($kept['guidance'][0]['sources'])->toBe([['id' => 'LB-XX-1', 'provision' => 'Act 1/2020 § 1', 'version' => 'text in force on 2026-01-01', 'source' => 'https://law.example/1', 'checked_on' => '2026-12-01']])
        ->and($kept['gaps'])->toBe(['unreviewed'])
        ->and($library->version('books.sk_vat_payer.invoice@3'))->toBeNull();
});

it('selects nothing without both the country and the registration, and never takes another one', function (string $jurisdiction, ?string $registration, Gap $gap) {
    $answer = afinaGuideAsk(afinaGuideKernel(), jurisdiction: $jurisdiction, registration: $registration);

    expect($answer->records)->toBe([])->and($answer->others)->toBe([])
        ->and($answer->gaps)->toBe([$gap])->and($answer->settled())->toBeFalse();
})->with([
    'nothing stated' => ['', null, Gap::CONTEXT_MISSING],
    'a country alone' => ['SK', null, Gap::CONTEXT_MISSING],
    'a country with an empty registration' => ['SK', '', Gap::CONTEXT_MISSING],
    'a registration alone' => ['', 'vat_payer', Gap::CONTEXT_MISSING],
    'an unsupported country' => ['AT', 'vat_payer', Gap::NOT_COVERED],
    'another registration' => ['SK', 'non_vat_payer', Gap::NOT_COVERED],
    'a part of a country' => ['SK-BL', 'vat_payer', Gap::NOT_COVERED],
]);

it('says what speaks against relying on a text', function (array $override, string $day, array $gaps) {
    $answer = afinaGuideAsk(afinaGuideLibrary(afinaGuide(1, $override + ['reviewer' => 'J. Example', 'reviewedOn' => '2026-12-05'])), $day);

    expect($answer->gaps)->toBe($gaps)->and($answer->settled())->toBe($gaps === []);
})->with([
    'reviewed and in time' => [[], '2026-12-19', []],
    'reviewed, for the past' => [[], '2026-01-01', []],
    'nobody reviewed it' => [['reviewer' => '', 'reviewedOn' => null], '2026-12-19', [Gap::UNREVIEWED]],
    'due today' => [['reviewBy' => '2026-12-19'], '2026-12-19', []],
    'overdue since today' => [['reviewBy' => '2026-12-18'], '2026-12-19', [Gap::REVIEW_OVERDUE]],
    // The reading of the sources is as old for a past event as for one of today.
    'overdue, for the past' => [['reviewBy' => '2026-12-18'], '2026-01-01', [Gap::REVIEW_OVERDUE]],
    'a source nobody checked' => [['statements' => [Says::law(afinaGuideLaw(['checkedOn' => null]), 'Rule (§ 1).')]], '2026-12-19', [Gap::SOURCE_UNVERIFIED]],
    'before its first day' => [[], '2025-12-31', [Gap::NOT_EFFECTIVE]],
    'after its last day' => [['effectiveUntil' => '2026-06-30'], '2026-12-19', [Gap::NOT_EFFECTIVE]],
]);

it('keeps the versions of other days out of the answer, and shows them apart', function () {
    $answer = afinaGuideAsk(afinaGuideLibrary(afinaGuide(1, ['effectiveUntil' => '2026-06-30'])));

    expect($answer->records)->toBe([])->and($answer->others[0]->ref())->toBe('books.sk_vat_payer.invoice@1')->and($answer->toArray()['guidance'])->toBe([]);
});

it('shows every text that covers a case instead of picking one', function () {
    $library = afinaGuideLibrary(afinaGuide(), afinaGuide(1, ['id' => 'books.sk_vat_payer.all_invoices', 'topic' => new GuidanceTopic(Area::INVOICE, Type::ANY),
        'statements' => [Says::law(afinaGuideLaw(['transaction' => Type::ANY]), 'Another rule (§ 1).')]]));
    $answer = afinaGuideAsk($library);

    expect(afinaGuideRefs($answer))->toBe(['books.sk_vat_payer.all_invoices@1', 'books.sk_vat_payer.invoice@1'])
        ->and($answer->gaps)->toBe([Gap::OVERLAPPING, Gap::UNREVIEWED])
        // Only the general one is about an advance.
        ->and(afinaGuideRefs(afinaGuideAsk($library, type: Type::ADVANCE)))->toBe(['books.sk_vat_payer.all_invoices@1']);
});

it('answers for each of several registrations apart', function () {
    $library = afinaGuideKernel();

    expect(afinaGuideRefs(afinaGuideAsk($library)))->toBe(['afina.sk_vat_payer.invoice_date@1'])
        ->and(afinaGuideRefs(afinaGuideAsk($library, jurisdiction: 'CZ')))->toBe(['afina.cz_vat_payer.invoice_date@1']);
});

it('leaves out the guidance of a package that is refused and says that something may be missing', function () {
    $library = afinaGuideLibrary(afinaGuide());
    $library->register('broken', static fn () => throw new RuntimeException('a secret'));
    $library->register('foreign', static fn () => [afinaGuide()]);
    $library->register('doubled', static fn () => [afinaGuide(1, ['id' => 'doubled.a']), afinaGuide(1, ['id' => 'doubled.a'])]);
    $library->register('moved', static fn () => [afinaGuide(1, ['id' => 'moved.a']), afinaGuide(2, ['id' => 'moved.a', 'registration' => 'non_vat_payer'])]);
    $library->register('twice', static fn () => [afinaGuide(1, ['id' => 'twice.a'])]);
    $library->register('twice', static fn () => [afinaGuide(1, ['id' => 'twice.a'])]);

    expect(array_keys($library->errors()))->toBe(['broken', 'foreign', 'doubled', 'moved', 'twice'])
        ->and($library->errors()['broken'])->toBe('RuntimeException')
        ->and(afinaGuideRefs(afinaGuideAsk($library)))->toBe(['books.sk_vat_payer.invoice@1'])
        ->and(afinaGuideAsk($library)->gaps)->toBe([Gap::UNREVIEWED, Gap::UNREADABLE])
        ->and(afinaGuideAsk($library, jurisdiction: 'AT')->gaps)->toBe([Gap::NOT_COVERED, Gap::UNREADABLE]);
});

it('lets neither of two packages answer that have the same version', function (bool $swap) {
    $library = new GuidanceLibrary();
    $own = ['books' => [afinaGuide(1, ['id' => 'books.tax.invoice'])], 'books.tax' => [afinaGuide(1, ['id' => 'books.tax.invoice', 'title' => 'Another'])],
        'shop' => [afinaGuide(1, ['id' => 'shop.a'])]];

    foreach ($swap ? array_reverse($own) : $own as $package => $records) {
        $library->register($package, static fn () => $records);
    }

    expect(array_keys($library->version('shop.a@1') === null ? [] : $library->errors()))->toEqualCanonicalizing(['books', 'books.tax'])
        ->and($library->version('books.tax.invoice@1'))->toBeNull()
        ->and($library->errors()['books'])->toContain('books.tax.invoice@1: more than one package')
        ->and(afinaGuideAsk($library)->gaps)->toContain(Gap::UNREADABLE);
})->with([false, true]);

it('takes a blank reviewer for nobody', function (string $blank) {
    $answer = afinaGuideAsk(afinaGuideLibrary(afinaGuide(1, ['reviewer' => $blank])));

    expect($answer->records[0]->reviewer)->toBe('')->and($answer->gaps)->toContain(Gap::UNREVIEWED)
        ->and(afinaGuide(1, ['reviewer' => ' J. Example ', 'reviewedOn' => '2026-12-01'])->reviewer)->toBe('J. Example');
})->with([' ', "\t\n", "\u{A0}", "\u{200B}"]);

it('refuses guidance that could mislead', function (array $override, string $message) {
    expect(static fn () => afinaGuide(1, $override))->toThrow(GuidanceException::class, $message);
})->with([
    'a country without a registration' => [['registration' => ''], 'the registration there'],
    'no country' => [['jurisdiction' => ''], 'the registration there'],
    'a country by name' => [['jurisdiction' => 'Slovakia'], 'ISO 3166'],
    'no source' => [['statements' => [Says::product('We do nothing.')]], 'at least one source'],
    'a source of another country' => [['jurisdiction' => 'CZ'], 'another jurisdiction'],
    'a source for another registration' => [['statements' => [Says::law(afinaGuideLaw(['entity' => 'non_vat_payer']), 'x')]], 'another jurisdiction'],
    'a source about another transaction' => [['statements' => [Says::law(afinaGuideLaw(['transaction' => Type::ADVANCE]), 'x')]], 'another jurisdiction'],
    'a source that ends earlier' => [['statements' => [Says::law(afinaGuideLaw(['effectiveUntil' => '2026-12-31']), 'x')]], 'all of its days'],
    'days before the text that was read' => [['statements' => [Says::law(afinaGuideLaw(['effectiveFrom' => '2026-01-02']), 'x')]], 'all of its days'],
    'no limits' => [['limits' => []], 'does not cover'],
    'no question' => [['question' => ' '], 'question for the adviser'],
    'a review by nobody' => [['reviewedOn' => '2026-12-01'], 'a reviewer and a day'],
    'a blank reviewer with a day' => [['reviewer' => " \u{A0}\t", 'reviewedOn' => '2026-12-01'], 'a reviewer and a day'],
    'a reviewer without a day' => [['reviewer' => 'J. Example'], 'a reviewer and a day'],
    'an end before the start' => [['effectiveUntil' => '2025-12-31'], 'ends before'],
    'an impossible day' => [['reviewBy' => '2027-02-30'], 'calendar dates'],
    'no version' => [['version' => 0], 'version from 1'],
    'an id without a package' => [['id' => 'invoice'], 'has an id'],
]);

it('refuses a topic nobody declares, a text without words and a language by name', function () {
    expect(static fn () => GuidanceTopic::parse('invoice'))->toThrow(GuidanceException::class)
        ->and(static fn () => SettingHelp::from(['question' => 'Why?', 'topics' => ['invoice/gift']]))->toThrow(GuidanceException::class)
        ->and(static fn () => new SettingHelp('Why?', topics: [1]))->toThrow(GuidanceException::class)
        ->and(static fn () => Says::product(' '))->toThrow(GuidanceException::class)
        ->and(static fn () => afinaGuideLaw(['language' => 'Slovak']))->toThrow(InvalidCapabilityException::class)
        ->and(SettingHelp::from(['question' => 'Why?', 'topics' => ['invoice/sale']])->toArray())->toBe(['question' => 'Why?', 'topics' => ['invoice/sale']]);
});

it('ships guidance for two registrations with sources, texts and no reviewer', function () {
    $records = afinaGuideKernel()->all();
    $fingerprints = [];

    foreach ($records as $r) {
        $fingerprints[$r->ref()] = GuidanceCheck::fingerprint($r, afinaGuideEnglish(...));

        expect(array_map(static fn (Says $s) => $s->kind, $r->statements))->toContain(GuidanceKind::LAW, GuidanceKind::PRODUCT, GuidanceKind::EXAMPLE)
            ->and([$r->reviewer, $r->reviewedOn])->toBe(['', null]);
    }

    expect(afinaGuideKernel()->errors())->toBe([])
        ->and(array_values(array_unique(array_map(static fn (GuidanceRecord $r) => "{$r->jurisdiction} {$r->registration}", $records))))->toBe(['CZ vat_payer', 'SK vat_payer'])
        ->and(GuidanceCheck::problems($records, afinaPath(), afinaGuideEnglish(...), AFINA_RELEASED_GUIDANCE))->toBe([])
        ->and($fingerprints)->toBe(AFINA_RELEASED_GUIDANCE);

    // The page for maintainers names every version with its days and sources.
    $doc = (string) file_get_contents(afinaPath('docs/guidance.md'));

    foreach ($records as $r) {
        $ids = array_unique(array_column($r->toArray()['sources'], 'id'));
        expect($doc)->toContain("| `{$r->ref()}` | {$r->effectiveFrom} | " . ($r->effectiveUntil ?? '-') . ' | ' . implode(', ', $ids) . " | {$r->reviewBy} | nobody |");
    }
});

it('uses every text it ships', function () {
    $used = [];

    foreach (KernelGuidance::records() as $r) {
        array_push($used, $r->title, $r->question, ...$r->limits, ...array_map(static fn (Says $s) => $s->text, $r->statements));
    }

    $keys = array_map(static fn (string $key) => 'aFina::guidance_records.' . $key, array_keys(require afinaPath('lang/en/guidance_records.php')));
    expect(array_values(array_diff($keys, $used)))->toBe([]);
});

it('finds a reference that leads nowhere and a released version that was changed', function () {
    $root = AFINA_TEST_ROOT . '/guided';
    is_dir($root . '/docs') || mkdir($root . '/docs', 0775, true);
    file_put_contents($root . '/docs/legal-basis.md', "## LB-XX-1: one\n\n- **Checked:** 2026-12-01\n- **Source:** https://law.example/1\n\n## LB-XX-10: ten\n\n**unverified**\n");
    $text = static fn (string $t): string => $t === 'lost' ? '' : $t;
    $law = static fn (array $o) => ['statements' => [Says::law(afinaGuideLaw($o), 'Rule 1 (§ 1).')]];
    $problems = static fn (array $o, array $released = []) => GuidanceCheck::problems([afinaGuide(1, $o)], $root, $text, $released);
    $ref = 'books.sk_vat_payer.invoice@1';
    $print = static fn (array $statements) => GuidanceCheck::fingerprint(afinaGuide(1, ['statements' => $statements]), $text);
    $released = [$ref => GuidanceCheck::fingerprint(afinaGuide(), $text)];

    expect($problems([], $released))->toBe([])
        ->and($problems(['title' => 'lost']))->toBe(["{$ref}: no English text lost"])
        ->and($problems($law(['id' => 'LB-XX-2'])))->toBe(["{$ref}: docs/legal-basis.md has no entry LB-XX-2"])
        ->and($problems($law(['source' => 'https://law.example/2'])))->toBe(["{$ref}: docs/legal-basis.md, LB-XX-1: another address, or none"])
        ->and($problems($law(['checkedOn' => '2026-12-02'])))->toBe(["{$ref}: docs/legal-basis.md, LB-XX-1: another day of the check, or none"])
        ->and($problems($law(['checkedOn' => null])))->toBe(["{$ref}: docs/legal-basis.md, LB-XX-1: not marked **unverified**"])
        ->and($problems($law(['id' => 'LB-XX-10', 'checkedOn' => null])))->toBe([])
        ->and($problems(['effectiveUntil' => '2026-12-31'], $released)[0])->toContain('was changed')
        ->and($problems(['title' => 'Bills'], $released)[0])->toContain('was changed')
        // The same texts and the same sources, told as something else.
        ->and(array_unique([$print([Says::product('A'), Says::law(afinaGuideLaw(), 'B')]), $print([Says::example('A'), Says::law(afinaGuideLaw(), 'B')]),
            $print([Says::law(afinaGuideLaw(), 'A'), Says::product('B')])]))->toHaveCount(3)
        ->and($problems([], ['books.sk_vat_payer.invoice@9' => 'x']))->toBe(['books.sk_vat_payer.invoice@9: a released version is gone'])
        // A later review is no change of the text.
        ->and($problems(['reviewer' => 'J. Example', 'reviewedOn' => '2026-12-05', 'reviewBy' => '2028-01-01'], $released))->toBe([]);
});

it('lists every provision it relies on among the requirements', function () {
    $app = afinaBoot();
    (new aFinaServiceProvider($app))->register();
    $requirements = $app->make(CapabilityRegistry::class)->declaration('afina')->requirements;
    $cited = array_merge(...array_map(static fn (GuidanceRecord $r) => array_column($r->toArray()['sources'], 'provision'), $app->make(GuidanceLibrary::class)->all()));

    expect(array_values(array_diff($cited, array_map(static fn ($r) => $r->provision, $requirements))))->toBe([])
        ->and($requirements)->toEqual(KernelRequirements::all());
});
