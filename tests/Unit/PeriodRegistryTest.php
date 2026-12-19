<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DeadlineWatcher;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\WatchedDeadline;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Periods\AccountingDate;
use Elcreator\aFina\Periods\AccountingDates;
use Elcreator\aFina\Periods\Ledger;
use Elcreator\aFina\Periods\Period;
use Elcreator\aFina\Periods\PeriodCheck;
use Elcreator\aFina\Periods\PeriodException;
use Elcreator\aFina\Periods\PeriodQueries;
use Elcreator\aFina\Periods\PeriodRegistry;
use Elcreator\aFina\Periods\PeriodReviews;
use Elcreator\aFina\Periods\PostingPlan;
use Elcreator\aFina\Periods\PostingRecord;
use Elcreator\aFina\Review\ReviewException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    $this->queries = new PeriodQueries();
    $this->periods = new PeriodRegistry($this->queries);
    $this->reviews = new PeriodReviews($this->periods, $this->queries, afinaDocQueries());
    $this->ledger = new Ledger('zoho', 'live', 'org-1', connectionId: 'c1');
});

afterEach(fn () => Carbon::setTestNow());

function afinaDay(string $date, string $zone = 'Europe/Bratislava', string $source = 'zoho_invoice'): AccountingDate
{
    return new AccountingDate($date, $zone, $source);
}

/** The correction of a sale of 28 December 2026, as its connector plans it; the books are kept in Bratislava. */
function afinaPosting(array $with = []): PostingPlan
{
    return new PostingPlan(...$with + [
        'ledger' => new Ledger('zoho', 'live', 'org-1', connectionId: 'c1'),
        'eventKey' => 'credit_note:refund:17',
        'purpose' => 'credit_note',
        'dates' => new AccountingDates(issue: afinaDay('2026-12-28'), supply: afinaDay('2026-12-27'), tax: afinaDay('2026-12-27'), payment: afinaDay('2026-12-29'),
            posting: afinaDay('2026-12-31', source: 'zoho_credit_note'), correction: afinaDay('2027-01-12', source: 'shop_refund')),
        'orders' => [Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '42'])],
    ]);
}

function afinaPeriodReason(Closure $call): ?string
{
    try {
        $call();
    } catch (PeriodException $e) {
        return $e->reason;
    }

    return null;
}

/** @return list<string> */
function afinaPeriodCodes(): array
{
    return DB::table('afina_posting_reviews')->whereNull('closed_at')->orderBy('id')->pluck('code')->all();
}

it('corrects a December sale in January on a day a person chose and keeps every original date', function () {
    $plan = afinaPosting(['adjustable' => true]);
    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'zoho_transaction_lock');
    $posting = $this->periods->plan($plan);

    expect($posting->status)->toBe(PostingRecord::WAITING)->and($posting->reviewCode)->toBe(PeriodRegistry::LOCKED)->and($posting->period->state)->toBe(Period::LOCKED)
        ->and($this->periods->begin($posting->id)->sending())->toBeFalse();

    $item = $this->reviews->open(1)[0];
    expect(array_column($item->toArray()['actions'], 'key'))->toBe([PeriodReviews::POST_ADJUSTMENT, PeriodReviews::LINK_EXTERNAL])
        ->and($item->details['locked_until'])->toBe('2026-12-31')->and($item->details['correction_date'])->toBe('2027-01-12 (shop_refund)');

    $this->reviews->resolveWithInputs($item->id, PeriodReviews::POST_ADJUSTMENT, 'manager:7', 'correct in January', ['date' => '2027-01-20', 'evidence' => 'mail of 2027-01-19']);
    $sent = $this->periods->begin($this->periods->plan($plan)->id);

    expect($sent->sending())->toBeTrue()->and($sent->adjusts())->toBeTrue()
        ->and($sent->postingDate->date)->toBe('2027-01-20')->and($sent->postingDate->origin)->toBe(AccountingDate::ENTERED)
        ->and($sent->dates->toArray())->toBe($plan->dates->toArray())
        ->and([$sent->actor, $sent->reason, $sent->evidence])->toBe(['manager:7', 'correct in January', 'mail of 2027-01-19']);

    $done = $this->periods->posted($sent->id, $sent->key, 'CN-9');
    expect($done->done())->toBeTrue()->and($done->postingDate->date)->toBe('2027-01-20')->and($done->dates->toArray())->toBe($plan->dates->toArray())
        ->and(array_column($this->queries->history($done->id), 'event'))->toBe(['planned', 'decided', 'sending', 'posted'])->and(afinaPeriodCodes())->toBe([]);
});

it('takes a refusal after the check without touching a date, and never lifts it by a newer report alone', function () {
    $plan = afinaPosting();
    $this->periods->report($this->ledger, [new Period(Period::OPEN)], 'Europe/Bratislava', 'zoho_transaction_lock');
    $sent = $this->periods->begin($this->periods->plan($plan)->id);
    expect($sent->sending())->toBeTrue()->and($sent->period->open())->toBeTrue()->and($sent->period->checkedAt)->toBe('2027-01-20T10:00:00.000Z');

    // The accountant locked December between the check and the write.
    $refused = $this->periods->rejected($sent->id, $sent->key, 'transaction_locked');
    expect($refused->waiting())->toBeTrue()->and($refused->reviewCode)->toBe(PeriodRegistry::REFUSED)->and($refused->rejection)->toBe('transaction_locked')
        ->and($refused->dates->toArray())->toBe($plan->dates->toArray())->and($refused->postingDate->date)->toBe('2026-12-31')
        ->and($refused->key)->not->toBe($sent->key)
        ->and($this->queries->state($this->ledger, afinaDay('2026-12-31'))->why)->toBe(PeriodCheck::REFUSED_SINCE)
        ->and($this->queries->state($this->ledger, afinaDay('2026-12-30'))->open())->toBeTrue();

    // The same refusal again, then a report that still says open: a person decides all the same.
    $this->periods->rejected($sent->id, $sent->key, 'transaction_locked');
    Carbon::setTestNow('2027-01-20 11:00:00');
    $this->periods->report($this->ledger, [new Period(Period::OPEN)], 'Europe/Bratislava', 'zoho_transaction_lock');
    expect($this->periods->begin($sent->id)->waiting())->toBeTrue()->and(afinaPeriodCodes())->toBe([PeriodRegistry::REFUSED])
        ->and(array_column($this->queries->history($sent->id), 'event'))->toBe(['planned', 'sending', 'rejected']);

    $this->reviews->resolveWithInputs($this->reviews->open(1)[0]->id, PeriodReviews::POST_ORIGINAL, 'manager:7', '', ['evidence' => 'opened by the accountant']);
    $again = $this->periods->begin($sent->id);
    expect($again->sending())->toBeTrue()->and($again->postingDate->date)->toBe('2026-12-31')->and($again->reason)->toBeNull()->and($again->rejection)->toBe('transaction_locked');
});

it('makes exactly one permitted adjustment however often it is retried', function () {
    $runner = new DatabaseOperationRunner(1);
    $remote = [];
    $lost = true;
    $plan = afinaPosting(['adjustable' => true, 'refusesLocked' => true]);
    $locked = true;
    $attempt = function () use (&$remote, &$lost, $plan, $runner) {
        $posting = $this->periods->begin($this->periods->plan($plan)->id);

        if (!$posting->sending()) {
            return $posting;
        }

        $request = new OperationRequest("zoho/post/{$posting->key}", OperationClass::NORMAL_WRITE, ['date' => $posting->postingDate->date], 'postings', recovery: RecoveryStrategy::QUERY);
        $result = $runner->run($request, function () use (&$remote, &$lost, $posting) {
            if ($posting->postingDate->date <= '2026-12-31') {
                throw new OperationRejectedException('locked');
            }

            $remote[] = $posting->postingDate->date;

            if ($lost) {
                throw new RuntimeException('timeout');
            }

            return ['id' => 'CN-1'];
        }, fn () => $remote === [] ? Recovery::absent() : Recovery::found(['id' => 'CN-1']));

        return match (true) {
            $result->succeeded() => $this->periods->posted($posting->id, $posting->key, $result->result['id']),
            $result->needsRecovery() => $posting,
            default => $this->periods->rejected($posting->id, $posting->key, 'locked'),
        };
    };

    expect($attempt()->waiting())->toBeTrue()->and($attempt()->waiting())->toBeTrue()->and($remote)->toBe([]);

    $review = $this->reviews->open(1)[0];
    $inputs = ['date' => '2027-01-20', 'evidence' => 'mail'];
    $this->reviews->resolveWithInputs($review->id, PeriodReviews::POST_ADJUSTMENT, 'manager:7', '', $inputs);
    expect(fn () => $this->reviews->resolveWithInputs($review->id, PeriodReviews::POST_ADJUSTMENT, 'manager:8', '', ['date' => '2027-01-21'] + $inputs))->toThrow(ReviewException::class);

    $unknown = $attempt();
    expect($unknown->sending())->toBeTrue()->and($remote)->toBe(['2027-01-20']);

    // While the outcome is unknown, neither a lock on the chosen day nor another begin() changes the day or the key.
    $this->periods->report($this->ledger, Period::lockedThrough('2027-01-31'), 'Europe/Bratislava', 'zoho_transaction_lock');
    expect($this->periods->begin($unknown->id)->key)->toBe($unknown->key)->and(afinaPeriodCodes())->toBe([]);

    $lost = false;
    $done = $attempt();
    $attempt();
    expect($done->reference)->toBe('CN-1')->and($done->key)->toBe($unknown->key)->and($attempt()->done())->toBeTrue()->and($remote)->toBe(['2027-01-20'])
        ->and($this->periods->posted($done->id, $done->key, 'CN-1')->done())->toBeTrue()
        ->and(afinaPeriodReason(fn () => $this->periods->posted($done->id, $done->key, 'CN-2')))->toBe(PeriodException::DUPLICATE);
});

it('handles a system without a period API: it may be tried when it refuses itself, otherwise a person is asked', function () {
    expect($this->queries->state($this->ledger, afinaDay('2026-12-31')))->toEqual(new PeriodCheck(Period::UNKNOWN, PeriodCheck::NO_REPORT));

    $tried = $this->periods->begin($this->periods->plan(afinaPosting(['refusesLocked' => true]))->id);
    $asked = $this->periods->plan(afinaPosting(['eventKey' => 'payment:1', 'purpose' => 'payment']));

    expect($tried->sending())->toBeTrue()->and($tried->period->state)->toBe(Period::UNKNOWN)
        ->and($this->periods->posted($tried->id, $tried->key, '1')->period->state)->toBe(Period::UNKNOWN)
        ->and($asked->reviewCode)->toBe(PeriodRegistry::UNKNOWN)->and($asked->adjustable)->toBeFalse();

    $item = $this->reviews->open(1)[0];
    expect(array_column($item->toArray()['actions'], 'key'))->toBe([PeriodReviews::POST_ORIGINAL, PeriodReviews::LINK_EXTERNAL])
        ->and(fn () => $this->reviews->resolveWithInputs($item->id, PeriodReviews::POST_ADJUSTMENT, 'manager:7', 'x', ['date' => '2027-01-20', 'evidence' => 'x']))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->resolveWithInputs($item->id, PeriodReviews::POST_ORIGINAL, 'manager:7', 'x', ['evidence' => ' ']))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->resolve($item->id, 'manager:7', 'x'))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->dismiss($item->id, 'manager:7', 'x'))->toThrow(ReviewException::class);

    $this->reviews->resolveWithInputs($item->id, PeriodReviews::POST_ORIGINAL, 'manager:7', 'checked', ['evidence' => 'seen in the closing screen']);
    expect($this->periods->begin($asked->id)->route)->toBe(PostingRecord::ORIGINAL);
});

it('keeps to the fiscal year the accounting system reports, both ends included', function () {
    // A year from April to March; aFina computes none.
    $this->periods->report($this->ledger, [new Period(Period::LOCKED, '2025-04-01', '2026-03-31'), new Period(Period::OPEN, '2026-04-01', '2027-03-31')], 'Europe/Bratislava', 'fiscal_years');
    $state = fn (string $day) => $this->queries->state($this->ledger, afinaDay($day));

    expect($state('2025-03-31')->state)->toBe(Period::UNKNOWN)->and($state('2025-03-31')->why)->toBe(PeriodCheck::NOT_COVERED)
        ->and($state('2025-04-01')->locked())->toBeTrue()->and($state('2026-03-31')->locked())->toBeTrue()->and($state('2026-03-31')->period->until)->toBe('2026-03-31')
        ->and($state('2026-04-01')->open())->toBeTrue()->and($state('2027-03-31')->open())->toBeTrue()->and($state('2027-04-01')->state)->toBe(Period::UNKNOWN);

    $last = $this->periods->plan(afinaPosting(['dates' => new AccountingDates(posting: afinaDay('2026-03-31')), 'adjustable' => true]));
    $first = $this->periods->plan(afinaPosting(['eventKey' => 'invoice:2', 'dates' => new AccountingDates(posting: afinaDay('2026-04-01'))]));
    expect($last->waiting())->toBeTrue()->and($first->ready())->toBeTrue();

    $id = $this->reviews->open(1)[0]->id;

    foreach (['2026-03-31', '2026-03-01', '2026-02-30', ''] as $day) {
        expect(fn () => $this->reviews->resolveWithInputs($id, PeriodReviews::POST_ADJUSTMENT, 'manager:7', 'x', ['date' => $day, 'evidence' => 'x']))->toThrow(ReviewException::class);
    }

    $this->reviews->resolveWithInputs($id, PeriodReviews::POST_ADJUSTMENT, 'manager:7', 'x', ['date' => '2026-04-01', 'evidence' => 'x']);
    expect($this->periods->begin($last->id)->postingDate->date)->toBe('2026-04-01');
});

it('lets the stricter period win where a report overlaps', function () {
    $this->periods->report($this->ledger, [new Period(Period::OPEN), new Period(Period::UNKNOWN, '2026-11-01'), new Period(Period::LOCKED, null, '2026-11-30')], 'Europe/Bratislava', 'x');
    $state = fn (string $day) => $this->queries->state($this->ledger, afinaDay($day))->state;

    expect([$state('2026-11-15'), $state('2026-12-01'), $state('2026-10-01')])->toBe([Period::LOCKED, Period::UNKNOWN, Period::LOCKED])
        ->and($this->queries->periods($this->ledger))->toHaveCount(3)
        ->and(Period::lockedThrough(null))->toEqual([new Period(Period::OPEN)])
        ->and(Period::lockedThrough('2026-12-31')[1]->from)->toBe('2027-01-01');
});

it('takes the calendar day of an instant in the zone of the books', function (string $instant, string $zone, string $day) {
    $date = AccountingDate::ofInstant($instant, $zone, 'shop_paid_at');

    expect($date->date)->toBe($day)->and($date->origin)->toBe(AccountingDate::DERIVED)->and($date->instant)->toBe($instant)->and(AccountingDate::fromArray($date->toArray()))->toEqual($date);
})->with([
    'ahead of UTC' => ['2026-12-31T23:30:00.000Z', 'Europe/Bratislava', '2027-01-01'],
    'just before midnight' => ['2026-12-31T22:59:59.999Z', 'Europe/Bratislava', '2026-12-31'],
    'behind UTC' => ['2027-01-01T04:30:00.000Z', 'America/New_York', '2026-12-31'],
    'UTC' => ['2027-01-01T00:00:00.000Z', 'UTC', '2027-01-01'],
]);

it('refuses a derived date that is not the day of its instant', function () {
    expect(fn () => new AccountingDate('2026-12-31', 'Europe/Bratislava', 'x', AccountingDate::DERIVED, '2026-12-31T23:30:00.000Z'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AccountingDate('2026-12-31', 'Europe/Bratislava', 'x', AccountingDate::DERIVED))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AccountingDate('2026-12-31', 'Europe/Bratislava', 'x', instant: '2026-12-31T10:00:00.000Z'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AccountingDate('2026-12-32', 'Europe/Bratislava', 'x'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AccountingDate('2026-12-31', 'Bratislava', 'x'))->toThrow(InvalidArgumentException::class);
});

it('does not convert a day to the zone of the ledger: near the lock it is unknown', function () {
    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x');
    $state = fn (string $day, string $zone) => $this->queries->state($this->ledger, afinaDay($day, $zone));

    expect($state('2026-12-31', 'Europe/Prague')->locked())->toBeTrue()
        ->and($state('2026-12-31', 'America/New_York')->why)->toBe(PeriodCheck::OTHER_ZONE)->and($state('2027-01-01', 'America/New_York')->why)->toBe(PeriodCheck::OTHER_ZONE)
        ->and($state('2026-12-30', 'America/New_York')->locked())->toBeTrue()->and($state('2027-01-02', 'America/New_York')->open())->toBeTrue();
});

it('compares both ends of a day with the zone of the ledger', function (string $day, string $zone, string $ledgerZone, string $lockedFrom, bool $same) {
    $before = (new DateTimeImmutable($lockedFrom))->modify('-1 day')->format('Y-m-d');
    $this->periods->report($this->ledger, [new Period(Period::OPEN, null, $before), new Period(Period::LOCKED, $lockedFrom)], $ledgerZone, 'x');
    $check = $this->queries->state($this->ledger, afinaDay($day, $zone));

    expect($check->open())->toBe($same)->and($check->why)->toBe($same ? null : PeriodCheck::OTHER_ZONE)
        ->and(afinaDay($day, $zone)->sameMidnightIn($ledgerZone))->toBe($same)->and(afinaDay($day, $ledgerZone)->sameMidnightIn($zone))->toBe($same);
})->with([
    'only the ledger springs forward during the day' => ['2026-03-08', 'America/Lima', 'America/New_York', '2026-03-09', false],
    'the day before, with the same offset' => ['2026-03-07', 'America/Lima', 'America/New_York', '2026-03-08', true],
    'only the zone of the posting falls back during the day' => ['2026-11-01', 'America/New_York', 'America/Puerto_Rico', '2026-11-02', false],
    'the day starts at 01:00 in the ledger, its midnight does not exist' => ['2026-09-06', 'America/La_Paz', 'America/Santiago', '2026-09-07', false],
    'the day ends at a midnight that does not exist' => ['2026-09-05', 'America/La_Paz', 'America/Santiago', '2026-09-06', true],
]);

it('does not take the planned day for the day of the accountant\'s entry when nobody told it', function () {
    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x');
    $posting = $this->periods->plan(afinaPosting());
    $this->reviews->resolveWithInputs($this->reviews->open(1)[0]->id, PeriodReviews::LINK_EXTERNAL, 'manager:7', 'booked by hand', ['reference' => 'JE-6', 'date' => '']);

    expect($posting->postingDate->date)->toBe('2026-12-31')
        ->and($this->queries->find($posting->id))->toMatchObject(['status' => PostingRecord::EXTERNAL, 'postingDate' => null])
        ->and($this->queries->find($posting->id)->dates->posting->date)->toBe('2026-12-31');
});

it('does not lose the date of the accountant\'s entry while the time zone of the books is unknown', function () {
    $posting = $this->periods->plan(afinaPosting(['dates' => new AccountingDates(supply: afinaDay('2026-12-27'))]));
    $link = fn (array $inputs) => $this->reviews->resolveWithInputs($this->reviews->open(1)[0]->id, PeriodReviews::LINK_EXTERNAL, 'manager:7', 'booked by hand', $inputs + ['reference' => 'JE-5']);

    expect(fn () => $link(['date' => '2027-01-18']))->toThrow(ReviewException::class, 'time zone')
        ->and(afinaPeriodCodes())->toBe([PeriodRegistry::DATE_MISSING]);

    $link(['date' => '']);
    expect($this->queries->find($posting->id))->toMatchObject(['status' => PostingRecord::EXTERNAL, 'reference' => 'JE-5', 'postingDate' => null]);
});

it('leaves a missing date missing until its source gives it', function () {
    $this->periods->report($this->ledger, [new Period(Period::OPEN)], 'Europe/Bratislava', 'x');
    $dates = AccountingDates::ofDocument(new DocumentDates('Europe/Bratislava', issue: '2026-12-28'), 'zoho_invoice');
    $plan = fn (AccountingDates $dates) => afinaPosting(['dates' => $dates, 'required' => [AccountingDates::SUPPLY]]);
    $posting = $this->periods->plan($plan($dates));

    expect($posting->reviewCode)->toBe(PeriodRegistry::DATE_MISSING)->and($posting->postingDate)->toBeNull()->and($posting->dates->supply)->toBeNull()
        ->and($this->reviews->open(1)[0]->details['missing'])->toBe('supply, posting')
        ->and(array_column($this->reviews->open(1)[0]->toArray()['actions'], 'key'))->toBe([PeriodReviews::LINK_EXTERNAL])
        ->and($this->periods->begin($posting->id)->waiting())->toBeTrue();

    $known = $this->periods->plan($plan(new AccountingDates(supply: afinaDay('2026-12-27'), posting: afinaDay('2026-12-28'))));
    expect($known->ready())->toBeTrue()->and($known->dates->issue->date)->toBe('2026-12-28')->and($known->dates->missing())->toBe(['tax', 'payment', 'correction'])
        ->and(afinaPeriodCodes())->toBe([])
        ->and(array_keys($this->queries->history($posting->id)[1]['data']['dates']))->toBe(['supply', 'posting']);
});

it('refuses to change a recorded date and stores nothing of it', function () {
    $posting = $this->periods->plan(afinaPosting(['refusesLocked' => true]));
    $other = new AccountingDates(tax: afinaDay('2027-01-02'), posting: afinaDay('2026-12-31', 'UTC'), correction: afinaDay('2027-01-12', source: 'another_source'));

    try {
        $this->periods->plan(afinaPosting(['dates' => $other]));
        $fields = [];
    } catch (PeriodException $e) {
        $fields = $e->fields;
    }

    expect($fields)->toBe(['tax', 'posting'])->and($this->queries->find($posting->id))->toEqual($posting);
});

it('clears a reported lock by a newer report only, and wakes nothing that is settled', function () {
    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x');
    $waiting = $this->periods->plan(afinaPosting());
    $linked = $this->periods->plan(afinaPosting(['eventKey' => 'credit_note:refund:18']));
    $items = $this->reviews->open(1);

    expect(fn () => $this->reviews->resolveWithInputs($items[0]->id, PeriodReviews::POST_ORIGINAL, 'manager:7', 'x', ['evidence' => 'x']))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->resolveWithInputs($items[1]->id, PeriodReviews::LINK_EXTERNAL, 'manager:7', 'x', ['reference' => '']))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->resolveWithInputs($items[1]->id, PeriodReviews::LINK_EXTERNAL, 'manager:7', 'x', ['reference' => 'JE-1', 'date' => '2027-02-30']))->toThrow(ReviewException::class);

    $this->reviews->resolveWithInputs($items[1]->id, PeriodReviews::LINK_EXTERNAL, 'manager:7', 'booked by hand', ['reference' => 'JE-2027-5', 'date' => '2027-01-18']);

    // Late news does not count, and a lock does not wear off.
    $this->periods->report($this->ledger, [new Period(Period::OPEN)], 'Europe/Bratislava', 'x', '2027-01-20T09:00:00.000Z');
    Carbon::setTestNow('2027-03-20 10:00:00');
    expect($this->periods->begin($waiting->id)->reviewCode)->toBe(PeriodRegistry::LOCKED)->and(afinaPeriodCodes())->toBe([PeriodRegistry::LOCKED])
        ->and(DB::table('afina_posting_reviews')->count())->toBe(2);

    $this->periods->report($this->ledger, [new Period(Period::OPEN)], 'Europe/Bratislava', 'x', new DateTimeImmutable('2030-01-01'));
    $external = $this->periods->begin($linked->id);
    expect($this->queries->find($waiting->id)->ready())->toBeTrue()->and(afinaPeriodCodes())->toBe([])
        ->and($this->queries->state($this->ledger, afinaDay('2026-12-31'))->checkedAt)->toBe('2027-03-20T10:00:00.000Z')
        ->and($external->status)->toBe(PostingRecord::EXTERNAL)->and($external->reference)->toBe('JE-2027-5')->and($external->postingDate->date)->toBe('2027-01-18')
        ->and($external->dates->posting->date)->toBe('2026-12-31')
        ->and(afinaPeriodReason(fn () => $this->periods->posted($linked->id, $linked->key, 'CN-3')))->toBe(PeriodException::DUPLICATE)
        ->and(DB::table('afina_period_reports')->count())->toBe(2);
});

it('does not rely on an old open answer and checks again right before the write', function () {
    $this->periods->report($this->ledger, [new Period(Period::OPEN)], 'Europe/Bratislava', 'x');
    $posting = $this->periods->plan(afinaPosting());
    expect($posting->ready())->toBeTrue();

    Carbon::setTestNow('2027-01-20 11:00:01');
    expect($this->periods->begin($posting->id)->reviewCode)->toBe(PeriodRegistry::UNKNOWN)
        ->and($this->queries->state($this->ledger, afinaDay('2026-12-31'))->why)->toBe(PeriodCheck::STALE);

    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x');
    expect(afinaPeriodCodes())->toBe([PeriodRegistry::LOCKED])->and($this->periods->begin($posting->id)->sending())->toBeFalse();
});

it('asks again when the day a person chose is locked meanwhile', function () {
    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x');
    $posting = $this->periods->plan(afinaPosting(['adjustable' => true]));
    $this->reviews->resolveWithInputs($this->reviews->open(1)[0]->id, PeriodReviews::POST_ADJUSTMENT, 'manager:7', 'x', ['date' => '2027-01-20', 'evidence' => 'x']);
    expect($this->queries->find($posting->id)->ready())->toBeTrue();

    $this->periods->report($this->ledger, Period::lockedThrough('2027-01-31'), 'Europe/Bratislava', 'x');
    expect($this->periods->begin($posting->id)->reviewCode)->toBe(PeriodRegistry::LOCKED)->and($this->reviews->open(1)[0]->details['posting_date'])->toBe('2027-01-20');
});

it('gives a new key after a write that is proven not to exist, and believes an entry found after a refusal', function () {
    $posting = $this->periods->begin($this->periods->plan(afinaPosting(['refusesLocked' => true]))->id);
    $next = $this->periods->notPosted($posting->id, $posting->key, 'unknown customer');

    expect($next->ready())->toBeTrue()->and($next->key)->not->toBe($posting->key)->and($this->periods->notPosted($posting->id, $posting->key, 'again')->key)->toBe($next->key)
        ->and(afinaPeriodReason(fn () => $this->periods->rejected($posting->id, $next->key, 'x')))->toBe(PeriodException::STATE)
        ->and(afinaPeriodReason(fn () => $this->periods->posted($posting->id, $next->key, 'CN-1')))->toBe(PeriodException::STATE)
        ->and(afinaPeriodReason(fn () => $this->periods->posted($posting->id, 'nonsense', 'CN-1')))->toBe(PeriodException::STATE)
        ->and(afinaPeriodReason(fn () => $this->periods->begin('nonsense')))->toBe(PeriodException::UNKNOWN);

    $sent = $this->periods->begin($posting->id);
    expect(afinaPeriodReason(fn () => $this->periods->posted($posting->id, $posting->key, 'CN-1')))->toBe(PeriodException::STATE);
    $this->periods->rejected($sent->id, $sent->key, 'locked');
    $found = $this->periods->posted($sent->id, $sent->key, 'CN-1');
    expect($found->done())->toBeTrue()->and($found->key)->toBe($sent->key)->and(afinaPeriodCodes())->toBe([]);
});

it('keeps the ledgers of other entities, parts, connections and environments apart', function (Ledger $other) {
    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x');
    $this->periods->report($other, [new Period(Period::OPEN)], 'Europe/Bratislava', 'x');
    $posting = $this->periods->plan(afinaPosting(['ledger' => $other]));

    expect($this->periods->plan(afinaPosting())->waiting())->toBeTrue()->and($posting->ready())->toBeTrue()->and($posting->ledger)->toEqual($other)
        ->and($this->queries->findByEvent($other, 'credit_note:refund:17')->id)->toBe($posting->id)->and($this->queries->findByEvent($this->ledger, 'credit_note:refund:17')->id)->not->toBe($posting->id);
})->with([
    'entity' => [new Ledger('zoho', 'live', 'org-2', connectionId: 'c1')],
    'ledger' => [new Ledger('zoho', 'live', 'org-1', 'sales', 'c1')],
    'connection' => [new Ledger('zoho', 'live', 'org-1', connectionId: 'c2')],
    'environment' => [new Ledger('zoho', 'test', 'org-1', connectionId: 'c1')],
]);

it('keeps the deadlines in sight and running while a posting waits', function () {
    $document = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [new DocumentDeadline(DocumentDeadline::REPORT_BY, '2027-01-19', 'Europe/Bratislava', 'demo rule')]))->document;
    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x');
    $posting = $this->periods->plan(afinaPosting(['documentId' => $document->id, 'deadlines' => [new DocumentDeadline('correct_by', '2027-01-25', 'Europe/Bratislava')]]));
    $details = $this->reviews->open(1)[0]->toArray()['details'];

    expect(array_slice($details, 0, 2))->toBe(['deadline_report_by' => '2027-01-19 Europe/Bratislava (demo rule) - review_periods_overdue', 'deadline_correct_by' => '2027-01-25 Europe/Bratislava'])
        ->and($this->queries->forDocument($document->id)[0]->id)->toBe($posting->id);

    $this->app->make(DeadlineWatcher::class)->run();
    expect(afinaDocQueries()->deadlines($document->id)[0]->state)->toBe(WatchedDeadline::OVERDUE);

    // A later plan moves its own deadline and forgets none.
    $this->periods->plan(afinaPosting(['deadlines' => [new DocumentDeadline('correct_by', '2027-01-27', 'Europe/Bratislava')]]));
    expect($this->queries->find($posting->id)->deadlines[0]->due)->toBe('2027-01-27')->and($this->queries->find($posting->id)->documentId)->toBe($document->id)
        ->and(afinaPeriodReason(fn () => $this->periods->plan(afinaPosting(['eventKey' => 'x', 'documentId' => 'no-such'])))) ->toBe(PeriodException::UNKNOWN);
});

it('shows every fact of a refused posting, however many deadlines it has', function () {
    $document = afinaDocRegistry()->record(afinaDocInvoice())->document;
    $this->periods->report($this->ledger, [new Period(Period::OPEN)], 'Europe/Bratislava', 'x');
    $deadlines = array_map(fn (int $n) => new DocumentDeadline("deadline_{$n}", "2027-02-0{$n}", 'Europe/Bratislava'), [6, 5, 4, 3, 2, 1]);
    $posting = $this->periods->begin($this->periods->plan(afinaPosting(['documentId' => $document->id, 'deadlines' => $deadlines]))->id);
    $this->periods->rejected($posting->id, $posting->key, 'locked');
    $details = $this->reviews->open(1)[0]->toArray()['details'];

    expect(array_keys($details)[0])->toBe('deadline_deadline_1')
        ->and($details)->toHaveKeys(['refusal', 'issue_date', 'supply_date', 'tax_date', 'payment_date', 'correction_date', 'event', 'ledger', 'period', 'checked_at', 'document'])
        ->and($details['original_posting_date'])->toBe('2026-12-31 (zoho_credit_note)')->and($details['posting_date'])->toBe('2026-12-31');
});

it('wakes the parked deliveries of the order when the period opens', function () {
    $signals = fn () => (int) DB::table('afina_sequences')->where('name', Elcreator\aFina\Delivery\Parking::SIGNALS)->value('value');
    $this->periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'x');
    $this->periods->plan(afinaPosting());
    $before = $signals();
    $this->periods->report($this->ledger, Period::lockedThrough('2026-11-30'), 'Europe/Bratislava', 'x');
    $opened = $signals();
    $this->periods->report($this->ledger, Period::lockedThrough('2026-11-30'), 'Europe/Bratislava', 'x');

    expect($opened)->toBe($before + 1)->and($signals())->toBe($opened);
});

it('reads everything it decides on with locks', function () {
    $this->periods->report($this->ledger, [new Period(Period::OPEN)], 'Europe/Bratislava', 'x');
    $posting = $this->periods->plan(afinaPosting());
    $db = DB::connection();
    // The grammar of a server database shows the locks SQLite leaves out.
    $grammar = new class($db) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
        public array $unlocked = [];

        public function compileSelect(Illuminate\Database\Query\Builder $query): string
        {
            $sql = parent::compileSelect($query);

            if ($query->lock === null) {
                $this->unlocked[] = $sql;
            }

            return $sql;
        }
    };
    $db->setQueryGrammar($grammar);
    $this->periods->plan(afinaPosting());
    $this->periods->begin($posting->id);
    $this->periods->rejected($posting->id, $posting->key, 'locked');

    // Only which ledger the posting belongs to, which never changes.
    expect(array_values(array_unique($grammar->unlocked)))->toBe(['select "id", "ledger_id" from "afina_postings" where "uuid" = ? limit 1']);
});

it('changes no hash of documents and exchange-rate entries recorded before', function () {
    $document = new DocumentChange(provider: 'zoho', environment: 'live', kind: 'invoice', externalId: '4711', issuerId: 'zoho:1', jurisdiction: 'SK', number: 'INV-1',
        dates: new DocumentDates('Europe/Bratislava', '2026-12-31', '2026-12-30', null, '2026-12-29'), totals: new DocumentTotals(new Money(12300, 'EUR')));
    $entry = new Elcreator\aFina\Fx\FxEntry(provider: 'zoho', environment: 'live', purpose: 'document', eventKey: 'invoice:4711', original: new Money(10000, 'USD'), currency: 'EUR',
        value: new Money(9000, 'EUR'), date: '2026-12-31');

    // Taken before this contract was added.
    expect($document->contentHash())->toBe('sha256:4931a1140595d79bb8a4aa8e8c8ec36d24f5498649b417b553052850672b6248')
        ->and($entry->contentHash())->toBe('sha256:e4104239cc29e8537357134d37809c66e83c55eb262077c106bcba257faca379')
        ->and(AccountingDates::ofDocument($document->dates, 'zoho_invoice')->missing())->toBe(['tax', 'posting', 'correction']);
});

it('refuses malformed values', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'ledger code' => [fn () => new Ledger('zoho', 'live', ledger: 'General Ledger')],
    'environment' => [fn () => new Ledger('zoho', 'prod')],
    'reversed period' => [fn () => new Period(Period::OPEN, '2027-01-01', '2026-12-31')],
    'state' => [fn () => new Period('closed')],
    'required date' => [fn () => afinaPosting(['required' => ['due']])],
    'event key' => [fn () => afinaPosting(['eventKey' => ''])],
    'report time' => [fn () => (new PeriodRegistry())->report(new Ledger('zoho', 'live'), [], 'UTC', 'x', '2027-01-01')],
]);

it('takes the decision from the manager form and shows it in plain words', function () {
    $this->app = afinaManagerBoot();
    (new Elcreator\aFina\aFinaServiceProvider($this->app))->register();
    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE]);
    $periods = $this->app->make(PeriodRegistry::class);
    $periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'zoho_transaction_lock');
    $posting = $periods->plan(afinaPosting(['adjustable' => true]));
    $operations = new Elcreator\aFina\Admin\Operations($this->app, Elcreator\aFina\Admin\Access::current(Elcreator\aFina\Admin\Access::MANAGER));
    $item = $operations->reviews(['source' => 'periods'])['sources'][0]['items'][0];
    $form = ['source' => 'periods', 'id' => $item['id'], 'action' => PeriodReviews::POST_ADJUSTMENT, 'reason' => 'agreed with the accountant', 'confirm' => '1'];

    expect((string) afinaManagerGet(['tab' => 'reviews'])->getContent())->toContain('credit_note:refund:17 belongs to a locked period (2026-12-31)')->toContain('inputs[evidence]')
        ->and(fn () => $operations->reviewDismiss(['source' => 'periods', 'id' => $item['id'], 'reason' => 'no', 'confirm' => '1']))->toThrow(Elcreator\aFina\Admin\AdminFailure::class)
        ->and(fn () => $operations->reviewAct($form + ['inputs' => ['date' => '2027-01-20']]))->toThrow(Elcreator\aFina\Admin\AdminFailure::class);

    afinaManagerPost('reviewAct', $form + ['inputs' => ['date' => '2027-01-20', 'evidence' => 'mail of 2027-01-19']]);
    $record = $periods->begin($posting->id); // the connector's next attempt

    expect($record->sending())->toBeTrue()->and($record->postingDate->date)->toBe('2027-01-20')->and($record->reason)->toBe('agreed with the accountant')
        ->and($record->actor)->toStartWith('manager:')->and($operations->reviews(['source' => 'periods'])['open_total'])->toBe(0);
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});
