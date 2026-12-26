<?php

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../finance.php';

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->instance('app', $this->app);
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    AfinaTestCore::$config['site_timezone'] = 'America/Los_Angeles';
});

afterEach(function () {
    Carbon::setTestNow();
    unset(AfinaTestCore::$config['site_timezone']);
});

function afinaZoneMigration(): object
{
    return require dirname(__DIR__, 2) . '/database/migrations/2027_01_18_000001_add_afina_finance_money_day_zone.php';
}

function afinaZoneCapture(string $reference = 'red-1', array $overrides = []): Elcreator\aFina\Finance\Internal\InternalCaptureResult
{
    return DB::transaction(static fn () => app(InternalPayments::class)->capture(new InternalCapture(...array_replace(['source' => 'giftcard', 'reference' => $reference,
        'money' => new Money(2500, 'EUR'), 'environment' => 'test', 'ledgerKind' => 'final', 'commerceSource' => 'scommerce', 'orderLocalId' => '813'], $overrides))));
}

/** @return list<list<string|null>> type, zone and where it is from, oldest first */
function afinaZones(string $table = 'afina_transactions'): array
{
    return DB::table($table)->orderBy('id')->get(['day_zone', 'day_zone_from'])->map(static fn (object $t) => [$t->day_zone, $t->day_zone_from])->all();
}

/** A movement row with only what the migration reads. */
function afinaZoneMovement(string $uuid, ?string $zone): void
{
    DB::table('afina_transactions')->where('causation_id', 'giftcard:' . $uuid)->update(['causation_id' => 'external:' . $uuid]);
    $row = ['uuid' => $uuid, 'day_zone' => $zone, 'identity_key' => hash('sha256', $uuid), 'source' => 'zoho', 'connection_id' => 'c', 'environment' => 'test', 'organization' => 'o',
        'kind' => 'payment', 'remote_id' => $uuid, 'basis' => 'service', 'currency' => 'EUR', 'amount_minor' => 1, 'applied_minor' => 1, 'state' => 'adopted', 'ledger_kind' => 'final',
        'method_code' => 'm', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()];
    DB::table('afina_finance_external_money')->insert(array_intersect_key($row, array_flip(Schema::getColumnListing('afina_finance_external_money'))));
}

it('keeps the zone of the website with a payment and a refund of a provider, also after the website moved', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $payment));
    AfinaTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'refund.succeeded', $payment, ['refund_id' => 're_1', 'amount_minor' => 1000]));

    expect(afinaZones())->toBe([['America/Los_Angeles', 'recorded'], ['Europe/Bratislava', 'recorded']]);
});

it('keeps the zone with an internal payment and its refund, or the zone its source names', function () {
    afinaZoneCapture();
    DB::transaction(static fn () => app(InternalPayments::class)->refund(new InternalRefund('giftcard', 'back-1', 'red-1', new Money(500, 'EUR'))));
    afinaZoneCapture('red-2', ['dayZone' => 'America/Chicago']);

    expect(afinaZones())->toBe([['America/Los_Angeles', 'recorded'], ['America/Los_Angeles', 'recorded'], ['America/Chicago', 'recorded']])
        ->and(fn () => afinaZoneCapture('red-3', ['dayZone' => '-06:00']))->toThrow(FinanceException::class, 'IANA');
});

it('takes a payment of 1 January in Texas as that day on a website in California, where it was still December', function () {
    Carbon::setTestNow('2027-01-01 06:30:00');
    afinaZoneCapture(overrides: ['dayZone' => 'America/Chicago']);
    $row = DB::table('afina_transactions')->first();

    expect(EventTime::dayOf($row, 'occurred_at'))->toBe('2027-01-01')
        ->and(Elcreator\aFina\Support\SiteDay::of(Carbon::now()))->toBe('2026-12-31');
});

it('repeats a capture after the website moved, publishes no zone and keeps the first one', function () {
    $first = afinaZoneCapture();
    AfinaTestCore::$config['site_timezone'] = 'Pacific/Auckland';
    $again = afinaZoneCapture(overrides: ['dayZone' => 'Europe/Bratislava']);
    $written = json_encode([DB::table('afina_events')->get()->all(), DB::table('afina_transactions')->value('metadata')]);

    expect([$again->duplicate(), $again->factId])->toBe([true, $first->factId])
        ->and(afinaZones())->toBe([['America/Los_Angeles', 'recorded']])
        ->and($written)->not->toContain('Los_Angeles')->not->toContain('day_zone');
});

it('journals money without its zone until the migration has run', function (array $missing) {
    foreach ($missing as $column) {
        Schema::table('afina_transactions', static fn ($t) => $t->dropColumn($column));
    }

    afinaZoneCapture();
    expect(DB::table('afina_transactions')->count())->toBe(1);

    afinaZoneMigration()->up();
    expect(afinaZones())->toBe([['America/Los_Angeles', 'assumed']]);
})->with(['neither column' => [['day_zone_from', 'day_zone']], 'stopped halfway' => [['day_zone_from']]]);

it('fills old rows once: an adopted payment from its movement, any other with the present zone, and no time', function () {
    $uuids = ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333'];
    array_map(afinaZoneCapture(...), [...$uuids, 'red-1']);
    afinaZoneMovement($uuids[0], 'Pacific/Auckland');
    afinaZoneMovement($uuids[1], null);
    DB::table('afina_transactions')->where('causation_id', 'giftcard:' . $uuids[2])->update(['causation_id' => 'external:' . $uuids[2]]); // its movement is gone
    $times = static fn (): array => DB::table('afina_transactions')->orderBy('id')->get(['occurred_at', 'recorded_at'])->map(static fn ($t) => (array) $t)->all();
    $before = $times();
    $migration = afinaZoneMigration();
    $migration->down();
    $gone = Schema::hasColumn('afina_transactions', 'day_zone') || Schema::hasColumn('afina_shop_manual_money', 'day_zone_from');
    AfinaTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $migration->up();
    $filled = afinaZones();
    AfinaTestCore::$config['site_timezone'] = 'Asia/Tokyo';
    $migration->up();

    expect($gone)->toBeFalse()
        ->and($filled)->toBe([['Pacific/Auckland', 'recorded'], ['Europe/Bratislava', 'assumed'], ['Europe/Bratislava', 'assumed'], ['Europe/Bratislava', 'assumed']])
        ->and(afinaZones())->toBe($filled)
        ->and($times())->toBe($before);
});
