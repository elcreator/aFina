<?php

use Carbon\Carbon;
use Elcreator\aFina\Capabilities\CapabilityArea as Area;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\StatutoryRequirement;
use Elcreator\aFina\Capabilities\TransactionType as Type;
use Elcreator\aFina\Console\GuidanceReportCommand;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\GuidanceFreshness as Fresh;
use Elcreator\aFina\Guidance\GuidanceGap as Gap;
use Elcreator\aFina\Guidance\GuidanceLibrary;
use Elcreator\aFina\Guidance\GuidanceRecord;
use Elcreator\aFina\Guidance\GuidanceReport;
use Elcreator\aFina\Guidance\GuidanceStatement as Says;
use Elcreator\aFina\Guidance\GuidanceTopic;
use Elcreator\aFina\Guidance\KernelGuidance;
use Elcreator\aFina\Guidance\LinkProbe;
use Elcreator\aFina\Guidance\Testing\GuidanceCheck;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;

/** Guidance that goes stale or is withdrawn, and the maintainers' report. All by a fixed clock and packaged data. */

beforeEach(function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaFreshLaw(array $override = []): StatutoryRequirement
{
    return new StatutoryRequirement(...$override + [
        'id' => 'LB-XX-1', 'area' => Area::INVOICE, 'jurisdiction' => 'SK', 'summary' => 'Invoices have a period.', 'provision' => 'Act 1/2020 § 1',
        'version' => 'text in force on 2026-01-01', 'source' => 'https://law.example/1', 'checkedOn' => '2026-12-01', 'transaction' => Type::SALE,
        'authority' => 'The legal portal of a ministry',
    ]);
}

function afinaFresh(int $version = 1, array $override = []): GuidanceRecord
{
    return new GuidanceRecord(...$override + [
        'id' => 'books.sk_vat_payer.invoice', 'version' => $version, 'topic' => GuidanceTopic::parse('invoice/sale'), 'jurisdiction' => 'SK', 'registration' => 'vat_payer',
        'title' => 'Invoices', 'question' => 'Which day counts?', 'statements' => [Says::law(afinaFreshLaw(), "Rule {$version} (§ 1).")],
        'limits' => ['Advances.'], 'effectiveFrom' => '2026-01-01', 'reviewBy' => '2027-06-30', 'reviewer' => 'J. Example', 'reviewedOn' => '2026-12-05',
    ]);
}

function afinaFreshLibrary(GuidanceRecord ...$records): GuidanceLibrary
{
    $library = new GuidanceLibrary();
    $library->register('books', static fn () => array_values($records));

    return $library;
}

function afinaFreshAsk(GuidanceLibrary $library, string $day = '2026-12-19'): Elcreator\aFina\Guidance\GuidanceAnswer
{
    return $library->ask(new CapabilityQuery(Area::INVOICE, Type::SALE, 'SK', 'vat_payer', day: $day));
}

/** @param list<Fresh> $states */
function afinaFreshValues(array $states): array
{
    return array_map(static fn (Fresh $f) => $f->value, $states);
}

it('derives freshness on, before and after the review day and the first day', function (array $override, string $today, array $expected) {
    $library = afinaFreshLibrary($record = afinaFresh(1, $override));

    expect(afinaFreshValues($library->freshness($record, $today)))->toBe($expected);
})->with([
    'the day before the deadline' => [['reviewBy' => '2026-12-19'], '2026-12-18', []],
    'on the deadline' => [['reviewBy' => '2026-12-19'], '2026-12-19', []],
    'the day after the deadline' => [['reviewBy' => '2026-12-19'], '2026-12-20', ['review_overdue']],
    'the day before it starts' => [['effectiveFrom' => '2027-01-01'], '2026-12-31', ['future']],
    'on its first day' => [['effectiveFrom' => '2027-01-01'], '2027-01-01', []],
    'a source with no day of the check' => [['statements' => [Says::law(afinaFreshLaw(['checkedOn' => null]), 'Rule (§ 1).')]], '2026-12-19', ['unverified']],
    'several at once, withdrawal first' => [['withdrawnOn' => '2026-12-19', 'withdrawnReason' => 'Repealed.', 'reviewBy' => '2026-12-01'], '2026-12-19', ['withdrawn', 'review_overdue']],
    'withdrawn only from its day' => [['withdrawnOn' => '2026-12-19', 'withdrawnReason' => 'Repealed.'], '2026-12-18', []],
]);

it('answers with a warning for each and offers questions instead of suggestions when a text is stale', function (array $override, Gap $gap) {
    $answer = afinaFreshAsk(afinaFreshLibrary(afinaFresh(1, $override)));

    expect($answer->gaps)->toBe([$gap])->and($answer->stale())->toBeTrue()->and($answer->settled())->toBeFalse()
        ->and($answer->suggestions())->toBe([])->and($answer->questions())->toBe(['Which day counts?']);
})->with([
    'overdue' => [['reviewBy' => '2026-12-18'], Gap::REVIEW_OVERDUE],
    'withdrawn' => [['withdrawnOn' => '2026-12-01', 'withdrawnReason' => 'It was wrong.'], Gap::WITHDRAWN],
    'unverified' => [['statements' => [Says::law(afinaFreshLaw(['checkedOn' => null]), 'Rule (§ 1).')]], Gap::SOURCE_UNVERIFIED],
]);

it('suggests only from a text that is current and reviewed', function () {
    $answer = afinaFreshAsk(afinaFreshLibrary(afinaFresh()));

    expect($answer->stale())->toBeFalse()->and($answer->suggestions())->toHaveCount(1)->and($answer->questions())->toBe([])
        ->and($answer->toArray()['guidance'][0])->not->toHaveKey('freshness');
});

it('says that an event after today is covered by a text that is not in force yet', function () {
    $library = afinaFreshLibrary(afinaFresh(1, ['effectiveUntil' => '2026-12-31']), afinaFresh(2, ['effectiveFrom' => '2027-01-01']));
    $answer = afinaFreshAsk($library, '2027-01-15');

    expect($answer->gaps)->toBe([Gap::FUTURE_TEXT])->and($answer->suggestions())->toBe([])
        ->and($answer->toArray()['guidance'][0]['freshness'])->toBe(['future']);
});

it('marks a version superseded only for the days a later one takes over', function () {
    $corrected = afinaFreshLibrary(afinaFresh(1), afinaFresh(2));
    $first = $corrected->version('books.sk_vat_payer.invoice@1');
    $answer = afinaFreshAsk($corrected);

    // The corrected version applies; the wrong one is kept, apart, for the decisions that used it.
    expect(afinaFreshValues($corrected->freshness($first, '2026-12-19')))->toBe(['superseded'])
        ->and(array_map(static fn (GuidanceRecord $r) => $r->ref(), $answer->records))->toBe(['books.sk_vat_payer.invoice@2'])
        ->and($answer->others[0]->ref())->toBe('books.sk_vat_payer.invoice@1')
        ->and($answer->stale())->toBeFalse();

    $later = afinaFreshLibrary(afinaFresh(1), afinaFresh(2, ['effectiveFrom' => '2027-01-01']));

    expect(afinaFreshValues($later->freshness($later->version('books.sk_vat_payer.invoice@1'), '2027-02-01')))->toBe(['superseded'])
        // A decision about a day before the later version took over is still read as it was.
        ->and(afinaFreshValues($later->freshness($later->version('books.sk_vat_payer.invoice@1'), '2027-02-01', '2026-12-31')))->toBe([]);
});

it('keeps a withdrawn version and what a decision kept with it', function () {
    $kept = afinaFreshAsk(afinaFreshLibrary(afinaFresh()))->toArray();
    Carbon::setTestNow('2027-02-01 10:00:00');
    $library = afinaFreshLibrary(afinaFresh(1, ['withdrawnOn' => '2027-01-15', 'withdrawnReason' => 'The text was withdrawn.']));
    $then = $library->version($kept['guidance'][0]['ref']);
    $now = afinaFreshAsk($library, '2026-12-19')->toArray();

    expect($then->withdrawn('2027-02-01'))->toBeTrue()
        // The sources, the days and the review are what the decision kept; the withdrawal and the warning come on top.
        ->and(array_diff_key($then->toArray(), ['withdrawn_on' => 0, 'withdrawn_reason' => 0]))->toBe($kept['guidance'][0])
        ->and($now['guidance'][0]['withdrawn_on'])->toBe('2027-01-15')->and($now['guidance'][0]['freshness'])->toBe(['withdrawn'])
        ->and($now['gaps'])->toBe(['withdrawn']);
});

it('asks for the day and the reason of a withdrawal', function () {
    expect(fn () => afinaFresh(1, ['withdrawnOn' => '2026-12-19']))->toThrow(GuidanceException::class, 'a withdrawal says why')
        ->and(fn () => afinaFresh(1, ['withdrawnReason' => 'Repealed.']))->toThrow(GuidanceException::class, 'needs the day')
        ->and(fn () => afinaFresh(1, ['withdrawnOn' => '19.12.2026', 'withdrawnReason' => 'x']))->toThrow(GuidanceException::class, 'calendar dates');
});

it('keeps the fingerprint of a released version when it is withdrawn or its authority is named', function () {
    $english = static fn (string $key): string => $key;
    $plain = afinaFresh(1, ['statements' => [Says::law(afinaFreshLaw(['authority' => '']), 'Rule 1.')]]);
    $named = afinaFresh(1, ['statements' => [Says::law(afinaFreshLaw(), 'Rule 1.')], 'withdrawnOn' => '2026-12-19', 'withdrawnReason' => 'Repealed.']);

    expect(GuidanceCheck::fingerprint($named, $english))->toBe(GuidanceCheck::fingerprint($plain, $english))
        ->and($plain->toArray()['sources'][0])->not->toHaveKey('authority')->and($named->toArray()['sources'][0]['authority'])->toBe('The legal portal of a ministry');
});

it('does not ask a version that ended before today to be read again', function () {
    $library = afinaFreshLibrary($ended = afinaFresh(1, ['reviewBy' => '2026-01-01', 'effectiveUntil' => '2026-12-18']), $open = afinaFresh(2, ['reviewBy' => '2026-01-01', 'effectiveFrom' => '2026-12-19', 'effectiveUntil' => '2026-12-19']));

    expect(afinaFreshValues($library->freshness($ended, '2026-12-19')))->toBe([])->and(afinaFreshValues($library->freshness($ended, '2026-12-18')))->toBe(['review_overdue'])
        ->and(afinaFreshValues($library->freshness($open, '2026-12-19')))->toBe(['review_overdue']);
});

/** @return array<string, array{has: Closure, revisions: array<string, string>}> */
function afinaFreshTranslations(GuidanceLibrary $library, array $locales): array
{
    $out = [];

    foreach ($locales as $locale => [$keys, $revisions]) {
        $out[$locale] = ['has' => static fn (string $key): bool => in_array($key, $keys, true), 'revisions' => $revisions];
    }

    return $out;
}

it('reports missing, overdue, withdrawn and incomplete guidance the same way every time', function () {
    $laws = static fn (array $o = []) => [Says::law(afinaFreshLaw($o), 'Rule (§ 1).')];
    $records = [
        afinaFresh(1, ['id' => 'books.a.fine', 'statements' => $laws()]),
        afinaFresh(1, ['id' => 'books.b.overdue', 'statements' => $laws(), 'reviewBy' => '2026-12-18']),
        afinaFresh(1, ['id' => 'books.c.unchecked', 'statements' => $laws(['checkedOn' => null])]),
        afinaFresh(1, ['id' => 'books.d.withdrawn', 'statements' => $laws(), 'reviewBy' => '2026-01-01', 'withdrawnOn' => '2026-12-01', 'withdrawnReason' => 'Repealed.']),
        afinaFresh(1, ['id' => 'books.e.bare', 'statements' => $laws(['authority' => '', 'source' => '', 'provision' => '', 'checkedOn' => null])]),
        // Ended in the past: read for past events only, nobody has to read it again.
        afinaFresh(1, ['id' => 'books.f.ended', 'statements' => $laws(), 'reviewBy' => '2026-01-01', 'effectiveUntil' => '2026-06-30']),
    ];
    $report = fn (array $order) => (new GuidanceReport(afinaFreshLibrary(...$order)))->build('2026-12-19', static fn (string $k) => $k);
    $one = $report($records);

    $kinds = array_map(static fn (array $f) => "{$f['ref']} {$f['kind']}", $one['findings']);

    expect($kinds)->toBe([
        'books.b.overdue@1 review_overdue', 'books.c.unchecked@1 unverified', 'books.d.withdrawn@1 withdrawn',
        'books.e.bare@1 source_incomplete', 'books.e.bare@1 unverified',
    ])->and($report(array_reverse($records)))->toBe($one)
        ->and($one['findings'][0]['detail'])->toContain('does not show that the law changed')
        ->and($one['findings'][3]['detail'])->toBe('LB-XX-1: no address, no provision, no authority')
        ->and(GuidanceReport::actionable($one))->toBe(4);
});

it('reports nothing for guidance that is in order', function () {
    $report = (new GuidanceReport(afinaFreshLibrary(afinaFresh())))->build('2026-12-19', static fn (string $k) => $k);

    expect($report['findings'])->toBe([])->and($report['records'][0]['freshness'])->toBe([])->and($report['links'][0]['status'])->toBe('unchecked');
});

it('compares translations with the revision of the source and says what it cannot know', function () {
    $library = afinaFreshLibrary($record = afinaFresh(1, ['title' => 'T', 'question' => 'Q', 'limits' => ['L'], 'statements' => [Says::law(afinaFreshLaw(), 'S')]]));
    $english = static fn (string $key): string => $key;
    $now = GuidanceCheck::fingerprint($record, $english);
    $all = ['T', 'Q', 'L', 'S'];
    $report = (new GuidanceReport($library))->build('2026-12-19', $english, afinaFreshTranslations($library, [
        'cs' => [$all, [$record->ref() => $now]],
        'de' => [$all, [$record->ref() => '0000000000000000']],
        'fr' => [$all, []],
        'pl' => [['T', 'Q'], [$record->ref() => $now]],
        'sk' => [[], []],
    ]));

    expect(array_map(static fn (array $f) => "{$f['kind']} {$f['detail']}", $report['findings']))->toBe([
        'translation_lagging de: translated from an older revision',
        'translation_lagging fr: the revision it was translated from is not recorded',
        'translation_missing pl: 2 of 4 texts',
        'translation_missing sk: 0 of 4 texts',
    ]);
});

it('asks addresses only on request and keeps their answer apart from the worth of a text', function () {
    $probe = new class () implements LinkProbe {
        /** @var list<string> */
        public array $asked = [];

        public function reachable(string $url): bool
        {
            $this->asked[] = $url;

            return false;
        }
    };
    $library = afinaFreshLibrary(afinaFresh());
    $english = static fn (string $key): string => $key;
    $offline = (new GuidanceReport($library))->build('2026-12-19', $english);
    $online = (new GuidanceReport($library, $probe))->build('2026-12-19', $english);

    expect($probe->asked)->toBe(['https://law.example/1'])->and($offline['links'][0]['status'])->toBe('unchecked')
        ->and($online['links'])->toBe([['source' => 'LB-XX-1', 'url' => 'https://law.example/1', 'status' => 'broken']])
        ->and(array_column($online['findings'], 'kind'))->toBe(['link_broken'])
        // The text is as verified, current and reviewed as before: only the address does not answer.
        ->and($online['records'])->toBe($offline['records'])->and(afinaFreshAsk($library)->settled())->toBeTrue();
});

it('asks for an English text of the reason of a withdrawal', function () {
    $dir = sys_get_temp_dir() . '/afina-fresh-' . bin2hex(random_bytes(4));
    mkdir($dir . '/docs', 0777, true);
    file_put_contents($dir . '/docs/legal-basis.md', "## LB-XX-1: x\n\n- **Checked:** 2026-12-01\n- **Source:** https://law.example/1\n");
    $gone = afinaFresh(1, ['withdrawnOn' => '2026-12-19', 'withdrawnReason' => 'books::why']);

    try {
        $problems = GuidanceCheck::problems([$gone], $dir, static fn (string $k): string => $k === 'books::why' ? '' : $k);
    } finally {
        unlink($dir . '/docs/legal-basis.md');
        rmdir($dir . '/docs');
        rmdir($dir);
    }

    expect($problems)->toBe(['books.sk_vat_payer.invoice@1: no English text books::why']);
});

it('compares the sources with the legal basis and the released fingerprints when asked', function () {
    $dir = sys_get_temp_dir() . '/afina-fresh-' . bin2hex(random_bytes(4));
    mkdir($dir . '/docs', 0777, true);
    file_put_contents($dir . '/docs/legal-basis.md', "## LB-XX-1: x\n\n- **Checked:** 2026-12-02\n- **Source:** https://law.example/1\n");

    try {
        $library = afinaFreshLibrary($record = afinaFresh());
        $report = (new GuidanceReport($library))->build('2026-12-19', static fn (string $k) => $k, [], ['books.sk_vat_payer.invoice@1' => '0000000000000000'], $dir);
    } finally {
        unlink($dir . '/docs/legal-basis.md');
        rmdir($dir . '/docs');
        rmdir($dir);
    }

    expect(array_column($report['findings'], 'kind'))->toBe(['changed', 'legal_basis']);
});

it('prints the report of the shipped guidance from packaged data and fails on request', function () {
    $loader = new ArrayLoader();
    $loader->addMessages('en', 'guidance_records', ['sk_invoice_who' => 'Who.'], 'aFina');
    $loader->addMessages('sk', 'guidance_records', ['sk_invoice_who' => 'Kto.'], 'aFina');
    $translator = new Translator($loader, 'en');
    $library = new GuidanceLibrary();
    $library->register(KernelGuidance::PACKAGE, KernelGuidance::records(...));
    $probe = new class () implements LinkProbe {
        public int $asked = 0;

        public function reachable(string $url): bool
        {
            $this->asked++;

            return true;
        }
    };

    [$ok, $text] = afinaRunCommand(new GuidanceReportCommand(), ['--on' => '2026-12-19', '--locale' => ['sk']], $library, $probe, $translator);
    [$strict, $json] = afinaRunCommand(new GuidanceReportCommand(), ['--on' => '2028-01-01', '--locale' => ['sk'], '--json' => true, '--strict' => true], $library, $probe, $translator);
    [$bad, $error] = afinaRunCommand(new GuidanceReportCommand(), ['--on' => '2026-02-30'], $library, $probe, $translator);
    [, $links] = afinaRunCommand(new GuidanceReportCommand(), ['--on' => '2026-12-19', '--locale' => ['sk'], '--links' => true], $library, $probe, $translator);
    $decoded = json_decode($json, true);

    expect($ok)->toBe(0)->and($text)->toContain('Guidance on 2026-12-19: 8 versions')->toContain('translation_missing  sk: 1 of')
        ->and($text)->not->toContain('review_overdue')->and($text)->not->toContain('link  ok')
        ->and($strict)->toBe(1)->and($decoded['date'])->toBe('2028-01-01')
        ->and(array_unique(array_column($decoded['findings'], 'kind')))->toContain('review_overdue')
        ->and($bad)->toBe(1)->and($error)->toContain('calendar day')
        ->and($links)->toContain('link  ok  LB-SK-VAT-72')->and($probe->asked)->toBeGreaterThan(0);
});

it('fingerprints the plain-text wording of guidance, so a changed English text makes a translation lag', function () {
    $key = 'aFina::guidance_records.title';
    $record = static fn (string $rule) => afinaFresh(1, ['title' => $key, 'question' => 'Which day counts', 'limits' => ['Advances'], 'statements' => [Says::law(afinaFreshLaw(), $rule)]]);
    $english = static fn (string $k): string => $k === $key ? 'Invoices' : $k;
    $report = function (string $rule, string $revisionOf) use ($key, $record, $english) {
        $library = afinaFreshLibrary($record($rule));
        $loader = new ArrayLoader();
        $loader->addMessages('en', 'guidance_records', ['title' => 'Invoices'], 'aFina');
        $loader->addMessages('sk', 'guidance_records', ['title' => 'Faktury', '_revisions' => ['books.sk_vat_payer.invoice@1' => GuidanceCheck::fingerprint($record($revisionOf), $english)]], 'aFina');
        $loader->addMessages('sk', '*', ['Which day counts' => 'Ktory den', 'Advances' => 'Zalohy', $revisionOf => 'Pravidlo', $rule => 'Pravidlo']);

        return afinaRunCommand(new GuidanceReportCommand(), ['--on' => '2026-12-19', '--locale' => ['sk']], $library, new class () implements LinkProbe {
            public function reachable(string $url): bool
            {
                return true;
            }
        }, new Translator($loader, 'en'))[1];
    };

    expect($report('Rule one', 'Rule one'))->not->toContain('translation_')
        ->and($report('Rule two', 'Rule one'))->toContain('translation_lagging  sk: translated from an older revision');
});

it('finds the recorded revision of a version whose title is plain text or an unnamespaced key', function (string $title, string $file) {
    $record = static fn (string $rule) => afinaFresh(1, ['title' => $title, 'limits' => ['Advances'], 'statements' => [Says::law(afinaFreshLaw(), $rule)]]);
    $english = static fn (string $k): string => $k === 'guidance_own.title' ? 'Invoices' : $k;
    $report = function (string $rule, string $revisionOf) use ($title, $file, $record, $english) {
        $loader = new ArrayLoader();
        $loader->addMessages('en', 'guidance_own', ['title' => 'Invoices']);
        $loader->addMessages('sk', $file === 'guidance_own' ? 'guidance_own' : 'guidance_revisions', ['_revisions' => ['books.sk_vat_payer.invoice@1' => GuidanceCheck::fingerprint($record($revisionOf), $english)]] + ($file === 'guidance_own' ? ['title' => 'Faktury'] : []), $file === 'guidance_own' ? null : 'aFina');
        $loader->addMessages('sk', '*', ['Invoices' => 'Faktury', 'Which day counts?' => 'Ktory den', 'Advances' => 'Zalohy', $revisionOf => 'Pravidlo', $rule => 'Pravidlo']);

        return afinaRunCommand(new GuidanceReportCommand(), ['--on' => '2026-12-19', '--locale' => ['sk']], afinaFreshLibrary($record($rule)), new class () implements LinkProbe {
            public function reachable(string $url): bool
            {
                return true;
            }
        }, new Translator($loader, 'en'))[1];
    };

    expect($report('Rule one', 'Rule one'))->not->toContain('translation_')
        ->and($report('Rule two', 'Rule one'))->toContain('translation_lagging  sk: translated from an older revision');
})->with([
    'plain text' => ['Invoices', 'guidance_revisions'],
    'an unnamespaced key' => ['guidance_own.title', 'guidance_own'],
]);
