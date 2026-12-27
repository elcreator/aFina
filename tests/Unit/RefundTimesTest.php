<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFina\Finance\Refunds\RefundRecord;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Support\Facades\DB;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

const AFINA_REFUND_TIMES_MIGRATION = 'database/migrations/2027_01_26_000001_add_afina_finance_refund_times.php';
const AFINA_REFUND_NEW_YEAR = 1798759800; // 2026-12-31T23:30:00Z, 1 January 00:30 in Bratislava

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = [Permissions::VIEW, Permissions::REFUND];
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $this->at = static function (string $utc, string $zone): void {
        Carbon::setTestNow(Carbon::parse($utc));
        afinaSiteZone($zone);
    };
    $this->captured = static function (): string {
        $uuid = afinaFinancePay();
        afinaFinanceDeliver(afinaFinanceBody('evt_cap', 'payment.captured', $uuid));

        return $uuid;
    };
    $this->notify = static fn (string $type, string $payment, string $refundId) => afinaFinanceDeliver(
        afinaFinanceBody('evt_' . $refundId, $type, $payment, ['refund_id' => $refundId, 'amount_minor' => 1000]));
    // One refund by each writer: aFina's own, pending at the provider, made in its dashboard, and one of an internal source.
    $this->refunds = function (): string {
        $payment = ($this->captured)();
        $this->app->make(PaymentRefunder::class)->refund(new RefundInstruction($payment, new Money(1000, 'EUR'), 'k-1', 'manager:7', 'damaged'));
        ($this->notify)('refund.pending', $payment, 're_pending');
        ($this->notify)('refund.succeeded', $payment, 're_dashboard');
        DB::transaction(function () {
            $internal = $this->app->make(InternalPayments::class);
            $internal->capture(new InternalCapture('giftcard', 'red-1', new Money(2500, 'EUR'), 'test', 'final', 'scommerce', '814'));
            $internal->refund(new InternalRefund('giftcard', 'back-1', 'red-1', new Money(500, 'EUR')));
        });

        return $payment;
    };
    $this->rows = static fn (): array => DB::table('afina_refunds')->orderBy('id')->get()->all();
    $this->listed = fn (): array => array_merge(...array_column((new Operations($this->app, new Access(7)))->payments([])['payments'], 'refunds'));
    $this->recover = fn (): int => $this->app->make(PaymentRefunder::class)->recover();
    // A refund pending at the provider for a day less than it may be, whose time is then changed.
    $this->pending = function (array $row): void {
        ($this->notify)('refund.pending', ($this->captured)(), 're_pending');
        DB::table('afina_refunds')->update($row);
    };
});

afterEach(fn () => afinaSiteZone(null));

dataset('websites that moved', [
    'Bratislava to Auckland' => ['Europe/Bratislava', 'Pacific/Auckland'],
    'Auckland to New York' => ['Pacific/Auckland', 'America/New_York'],
    'New York to Bratislava' => ['America/New_York', 'Europe/Bratislava'],
]);

it('keeps the moment and the zone of every kind of refund when the website moves', function (string $from, string $to) {
    ($this->at)('2026-12-31T23:30:00Z', $from);
    $payment = ($this->refunds)();
    afinaSiteZone($to);
    $listed = ($this->listed)();

    expect(($this->rows)())->toHaveCount(4)->each(fn ($row) => $row->toMatchObject(['day_zone' => $from, 'day_zone_from' => EventTime::RECORDED])
        ->and((int) $row->value->created_ts)->toBe(AFINA_REFUND_NEW_YEAR))
        ->and($listed)->toHaveCount(4)->each->toMatchArray(['created_at' => '2026-12-31T23:30:00.000Z', 'zone' => $from, 'zone_from' => 'recorded'])
        ->and(array_map(static fn (RefundRecord $r) => $r->createdAt->format('c'), (new RefundQueries())->forPayment($payment)))
        ->toBe(array_fill(0, 3, '2026-12-31T23:30:00+00:00'));
})->with('websites that moved');

it('keeps the seconds of a refund when its outcome arrives', function () {
    ($this->at)('2026-12-31T23:30:00Z', 'Europe/Bratislava');
    $payment = ($this->captured)();
    ($this->notify)('refund.pending', $payment, 're_1');
    afinaSiteZone('Pacific/Auckland');
    afinaAdvance(3600);
    afinaFinanceDeliver(afinaFinanceBody('evt_done', 'refund.succeeded', $payment, ['refund_id' => 're_1', 'amount_minor' => 1000]));

    expect(($this->rows)())->toHaveCount(1)
        ->and(($this->rows)()[0])->toMatchObject(['status' => 'confirmed', 'day_zone' => 'Europe/Bratislava'])
        ->and((int) ($this->rows)()[0]->created_ts)->toBe(AFINA_REFUND_NEW_YEAR);
});

it('expires a refund pending at the provider by its moment when the website moved', function (string $from, string $to) {
    ($this->at)('2026-12-31T23:30:00Z', $from);
    ($this->notify)('refund.pending', ($this->captured)(), 're_1');
    afinaSiteZone($to);
    afinaAdvance(30 * 86400);
    $early = ($this->recover)();
    afinaAdvance(1);

    expect([$early, ($this->recover)()])->toBe([0, 1])
        ->and(DB::table('afina_refunds')->value('error_code'))->toBe(PaymentRefunder::PROVIDER_PENDING_EXPIRED);
})->with('websites that moved');

it('does not expire a refund before its fraction of a second has passed', function () {
    ($this->at)('2026-12-06T10:00:00.900Z', 'Europe/Bratislava');
    ($this->notify)('refund.pending', ($this->captured)(), 're_1');
    Carbon::setTestNow(Carbon::parse('2027-01-05T10:00:00.500Z'));

    expect(($this->recover)())->toBe(0);
});

it('counts 24 hours for a day, whatever the clocks do', function (string $zone, string $from) {
    ($this->at)($from, $zone);
    ($this->notify)('refund.pending', ($this->captured)(), 're_1');
    afinaAdvance(30 * 86400);
    $early = ($this->recover)();
    afinaAdvance(1);

    expect([$early, ($this->recover)()])->toBe([0, 1]);
})->with([
    'an hour is skipped' => ['Europe/Bratislava', '2027-03-10T10:00:00Z'],
    'an hour is repeated' => ['America/New_York', '2027-10-25T10:00:00Z'],
]);

it('never expires a refund without seconds too early', function (string $now, array $row, bool $expires) {
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    ($this->pending)($row + ['created_ts' => null, 'day_zone' => 'Europe/Bratislava']);
    Carbon::setTestNow(Carbon::parse($now));

    expect(($this->recover)())->toBe($expires ? 1 : 0);
})->with([
    'old enough' => ['2027-01-05T10:00:01Z', ['created_at' => '2026-12-06 11:00:00'], true],
    'too young' => ['2027-01-05T10:00:00Z', ['created_at' => '2026-12-06 11:00:00'], false],
    'zone unknown' => ['2027-01-05T10:00:01Z', ['created_at' => '2026-12-06 11:00:00', 'day_zone' => null], true],
    // 02:30 may be meant for the second pass, an hour later.
    'repeated hour, the first pass is over' => ['2026-11-24T00:45:00Z', ['created_at' => '2026-10-25 02:30:00'], false],
    'repeated hour, both are over' => ['2026-11-24T01:30:01Z', ['created_at' => '2026-10-25 02:30:00'], true],
    'written in another zone' => ['2027-01-05T10:00:00Z', ['created_at' => '2026-12-06 05:00:00', 'day_zone' => 'America/New_York'], false],
    'written in another zone, days ago' => ['2027-01-07T10:00:00Z', ['created_at' => '2026-12-06 05:00:00', 'day_zone' => 'America/New_York'], true],
    'no time at all' => ['2027-06-01T10:00:00Z', ['created_at' => null], false],
]);

it('tells the second pass of the repeated hour apart', function (string $zone, string $second) {
    ($this->at)('2026-12-06T10:00:00Z', $zone);
    $payment = ($this->captured)();
    ($this->notify)('refund.pending', $payment, 're_1');
    // Written here: a mocked clock of PHP cannot be set to each pass.
    DB::table('afina_refunds')->update(RowTimes::at('afina_refunds', 'created_at', new DateTimeImmutable($second)));

    expect(($this->listed)()[0]['created_at'])->toBe($second)
        ->and((new RefundQueries())->forPayment($payment)[0]->createdAt->format('Y-m-d\TH:i:s.v\Z'))->toBe($second);
})->with([
    ['Europe/Bratislava', '2026-10-25T01:15:00.000Z'],
    ['America/New_York', '2026-11-01T06:15:00.000Z'],
    ['Pacific/Auckland', '2027-04-03T14:15:00.000Z'],
]);

it('writes and reads refunds as before until the migration ran', function () {
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    (require afinaPath(AFINA_REFUND_TIMES_MIGRATION))->down();
    $payment = ($this->refunds)();
    $listed = ($this->listed)();
    $read = array_map(static fn (RefundRecord $r) => $r->createdAt->getTimestamp(), (new RefundQueries())->forPayment($payment));
    afinaAdvance(30 * 86400);
    $early = ($this->recover)();
    afinaAdvance(1);
    ($this->recover)();

    expect($listed)->toHaveCount(4)->each->toMatchArray(['created_at' => '2026-12-06T10:00:00.000Z', 'zone' => null, 'zone_from' => null])
        ->and($read)->toBe(array_fill(0, 3, 1796551200))
        ->and($early)->toBe(0)
        ->and(DB::table('afina_refunds')->where('error_code', PaymentRefunder::PROVIDER_PENDING_EXPIRED)->pluck('provider_refund_id')->all())->toBe(['re_pending']);
});

it('fills the seconds and the assumed zone of older refunds once, and lists the repeated hour', function () {
    $log = new class extends AbstractLogger {
        public array $rows = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->rows[] = $context;
        }
    };
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    ($this->refunds)();
    $migration = require afinaPath(AFINA_REFUND_TIMES_MIGRATION);
    $migration->down();
    [$clear, $unclear] = array_column(($this->rows)(), 'id');
    DB::table('afina_refunds')->update(['created_at' => '2027-01-01 00:30:00']);
    DB::table('afina_refunds')->where('id', $unclear)->update(['created_at' => '2026-10-25 02:30:00']);
    $this->app->instance(LoggerInterface::class, $log);
    $migration->up();
    $logged = $log->rows;
    afinaSiteZone('Pacific/Auckland');
    $migration->up();
    $rows = array_column(($this->rows)(), null, 'id');

    expect((int) $rows[$clear]->created_ts)->toBe(AFINA_REFUND_NEW_YEAR)
        ->and($rows[$unclear]->created_ts)->toBeNull()
        ->and($rows)->each->toMatchObject(['day_zone' => 'Europe/Bratislava', 'day_zone_from' => EventTime::ASSUMED])
        ->and($logged)->toBe([['ids' => [(int) $unclear]]])
        // Still read in the zone kept with it, the earlier of the two moments.
        ->and(array_column(($this->listed)(), 'created_at', 'id')[$rows[$unclear]->uuid])->toBe('2026-10-25T00:30:00.000Z');
});
