<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../settlement.php';

use Carbon\Carbon;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Periods\PeriodQueries;
use Elcreator\aFina\Settlement\SettlementQueries;
use Elcreator\aFina\Settlement\SettlementRequest;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const AFINA_DECISION_TIMES_MIGRATION = 'database/migrations/2027_01_23_000001_add_afina_decision_and_review_times.php';
const AFINA_PERIOD_ZONE_MIGRATION = 'database/migrations/2027_01_23_000002_add_afina_settlement_period_zone.php';

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    $this->at = static function (string $utc, string $zone): void {
        Carbon::setTestNow(Carbon::parse($utc));
        afinaSiteZone($zone);
    };
    $this->log = static fn (): object => DB::table(PeriodQueries::LOG)->orderBy('id')->first();
});

afterEach(fn () => afinaSiteZone(null));

it('keeps the moment of a logged step and its zone when the website moves', function (string $from, string $to) {
    ($this->at)('2026-12-31T23:30:00Z', $from);
    DB::table(PeriodQueries::LOG)->insert(['posting_id' => 1, 'event' => 'planned', 'attempt' => 0, 'data' => '{}', 'actor' => 'system']
        + RowTimes::at(PeriodQueries::LOG, 'created_at', Carbon::now(), true));
    DB::table(PeriodQueries::POSTINGS)->insert(afinaPostingRow());
    afinaSiteZone($to);

    $history = (new PeriodQueries())->history('00000000-0000-4000-8000-000000000001');

    expect(($this->log)())->toMatchObject(['day_zone' => $from, 'day_zone_from' => 'recorded'])
        ->and((int) ($this->log)()->created_ts)->toBe(1798759800)
        ->and([$history[0]['at'], $history[0]['zone'], $history[0]['zone_from']])->toBe(['2026-12-31T23:30:00.000Z', $from, 'recorded']);
})->with([
    'Bratislava to Auckland' => ['Europe/Bratislava', 'Pacific/Auckland'],
    'New York to Bratislava' => ['America/New_York', 'Europe/Bratislava'],
]);

it('counts and shows a review opened at the repeated hour by its moment', function () {
    $table = SettlementQueries::REVIEWS;
    ($this->at)('2026-10-25T01:15:00Z', 'Europe/Bratislava');
    DB::table($table)->insert(['period_id' => 1, 'balance' => 'main', 'currency' => 'EUR', 'code' => 'X', 'findings' => '{}', 'findings_hash' => str_repeat('a', 64)]
        + RowTimes::at($table, 'opened_at', Carbon::now()));
    afinaSiteZone('Pacific/Auckland');
    $row = DB::table($table)->first();

    expect(RowTimes::told($row, 'opened_at')->format(DATE_ATOM))->toBe('2026-10-25T01:15:00+00:00')
        ->and(RowTimes::since(DB::table($table), $table, 'opened_at', new DateTimeImmutable('2026-10-25T01:00:00Z'))->count())->toBe(1)
        ->and(RowTimes::since(DB::table($table), $table, 'opened_at', new DateTimeImmutable('2026-10-25T01:30:00Z'))->count())->toBe(0);
});

it('reads an older time of external money in the website zone, not in the zone of the movement', function () {
    ($this->at)('2027-01-15T10:00:00Z', 'Europe/Bratislava');
    $row = (object) ['opened_at' => '2027-01-15 11:00:00', 'opened_ts' => null, 'day_zone' => 'America/Chicago'];

    expect(RowTimes::told($row, 'opened_at')->format(DATE_ATOM))->toBe('2027-01-15T10:00:00+00:00')
        ->and(RowTimes::told((object) ['opened_at' => null], 'opened_at'))->toBeNull();
});

it('fills the seconds of older rows in the website zone and leaves the repeated hour open', function () {
    ($this->at)('2027-01-20T10:00:00Z', 'Europe/Bratislava');
    $money = ExternalMoneyLedger::TABLE;
    afinaDropTimes(AFINA_DECISION_TIMES_MIGRATION);
    DB::table(PeriodQueries::LOG)->insert([
        ['posting_id' => 1, 'event' => 'planned', 'attempt' => 0, 'data' => '{}', 'created_at' => '2027-01-01 00:30:00'],
        ['posting_id' => 1, 'event' => 'planned', 'attempt' => 0, 'data' => '{}', 'created_at' => '2026-10-25 02:30:00'],
    ]);

    expect(RowTimes::at(PeriodQueries::LOG, 'created_at', Carbon::now(), true))->toHaveKeys(['created_at'])
        ->and(RowTimes::at(PeriodQueries::LOG, 'created_at', Carbon::now(), true))->not->toHaveKey('created_ts');

    $migration = require __DIR__ . '/../../' . AFINA_DECISION_TIMES_MIGRATION;
    $migration->up();
    afinaSiteZone('Pacific/Auckland');
    $migration->up();
    $rows = DB::table(PeriodQueries::LOG)->orderBy('id')->get();

    expect((int) $rows[0]->created_ts)->toBe(1798759800)->and($rows[1]->created_ts)->toBeNull()
        ->and($rows->pluck('day_zone')->all())->toBe(['Europe/Bratislava', 'Europe/Bratislava'])
        ->and($rows[0]->day_zone_from)->toBe('assumed')
        ->and(Schema::hasColumn($money, 'opened_ts'))->toBeTrue();
});

it('tells the period of a settlement by the day of the zone its bounds were made in', function () {
    $zone = static fn (string|DateTimeInterface $from, string $to = '2027-03-01T00:00:00.000Z') => (new SettlementRequest(afinaSettleScope(), $from, $to))->zone;

    expect($zone(new DateTimeImmutable('2027-01-01 00:00', new DateTimeZone('America/Chicago'))))->toBe('America/Chicago')
        ->and($zone('2027-01-01T06:00:00.000Z'))->toBeNull()
        ->and($zone(new DateTimeImmutable('2027-01-01T00:00:00Z')))->toBeNull()
        ->and((new SettlementRequest(afinaSettleScope(), new DateTimeImmutable('2027-01-01 00:00', new DateTimeZone('Pacific/Auckland')), '2027-02-01T00:00:00.000Z'))->at([])->zone)
        ->toBe('Pacific/Auckland');

    afinaSiteZone('America/New_York');
    expect(SettlementRequest::dayZone(null, '2027-01-01T00:00:00.000Z'))->toBe('UTC')
        ->and(SettlementRequest::dayZone(null, '2027-01-01T05:00:00.000Z'))->toBe('America/New_York');
});

it('marks the zone of earlier settlement periods as assumed', function () {
    ($this->at)('2027-01-20T10:00:00Z', 'Europe/Bratislava');
    afinaDropTimes(AFINA_PERIOD_ZONE_MIGRATION);
    $period = static fn (string $uuid, string $from) => ['uuid' => $uuid, 'provider' => 'p', 'connection_id' => 'c', 'environment' => 'test', 'account' => 'a',
        'period_from' => $from, 'period_to' => '2027-03-01T00:00:00.000Z'];
    DB::table(SettlementQueries::PERIODS)->insert([$period('00000000-0000-4000-8000-000000000001', '2026-12-31T23:00:00.000Z'),
        $period('00000000-0000-4000-8000-000000000002', '2027-01-01T00:00:00.000Z')]);

    (require __DIR__ . '/../../' . AFINA_PERIOD_ZONE_MIGRATION)->up();

    expect(DB::table(SettlementQueries::PERIODS)->orderBy('id')->get(['day_zone', 'day_zone_from'])->map(static fn ($r) => [$r->day_zone, $r->day_zone_from])->all())
        ->toBe([['Europe/Bratislava', 'assumed'], ['UTC', 'assumed']]);
});

/** Puts the tables back as before the migration. */
function afinaDropTimes(string $migration): void
{
    (require __DIR__ . '/../../' . $migration)->down();
}

function afinaPostingRow(): array
{
    return ['uuid' => '00000000-0000-4000-8000-000000000001', 'ledger_id' => 1, 'event_key' => 'e', 'purpose' => 'credit_note',
        'status' => 'ready', 'dates' => '{}', 'required' => '[]'];
}
