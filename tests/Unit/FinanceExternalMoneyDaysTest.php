<?php

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\AdoptionResult;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMoneyReviews;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSources;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

/** A payment of the service for order 813 with the day it shows; null when it shows none. */
function afinaDayMovement(?string $day = '2026-12-05', int $amount = 10000, array $overrides = []): ExternalMovement
{
    app(ExternalReferenceRepository::class)->attach(new ReferenceBinding(
        new ReferenceQuery('zoho', 'invoice', 'order', '813', 'zoho-day', 'test', 'scommerce'), 'inv-813'));

    return new ExternalMovement(...array_replace(['source' => 'zoho', 'connectionId' => 'zoho-day', 'environment' => 'test', 'organization' => 'org-1',
        'kind' => ExternalMovement::PAYMENT, 'remoteId' => 'pay-1', 'money' => new Money($amount, 'EUR'),
        'candidates' => [new AdoptionTarget(new OrderIdentity('test', 'scommerce', '813'), 'org-1', 'EUR', 10000,
            new ExternalIdentity('zoho', 'invoice', 'inv-813', 'zoho-day', 'test'), 'INV-813')],
        'occurredAt' => $day === null ? null : $day . 'T12:00:00.000Z'], $overrides));
}

function afinaDayObserve(?string $day = '2026-12-05', int $amount = 10000, array $overrides = []): AdoptionResult
{
    return app(ExternalMoneyLedger::class)->observe(afinaDayMovement($day, $amount, $overrides));
}

function afinaDayWithdraw(string $how = ExternalMoneyLedger::REVERSED): AdoptionResult
{
    return app(ExternalMoneyLedger::class)->withdraw('test', 'zoho-day', 'org-1', ExternalMovement::PAYMENT, 'pay-1', '', $how);
}

function afinaDayReview(): ?ReviewItem
{
    return app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->open(1)[0] ?? null;
}

function afinaDayDecide(string $action = ExternalMoneyLedger::SETTLED): void
{
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith(afinaDayReview()->id, $action, 'manager:7', '');
}

function afinaDayRow(): object
{
    return DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', 'pay-1')->first();
}

/** @return list<string> each event with the day it left the movement at */
function afinaDayEvents(): array
{
    return DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->get(['kind', 'occurred_at'])
        ->map(static fn (object $e) => $e->kind . ' ' . substr((string) $e->occurred_at, 0, 10))->all();
}

/** Everything Finance holds or sent, to show that a day changes none of it. */
function afinaDayFinance(): string
{
    $keys = ['afina_payments' => 'id', 'afina_transactions' => 'id', 'afina_refunds' => 'id', 'afina_events' => 'event_id', 'afina_deliveries' => 'id'];

    return serialize(array_map(static fn (string $table, string $key) => DB::table($table)->orderBy($key)->get()
        ->map(static fn (object $row) => (array) $row)->all(), array_keys($keys), $keys));
}

beforeEach(function () {
    AfinaTestCore::$config['site_timezone'] = 'UTC';
    $this->app = afinaFinanceBoot();
    $this->app->instance('app', $this->app);
    $this->app->singleton(ReviewSources::class);
    $this->app->singleton(ExternalMoneyLedger::class);
    $this->app->make(ReviewSources::class)->add(new ExternalMoneyReviews($this->app->make(ExternalMoneyLedger::class)));
    $this->app->make(ProviderRegistry::class)->registerInternalSource('zoho');
    $this->app->make(SubscriptionRegistry::class)->subscribe('tests/payments', ['PaymentCaptured', 'PaymentRefunded'], '', SubscriptionRegistry::ALL);
});

it('asks a person about another day of an adopted payment and leaves Finance as it was', function () {
    afinaDayObserve();
    $finance = afinaDayFinance();
    $moved = afinaDayObserve('2027-01-02');
    $review = afinaDayReview();

    expect([$moved->status, $moved->state, $moved->code])->toBe([AdoptionResult::REVIEW, ExternalMoneyLedger::ADOPTED, 'EXTERNAL_MONEY_CASH_REDATED'])
        ->and(afinaDayFinance())->toBe($finance)
        ->and([$review->details['day_adopted'], $review->details['day_now']])->toBe(['2026-12-05', '2027-01-02'])
        ->and(array_map(static fn ($a) => $a->key, $review->actions))->toBe([ExternalMoneyLedger::SETTLED])
        ->and(fn () => afinaDayDecide(ExternalMoneyLedger::TAKE_OUT))->toThrow(ReviewException::class)
        ->and(afinaDayEvents())->toBe(['adopted 2026-12-05', 'redated 2027-01-02']);
});

it('offers no way to take a payment out for its day, and names both days in the text of the review', function () {
    $lang = require dirname(__DIR__, 2) . '/lang/en/global.php';

    expect(ExternalMoneyLedger::actionsOf(ExternalMoneyLedger::CASH_REDATED, false, true))->toBe([ExternalMoneyLedger::SETTLED])
        ->and($lang['review_external_money_cash_redated'])->toContain(':day')->toContain(':adopted')
        ->and($lang)->toHaveKey('review_external_money_cash_redated_remedy');
});

it('changes nothing when the same changed day, another hour of it or no day is reported again', function () {
    afinaDayObserve();
    afinaDayObserve('2027-01-02');
    $row = afinaDayRow();
    $again = afinaDayObserve('2027-01-02');
    $hour = afinaDayObserve(null, 10000, ['occurredAt' => '2027-01-02T08:30:00.000Z']);
    $none = afinaDayObserve(null);

    expect([$again->status, $hour->status, $none->status])->toBe(array_fill(0, 3, AdoptionResult::UNCHANGED))
        ->and($none->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDayRow())->toEqual($row)
        ->and(afinaDayEvents())->toHaveCount(2);
});

it('closes the review by itself when the day is back at the adopted one', function () {
    afinaDayObserve();
    afinaDayObserve('2027-01-02');
    $back = afinaDayObserve();

    expect([$back->status, $back->code])->toBe([AdoptionResult::ADOPTED, null])
        ->and(afinaDayReview())->toBeNull()
        ->and(afinaDayObserve()->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayObserve('2027-01-02')->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
});

it('asks about the amount first when both changed, naming both days, and about the day once the amount is back', function () {
    afinaDayObserve();
    $both = afinaDayObserve('2027-01-02', 9000);
    $details = afinaDayReview()->details;
    $amountBack = afinaDayObserve('2027-01-02');
    $allBack = afinaDayObserve();

    expect($both->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and([$details['day_adopted'], $details['day_now']])->toBe(['2026-12-05', '2027-01-02'])
        ->and([$amountBack->status, $amountBack->code])->toBe([AdoptionResult::REVIEW, ExternalMoneyLedger::CASH_REDATED])
        ->and([$allBack->status, $allBack->code])->toBe([AdoptionResult::ADOPTED, null])
        ->and(afinaDayEvents())->toBe(['adopted 2026-12-05', 'corrected 2027-01-02', 'corrected 2027-01-02', 'redated 2026-12-05']);
});

it('keeps the open question about the amount when only the day changes then, as a new revision', function () {
    afinaDayObserve();
    afinaDayObserve('2026-12-05', 9000);
    $seen = afinaDayReview();
    $moved = afinaDayObserve('2027-01-02', 9000);

    expect($moved->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(afinaDayReview()->id)->not->toBe($seen->id)
        ->and(fn () => app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith($seen->id, ExternalMoneyLedger::SETTLED, 'manager:7', ''))
        ->toThrow(ReviewException::class);
});

it('refuses a decision on a day the service has changed once more', function () {
    afinaDayObserve();
    afinaDayObserve('2027-01-02');
    $seen = afinaDayReview();
    afinaDayObserve('2027-01-03');

    expect(fn () => app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith($seen->id, ExternalMoneyLedger::SETTLED, 'manager:7', ''))
        ->toThrow(ReviewException::class)
        ->and(afinaDayReview()->details['day_now'])->toBe('2027-01-03');
});

it('stays quiet about a settled day and asks again about yet another one', function () {
    afinaDayObserve();
    afinaDayObserve('2027-01-02');
    $finance = afinaDayFinance();
    afinaDayDecide();
    $quiet = afinaDayObserve('2027-01-02');
    $other = afinaDayObserve('2027-01-03');

    expect([$quiet->status, $quiet->code])->toBe([AdoptionResult::UNCHANGED, null])
        ->and([$other->status, $other->code])->toBe([AdoptionResult::REVIEW, ExternalMoneyLedger::CASH_REDATED])
        ->and(afinaDayFinance())->toBe($finance);

    // As with an amount: the settled day was left, so its return is a change again.
    expect(afinaDayObserve('2027-01-02')->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
});

it('asks about each of the amount and the day only until it is settled', function () {
    afinaDayObserve();
    afinaDayObserve('2027-01-02');
    afinaDayDecide();
    $amount = afinaDayObserve('2027-01-02', 9000);
    $amountBack = afinaDayObserve('2027-01-02');
    afinaDayObserve('2027-01-02', 9000);
    afinaDayDecide();
    $settled = afinaDayObserve('2027-01-02', 9000);
    $day = afinaDayObserve('2027-01-03', 9000);

    expect($amount->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and([$amountBack->status, $amountBack->code])->toBe([AdoptionResult::ADOPTED, null])
        ->and([$settled->status, $settled->code])->toBe([AdoptionResult::UNCHANGED, null])
        ->and($day->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
});

it('asks about the day of a payment that comes back on its invoice with another one', function () {
    afinaDayObserve();
    afinaDayWithdraw();
    $moved = afinaDayObserve('2027-01-02');
    afinaDayWithdraw();
    // The reversal is settled, not the day.
    afinaDayDecide();
    $still = afinaDayObserve('2027-01-02');
    afinaDayDecide();
    afinaDayWithdraw();
    $settled = afinaDayObserve('2027-01-02');

    expect([$moved->state, $moved->code])->toBe([ExternalMoneyLedger::ADOPTED, ExternalMoneyLedger::CASH_REDATED])
        ->and($still->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and([$settled->status, $settled->code])->toBe([AdoptionResult::ADOPTED, null]);
});

it('takes the first day of a row without one as its own, quietly', function () {
    afinaDayObserve(null);
    $row = afinaDayRow();
    $finance = afinaDayFinance();
    $first = afinaDayObserve('2026-12-05');
    $filled = afinaDayRow();
    $events = afinaDayEvents();
    $moved = afinaDayObserve('2027-01-02');

    expect($row->occurred_at)->toBeNull()
        ->and([$first->status, $first->code])->toBe([AdoptionResult::UNCHANGED, null])
        ->and((int) $filled->revision)->toBe((int) $row->revision)
        ->and($events)->toHaveCount(1)
        ->and($moved->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDayObserve('2026-12-05')->code)->toBeNull()
        ->and(afinaDayFinance())->toBe($finance);
});

it('records a new day of a credit or write-off without a review', function (string $kind) {
    afinaDayObserve('2026-12-05', 2500, ['kind' => $kind, 'partialAllowed' => true]);
    $moved = afinaDayObserve('2027-01-02', 2500, ['kind' => $kind]);
    $again = afinaDayObserve('2027-01-02', 2500, ['kind' => $kind]);
    $position = app(ExternalMoneyLedger::class)->position(new OrderIdentity('test', 'scommerce', '813'), 'EUR', 10000);

    expect([$moved->status, $moved->state, $moved->code])->toBe([AdoptionResult::CHANGED, ExternalMoneyLedger::ADOPTED, null])
        ->and($again->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(substr((string) afinaDayRow()->reported_occurred_at, 0, 10))->toBe('2027-01-02')
        ->and($position->openMinor)->toBe(7500)
        ->and(afinaDayEvents())->toBe(['adopted 2026-12-05', 'redated 2027-01-02'])
        ->and(afinaDayReview())->toBeNull();
})->with([ExternalMovement::CREDIT, ExternalMovement::WRITE_OFF]);

it('adopts money that waited with the day the service shows by then', function () {
    $held = afinaDayObserve('2026-12-05', 4000);
    $moved = afinaDayObserve('2026-12-03', 4000);
    $review = afinaDayReview();
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)
        ->resolveWithInputs($review->id, ExternalMoneyLedger::ADOPT, 'manager:7', '', ['target' => $review->actions[0]->inputs[0]->options[0]]);
    $repeat = afinaDayObserve('2026-12-03', 4000);

    expect([$held->code, $moved->code])->toBe([ExternalMoneyLedger::PARTIAL, ExternalMoneyLedger::PARTIAL])
        ->and(substr((string) DB::table('afina_transactions')->value('occurred_at'), 0, 10))->toBe('2026-12-03')
        ->and([$repeat->status, $repeat->code])->toBe([AdoptionResult::UNCHANGED, null]);
});

it('adopts a payment taken out of Finance again with its new day and asks nothing', function () {
    afinaDayObserve();
    afinaDayObserve('2026-12-03');
    afinaDayWithdraw();
    afinaDayDecide(ExternalMoneyLedger::TAKE_OUT);
    $new = afinaDayObserve('2026-12-03');

    expect([$new->status, $new->code])->toBe([AdoptionResult::ADOPTED, null])
        ->and(substr((string) afinaDayRow()->occurred_at, 0, 10))->toBe('2026-12-03')
        ->and(substr((string) DB::table('afina_transactions')->orderByDesc('id')->value('occurred_at'), 0, 10))->toBe('2026-12-03')
        ->and(afinaDayObserve('2026-12-03')->status)->toBe(AdoptionResult::UNCHANGED);
});

it('ignores days until its migration ran, and compares a row adopted before with its own day', function () {
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_01_13_000001_add_afina_finance_external_money_days.php';
    $migration->down();
    afinaDayObserve();
    $before = afinaDayObserve('2027-01-02');
    afinaDayObserve('2026-12-05', 9000);
    $review = afinaDayReview();
    afinaDayDecide();
    $migration->up();
    $migration->up();

    expect($before->status)->toBe(AdoptionResult::UNCHANGED)
        ->and($review->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(afinaDayObserve('2026-12-05', 9000)->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayObserve('2027-01-02', 9000)->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
});

/** Chooses the first order an open review offers. */
function afinaDayAdopt(ReviewItem $review): void
{
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)
        ->resolveWithInputs($review->id, ExternalMoneyLedger::ADOPT, 'manager:7', '', ['target' => $review->actions[0]->inputs[0]->options[0]]);
}

it('refuses a decision on money that waits once the day it would be adopted with changed', function (?string $first) {
    afinaDayObserve($first, 4000);
    $old = afinaDayReview();
    afinaDayObserve('2026-12-03', 4000);

    expect(fn () => afinaDayAdopt($old))->toThrow(ReviewException::class)
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(afinaDayRow()->state)->toBe(ExternalMoneyLedger::REVIEW);

    afinaDayAdopt(afinaDayReview());

    expect(substr((string) DB::table('afina_transactions')->value('occurred_at'), 0, 10))->toBe('2026-12-03')
        // The first day of a row without one writes no event.
        ->and(afinaDayEvents())->toBe($first === null ? ['adopted 2026-12-03'] : ['redated 2026-12-03', 'adopted 2026-12-03']);
})->with([['2026-12-05'], [null]]);

it('keeps a waiting review as shown while its day stays', function () {
    afinaDayObserve('2026-12-05', 4000);
    $shown = afinaDayReview()->id;
    afinaDayObserve('2026-12-05', 4000, ['occurredAt' => '2026-12-05T23:00:00.000Z']);
    afinaDayObserve(null, 4000);

    expect(afinaDayReview()->id)->toBe($shown);
});

const AFINA_DAY_ZONES = ['UTC', 'Europe/Prague', 'America/Los_Angeles', 'Pacific/Auckland', 'Pacific/Kiritimati'];

afterEach(function () {
    unset(AfinaTestCore::$config['site_timezone']);
});

function afinaDayZone(string $zone): void
{
    AfinaTestCore::$config['site_timezone'] = $zone;
}

/** The service tells only a day. */
function afinaDayOnly(string $day, int $amount = 10000, array $overrides = []): AdoptionResult
{
    return afinaDayObserve(null, $amount, ['occurredOn' => $day] + $overrides);
}

function afinaDayAt(string $time, int $amount = 10000): AdoptionResult
{
    return afinaDayObserve(null, $amount, ['occurredAt' => $time]);
}

function afinaDaySiteMigration(): object
{
    return require dirname(__DIR__, 2) . '/database/migrations/2027_01_15_000001_add_afina_finance_external_money_site_days.php';
}

/** What a person sees of the row: its review, revision and the days it names. */
function afinaDaySeen(): array
{
    $row = afinaDayRow();

    return [$row->code, (int) $row->revision, app(ExternalMoneyLedger::class)->daysOf($row)];
}

it('takes a day as a day at the website: counted at once, asked about when it changes, closed when it is back', function (string $zone) {
    afinaDayZone($zone);
    $first = afinaDayOnly('2026-12-05');
    $captured = new DateTimeImmutable((string) DB::table('afina_transactions')->value('occurred_at'), new DateTimeZone('UTC'));
    $row = afinaDayRow();
    Carbon\Carbon::setTestNow('2026-12-09 10:00:00');
    $again = afinaDayOnly('2026-12-05');
    $moved = afinaDayOnly('2026-12-06');
    $details = afinaDayReview()->details;
    $repeat = afinaDayOnly('2026-12-06');
    $back = afinaDayOnly('2026-12-05');

    expect($first->status)->toBe(AdoptionResult::ADOPTED)
        ->and($captured->setTimezone(new DateTimeZone($zone))->format('Y-m-d'))->toBe('2026-12-05')
        ->and([$row->occurred_on, $row->day_zone])->toBe(['2026-12-05', $zone])
        ->and($again->status)->toBe(AdoptionResult::UNCHANGED)
        ->and($moved->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and([$details['day_adopted'], $details['day_now']])->toBe(['2026-12-05', '2026-12-06'])
        ->and($repeat->status)->toBe(AdoptionResult::UNCHANGED)
        ->and([$back->status, $back->code])->toBe([AdoptionResult::ADOPTED, null])
        ->and(afinaDaySeen()[2])->toBeNull();
})->with(AFINA_DAY_ZONES);

it('counts a payment dated today in the first minutes of the day at the website', function (string $zone, string $now) {
    afinaDayZone($zone);
    Carbon\Carbon::setTestNow($now);

    expect(afinaDayOnly('2026-12-05')->status)->toBe(AdoptionResult::ADOPTED);
    Carbon\Carbon::setTestNow('2026-12-07 10:00:00');
    expect(afinaDayOnly('2026-12-05')->status)->toBe(AdoptionResult::UNCHANGED);
})->with([['Europe/Prague', '2026-12-04 23:01:00'], ['America/Los_Angeles', '2026-12-05 08:01:00'],
    ['Pacific/Auckland', '2026-12-04 11:01:00'], ['Pacific/Kiritimati', '2026-12-04 10:01:00']]);

it('compares reported times by their day at the website', function (string $zone, string $adopted, string $sameDay, string $otherDay, array $days) {
    afinaDayZone($zone);
    afinaDayAt($adopted);
    $same = afinaDayAt($sameDay);
    $other = afinaDayAt($otherDay);

    expect($same->status)->toBe(AdoptionResult::UNCHANGED)
        ->and($other->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDaySeen()[2])->toBe($days);
})->with([
    'UTC' => ['UTC', '2026-12-05T00:10:00.000Z', '2026-12-05T23:50:00.000Z', '2026-12-06T00:10:00.000Z', ['2026-12-05', '2026-12-06']],
    'Prague' => ['Europe/Prague', '2026-12-04T23:10:00.000Z', '2026-12-05T22:50:00.000Z', '2026-12-05T23:10:00.000Z', ['2026-12-05', '2026-12-06']],
    'Los Angeles' => ['America/Los_Angeles', '2026-12-04T23:00:00.000Z', '2026-12-05T01:00:00.000Z', '2026-12-05T09:00:00.000Z', ['2026-12-04', '2026-12-05']],
    'Auckland' => ['Pacific/Auckland', '2026-12-04T12:00:00.000Z', '2026-12-05T10:50:00.000Z', '2026-12-05T11:10:00.000Z', ['2026-12-05', '2026-12-06']],
    'UTC+14' => ['Pacific/Kiritimati', '2026-12-04T10:10:00.000Z', '2026-12-05T09:50:00.000Z', '2026-12-05T10:10:00.000Z', ['2026-12-05', '2026-12-06']],
    'Prague, clocks forward' => ['Europe/Prague', '2026-03-28T23:10:00.000Z', '2026-03-29T21:50:00.000Z', '2026-03-29T22:10:00.000Z', ['2026-03-29', '2026-03-30']],
    'Prague, clocks back' => ['Europe/Prague', '2026-10-24T22:10:00.000Z', '2026-10-25T22:50:00.000Z', '2026-10-25T23:10:00.000Z', ['2026-10-25', '2026-10-26']],
]);

it('asks nothing after an upgrade about a day nobody changed, and still about a changed one', function (string $zone, string $adopted, array $repeats) {
    $migration = afinaDaySiteMigration();
    $migration->down();
    afinaDayAt($adopted);
    $row = (array) afinaDayRow();
    $migration->up();
    $migration->up();
    afinaDayZone($zone);

    foreach ($repeats as $time) {
        expect(afinaDayAt($time)->status)->toBe(AdoptionResult::UNCHANGED);
    }

    expect(afinaDayOnly('2026-12-05')->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(array_intersect_key((array) afinaDayRow(), $row))->toEqual($row)
        ->and(afinaDayOnly('2026-12-06')->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDaySeen()[2])->toBe(['2026-12-05', '2026-12-06'])
        ->and(afinaDayAt($adopted)->code)->toBeNull();
})->with(AFINA_DAY_ZONES)->with([
    'a day as midnight' => ['2026-12-05T00:00:00.000Z', ['2026-12-05T00:00:00.000Z']],
    'noon, read before it first' => ['2026-12-05T09:00:00.000Z', ['2026-12-05T09:00:00.000Z', '2026-12-05T12:00:00.000Z']],
    'late in the day' => ['2026-12-05T23:30:00.000Z', ['2026-12-05T23:30:00.000Z', '2026-12-05T11:00:00.000Z']],
]);

it('keeps what was open or settled before an upgrade', function (string $zone, bool $settled) {
    $migration = afinaDaySiteMigration();
    $migration->down();
    afinaDayAt('2026-12-05T00:00:00.000Z');
    afinaDayAt('2026-12-03T00:00:00.000Z');

    if ($settled) {
        afinaDayDecide();
    }

    $seen = afinaDaySeen();
    $migration->up();
    afinaDayZone($zone);
    $time = afinaDayAt('2026-12-03T00:00:00.000Z');
    $day = afinaDayOnly('2026-12-03');

    expect([$time->status, $day->status])->toBe([AdoptionResult::UNCHANGED, AdoptionResult::UNCHANGED])
        ->and(afinaDaySeen())->toBe($seen)
        ->and($seen[0])->toBe($settled ? null : ExternalMoneyLedger::CASH_REDATED)
        // The amount alone changes and is back: a settled day stays settled.
        ->and(afinaDayOnly('2026-12-03', 9000)->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(afinaDayOnly('2026-12-03')->code)->toBe($settled ? null : ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDayOnly('2026-12-05')->code)->toBeNull();
})->with(AFINA_DAY_ZONES)->with([[false], [true]]);

it('asks nothing after the website changed its time zone', function (string $from, string $to) {
    if ($from === $to) {
        expect(true)->toBeTrue();

        return;
    }

    $at = static fn (string $day): string => Elcreator\aFina\Events\Timestamp::format(Elcreator\aFina\Support\SiteDay::at($day));
    Carbon\Carbon::setTestNow('2026-12-20 10:00:00');
    afinaDayZone($from);
    afinaDayOnly('2026-12-05');
    $seen = afinaDaySeen();
    $old = $at('2026-12-05');
    afinaDayZone($to);

    // As a day and as the same time.
    expect(afinaDayOnly('2026-12-05')->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayAt($old)->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDaySeen())->toBe($seen);

    // A package that makes a time of the day itself, in the new zone: asked about once where that is another day in the
    // zone of the movement, and closed by the day itself.
    $made = $at('2026-12-05');
    $day = (new DateTimeImmutable($made))->setTimezone(new DateTimeZone($from))->format('Y-m-d');
    expect(afinaDayAt($made)->code)->toBe($day === '2026-12-05' ? null : ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDayAt($made)->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayOnly('2026-12-05')->code)->toBeNull()
        ->and(afinaDayOnly('2026-12-07')->code)->toBe(ExternalMoneyLedger::CASH_REDATED);

    // An open review stays as it was shown too.
    $seen = afinaDaySeen();
    afinaDayZone($from);
    expect(afinaDayOnly('2026-12-07')->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDaySeen())->toBe($seen)
        ->and($seen[2])->toBe(['2026-12-05', '2026-12-07']);
})->with(AFINA_DAY_ZONES)->with(AFINA_DAY_ZONES);

it('asks nothing about a row from before the upgrade when the website changes its time zone later', function (string $from, string $to) {
    $migration = afinaDaySiteMigration();
    $migration->down();
    afinaDayAt('2026-12-05T00:00:00.000Z');
    $seen = afinaDaySeen();
    $migration->up();

    foreach ([$from, $to] as $zone) {
        afinaDayZone($zone);

        expect(afinaDayOnly('2026-12-05')->status)->toBe(AdoptionResult::UNCHANGED)
            ->and(afinaDayAt('2026-12-05T00:00:00.000Z')->status)->toBe(AdoptionResult::UNCHANGED)
            ->and(afinaDaySeen())->toBe($seen);
    }
})->with(AFINA_DAY_ZONES)->with(AFINA_DAY_ZONES);

it('keeps a waiting review through an upgrade and a new time zone, and adopts with the day shown', function (string $zone) {
    $migration = afinaDaySiteMigration();
    $migration->down();
    afinaDayAt('2026-12-03T00:00:00.000Z', 4000);
    $shown = afinaDayReview()->id;
    $migration->up();
    afinaDayZone($zone);
    afinaDayOnly('2026-12-03', 4000);
    $kept = afinaDayReview()->id;
    afinaDayOnly('2026-12-04', 4000);
    $new = afinaDayReview()->id;
    afinaDayAdopt(afinaDayReview());

    expect($kept)->toBe($shown)
        ->and($new)->not->toBe($shown)
        ->and([afinaDayRow()->occurred_on, afinaDayRow()->day_zone])->toBe(['2026-12-04', null])
        ->and(afinaDayOnly('2026-12-04', 4000)->status)->toBe(AdoptionResult::UNCHANGED);
})->with(AFINA_DAY_ZONES);

it('takes a day before the migration as 0.1.86 did', function () {
    $migration = afinaDaySiteMigration();
    $migration->down();
    afinaDayZone('America/Los_Angeles');
    afinaDayOnly('2026-12-05');
    $moved = afinaDayOnly('2026-12-04');

    expect((string) afinaDayRow()->occurred_at)->toStartWith('2026-12-05 00:00:00')
        ->and($moved->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDaySeen()[2])->toBe(['2026-12-05', '2026-12-04'])
        ->and(afinaDayOnly('2026-12-05')->code)->toBeNull();
});

it('refuses a movement with a time and a day, or with no real day', function (array $overrides) {
    expect(fn () => afinaDayMovement('2026-12-05', 10000, $overrides))->toThrow(Elcreator\aFina\Finance\FinanceException::class);
})->with([[['occurredOn' => '2026-12-05']], [['occurredAt' => null, 'occurredOn' => '2026-02-30']]]);

function afinaDayOriginMigration(): object
{
    return require dirname(__DIR__, 2) . '/database/migrations/2027_01_17_000003_add_afina_finance_external_money_time_origin.php';
}

it('looks at a reported time in the time zone of the movement only, whatever the website has now',
    function (string $from, string $to, string $adopted, string $changed, string $same, array $days) {
        afinaDayZone($from);
        afinaDayAt($adopted);
        $row = afinaDayRow();
        afinaDayZone($to);

        // Another day at the website now, the same one where it was recorded.
        expect(afinaDayAt($same)->status)->toBe(AdoptionResult::UNCHANGED)
            ->and(afinaDayRow())->toEqual($row)
            // The same day at the website now, another one where it was recorded.
            ->and(afinaDayAt($changed)->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
            ->and(afinaDaySeen()[2])->toBe($days)
            ->and([afinaDayRow()->occurred_on, afinaDayRow()->day_zone])->toBe([$days[0], $from]);

        // Back to the first zone: the open review stays as it was shown.
        $seen = afinaDaySeen();
        afinaDayZone($from);
        expect(afinaDayAt($changed)->status)->toBe(AdoptionResult::UNCHANGED)
            ->and(afinaDaySeen())->toBe($seen)
            ->and(afinaDayAt($adopted)->code)->toBeNull();
    })->with([
        'to the west' => ['Europe/Prague', 'America/Los_Angeles', '2026-12-05T20:00:00.000Z', '2026-12-05T23:30:00.000Z', '2026-12-05T02:00:00.000Z', ['2026-12-05', '2026-12-06']],
        'to the east' => ['America/Los_Angeles', 'Europe/Prague', '2026-12-05T09:00:00.000Z', '2026-12-05T07:00:00.000Z', '2026-12-06T02:00:00.000Z', ['2026-12-05', '2026-12-04']],
    ]);

it('looks at a reported time in UTC for a row from before the days were kept', function (string $zone, string $changed, string $day) {
    $migration = afinaDaySiteMigration();
    $migration->down();
    afinaDayAt('2026-12-05T12:00:00.000Z');
    $row = (array) afinaDayRow();
    $migration->up();
    afinaDayZone($zone);

    foreach (['2026-12-05T00:00:00.000Z', '2026-12-05T23:59:59.999Z'] as $same) {
        expect(afinaDayAt($same)->status)->toBe(AdoptionResult::UNCHANGED);
    }

    expect(array_intersect_key((array) afinaDayRow(), $row))->toEqual($row)
        ->and(afinaDayAt($changed)->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDaySeen()[2])->toBe(['2026-12-05', $day])
        ->and([afinaDayRow()->occurred_on, afinaDayRow()->day_zone])->toBe([null, null]);
})->with([
    // Each changed time is on the day of the adopted one at the website.
    'west' => ['America/Los_Angeles', '2026-12-06T02:00:00.000Z', '2026-12-06'],
    'east' => ['Pacific/Auckland', '2026-12-06T05:00:00.000Z', '2026-12-06'],
]);

it('never takes the very time the service told before for a change', function () {
    afinaDayAt('2026-12-05T12:00:00.250Z');
    // As if the rules of the zone had changed since: the day of the time is another one there now.
    DB::table(ExternalMoneyLedger::TABLE)->update(['occurred_on' => '2026-12-04']);

    expect(afinaDayAt('2026-12-05T12:00:00.250Z')->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayAt('2026-12-05T12:00:00.251Z')->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
});

it('compares a time with the day where the time kept is one aFina made', function () {
    afinaDayOnly('2026-12-05');
    $made = afinaDayRow()->occurred_at;
    DB::table(ExternalMoneyLedger::TABLE)->update(['day_zone' => 'America/Los_Angeles']);

    expect(substr((string) $made, 0, 19))->toBe('2026-12-05 00:00:00')
        ->and(afinaDayAt('2026-12-05T00:00:00.000Z')->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
});

it('keeps the zone of money that waits when its day changes after the website moved', function () {
    afinaDayZone('Europe/Prague');
    afinaDayAt('2026-12-05T12:00:00.000Z', 4000);
    afinaDayZone('America/Los_Angeles');
    // The 6th in Prague, still the 5th in Los Angeles.
    afinaDayAt('2026-12-06T02:00:00.000Z', 4000);
    $row = afinaDayRow();
    afinaDayAdopt(afinaDayReview());

    expect([$row->occurred_on, $row->day_zone])->toBe(['2026-12-06', 'Europe/Prague'])
        ->and(afinaDayAt('2026-12-06T02:00:00.000Z', 4000)->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayRow()->occurred_on)->toBe('2026-12-06');
});

it('takes the first day of a movement recorded without one in the zone it was recorded in', function () {
    afinaDayZone('Europe/Prague');
    afinaDayObserve(null);
    afinaDayZone('America/Los_Angeles');
    afinaDayAt('2026-12-06T02:00:00.000Z');

    expect([afinaDayRow()->occurred_on, afinaDayRow()->day_zone])->toBe(['2026-12-06', 'Europe/Prague']);
});

it('takes the first day at the website for a movement that 0.1.87 recorded without a day or a zone', function () {
    afinaDayObserve(null);
    DB::table(ExternalMoneyLedger::TABLE)->update(['day_zone' => null]);
    afinaDayZone('Europe/Prague');
    afinaDayAt('2026-12-05T23:30:00.000Z');
    afinaDayZone('America/Los_Angeles');

    expect([afinaDayRow()->occurred_on, afinaDayRow()->day_zone])->toBe(['2026-12-06', 'Europe/Prague'])
        ->and(afinaDayAt('2026-12-06T02:00:00.000Z')->status)->toBe(AdoptionResult::UNCHANGED);
});

/** @return array{0: ?string, 1: ?string} */
function afinaDayOrigins(): array
{
    return [afinaDayRow()->occurred_from, afinaDayRow()->reported_from];
}

it('tells a time of the service from one made of a day', function () {
    afinaDayOnly('2026-12-05');
    $day = afinaDayOrigins();
    afinaDayAt('2026-12-05T08:00:00.000Z');
    $sameDay = afinaDayOrigins();
    afinaDayAt('2026-12-07T08:00:00.000Z');
    $time = afinaDayOrigins();
    afinaDayDecide();
    afinaDayOnly('2026-12-08');
    $other = afinaDayOrigins();
    afinaDayOnly('2026-12-05');
    $back = afinaDayOrigins();

    // The time kept is still the one made of the day, so it does not become the service's own.
    expect([$day, $sameDay])->toBe([['day', null], ['day', null]])
        ->and([$time, $other, $back])->toBe([['day', 'time'], ['day', 'day'], ['day', null]])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->get(['kind', 'occurred_from'])->map(static fn (object $e) => $e->kind . ' ' . $e->occurred_from)->all())
        ->toBe(['adopted day', 'redated time', 'settled time', 'redated day', 'redated day']);
});

it('moves the origin with the time when the day shown becomes the one counted', function () {
    afinaDayAt('2026-12-05T08:00:00.000Z');
    afinaDayOnly('2026-12-03');
    $shown = afinaDayOrigins();
    afinaDayWithdraw();
    afinaDayDecide(ExternalMoneyLedger::TAKE_OUT);
    afinaDayOnly('2026-12-03');

    expect($shown)->toBe(['time', 'day'])
        ->and([afinaDayRow()->occurred_on, ...afinaDayOrigins()])->toBe(['2026-12-03', 'day', null]);
});

it('does not guess the origin of a time from before it was kept', function () {
    $migration = afinaDayOriginMigration();
    $migration->down();
    afinaDayOnly('2026-12-05');
    afinaDayAt('2026-12-07T08:00:00.000Z');
    $row = (array) afinaDayRow();
    $migration->up();
    $migration->up();
    $again = afinaDayAt('2026-12-07T08:00:00.000Z');

    expect($again->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(array_intersect_key((array) afinaDayRow(), $row))->toEqual($row)
        ->and(afinaDayOrigins())->toBe([null, null])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->whereNotNull('occurred_from')->count())->toBe(0);

    afinaDayOnly('2026-12-08');
    expect(afinaDayOrigins())->toBe([null, 'day']);
});

it('has no origin for a movement without a time', function () {
    afinaDayObserve(null);
    $none = afinaDayOrigins();
    afinaDayAt('2026-12-05T08:00:00.000Z');

    expect($none)->toBe([null, null])->and(afinaDayOrigins())->toBe(['time', null]);
});

/** The website moves between the two zones after a movement was recorded; the time is now, when its new day is reported. */
const AFINA_DAY_MOVES = [
    'west to east' => ['America/Los_Angeles', 'Europe/Prague', '2026-12-09 10:00:00'],
    'east to west' => ['Pacific/Auckland', 'Pacific/Pago_Pago', '2026-12-09 10:00:00'],
    'east to west, before midnight UTC' => ['Pacific/Auckland', 'America/Los_Angeles', '2026-12-05 20:00:00'],
];

/** The day of a stored time in a time zone. */
function afinaDayIn(string $zone, mixed $time): string
{
    return (new DateTimeImmutable((string) $time, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
}

it('adopts money that waited at a time on its day in the zone kept, after the website moved', function (string $from, string $to, string $now) {
    Carbon\Carbon::setTestNow('2026-12-05 12:00:00');
    afinaDayZone($from);
    afinaDayOnly('2026-12-04', 4000);
    Carbon\Carbon::setTestNow($now);
    afinaDayZone($to);
    afinaDayOnly('2026-12-06', 4000);
    afinaDayAdopt(afinaDayReview());
    $row = afinaDayRow();

    expect([$row->state, $row->occurred_on, $row->day_zone])->toBe([ExternalMoneyLedger::ADOPTED, '2026-12-06', $from])
        ->and(afinaDayIn($from, $row->occurred_at))->toBe('2026-12-06')
        ->and(afinaDayIn($from, DB::table('afina_transactions')->value('occurred_at')))->toBe('2026-12-06')
        ->and((array) DB::table('afina_transactions')->first(['day_zone', 'day_zone_from']))->toBe(['day_zone' => $from, 'day_zone_from' => 'recorded'])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->pluck('occurred_at')->map(static fn ($at) => afinaDayIn($from, $at))->unique()->values()->all())
        ->toBe(['2026-12-06']);
})->with(AFINA_DAY_MOVES);

it('takes the first day of a movement at a time in the zone kept, after the website moved', function (string $from, string $to, string $now) {
    afinaDayZone($from);
    afinaDayObserve(null, 4000);
    Carbon\Carbon::setTestNow($now);
    afinaDayZone($to);
    afinaDayOnly('2026-12-06', 4000);

    expect([afinaDayRow()->occurred_on, afinaDayRow()->day_zone])->toBe(['2026-12-06', $from])
        ->and(afinaDayIn($from, afinaDayRow()->occurred_at))->toBe('2026-12-06');
})->with(AFINA_DAY_MOVES);

it('keeps the day shown of an adopted payment at a time in the zone kept, also when it is adopted again', function (string $from, string $to, string $now) {
    Carbon\Carbon::setTestNow('2026-12-05 12:00:00');
    afinaDayZone($from);
    afinaDayOnly('2026-12-04');
    Carbon\Carbon::setTestNow($now);
    afinaDayZone($to);
    afinaDayOnly('2026-12-06');
    $shown = afinaDayRow();
    $event = DB::table(ExternalMoneyLedger::EVENTS)->orderByDesc('id')->first();
    afinaDayDecide();
    $settled = afinaDayRow();
    afinaDayWithdraw();
    afinaDayDecide(ExternalMoneyLedger::TAKE_OUT);
    afinaDayOnly('2026-12-06');
    $times = DB::table('afina_transactions')->where('type', 'capture')->orderBy('id')->pluck('occurred_at')->map(static fn ($at) => afinaDayIn($from, $at))->all();

    expect([$shown->reported_on, afinaDayIn($from, $shown->reported_occurred_at)])->toBe(['2026-12-06', '2026-12-06'])
        ->and([$event->kind, afinaDayIn($from, $event->occurred_at)])->toBe(['redated', '2026-12-06'])
        ->and([$settled->settled_on, afinaDayIn($from, $settled->settled_occurred_at)])->toBe(['2026-12-06', '2026-12-06'])
        ->and([afinaDayRow()->occurred_on, afinaDayRow()->day_zone])->toBe(['2026-12-06', $from])
        ->and($times)->toBe(['2026-12-04', '2026-12-06']);
})->with(AFINA_DAY_MOVES);

it('makes the time of a day in UTC for a row from before the days were kept', function () {
    $migration = afinaDaySiteMigration();
    $migration->down();
    afinaDayAt('2026-12-04T12:00:00.000Z');
    $migration->up();
    afinaDayZone('America/Los_Angeles');
    Carbon\Carbon::setTestNow('2026-12-09 10:00:00');
    afinaDayOnly('2026-12-06');

    expect(afinaDayRow()->day_zone)->toBeNull()
        ->and(substr((string) afinaDayRow()->reported_occurred_at, 0, 19))->toBe('2026-12-06 00:00:00');
});

it('keeps the zone of the website, as assumed, with a payment adopted from a movement without a zone', function () {
    $migration = afinaDaySiteMigration();
    $migration->down();
    afinaDayObserve(null, 4000, ['occurredAt' => '2026-12-04T00:00:00.000Z']);
    $migration->up();
    afinaDayZone('America/Los_Angeles');
    afinaDayAdopt(afinaDayReview());
    $payment = DB::table('afina_transactions')->first();

    expect([$payment->day_zone, $payment->day_zone_from])->toBe(['America/Los_Angeles', 'assumed'])
        ->and(substr((string) $payment->occurred_at, 0, 19))->toBe('2026-12-04 00:00:00')
        // The movement counts its UTC day, the 4th; west of UTC the payment shows the day before.
        ->and(Elcreator\aFina\Support\EventTime::dayOf($payment, 'occurred_at'))->toBe('2026-12-03');
});

it('refuses a payment whose day has not begun in the zone kept, changes nothing, and takes it once it has', function () {
    Carbon\Carbon::setTestNow('2026-12-05 12:00:00');
    afinaDayZone('America/Los_Angeles');
    afinaDayObserve('2026-12-04', 4000);
    // The 6th in Prague, still the 5th in Los Angeles.
    Carbon\Carbon::setTestNow('2026-12-06 01:00:00');
    afinaDayZone('Europe/Prague');
    $before = [(array) afinaDayRow(), afinaDayFinance()];

    expect(fn () => afinaDayOnly('2026-12-06'))->toThrow(Elcreator\aFina\Finance\FinanceException::class, 'far ahead')
        ->and([(array) afinaDayRow(), afinaDayFinance()])->toEqual($before);

    Carbon\Carbon::setTestNow('2026-12-06 08:00:00');
    expect(afinaDayOnly('2026-12-06')->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaDayIn('America/Los_Angeles', DB::table('afina_transactions')->value('occurred_at')))->toBe('2026-12-06');
});

/** @return array{0: string, 1: string|null, 2: string, 3: string} zone and day of the movement, zone of its payment and where that is from */
function afinaDayZones(): array
{
    $row = afinaDayRow();
    $paid = DB::table('afina_transactions')->first();

    return [$row->day_zone, $row->occurred_on, $paid->day_zone, $paid->day_zone_from];
}

it('keeps the zone the service works in with a new movement and its payment', function (string $site, string $zone) {
    afinaDayZone($site);
    Carbon\Carbon::setTestNow('2027-01-02 12:00:00');

    expect(afinaDayOnly('2027-01-01', overrides: ['dayZone' => $zone])->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaDayZones())->toBe([$zone, '2027-01-01', $zone, 'recorded'])
        ->and(app(ExternalMoneyLedger::class)->find('test', 'zoho-day', 'org-1', ExternalMovement::PAYMENT, 'pay-1')?->dayZone)->toBe($zone)
        ->and(afinaDayOnly('2027-01-01', overrides: ['dayZone' => $zone])->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayOnly('2027-01-02', overrides: ['dayZone' => $zone])->code)->toBe(ExternalMoneyLedger::CASH_REDATED);
    Carbon\Carbon::setTestNow();
})->with([
    'bank in Texas, site in Bratislava' => ['Europe/Bratislava', 'America/Chicago'],
    'bank in Texas, site in Auckland' => ['Pacific/Auckland', 'America/Chicago'],
    'bank in Auckland, site in New York' => ['America/New_York', 'Pacific/Auckland'],
]);

it('takes the day of a time in the zone the service works in', function () {
    afinaDayZone('Europe/Bratislava');
    Carbon\Carbon::setTestNow('2027-01-02 12:00:00');
    afinaDayObserve(null, 10000, ['occurredAt' => '2026-12-31T23:30:00.000Z', 'dayZone' => 'America/Chicago']);

    expect(afinaDayZones())->toBe(['America/Chicago', '2026-12-31', 'America/Chicago', 'recorded'])
        // Another time of the same day in Texas, though the next one at the website.
        ->and(afinaDayObserve(null, 10000, ['occurredAt' => '2026-12-31T12:00:00.000Z', 'dayZone' => 'America/Chicago'])->status)->toBe(AdoptionResult::UNCHANGED);
});

it('leaves a movement recorded before in the zone it has', function () {
    afinaDayZone('Europe/Bratislava');
    Carbon\Carbon::setTestNow('2027-01-02 12:00:00');
    afinaDayAt('2026-12-31T23:30:00.000Z');
    $row = afinaDayRow();
    $finance = afinaDayFinance();

    expect(afinaDayObserve(null, 10000, ['occurredAt' => '2026-12-31T23:30:00.000Z', 'dayZone' => 'America/Chicago'])->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayOnly('2027-01-01', overrides: ['dayZone' => 'America/Chicago'])->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaDayRow())->toEqual($row)
        ->and($row->day_zone)->toBe('Europe/Bratislava')
        ->and(afinaDayFinance())->toBe($finance);
});

it('takes a day that has begun where the service works, though not yet at the website', function () {
    afinaDayZone('Europe/Bratislava');
    Carbon\Carbon::setTestNow('2026-12-31 11:30:00');

    expect(fn () => afinaDayOnly('2027-01-01', overrides: ['remoteId' => 'pay-2']))->toThrow(FinanceException::class, 'far ahead')
        ->and(afinaDayOnly('2027-01-01', overrides: ['dayZone' => 'Pacific/Auckland'])->status)->toBe(AdoptionResult::ADOPTED)
        ->and(substr((string) DB::table('afina_transactions')->value('occurred_at'), 0, 16))->toBe('2026-12-31 11:00');
    Carbon\Carbon::setTestNow();
});

it('refuses a zone that is not an IANA name', function (string $zone) {
    expect(fn () => afinaDayMovement(overrides: ['dayZone' => $zone]))->toThrow(FinanceException::class, 'IANA');
})->with(['-06:00', '', 'Texas']);

function afinaDayFind(): ?Elcreator\aFina\Finance\External\MovementState
{
    return app(ExternalMoneyLedger::class)->find('test', 'zoho-day', 'org-1', ExternalMovement::PAYMENT, 'pay-1');
}

it('tells the day a movement was counted with and the one shown last', function () {
    $never = afinaDayFind();
    afinaDayObserve(null, 4000);
    $waits = afinaDayFind();
    afinaDayAdopt(afinaDayReview());
    $undated = afinaDayFind();
    afinaDayObserve('2026-12-05', 4000);
    $first = afinaDayFind();
    afinaDayObserve('2027-01-02', 4000);
    $changed = afinaDayFind();
    afinaDayDecide();
    $settled = afinaDayFind();
    afinaDayObserve('2026-12-05', 4000);
    $back = afinaDayFind();

    expect($never)->toBeNull();

    foreach ([[$waits, null, null], [$undated, null, null], [$first, '2026-12-05', '2026-12-05'], [$changed, '2026-12-05', '2027-01-02'],
        [$settled, '2026-12-05', '2027-01-02'], [$back, '2026-12-05', '2026-12-05']] as [$state, $counted, $shown]) {
        expect([$state->countedDay, $state->shownDay, $state->takenOut])->toBe([$counted, $shown, false]);
    }
});

it('tells the days in the zone kept, and in UTC before days were kept', function () {
    afinaDayObserve(null, 10000, ['occurredAt' => '2026-12-04T23:30:00.000Z', 'dayZone' => 'Europe/Bratislava']);
    afinaDayZone('America/Los_Angeles');
    $kept = afinaDayFind();
    afinaDaySiteMigration()->down();
    $this->app->forgetInstance(ExternalMoneyLedger::class);

    expect([$kept->countedDay, $kept->shownDay])->toBe(['2026-12-05', '2026-12-05'])
        ->and([afinaDayFind()->countedDay, afinaDayFind()->shownDay])->toBe(['2026-12-04', '2026-12-04']);
});

it('tells whether it watches the day of a payment, never with an exception', function () {
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_01_13_000001_add_afina_finance_external_money_days.php';
    $fresh = function (): bool {
        $this->app->forgetInstance(ExternalMoneyLedger::class);

        return app(ExternalMoneyLedger::class)->tracksDays();
    };
    $now = $fresh();
    $migration->down();
    $before = $fresh();
    // A migration stopped halfway.
    DB::getSchemaBuilder()->table(ExternalMoneyLedger::TABLE, static fn ($t) => $t->dateTime('reported_occurred_at', 3)->nullable());
    $halfway = $fresh();
    $migration->up();
    $after = $fresh();
    DB::getSchemaBuilder()->drop(ExternalMoneyLedger::TABLE);

    expect([$now, $before, $halfway, $after, $fresh()])->toBe([true, false, false, true, false])
        ->and(afinaDayFind())->toBeNull();
});

it('shows with money that waits the day Finance gets when a person counts it', function (array $time, string $site, bool $zoned, string $day) {
    $zoned ?: afinaDaySiteMigration()->down();
    $this->app->forgetInstance(ExternalMoneyLedger::class);
    afinaDayObserve(null, 4000, $time);
    $zoned ?: afinaDaySiteMigration()->up();
    afinaDayZone($site);
    $review = afinaDayReview();
    afinaDayAdopt($review);

    expect($review->details['day_to_count'])->toBe($day)
        ->and(Elcreator\aFina\Support\EventTime::dayOf(DB::table('afina_transactions')->first(), 'occurred_at'))->toBe($day);
})->with([
    'time, zone of the service' => [['occurredAt' => '2026-12-04T23:30:00.000Z', 'dayZone' => 'Europe/Bratislava'], 'America/Los_Angeles', true, '2026-12-05'],
    'day, zone of the service' => [['occurredOn' => '2026-12-05', 'dayZone' => 'America/Chicago'], 'Europe/Bratislava', true, '2026-12-05'],
    'time, zone of the website' => [['occurredAt' => '2026-12-04T23:30:00.000Z'], 'America/Los_Angeles', true, '2026-12-04'],
    'from before zones were kept' => [['occurredAt' => '2026-12-04T00:00:00.000Z'], 'America/Los_Angeles', false, '2026-12-03'],
]);

it('follows the day of money that waits, and leaves the page valid when nothing changed', function () {
    afinaDayObserve('2026-12-04', 4000);
    $first = afinaDayReview();
    afinaDayObserve('2026-12-04', 4000);
    $same = afinaDayReview();
    afinaDayObserve('2026-12-05', 4000);
    $moved = afinaDayReview();

    expect([$first->id, $first->details['day_to_count']])->toBe([$same->id, '2026-12-04'])
        ->and($moved->id)->not->toBe($first->id)
        ->and($moved->details['day_to_count'])->toBe('2026-12-05');
});

it('shows no day to count for money without one, or that counts already', function () {
    afinaDayObserve(null, 4000);
    $undated = afinaDayReview();
    afinaDayAdopt($undated);
    afinaDayObserve('2026-12-05', 4000);
    afinaDayObserve('2027-01-02', 4000);

    expect($undated->details)->not->toHaveKey('day_to_count')
        ->and(afinaDayReview()->code)->toBe(ExternalMoneyLedger::CASH_REDATED)
        ->and(afinaDayReview()->details)->not->toHaveKey('day_to_count');
});

it('shows the day of a credit that waits', function () {
    afinaDayObserve('2026-12-05', 4000, ['kind' => ExternalMovement::CREDIT]);

    expect(afinaDayReview()->details['day_to_count'])->toBe('2026-12-05');
});
