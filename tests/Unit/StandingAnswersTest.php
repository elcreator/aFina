<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\LedgerAdmin;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Mcp\Tools\ReviewsTool;
use Elcreator\aFina\Periods\AccountingDate;
use Elcreator\aFina\Periods\AccountingDates;
use Elcreator\aFina\Periods\AgentDecisions;
use Elcreator\aFina\Periods\Ledger;
use Elcreator\aFina\Periods\Period;
use Elcreator\aFina\Periods\PeriodCheck;
use Elcreator\aFina\Periods\PeriodException;
use Elcreator\aFina\Periods\PeriodQueries;
use Elcreator\aFina\Periods\PeriodRegistry;
use Elcreator\aFina\Periods\PeriodReviews;
use Elcreator\aFina\Periods\PostingPlan;
use Elcreator\aFina\Periods\PostingRecord;
use Elcreator\aFina\Periods\StandingAnswers;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    $this->queries = new PeriodQueries();
    $this->periods = new PeriodRegistry($this->queries);
    $this->reviews = new PeriodReviews($this->periods, $this->queries, afinaDocQueries());
    $this->answers = new StandingAnswers($this->periods);
    $this->ledger = new Ledger('zoho', 'live', 'org-1', connectionId: 'c1');
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

/** A payment on 31 December in a ledger whose system would take it in a closed period too. */
function afinaUntold(string $event = 'payment:1', array $with = [], string $day = '2026-12-31', string $zone = 'Europe/Bratislava'): PostingPlan
{
    return new PostingPlan(...$with + ['ledger' => new Ledger('zoho', 'live', 'org-1', connectionId: 'c1'), 'eventKey' => $event, 'purpose' => 'payment',
        'dates' => new AccountingDates(posting: new AccountingDate($day, $zone, 'zoho_payment')),
        'orders' => [Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '42'])]]);
}

/** The id of the ledger's row; a posting that another system refuses itself makes it known without opening a review. */
function afinaLedgerId(object $test, ?Ledger $ledger = null): int
{
    $ledger ??= $test->ledger;
    $test->periods->plan(afinaUntold('known', ['ledger' => $ledger, 'refusesLocked' => true], '2025-01-01'));

    return (int) DB::table('afina_period_ledgers')->where(PeriodQueries::identity($ledger))->value('id');
}

function afinaGive(object $test, ?Ledger $ledger = null): int
{
    $id = afinaLedgerId($test, $ledger);

    return $test->answers->give($id, (int) DB::table('afina_period_answers')->where('ledger_id', $id)->max('id'), 'manager:7', 'closed on paper only')['answer'];
}

function afinaSend(object $test, PostingPlan $plan): PostingRecord
{
    return $test->periods->begin($test->periods->plan($plan)->id);
}

function afinaPeriodRefusal(Closure $call): ?string
{
    try {
        $call();
    } catch (PeriodException $e) {
        return $e->reason;
    }

    return null;
}

it('gives, withdraws, meets a lock and meets a refusal at every moment of a posting', function (string $act, string $moment, string $status, ?string $code, bool $answered) {
    $answer = $act === 'give' ? null : afinaGive($this);
    // What is on its way before anybody answered goes because the system refuses by itself.
    $plan = afinaUntold(with: $act === 'give' && in_array($moment, ['sending', 'posted'], true) ? ['refusesLocked' => true] : []);
    $run = fn () => match ($act) {
        'give' => afinaGive($this),
        'withdraw' => $this->answers->withdraw($answer, 'manager:8', 'the year is closed'),
        'lock' => $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x'),
        'refusal' => $this->periods->rejected(($other = afinaSend($this, afinaUntold('payment:other')))->id, $other->key, 'closed'),
    };
    $moment === 'before' && $run();
    $posting = $this->periods->plan($plan);
    $moment === 'between' && $run();

    if (in_array($moment, ['sending', 'posted'], true)) {
        $posting = $this->periods->begin($posting->id);
        $moment === 'posted' && $this->periods->posted($posting->id, $posting->key, 'P-1');
        expect($posting->sending())->toBeTrue();
        // On its way the refusal is about this very attempt, else about another posting of the day.
        $act === 'refusal' && $moment === 'sending' ? $this->periods->rejected($posting->id, $posting->key, 'closed') : $run();
    }

    $after = $this->periods->begin($posting->id);

    expect($after->status)->toBe($status)->and($after->reviewCode)->toBe($code)->and($after->period->answer !== null)->toBe($answered)
        ->and($after->key === $posting->key)->toBe($code !== PeriodRegistry::REFUSED);
})->with([
    'give before the plan' => ['give', 'before', PostingRecord::SENDING, null, true],
    'give between plan and begin' => ['give', 'between', PostingRecord::SENDING, null, true],
    'give while sending' => ['give', 'sending', PostingRecord::SENDING, null, false],
    'give after posted' => ['give', 'posted', PostingRecord::POSTED, null, false],
    'withdraw before the plan' => ['withdraw', 'before', PostingRecord::WAITING, PeriodRegistry::UNKNOWN, false],
    'withdraw between plan and begin' => ['withdraw', 'between', PostingRecord::WAITING, PeriodRegistry::UNKNOWN, false],
    'withdraw while sending' => ['withdraw', 'sending', PostingRecord::SENDING, null, true],
    'withdraw after posted' => ['withdraw', 'posted', PostingRecord::POSTED, null, true],
    'lock before the plan' => ['lock', 'before', PostingRecord::WAITING, PeriodRegistry::LOCKED, false],
    'lock between plan and begin' => ['lock', 'between', PostingRecord::WAITING, PeriodRegistry::LOCKED, false],
    'lock while sending' => ['lock', 'sending', PostingRecord::SENDING, null, true],
    'lock after posted' => ['lock', 'posted', PostingRecord::POSTED, null, true],
    'refusal before the plan' => ['refusal', 'before', PostingRecord::WAITING, PeriodRegistry::UNKNOWN, false],
    'refusal between plan and begin' => ['refusal', 'between', PostingRecord::WAITING, PeriodRegistry::UNKNOWN, false],
    'refusal while sending' => ['refusal', 'sending', PostingRecord::WAITING, PeriodRegistry::REFUSED, false],
    'refusal after posted' => ['refusal', 'posted', PostingRecord::POSTED, null, true],
]);

it('covers only that the system tells nothing, and says why else it asks', function (Closure $set, string $day, string $zone, ?string $why, bool $covered) {
    afinaGive($this);
    $set($this);
    $posting = $this->periods->plan(afinaUntold(day: $day, zone: $zone));

    expect($posting->period->why)->toBe($why)->and($posting->period->state)->toBe(Period::UNKNOWN)->and($posting->period->answer !== null)->toBe($covered)
        ->and($posting->ready())->toBe($covered)->and($posting->reviewCode)->toBe($covered ? null : PeriodRegistry::UNKNOWN);
})->with(function () {
    $report = fn (array $periods, string $at = '2027-01-20T10:00:00.000Z') => fn (object $test) => $test->periods->report($test->ledger, $periods, 'Europe/Bratislava', 'x', $at);
    $refuse = function (object $test) {
        $other = afinaSend($test, afinaUntold('payment:other'));
        $test->periods->rejected($other->id, $other->key, 'closed');
    };

    return [
        'nothing reported' => [fn () => null, '2026-12-31', 'Europe/Bratislava', PeriodCheck::NO_REPORT, true],
        'an empty report' => [$report([]), '2026-12-31', 'Europe/Bratislava', PeriodCheck::NOT_COVERED, true],
        'a report of unknown periods only' => [$report([new Period(Period::UNKNOWN)]), '2026-12-31', 'America/Los_Angeles', PeriodCheck::NOT_COVERED, true],
        'a day left out by a system that reports open ones' => [$report([new Period(Period::OPEN, '2027-01-01')]), '2026-12-31', 'Europe/Bratislava', PeriodCheck::NOT_COVERED, false],
        'a day left out by a system that reports locked ones' => [$report([new Period(Period::LOCKED, null, '2026-11-30')]), '2026-12-31', 'Europe/Bratislava', PeriodCheck::NOT_COVERED, false],
        'an open answer that is too old' => [$report([new Period(Period::OPEN)], '2027-01-20T08:00:00.000Z'), '2026-12-31', 'Europe/Bratislava', PeriodCheck::STALE, false],
        'a day next to a lock in another zone' => [$report(Period::lockedThrough('2026-12-31')), '2027-01-01', 'America/Los_Angeles', PeriodCheck::OTHER_ZONE, false],
        'a day the system refused, without a report' => [$refuse, '2026-12-31', 'Europe/Bratislava', PeriodCheck::REFUSED_SINCE, false],
        'another day than the refused one' => [$refuse, '2026-12-30', 'Europe/Bratislava', PeriodCheck::NO_REPORT, true],
    ];
});

it('never answers for a day that was refused before it was given, or for the first of two refused days', function () {
    $first = afinaSend($this, afinaUntold(with: ['refusesLocked' => true, 'adjustable' => true]));
    $this->periods->rejected($first->id, $first->key, 'closed');
    $this->reviews->resolveWithInputs($this->reviews->open(1)[0]->id, PeriodReviews::POST_ADJUSTMENT, 'manager:7', 'x', ['date' => '2027-01-05', 'evidence' => 'mail']);
    $second = $this->periods->begin($first->id);
    $this->periods->rejected($second->id, $second->key, 'closed too');
    afinaGive($this);

    expect($this->periods->plan(afinaUntold('payment:2'))->period->why)->toBe(PeriodCheck::REFUSED_SINCE)
        ->and($this->periods->plan(afinaUntold('payment:3', day: '2027-01-05'))->period->why)->toBe(PeriodCheck::REFUSED_SINCE)
        ->and($this->periods->plan(afinaUntold('payment:4', day: '2027-01-06'))->ready())->toBeTrue()
        ->and($this->periods->plan(afinaUntold(with: ['refusesLocked' => true, 'adjustable' => true]))->reviewCode)->toBe(PeriodRegistry::REFUSED);
});

it('lets the waiting postings go in batches, wakes their deliveries and closes no review with another cause', function () {
    $this->periods->plan(afinaUntold('no_date', ['dates' => new AccountingDates()]));
    $refused = afinaSend($this, afinaUntold('refused', ['refusesLocked' => true], '2026-11-30'));
    $this->periods->rejected($refused->id, $refused->key, 'closed');
    $left = DB::table('afina_posting_reviews')->whereNull('closed_at')->get()->all();

    foreach (range(1, StandingAnswers::BATCH + 1) as $n) {
        $this->periods->plan(afinaUntold("payment:{$n}", ['orders' => [Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => (string) $n])]]));
    }

    $signals = fn () => (int) DB::table('afina_sequences')->where('name', Parking::SIGNALS)->value('value');
    $before = $signals();
    $answer = afinaGive($this);
    $periods = DB::table('afina_postings')->where('event_key', 'like', 'payment:%')->where('status', PostingRecord::READY)->pluck('period');

    expect($periods)->toHaveCount(StandingAnswers::BATCH + 1)->and(json_decode($periods->last(), true)['answer'])->toBe($answer)
        ->and($signals())->toBe($before + StandingAnswers::BATCH + 1)
        ->and(DB::table('afina_posting_reviews')->whereNull('closed_at')->get()->all())->toEqual($left)
        ->and(DB::table('afina_posting_reviews')->where('code', PeriodRegistry::UNKNOWN)->where('action', 'cleared')->count())->toBe(StandingAnswers::BATCH + 1);
});

it('finishes an interrupted run on the next click, with one act in the history', function () {
    foreach (range(1, StandingAnswers::BATCH + 1) as $n) {
        $this->periods->plan(afinaUntold("payment:{$n}"));
    }

    $ledger = afinaLedgerId($this);
    $updates = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$updates) {
        if (str_starts_with(afinaPlainSql($sql), 'update afina_postings') && ++$updates === StandingAnswers::BATCH + 1) {
            throw new RuntimeException('The database went away.');
        }
    });
    $ready = fn () => DB::table('afina_postings')->where('event_key', 'like', 'payment:%')->where('status', PostingRecord::READY)->count();

    expect(fn () => $this->answers->give($ledger, 0, 'manager:7', 'open'))->toThrow(RuntimeException::class)->and($ready())->toBe(StandingAnswers::BATCH)
        ->and($this->answers->ledgers()[0]['waiting'])->toBe(1)
        ->and($this->answers->give($ledger, 0, 'manager:7', 'open')['given'])->toBeFalse()->and($ready())->toBe(StandingAnswers::BATCH + 1)
        ->and(DB::table('afina_period_answers')->count())->toBe(1);
});

it('lets one of two people give it, repeats nothing, and never undoes a later act by a late click', function () {
    $ledger = afinaLedgerId($this);
    $first = $this->answers->give($ledger, 0, 'manager:7', 'open');
    $second = $this->answers->give($ledger, 0, 'manager:8', 'open too');

    expect($first['given'])->toBeTrue()->and($second)->toBe(['answer' => $first['answer'], 'given' => false])
        ->and($this->answers->withdraw($first['answer'], 'manager:8', 'closed'))->toBeTrue()->and($this->answers->withdraw($first['answer'], 'manager:7', 'closed'))->toBeFalse()
        // The click of somebody who had not seen that it was given and withdrawn.
        ->and(afinaPeriodRefusal(fn () => $this->answers->give($ledger, 0, 'manager:7', 'open')))->toBe(PeriodException::STATE);

    $again = $this->answers->give($ledger, $this->answers->ledgers()[0]['seen'], 'manager:9', 'open again')['answer'];

    expect($this->answers->withdraw($first['answer'], 'manager:8', 'closed'))->toBeFalse()->and($this->answers->ledgers()[0]['standing'])->toMatchArray(['id' => $again, 'actor' => 'manager:9'])
        ->and(array_map(fn ($act) => [$act['event'], $act['actor'], $act['reason']], $this->answers->ledgers()[0]['history']))
        ->toBe([['given', 'manager:9', 'open again'], ['withdrawn', 'manager:8', 'closed'], ['given', 'manager:7', 'open']])
        ->and(afinaPeriodRefusal(fn () => $this->answers->give(999, 0, 'manager:7', 'x')))->toBe(PeriodException::UNKNOWN)
        ->and(afinaPeriodRefusal(fn () => $this->answers->withdraw(999, 'manager:7', 'x')))->toBe(PeriodException::UNKNOWN);
});

it('takes it from nobody but a person', function (string $actor) {
    $ledger = afinaLedgerId($this);
    $answer = afinaGive($this);

    foreach ([fn () => $this->answers->give($ledger, 0, $actor, 'x'), fn () => $this->answers->withdraw($answer, $actor, 'x'), fn () => $this->answers->recheck($ledger, $actor)] as $call) {
        expect(afinaPeriodRefusal($call))->toBe(PeriodException::PEOPLE_ONLY);
    }

    expect($this->answers->ledgers()[0]['standing']['id'])->toBe($answer);
})->with(['an agent' => ['mcp:7'], 'a console run' => ['console'], 'nobody' => ['']]);

it('counts for its own ledger only', function (Ledger $other) {
    afinaGive($this);
    expect($this->periods->plan(afinaUntold())->ready())->toBeTrue()->and($this->periods->plan(afinaUntold(with: ['ledger' => $other]))->reviewCode)->toBe(PeriodRegistry::UNKNOWN);
})->with([
    'test instead of live' => [fn () => new Ledger('zoho', 'test', 'org-1', connectionId: 'c1')],
    'another connection' => [fn () => new Ledger('zoho', 'live', 'org-1', connectionId: 'c2')],
    'another entity' => [fn () => new Ledger('zoho', 'live', 'org-2', connectionId: 'c1')],
    'another part of the books' => [fn () => new Ledger('zoho', 'live', 'org-1', 'vat', 'c1')],
]);

it('leaves a posting to people once a person undid an agent there', function () {
    $posting = $this->periods->plan(afinaUntold(with: ['adjustable' => true]));
    $this->reviews->resolveWithInputs($this->reviews->open(1)[0]->id, PeriodReviews::POST_ADJUSTMENT, 'mcp:5', 'x', ['date' => '2027-01-20', 'evidence' => 'mail']);
    $decision = (int) DB::table('afina_posting_decisions')->value('id');
    afinaGive($this);
    // Held as before: the answer is about the original day only.
    expect($this->periods->begin($posting->id)->reviewCode)->toBe(PeriodRegistry::HELD);
    $this->periods->settle($decision, AgentDecisions::UNDO, 'manager:7', 'wrong');
    $this->answers->recheck(afinaLedgerId($this), 'manager:7');

    expect($this->periods->begin($posting->id))->toMatchObject(['status' => PostingRecord::WAITING, 'reviewCode' => PeriodRegistry::UNKNOWN])
        ->and($this->periods->plan(afinaUntold('payment:2'))->ready())->toBeTrue();
});

it('answers no missing date and moves no adjustment before the original day', function () {
    afinaGive($this);
    $dateless = $this->periods->plan(afinaUntold('no_date', ['dates' => new AccountingDates()]));
    expect($dateless->reviewCode)->toBe(PeriodRegistry::DATE_MISSING)->and($dateless->period->answer)->toBeNull();

    $sent = afinaSend($this, afinaUntold(with: ['adjustable' => true]));
    $this->periods->rejected($sent->id, $sent->key, 'closed');
    $review = array_values(array_filter($this->reviews->open(1), fn ($item) => $item->code === PeriodRegistry::REFUSED))[0]->id;

    foreach (['2026-12-31', '2026-12-30'] as $day) {
        expect(fn () => $this->reviews->resolveWithInputs($review, PeriodReviews::POST_ADJUSTMENT, 'manager:7', 'x', ['date' => $day, 'evidence' => 'x']))->toThrow(ReviewException::class);
    }

    $this->reviews->resolveWithInputs($review, PeriodReviews::POST_ADJUSTMENT, 'manager:7', 'x', ['date' => '2027-01-02', 'evidence' => 'x']);
    expect($this->periods->begin($sent->id)->postingDate->date)->toBe('2027-01-02');
});

it('keeps with the posting that the answer let it through, also after it was withdrawn', function () {
    $answer = afinaGive($this);
    $sent = afinaSend($this, afinaUntold());
    $this->answers->withdraw($answer, 'manager:7', 'closed');
    $done = $this->periods->posted($sent->id, $sent->key, 'P-1');
    $log = array_column($this->queries->history($sent->id), 'data', 'event');

    expect($done->period->answer)->toBe($answer)->and($log['sending']['period']['answer'])->toBe($answer);

    $other = afinaUntold('payment:2', ['refusesLocked' => true]);
    expect($this->periods->plan($other)->period->answer)->toBeNull();
});

it('asks again after a withdrawal when an attempt is proven to have made no entry', function () {
    $answer = afinaGive($this);
    $sent = afinaSend($this, afinaUntold());
    $this->answers->withdraw($answer, 'manager:7', 'closed');

    expect($this->periods->notPosted($sent->id, $sent->key, 'timeout')->reviewCode)->toBe(PeriodRegistry::UNKNOWN);
});

it('reads everything the answer decides with locks', function () {
    $ledger = afinaLedgerId($this);
    $this->periods->report($this->ledger, [], 'Europe/Bratislava', 'x');
    $posting = $this->periods->plan(afinaUntold());
    $grammar = afinaUnlockedReads();
    $answer = $this->answers->give($ledger, 0, 'manager:7', 'open')['answer'];
    $this->periods->begin($posting->id);
    $this->answers->withdraw($answer, 'manager:7', 'closed');

    // Only what never changes: the ledger of a posting and of an answer. The counter is that of the wake, under its own lock.
    expect(array_values(array_diff(array_unique($grammar->unlocked), ['select value from afina_sequences where name = ? limit 1'])))->toBe(['select id, ledger_id from afina_postings where uuid = ? limit 1',
        'select ledger_id from afina_period_answers where id = ? and event = ? limit 1']);
});

it('stores the longest values it takes, with the time zone of the act', function () {
    $ledger = afinaLedgerId($this);
    $answer = $this->answers->give($ledger, 0, 'manager:' . str_repeat('7', 300), str_repeat('ž', 600))['answer'];
    $this->answers->withdraw($answer, 'manager:' . str_repeat('8', 300), str_repeat('ž', 600));

    foreach (DB::table('afina_period_answers')->get() as $row) {
        expect(mb_strlen($row->actor))->toBe(191)->and(mb_strlen($row->reason))->toBeLessThanOrEqual(500)->and((int) $row->recorded_ts)->toBe(Carbon::now()->getTimestamp())
            ->and($row->day_zone_from)->toBe('recorded')->and($row->day_zone)->not->toBeEmpty();
    }

    expect($this->answers->ledgers()[0]['history'][0]['at'])->toBe('2027-01-20T10:00:00.000Z');
});

it('asks for every posting as before until the migration has run, and the migration can run twice', function () {
    $migration = require afinaPath('database/migrations/2027_02_08_000001_create_afina_period_answers.php');
    Schema::drop('afina_period_answers');
    Schema::table('afina_period_ledgers', fn ($table) => $table->dropColumn('answer_id'));
    $ledger = afinaLedgerId($this);
    $posting = $this->periods->plan(afinaUntold());

    expect($posting->reviewCode)->toBe(PeriodRegistry::UNKNOWN)->and($this->answers->ledgers())->toBe([])
        ->and(afinaPeriodRefusal(fn () => $this->answers->give($ledger, 0, 'manager:7', 'open')))->toBe(PeriodException::STATE)
        ->and($this->periods->recheckUnknown($ledger, 0, 10))->toBeNull();

    $migration->up();
    $migration->up();
    $this->answers->give($ledger, 0, 'manager:7', 'open');
    expect($this->periods->begin($posting->id)->sending())->toBeTrue();
});

/** A manager site with one posting that waits because nobody knows; the signed-in person has these permissions. */
function afinaLedgerSite(object $test, array $permissions = [Permissions::VIEW, Permissions::MANAGE]): PostingRecord
{
    $test->app = afinaManagerBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    (new aFinaServiceProvider($test->app))->register();
    afinaMcpAs(AFINA_MCP_MANAGER, $permissions);
    $test->periods = $test->app->make(PeriodRegistry::class);
    $test->answers = $test->app->make(StandingAnswers::class);

    return $test->periods->plan(afinaUntold());
}

it('is given and withdrawn on the Reviews tab, with a confirmation that names the ledger', function () {
    $posting = afinaLedgerSite($this);
    $page = fn (array $query = []) => html_entity_decode((string) afinaManagerGet(['tab' => 'reviews'] + $query)->getContent(), ENT_QUOTES);
    $ledger = $this->answers->ledgers()[0]['id'];
    $form = ['ledger' => (string) $ledger, 'seen' => '0', 'reason' => 'closed on paper only', 'confirm' => '1'];

    expect($page())->toContain('I made sure that the periods of zoho org-1 general (live, connection c1) are open')->toContain('Postings that wait because nobody knows: 1')
        ->toContain('reviews/ledger/open')->not->toContain('reviews/ledger/recheck')
        ->and($page(['source' => 'agent_decisions']))->not->toContain('reviews/ledger/open')
        ->and(afinaManagerPost('ledgerOpen', ['confirm' => ''] + $form)->getStatusCode())->toBe(422)
        ->and(afinaManagerPost('ledgerOpen', ['reason' => ' '] + $form)->getStatusCode())->toBe(422)
        ->and($this->answers->ledgers()[0]['standing'])->toBeNull();

    $given = afinaManagerPost('ledgerOpen', $form);
    expect($given->getStatusCode())->toBe(303)->and($given->headers->get('Location'))->toContain('notice=ledger_opened')->toEndWith('#af-ledgers')
        ->and(afinaManagerPost('ledgerOpen', $form)->headers->get('Location'))->toContain('notice=ledger_open_already')
        ->and($page())->toContain('2027-01-20 10:00:00 UTC: counted as open by manager:' . AFINA_MCP_MANAGER . '. Reason: closed on paper only')->toContain('reviews/ledger/withdraw')
        ->not->toContain('reviews/ledger/recheck')
        ->and($this->periods->plan(afinaUntold())->ready())->toBeTrue();

    $withdraw = ['answer' => (string) $this->answers->ledgers()[0]['standing']['id'], 'reason' => 'the year is closed', 'confirm' => '1'];
    expect(afinaManagerPost('ledgerWithdraw', ['confirm' => ''] + $withdraw)->getStatusCode())->toBe(422)
        ->and(afinaManagerPost('ledgerWithdraw', $withdraw)->headers->get('Location'))->toContain('notice=ledger_withdrawn')
        ->and(afinaManagerPost('ledgerWithdraw', $withdraw)->headers->get('Location'))->toContain('notice=ledger_withdrawn_already')
        ->and($page())->toContain('Reason: the year is closed')->toContain('Reason: closed on paper only')
        ->and(afinaManagerPost('ledgerOpen', $form)->getStatusCode())->toBe(409)
        ->and(afinaManagerPost('ledgerOpen', ['ledger' => '999'] + $form)->getStatusCode())->toBe(404)
        ->and($this->periods->begin($posting->id)->waiting())->toBeTrue();
});

it('offers to check the postings an interrupted run left', function () {
    $posting = afinaLedgerSite($this);
    $ledger = $this->answers->ledgers()[0]['id'];
    DB::table('afina_period_answers')->insert(['ledger_id' => $ledger, 'event' => 'given', 'actor' => 'manager:7', 'reason' => 'x', 'recorded_at' => Carbon::now()]);
    DB::table('afina_period_ledgers')->update(['answer_id' => DB::table('afina_period_answers')->value('id')]);

    expect((string) afinaManagerGet(['tab' => 'reviews'])->getContent())->toContain('reviews/ledger/recheck')
        ->and(afinaManagerPost('ledgerRecheck', ['ledger' => (string) $ledger])->headers->get('Location'))->toContain('notice=ledger_rechecked')
        ->and($this->app->make(PeriodQueries::class)->find($posting->id)->ready())->toBeTrue();
});

it('lets only a person who may manage decide; a viewer sees no reason and an agent sees only that it stands', function () {
    afinaLedgerSite($this);
    $ledger = $this->answers->ledgers()[0]['id'];
    $this->answers->give($ledger, 0, 'manager:7', 'a private reason');
    $standing = $this->answers->ledgers()[0]['standing']['id'];
    $calls = fn (LedgerAdmin $admin) => [fn () => $admin->give(['ledger' => $ledger, 'seen' => $standing, 'reason' => 'x', 'confirm' => true]),
        fn () => $admin->withdraw(['answer' => $standing, 'reason' => 'x', 'confirm' => true]), fn () => $admin->recheck(['ledger' => $ledger])];

    foreach ($calls((new Operations($this->app, Access::current(Access::MCP)))->ledgerAdmin()) as $call) {
        expect($call)->toThrow(AdminFailure::class, 'Only a person');
    }

    $told = afinaMcpCall(ReviewsTool::class, ['source' => 'periods'])['data'];
    expect($told['open_ledgers'])->toBe([['provider' => 'zoho', 'connection' => 'c1', 'environment' => 'live', 'entity' => 'org-1', 'ledger' => 'general', 'since' => '2027-01-20T10:00:00.000Z']])
        ->and(json_encode($told))->not->toContain('a private reason')
        ->and(afinaMcpCall(ReviewsTool::class, ['source' => AgentDecisions::KEY])['data'])->not->toHaveKey('open_ledgers');

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $page = (string) afinaManagerGet(['tab' => 'reviews'])->getContent();
    expect($page)->toContain('Open until you say otherwise')->toContain('(shown to managers who may decide)')->not->toContain('a private reason')->not->toContain('reviews/ledger/');

    foreach ($calls((new Operations($this->app, Access::current(Access::MANAGER)))->ledgerAdmin()) as $call) {
        expect($call)->toThrow(AdminFailure::class);
    }

    expect($this->answers->ledgers()[0]['standing']['id'])->toBe($standing);
});

it('reaches the answer of every ledger, however many there are', function () {
    afinaLedgerSite($this);
    $first = $this->answers->ledgers()[0]['id'];
    $row = (array) DB::table('afina_period_ledgers')->where('id', $first)->first();

    foreach (range(100, 319) as $n) {
        DB::table('afina_period_ledgers')->insert(['id' => $first + $n, 'entity' => "org-{$n}"] + $row);
    }

    $last = $first + 319;
    $answer = $this->answers->give($last, 0, 'manager:7', 'closed on paper only')['answer'];
    $page = fn (int $n) => (string) afinaManagerGet(['tab' => 'reviews', 'ledgers_page' => (string) $n])->getContent();

    // 221 ledgers: org-1 and 220 more, 50 per page.
    expect($page(1))->toContain('ledgers_page=2')->not->toContain('org-319')
        ->and($page(5))->toContain('org-319')->toContain('ledgers_page=4')->not->toContain('ledgers_page=6')
        ->and($page(6))->toContain('ledgers_page=5')
        ->and(array_column(afinaMcpCall(ReviewsTool::class, ['source' => 'periods'])['data']['open_ledgers'], 'entity'))->toBe(['org-319']);

    $withdrawn = afinaManagerPost('ledgerWithdraw', ['answer' => (string) $answer, 'reason' => 'the year is closed', 'confirm' => '1', 'return' => 'ledgers_page=5']);
    expect($withdrawn->headers->get('Location'))->toContain('ledgers_page=5')->toContain('notice=ledger_withdrawn')
        ->and($this->answers->ledgers(true))->toBe([]);
});

it('shows the Reviews tab without the ledgers until the migration has run', function () {
    afinaLedgerSite($this);
    Schema::drop('afina_period_answers');
    Schema::table('afina_period_ledgers', fn ($table) => $table->dropColumn('answer_id'));

    expect((string) afinaManagerGet(['tab' => 'reviews'])->getContent())->toContain('payment:1')->not->toContain('af-ledgers')
        ->and(afinaMcpCall(ReviewsTool::class, [])['data']['open_ledgers'])->toBe([]);
});
