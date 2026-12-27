<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\CaptureErrors;
use Elcreator\aFina\Finance\Payments\LateCaptures;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PendingPayment;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Support\Facades\DB;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

const AFINA_PAYMENT_TIMES_MIGRATION = 'database/migrations/2027_01_25_000001_add_afina_finance_payment_times.php';
const AFINA_NEW_YEAR = 1798759800; // 2026-12-31T23:30:00Z, 1 January 00:30 in Bratislava

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = [Permissions::VIEW];
    $this->at = static function (string $utc, string $zone): void {
        Carbon::setTestNow(Carbon::parse($utc));
        afinaSiteZone($zone);
    };
    $this->listed = fn (): array => (new Operations($this->app, new Access(7)))->payments([])['payments'];
    $this->set = static fn (string $uuid, array $values): int => DB::table('afina_payments')->where('uuid', $uuid)->update($values);
    $this->store = static fn (string $uuid, string $code): int => CaptureErrors::store(DB::table('afina_payments')->where('uuid', $uuid), $code);
    // Pending payments of the mock connection that are at least so old, by uuid.
    $this->pending = static fn (int $minutes): array => array_map(static fn (PendingPayment $p) => $p->id,
        (new PaymentQueries())->pending(afinaFinanceConnectionFor('test')->id(), $minutes));
});

afterEach(fn () => afinaSiteZone(null));

dataset('moved websites', [
    'Bratislava to Auckland' => ['Europe/Bratislava', 'Pacific/Auckland'],
    'Auckland to New York' => ['Pacific/Auckland', 'America/New_York'],
    'New York to Bratislava' => ['America/New_York', 'Europe/Bratislava'],
]);

it('keeps the moments of a payment and its zone when the website moves', function (string $from, string $to) {
    ($this->at)('2026-12-31T23:30:00.000Z', $from);
    $uuid = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_fail', 'payment.expired', $uuid));
    afinaFinanceDeliver(afinaFinanceBody('evt_late', 'payment.captured', $uuid));
    $reviews = new LateCaptures();
    $open = $reviews->open(1)[0]->toArray();
    afinaSiteZone($to);
    $moved = $reviews->open(1)[0]->toArray();
    $since = [$reviews->openCount(new DateTimeImmutable('2026-12-31T23:30:00Z')), $reviews->openCount(new DateTimeImmutable('2026-12-31T23:31:00Z'))];
    afinaAdvance(3600);
    $reviews->dismiss($moved['id'], '7', 'Paid on purpose.');
    afinaSiteZone($from);
    $payment = ($this->listed)()[0];

    expect(afinaFinancePayment($uuid))->toMatchObject(['day_zone' => $from, 'day_zone_from' => EventTime::RECORDED])
        ->and((int) afinaFinancePayment($uuid)->created_ts)->toBe(AFINA_NEW_YEAR)
        ->and((int) afinaFinancePayment($uuid)->late_captured_ts)->toBe(AFINA_NEW_YEAR)
        ->and([$open['created_at'], $moved['created_at']])->toBe(['2026-12-31T23:30:00Z', '2026-12-31T23:30:00Z'])
        ->and($since)->toBe([1, 0])
        ->and([$payment['created_at'], $payment['late_capture']['at'], $payment['late_capture']['review']['at'], $payment['zone'], $payment['zone_from']])
        ->toBe(['2026-12-31T23:30:00.000Z', '2026-12-31T23:30:00.000Z', '2027-01-01T00:30:00.000Z', $from, 'recorded'])
        ->and((new PaymentQueries())->forOrder('813', 'test')[0]->createdAt->format('c'))->toBe('2026-12-31T23:30:00+00:00');
})->with('moved websites');

it('empties the seconds of a late capture decision when another capture opens the review again', function () {
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    $uuid = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_fail', 'payment.expired', $uuid));
    afinaFinanceDeliver(afinaFinanceBody('evt_a', 'payment.captured', $uuid, ['capture_id' => 'cap_a', 'amount_minor' => 1000]));
    $reviews = new LateCaptures();
    $reviews->dismiss($reviews->open(1)[0]->toArray()['id'], '7', 'Known.');
    $reviewed = afinaFinancePayment($uuid)->late_capture_reviewed_ts;
    afinaAdvance(60);
    afinaFinanceDeliver(afinaFinanceBody('evt_b', 'payment.captured', $uuid, ['capture_id' => 'cap_b', 'amount_minor' => 1000]));
    $row = afinaFinancePayment($uuid);

    expect((int) $reviewed)->toBe(1796551200)
        ->and([$row->late_capture_reviewed_at, $row->late_capture_reviewed_ts])->toBe([null, null])
        ->and((int) $row->late_captured_ts)->toBe(1796551260);
});

it('keeps when a cancel was asked for, also after the website moved', function (string $from, string $to) {
    ($this->at)('2026-12-31T23:30:00.000Z', $from);
    $uuid = afinaFinancePay();
    $this->app->make(PaymentCancels::class)->cancel($uuid, 'manager:7', 'pays by transfer');
    afinaSiteZone($to);

    expect((int) afinaFinancePayment($uuid)->cancel_requested_ts)->toBe(AFINA_NEW_YEAR)
        ->and(($this->listed)()[0]['cancel']['at'])->toBe('2026-12-31T23:30:00.000Z');
})->with('moved websites');

it('stamps the seconds of a new capture error only, and empties them on a retry', function () {
    ($this->at)('2026-12-31T23:30:00Z', 'Europe/Bratislava');
    $uuid = afinaFinancePay();
    $seconds = static fn (): ?int => ($ts = afinaFinancePayment($uuid)->capture_error_ts) === null ? null : (int) $ts;
    ($this->store)($uuid, 'capture_mismatch');
    $first = $seconds();
    afinaAdvance(60);
    ($this->store)($uuid, 'capture_mismatch');
    $same = $seconds();
    ($this->store)($uuid, 'over_capture');
    $other = $seconds();
    afinaSiteZone('Pacific/Auckland');
    $reviews = new CaptureErrors();
    $item = $reviews->open(1)[0]->toArray();
    $since = [$reviews->openCount(new DateTimeImmutable('2026-12-31T23:31:00Z')), $reviews->openCount(new DateTimeImmutable('2026-12-31T23:32:00Z'))];
    $reviews->resolve($item['id'], '7', 'Fixed.');

    expect([$first, $same, $other])->toBe([AFINA_NEW_YEAR, AFINA_NEW_YEAR, AFINA_NEW_YEAR + 60])
        ->and($item['created_at'])->toBe('2026-12-31T23:31:00Z')
        ->and($since)->toBe([1, 0])
        ->and([afinaFinancePayment($uuid)->capture_error_at, $seconds()])->toBe([null, null]);
});

it('orders reviews by the moment, also when the website moved between them, those without seconds first', function () {
    ($this->at)('2026-12-06T10:00:00Z', 'Pacific/Auckland');
    $first = afinaFinancePay(order: '901');
    ($this->store)($first, 'capture_mismatch');
    // An hour later, though its local time is earlier.
    afinaSiteZone('America/New_York');
    afinaAdvance(3600);
    $second = afinaFinancePay(order: '902');
    ($this->store)($second, 'capture_mismatch');
    $third = afinaFinancePay(order: '903');
    ($this->store)($third, 'capture_mismatch');
    ($this->set)($third, ['capture_error_ts' => null]);
    $late = static fn (string $uuid): int => DB::table('afina_payments')->where('uuid', $uuid)
        ->update(['late_captured_at' => DB::raw('capture_error_at'), 'late_captured_ts' => DB::raw('capture_error_ts')]);
    array_map($late, [$first, $second, $third]);
    $ids = static fn (array $items): array => array_map(static fn ($i) => explode('@', explode(':', $i->toArray()['id'])[0])[0], $items);

    expect($ids((new CaptureErrors())->open(1)))->toBe([$third, $first, $second])
        ->and($ids((new LateCaptures())->open(1)))->toBe([$third, $first, $second]);
});

it('tells the age of a pending payment by its moment when the website moved', function (string $from, string $to) {
    ($this->at)('2026-12-31T23:30:00Z', $from);
    $uuid = afinaFinancePay();
    afinaSiteZone($to);
    afinaAdvance(600);

    expect(($this->pending)(11))->toBe([])
        ->and(($this->pending)(10))->toBe([$uuid])
        ->and((new PaymentQueries())->pending(afinaFinanceConnectionFor('test')->id())[0]->ageSeconds(Carbon::now()))->toBe(600);
})->with('moved websites');

it('counts a payment without seconds as the younger of what its local time allows', function (string $now, array $row, int $minutes, bool $old) {
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    $uuid = afinaFinancePay();
    ($this->set)($uuid, $row + ['created_ts' => null, 'day_zone' => 'Europe/Bratislava']);
    $found = RowTimes::until(DB::table('afina_payments'), 'afina_payments', 'created_at', (new DateTimeImmutable($now))->modify("-{$minutes} minutes"))->count();

    expect($found)->toBe($old ? 1 : 0);
})->with([
    'plain, old enough' => ['2026-12-06T10:15:00Z', ['created_at' => '2026-12-06 11:00:00'], 15, true],
    'plain, too young' => ['2026-12-06T10:14:00Z', ['created_at' => '2026-12-06 11:00:00'], 15, false],
    'zone unknown' => ['2026-12-06T10:15:00Z', ['created_at' => '2026-12-06 11:00:00', 'day_zone' => null], 15, true],
    // 02:03 may be five minutes ago or over an hour ago.
    'repeated hour, cutoff in the first pass' => ['2026-10-25T01:05:00Z', ['created_at' => '2026-10-25 02:03:00'], 10, false],
    'repeated hour, cutoff in the second pass' => ['2026-10-25T01:15:00Z', ['created_at' => '2026-10-25 02:03:00'], 10, true],
    'written in another zone' => ['2026-12-06T10:15:00Z', ['created_at' => '2026-12-06 05:00:00', 'day_zone' => 'America/New_York'], 10, false],
    'written in another zone, days ago' => ['2026-12-08T10:15:00Z', ['created_at' => '2026-12-06 05:00:00', 'day_zone' => 'America/New_York'], 10, true],
]);

it('keeps the second pass of the repeated hour apart', function (string $zone, string $second, string $local) {
    ($this->at)('2026-12-06T10:00:00Z', $zone);
    $uuid = afinaFinancePay();
    // Written here: a mocked clock of PHP cannot be set to each pass.
    $at = new DateTimeImmutable($second);
    ($this->set)($uuid, RowTimes::at('afina_payments', 'created_at', $at) + RowTimes::at('afina_payments', 'cancel_requested_at', $at));

    expect((string) afinaFinancePayment($uuid)->created_at)->toStartWith($local)
        ->and(($this->listed)()[0]['created_at'])->toBe($second)
        ->and(($this->listed)()[0]['cancel']['at'])->toBe($second);
})->with([
    ['Europe/Bratislava', '2026-10-25T01:15:00.000Z', '2026-10-25 02:15:00'],
    ['America/New_York', '2026-11-01T06:15:00.000Z', '2026-11-01 01:15:00'],
    ['Pacific/Auckland', '2027-04-03T14:15:00.000Z', '2027-04-04 02:15:00'],
]);

it('keeps the zone an internal source names, and still tells when the payment was recorded', function (bool $assumed) {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    ($this->at)('2026-12-31T23:30:00Z', 'Europe/Bratislava');
    DB::transaction(fn () => $this->app->make(InternalPayments::class)->capture(new InternalCapture('giftcard', 'red-1', new Money(2500, 'EUR'), 'test', 'final',
        'scommerce', '813', dayZone: 'America/Chicago', dayZoneAssumed: $assumed)));
    afinaSiteZone('America/Los_Angeles');
    $payment = ($this->listed)()[0];

    expect([$payment['created_at'], $payment['zone'], $payment['zone_from']])
        ->toBe(['2026-12-31T23:30:00.000Z', 'America/Chicago', $assumed ? 'assumed' : 'recorded'])
        ->and((int) DB::table('afina_payments')->value('created_ts'))->toBe(AFINA_NEW_YEAR)
        ->and((new PaymentQueries())->forOrder('813', 'test')[0]->createdAt->getTimestamp())->toBe(AFINA_NEW_YEAR);
})->with([[false], [true]]);

it('writes and reads as before until the migration ran', function () {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    (require afinaPath(AFINA_PAYMENT_TIMES_MIGRATION))->down();
    $uuid = afinaFinancePay();
    ($this->store)($uuid, 'capture_mismatch');
    $error = (new CaptureErrors())->open(1)[0]->toArray();
    (new CaptureErrors())->resolve($error['id'], '7', 'Fixed.');
    $pending = [($this->pending)(0), ($this->pending)(1)];
    afinaFinanceDeliver(afinaFinanceBody('evt_fail', 'payment.expired', $uuid));
    afinaFinanceDeliver(afinaFinanceBody('evt_late', 'payment.captured', $uuid));
    $late = (new LateCaptures())->open(1)[0]->toArray();
    (new LateCaptures())->dismiss($late['id'], '7', 'Known.');
    DB::transaction(fn () => $this->app->make(InternalPayments::class)->capture(new InternalCapture('giftcard', 'red-1', new Money(2500, 'EUR'), 'test', 'final',
        'scommerce', '814', dayZone: 'America/Chicago')));
    $payment = ($this->listed)()[1];

    expect([$error['created_at'], $late['created_at']])->toBe(['2026-12-06T10:00:00Z', '2026-12-06T10:00:00Z'])
        ->and($pending)->toBe([[$uuid], []])
        ->and([$payment['created_at'], $payment['late_capture']['at'], $payment['late_capture']['review']['at'], $payment['zone']])
        ->toBe(['2026-12-06T10:00:00.000Z', '2026-12-06T10:00:00.000Z', '2026-12-06T10:00:00.000Z', null])
        ->and((new PaymentQueries())->forOrder('814', 'test')[0]->createdAt->getTimestamp())->toBe(1796551200);
});

it('fills the seconds and the assumed zone of older payments once, and lists the repeated hour', function () {
    $log = new class extends AbstractLogger {
        public array $rows = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->rows[] = [(string) $message, $context];
        }
    };
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    $clear = afinaFinancePay(order: '901');
    $unclear = afinaFinancePay(order: '902');
    $columns = ['created_at', 'late_captured_at', 'late_capture_reviewed_at', 'capture_error_at', 'cancel_requested_at'];
    $seconds = ['created_ts', 'late_captured_ts', 'late_capture_reviewed_ts', 'capture_error_ts', 'cancel_requested_ts'];
    $migration = require afinaPath(AFINA_PAYMENT_TIMES_MIGRATION);
    $migration->down();
    ($this->set)($clear, array_fill_keys($columns, '2027-01-01 00:30:00'));
    ($this->set)($unclear, array_fill_keys($columns, '2026-10-25 02:30:00'));
    $this->app->instance(LoggerInterface::class, $log);
    $migration->up();
    $logged = $log->rows;
    afinaSiteZone('Pacific/Auckland');
    $migration->up();
    $of = static fn (string $uuid): array => array_map(static fn (string $c) => ($v = afinaFinancePayment($uuid)->{$c}) === null ? null : (int) $v, $seconds);

    expect($of($clear))->toBe(array_fill(0, 5, AFINA_NEW_YEAR))
        ->and($of($unclear))->toBe(array_fill(0, 5, null))
        ->and(afinaFinancePayment($clear))->toMatchObject(['day_zone' => 'Europe/Bratislava', 'day_zone_from' => EventTime::ASSUMED])
        ->and(afinaFinancePayment($unclear)->day_zone)->toBe('Europe/Bratislava')
        ->and($logged)->toHaveCount(5)
        ->and($logged[0][1])->toBe(['ids' => [(int) afinaFinancePayment($unclear)->id]])
        // Still read in the zone kept with it, the earlier of the two moments.
        ->and(array_column(($this->listed)(), 'created_at', 'id')[$unclear])->toBe('2026-10-25T00:30:00.000Z');
});
