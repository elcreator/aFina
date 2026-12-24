<?php

require_once __DIR__ . '/../settlement.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Fx\ExchangeRate;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFina\Settlement\SettlementImporter;
use Elcreator\aFina\Settlement\SettlementLine;
use Elcreator\aFina\Settlement\SettlementPage;
use Elcreator\aFina\Settlement\SettlementQueries;
use Elcreator\aFina\Settlement\SettlementReconciler;
use Elcreator\aFina\Settlement\SettlementReviews;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = afinaManagerBoot();
    Carbon::setTestNow('2027-03-10 08:00:00');
    [$this->source, $this->importer, $this->queries, $this->reviews, $this->ledger] = afinaSettlements();
    $this->resume = function (string $month, bool $resume = true) {
        $request = afinaMonth($month);

        return $this->importer->import($request->scope, $request->from, $request->to, resume: $resume);
    };
    $this->codes = fn (): array => DB::table('afina_settlement_reviews')->whereNull('closed_at')->orderBy('id')->pluck('code')->all();
    $this->imports = fn () => DB::table(SettlementQueries::IMPORTS)->orderBy('id')->get();

    // Five pages of one movement each; the balances come with the first page only.
    foreach (range(1, 5) as $i) {
        $this->source->add(afinaMovement("txn_{$i}", 'charge', '10', "2027-01-0{$i}"));
    }

    $this->source->perPage = 1;
    $this->source->balance('2027-01', '0', '50');
});

afterEach(fn () => Carbon::setTestNow());

it('goes on after a failure from the page that failed and stores every page once', function () {
    $this->source->failAt = 3;
    $this->source->asOf = '2027-03-01T00:00:00.000Z';

    expect(fn () => afinaReadMonth($this->importer, '2027-01'))->toThrow(RuntimeException::class, '503');
    expect($this->source->asked)->toBe([1, 2, 3]);

    $this->source->failAt = null;
    // Pages read later are of a newer time; the reading keeps the oldest.
    $this->source->asOf = '2027-03-10T08:00:00.000Z';
    $statement = ($this->resume)('2027-01');
    [$stopped, $resumed] = ($this->imports)()->all();

    expect($this->source->asked)->toBe([1, 2, 3, 3, 4, 5])->and($statement->complete)->toBeTrue()->and($statement->problem)->toBeNull()
        ->and($statement->asOf)->toBe('2027-03-01T00:00:00.000Z')->and($statement->line('EUR')->state)->toBe(SettlementLine::BALANCED)
        ->and(($this->codes)())->toBe([])
        ->and([$stopped->status, $stopped->problem, (int) $stopped->pages])->toBe(['partial', SettlementImporter::FAILED, 2])
        ->and([(int) $resumed->pages, (int) $resumed->resumed_from, $resumed->resume_cursor])->toBe([5, (int) $stopped->id, null])
        ->and(DB::table('afina_settlement_sightings')->where('import_id', $resumed->id)->count())->toBe(5)
        ->and(DB::table('afina_settlement_revisions')->count())->toBe(5);
});

it('goes on after a killed process with the balances its pages told', function () {
    $request = afinaMonth('2027-01');
    $import = $this->ledger->begin($request);

    // A reading that stored two pages and never finished, as the importer stores them.
    foreach ([[], ['page' => 2]] as $cursor) {
        $page = $this->source->movements($request->at($cursor));
        $told = $page->balances === [] ? null : [['balance' => 'main', 'currency' => 'EUR', 'opening' => 0, 'closing' => 5000]];
        $this->ledger->store($import, $page, $page->next, $told);
    }

    $statement = ($this->resume)('2027-01');

    expect($this->source->asked)->toBe([1, 2, 3, 4, 5])->and($statement->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and(($this->codes)())->toBe([])
        ->and((int) ($this->imports)()->last()->pages)->toBe(5)->and(($this->imports)()->first()->status)->toBe('running');
});

it('reads an incomplete page again, and keeps why it was incomplete for the operator', function () {
    $this->source->cutAt = 2;
    $this->source->cutReason = SettlementPage::PERMISSION_MISSING;
    $this->source->cutNote = 'The key lacks report_runs_and_report_types_read';
    $statement = afinaReadMonth($this->importer, '2027-01');

    expect($statement->problem)->toBe(SettlementImporter::CUT_SHORT)->and($statement->reason)->toBe(SettlementPage::PERMISSION_MISSING)
        ->and($statement->note)->toBe('The key lacks report_runs_and_report_types_read')->and(($this->codes)())->toBe([SettlementReconciler::PARTIAL]);

    (new aFinaServiceProvider($this->app))->register();
    $item = $this->app->make(ReviewSources::class)->get(SettlementReviews::KEY)->open(1)[0];

    expect($item->title)->toBe('fakepay: the report from 2027-01-01 is not complete: a permission is missing')->and($item->remedy)->toContain('missing permission')
        ->and($item->details)->toMatchArray(['reason' => SettlementPage::PERMISSION_MISSING, 'note' => 'The key lacks report_runs_and_report_types_read']);
    expect((string) afinaManagerGet(['tab' => 'reviews', 'source' => SettlementReviews::KEY, 'case' => $item->id])->getContent())
        ->toContain('a permission is missing')->toContain('note: The key lacks report_runs_and_report_types_read');

    $this->source->cutAt = null;
    $statement = ($this->resume)('2027-01');

    expect($this->source->asked)->toBe([1, 2, 2, 3, 4, 5])->and($statement->complete)->toBeTrue()->and($statement->reason)->toBeNull()
        ->and((int) ($this->imports)()->last()->pages)->toBe(5)
        ->and($statement->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and(($this->codes)())->toBe([]);
});

it('takes over no movement of the incomplete page it reads again', function () {
    $this->source->cutAt = 2;
    afinaReadMonth($this->importer, '2027-01');

    // When read again, the page no longer lists the movement it had.
    unset($this->source->entries['txn_2']);
    $this->source->cutAt = null;
    $statement = ($this->resume)('2027-01');
    $resumed = ($this->imports)()->last();
    $listed = DB::table('afina_settlement_sightings')->join('afina_settlement_entries', 'afina_settlement_entries.id', '=', 'afina_settlement_sightings.entry_id')
        ->where('import_id', $resumed->id)->orderBy('source_id')->pluck('source_id')->all();

    expect($statement->complete)->toBeTrue()->and($listed)->toBe(['txn_1', 'txn_3', 'txn_4', 'txn_5'])->and((int) $resumed->pages)->toBe(4);
});

it('counts no movement of an incomplete page that the page no longer lists when read again', function () {
    $this->source->balance('2027-01', '0', '40');
    $this->source->cutAt = 2;
    afinaReadMonth($this->importer, '2027-01');

    unset($this->source->entries['txn_2']);
    $this->source->cutAt = null;
    $statement = ($this->resume)('2027-01');

    expect($statement->complete)->toBeTrue()->and($statement->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and(($this->codes)())->toBe([])
        ->and($this->queries->find(afinaSettleScope(), 'txn_2'))->toBeNull();
});

it('records a movement of an incomplete page once, when the page is read again complete', function () {
    $this->source->cutAt = 2;
    afinaReadMonth($this->importer, '2027-01');
    $this->source->cutAt = null;
    ($this->resume)('2027-01');
    $entry = DB::table('afina_settlement_entries')->where('source_id', 'txn_2')->value('id');

    expect(DB::table('afina_settlement_revisions')->where('entry_id', $entry)->pluck('origin')->all())->toBe(['reported'])->and(($this->codes)())->toBe([]);
});

it('changes no known movement by what an incomplete page reports of it', function () {
    afinaReadMonth($this->importer, '2027-01');

    $this->source->add(afinaMovement('txn_2', 'charge', '20', '2027-01-02'));
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $this->source->cutAt = 2;
    $statement = afinaReadMonth($this->importer, '2027-01');

    expect($statement->problem)->toBe(SettlementImporter::CUT_SHORT)->and($statement->line('EUR')->state)->toBe(SettlementLine::BALANCED)
        ->and($this->queries->find(afinaSettleScope(), 'txn_2')->entry->amount->toDecimalString())->toBe('10.00')
        ->and(DB::table('afina_settlement_revisions')->count())->toBe(5)->and(($this->codes)())->toBe([]);
});

it('takes over no balance of the incomplete page it reads again', function () {
    $this->source->cutAt = 1;
    $this->source->asOf = '2027-03-01T00:00:00.000Z';
    $this->source->balance('2027-01', '0', '60');
    afinaReadMonth($this->importer, '2027-01');

    // The page that was incomplete tells the right closing balance when read again, and is of a newer time.
    $this->source->balance('2027-01', '0', '50');
    $this->source->asOf = '2027-03-10T08:00:00.000Z';
    $this->source->cutAt = null;
    $statement = ($this->resume)('2027-01');

    expect($statement->complete)->toBeTrue()->and($statement->asOf)->toBe('2027-03-10T08:00:00.000Z')->and($statement->line('EUR')->state)->toBe(SettlementLine::BALANCED)
        ->and(SettlementQueries::decode(($this->imports)()->last()->balances))->toBe([['balance' => 'main', 'currency' => 'EUR', 'opening' => 0, 'closing' => 5000]]);
});

it('records an incomplete page whose balance differs from the one told before', function () {
    $this->source->cutAt = 2;
    $this->source->cutBalance = ['0', '99'];
    $statement = afinaReadMonth($this->importer, '2027-01');

    expect($statement->complete)->toBeFalse()->and($statement->problem)->toBe(SettlementImporter::CUT_SHORT)
        ->and(SettlementQueries::decode(($this->imports)()->last()->balances))->toBe([['balance' => 'main', 'currency' => 'EUR', 'opening' => 0, 'closing' => 5000]]);

    $this->source->cutAt = null;
    $resumed = ($this->resume)('2027-01');

    expect($resumed->complete)->toBeTrue()->and($resumed->line('EUR')->state)->toBe(SettlementLine::BALANCED);
});

it('counts only the complete pages of a killed reading whose last page was incomplete', function () {
    $request = afinaMonth('2027-01');
    $import = $this->ledger->begin($request);
    $this->source->cutAt = 2;

    foreach ([[], ['page' => 2]] as $cursor) {
        $page = $this->source->movements($request->at($cursor));
        $this->ledger->store($import, $page, $page->complete ? $page->next : $cursor);
    }

    $this->source->cutAt = null;
    $statement = ($this->resume)('2027-01');

    expect($this->source->asked)->toBe([1, 2, 2, 3, 4, 5])->and($statement->complete)->toBeTrue()->and((int) ($this->imports)()->last()->pages)->toBe(5);
});

it('finds a circle of more pages than one call reads, and reads the period from the start then', function () {
    $this->source->backTo = 2;
    $request = afinaMonth('2027-01');
    $read = fn () => $this->importer->import($request->scope, $request->from, $request->to, 2, true);

    // Pages 1-2, 3-4, then 5 leads back to page 2.
    foreach (range(1, 3) as $call) {
        expect($read()->problem)->toBe(SettlementImporter::ENDLESS);
    }

    expect($this->source->asked)->toBe([1, 2, 3, 4, 5])->and(($this->imports)()->last()->resume_cursor)->toBeNull();

    $this->source->asked = [];
    $read();

    expect($this->source->asked)->toBe([1, 2])->and(($this->imports)()->last()->resumed_from)->toBeNull();
});

it('keeps the review of a source that gives no reason as it was', function () {
    $this->source->cutAt = 2;
    $statement = afinaReadMonth($this->importer, '2027-01');
    $findings = SettlementQueries::decode(DB::table('afina_settlement_reviews')->value('findings'));

    expect($statement->reason)->toBeNull()->and($statement->note)->toBeNull()
        ->and($findings)->toBe([SettlementReconciler::PARTIAL => ['numbers' => [], 'hash' => Jcs::hash([SettlementReconciler::PARTIAL, [], [], []])]])
        ->and($this->reviews->open(1)[0]->remedy)->toBe('review_settlement_partial_remedy');
});

it('reads from the start without resume, after a complete reading, and after one that went round in circles', function (Closure $first, bool $resume) {
    $first($this->source);

    try {
        afinaReadMonth($this->importer, '2027-01');
    } catch (RuntimeException) {
    }

    $this->source->failAt = null;
    $this->source->loop = false;
    $this->source->asked = [];
    ($this->resume)('2027-01', $resume);

    expect($this->source->asked)->toBe([1, 2, 3, 4, 5])->and(($this->imports)()->last()->resumed_from)->toBeNull();
})->with([
    'not asked to resume' => [static fn (AfinaFakeSettlements $s) => $s->failAt = 3, false],
    'complete before' => [static fn (AfinaFakeSettlements $s) => null, true],
    'endless before' => [static fn (AfinaFakeSettlements $s) => $s->loop = true, true],
]);

it('reads a long period in parts of at most maxPages pages', function () {
    $request = afinaMonth('2027-01');
    $read = fn () => $this->importer->import($request->scope, $request->from, $request->to, 2, true);

    expect($read()->problem)->toBe(SettlementImporter::ENDLESS)->and($read()->problem)->toBe(SettlementImporter::ENDLESS);
    $statement = $read();

    expect($this->source->asked)->toBe([1, 2, 3, 4, 5])->and($statement->complete)->toBeTrue()->and($statement->line('EUR')->state)->toBe(SettlementLine::BALANCED)
        ->and((int) ($this->imports)()->last()->pages)->toBe(5)->and(($this->codes)())->toBe([]);
});

it('masks secrets in a reason note, bounds it, and refuses a reason that does not fit', function () {
    $secret = 'sk_' . 'live_' . str_repeat('a1B2', 10);
    $page = new SettlementPage([], '2027-03-10T08:00:00.000Z', complete: false, reason: SettlementPage::OTHER, note: "Stripe said {$secret} " . str_repeat('x', 400));

    expect($page->note)->not->toContain($secret)->and(strlen($page->note))->toBeLessThanOrEqual(SettlementPage::NOTE_LIMIT)
        ->and(fn () => new SettlementPage([], '2027-03-10T08:00:00.000Z', reason: SettlementPage::OTHER))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SettlementPage([], '2027-03-10T08:00:00.000Z', complete: false, reason: 'rate_limited'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SettlementPage([], '2027-03-10T08:00:00.000Z', complete: false, note: 'why'))->toThrow(InvalidArgumentException::class)
        ->and((new SettlementPage([], '2027-03-10T08:00:00.000Z', complete: false, reason: SettlementPage::OTHER, note: '  '))->note)->toBeNull();
});

it('keeps a rate the provider told without the original amount', function () {
    $this->source->entries = [];
    $this->source->add(afinaMovement('txn_1', 'charge', '92', '2027-01-05', ['rate' => new ExchangeRate('USD', 'EUR', '0.92', 'fakepay', '2027-01-05')]))
        ->balance('2027-01', '0', '92');
    afinaReadMonth($this->importer, '2027-01');
    $entry = $this->queries->find(afinaSettleScope(), 'txn_1')->entry;

    expect($entry->original)->toBeNull()->and($entry->rate->text())->toContain('0.92')->and(($this->codes)())->toBe([])
        ->and(fn () => afinaMovement('txn_2', 'charge', '92', '2027-01-05', ['rate' => new ExchangeRate('USD', 'GBP', '0.79', 'fakepay', '2027-01-05')]))
        ->toThrow(InvalidArgumentException::class, 'a rate converts');
});

it('keeps the content hash of an entry that uses none of the additions', function () {
    $entry = new SettlementEntry('txn_1', SettlementEntry::CHARGE, new Money(9200, 'EUR'), '2027-01-05T12:00:00.000Z', [new PaymentFee(new Money(300, 'EUR'))], payout: null,
        original: new Money(10000, 'USD'), rate: new ExchangeRate('USD', 'EUR', '0.92', 'fakepay', '2027-01-05'), references: ['charge' => 'ch_1']);

    // Computed with aFina 0.1.84, before charge_failure and a rate without the original amount.
    expect(Jcs::hash($entry->content()))->toBe('sha256:07c75e556af1724d96d4350f82f2f2590d810a0fda6443238e202ffc83d2e757');
});

it('counts a charge that failed after it was booked as money that left the balance, not as a refund', function () {
    $this->source->entries = [];
    $this->source->add(afinaMovement('txn_1', 'charge', '50', '2027-01-05', ['references' => ['charge' => 'py_1']]),
        afinaMovement('txn_2', SettlementEntry::CHARGE_FAILURE, '-50', '2027-01-09', ['reverses' => 'txn_1', 'references' => ['charge' => 'py_1']]))
        ->balance('2027-01', '0', '0');
    $line = afinaReadMonth($this->importer, '2027-01')->line('EUR');

    expect($line->state)->toBe(SettlementLine::BALANCED)->and($line->totals)->toHaveKeys(['charge', 'charge_failure'])->not->toHaveKey('refund')
        ->and($line->totals['charge_failure']->amount_minor)->toBe(-5000)->and(($this->codes)())->toBe([])
        ->and(array_map(static fn ($r) => $r->entry->sourceId, $this->queries->reversals(afinaSettleScope(), 'txn_1')))->toBe(['txn_2']);
});

it('has the texts of every reason and a migration that can run again and roll back', function () {
    $lang = require afinaPath('lang/en/global.php');

    foreach (SettlementPage::REASONS as $reason) {
        expect($lang)->toHaveKey("settlement_reason_{$reason}")->toHaveKey("review_settlement_partial_{$reason}_remedy");
    }

    $migration = require afinaPath('database/migrations/2027_01_12_000001_add_afina_settlement_import_resume.php');
    $migration->up();
    $migration->down();
    expect(Schema::hasColumn(SettlementQueries::IMPORTS, 'resume_cursor'))->toBeFalse()->and(Schema::hasColumn(SettlementQueries::IMPORTS, 'reason'))->toBeFalse()
        ->and(Schema::hasColumn(SettlementQueries::IMPORTS, 'resume_state'))->toBeFalse()->and(Schema::hasColumn(SettlementQueries::SIGHTINGS, 'page'))->toBeFalse();

    // A ledger before the migration reads as before: nothing to resume, no reason kept.
    $statement = ($this->resume)('2027-01');
    $migration->up();
    $migration->up();

    expect($statement->complete)->toBeTrue()->and(Schema::hasColumn(SettlementQueries::IMPORTS, 'reason_note'))->toBeTrue()
        ->and(Schema::hasColumn(SettlementQueries::IMPORTS, 'resume_state'))->toBeTrue()->and(Schema::hasColumn(SettlementQueries::SIGHTINGS, 'page'))->toBeTrue();
});
