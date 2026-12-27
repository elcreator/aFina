<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\PrebindReceipts;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\ReceiptQuarantine;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\ReceiptTimes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const AFINA_RECEIPT_TIMES_MIGRATION = 'database/migrations/2027_01_22_000001_add_afina_finance_receipt_times.php';

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = [Permissions::VIEW];
    $this->at = static function (string $utc, string $zone): void {
        Carbon::setTestNow(Carbon::parse($utc));
        afinaSiteZone($zone);
    };
    // A capture nobody knows: quarantined while it is processed.
    $this->orphan = static function (string $event = 'evt_orphan'): int {
        $payment = afinaFinancePay();
        afinaFinanceDeliver(afinaFinanceBody($event, 'payment.captured', $payment, ['payment_ref' => null, 'payment_id' => 'pi_nobody']));

        return (int) DB::table(ReceiptTimes::TABLE)->where('provider_event_id', $event)->value('id');
    };
    $this->quarantine = fn (): ReceiptQuarantine => new ReceiptQuarantine($this->app->make(ReceiptProcessor::class));
    $this->row = static fn (): object => DB::table(ReceiptTimes::TABLE)->orderBy('id')->first();
});

afterEach(fn () => afinaSiteZone(null));

it('keeps the moments of a receipt and its zone when the website moves', function (string $from, string $to) {
    ($this->at)('2026-12-31T23:30:00.000Z', $from);
    $id = ($this->orphan)();
    afinaSiteZone($to);
    afinaAdvance(3600);
    ($this->quarantine)()->dismiss($id, 'manager:7', 'not ours');
    afinaSiteZone('Europe/Bratislava');

    $listed = ($this->quarantine)()->list(withDismissed: true)['receipts'][0];
    $admin = (new Operations($this->app, new Access(7)))->financeReceipts(['status' => 'dismissed'])['receipts'][0];

    expect(($this->row)())->toMatchObject(['day_zone' => $from, 'day_zone_from' => 'recorded'])
        ->and((int) ($this->row)()->received_ts)->toBe(1798759800)
        ->and((int) ($this->row)()->dismissed_ts)->toBe(1798763400)
        ->and([$listed['received_at'], $listed['quarantined_at'], $listed['dismissed_at'], $listed['zone'], $listed['zone_from']])
        ->toBe(['2026-12-31T23:30:00.000Z', '2026-12-31T23:30:00.000Z', '2027-01-01T00:30:00.000Z', $from, 'recorded'])
        ->and([$admin['received_at'], $admin['quarantined_at'], $admin['dismissed']['at'], $admin['zone']])
        ->toBe(['2026-12-31T23:30:00.000Z', '2026-12-31T23:30:00.000Z', '2027-01-01T00:30:00.000Z', $from]);
})->with([
    'Bratislava to Auckland' => ['Europe/Bratislava', 'Pacific/Auckland'],
    'Auckland to New York' => ['Pacific/Auckland', 'America/New_York'],
    'New York to Bratislava' => ['America/New_York', 'Europe/Bratislava'],
]);

it('keeps the second pass of the repeated hour apart when a receipt is replayed', function (string $zone, string $second, string $local) {
    ($this->at)('2026-12-06T10:00:00Z', $zone);
    ($this->orphan)();
    // Written here: a mocked clock of PHP cannot be set to each pass.
    DB::table(ReceiptTimes::TABLE)->update(ReceiptTimes::at('replayed_at', new DateTimeImmutable($second)) + ['replayed_by' => 'x']);

    expect((string) ($this->row)()->replayed_at)->toStartWith($local)
        ->and((new Operations($this->app, new Access(7)))->financeReceipts([])['receipts'][0]['replayed']['at'])->toBe($second);
})->with([
    ['Europe/Bratislava', '2026-10-25T01:15:00.000Z', '2026-10-25 02:15:00'],
    ['America/New_York', '2026-11-01T06:15:00.000Z', '2026-11-01 01:15:00'],
    ['Pacific/Auckland', '2027-04-03T14:15:00.000Z', '2027-04-04 02:15:00'],
]);

it('releases a receipt at the account binding by the moment it arrived, not by the local time', function (int $hours, string $status) {
    ($this->at)('2027-01-01T00:00:00Z', 'America/New_York');
    $payment = afinaFinancePay();
    $connection = afinaFinanceConnectionFor('test');
    DB::table('afina_connections')->where('id', $connection->id())
        ->update(['account_key' => Connection::provisionalAccountKey($connection->id()), 'account_key_bound_at' => null]);
    $body = afinaFinanceBody('evt_wait', 'payment.captured', $payment);
    $this->app->make(WebhookReceiver::class)->receive($connection->publicId(), $body,
        ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp())]);
    // By the local time of New York the receipt would look 18 hours older.
    afinaSiteZone('Pacific/Auckland');
    afinaAdvance($hours * 3600);
    $repository = $this->app->make(ConnectionRepository::class);
    $repository->bindAccountKey($repository->get($connection->id()), 'acct_demo');

    expect(($this->row)()->status)->toBe($status)
        ->and([($this->row)()->quarantined_at === null, ($this->row)()->quarantined_ts === null])->toBe(array_fill(0, 2, $status === 'received'));
})->with(['an hour before seven days' => [7 * 24 - 1, 'received'], 'an hour after' => [7 * 24 + 1, 'quarantined']]);

it('counts a receipt of the same second as the cutoff as too old, once', function () {
    ($this->at)('2027-01-01T10:00:00.200Z', 'Europe/Bratislava');
    ($this->orphan)();
    $found = static fn (string $cutoff): array => array_map(static fn (bool $before): int => ReceiptTimes::arrived(DB::table(ReceiptTimes::TABLE), new DateTimeImmutable($cutoff), $before)->count(),
        ['before' => true, 'after' => false]);

    expect($found('2027-01-01T10:00:00.300Z'))->toBe(['before' => 1, 'after' => 0])
        ->and($found('2027-01-01T10:00:00.000Z'))->toBe(['before' => 0, 'after' => 1]);
});

it('times out a receipt awaiting its binding by the moment it arrived, not by the local time', function (int $hours, int $moved) {
    ($this->at)('2027-01-01T00:00:00Z', 'America/New_York');
    ($this->orphan)();
    DB::table(ReceiptTimes::TABLE)->update(['status' => 'quarantined', 'last_error_code' => PrebindReceipts::AWAITING]);
    // By the local time of New York the receipt would look 18 hours older.
    afinaSiteZone('Pacific/Auckland');
    afinaAdvance($hours * 3600);

    expect(PrebindReceipts::expire(7))->toBe($moved);
})->with(['an hour before seven days' => [7 * 24 - 1, 0], 'an hour after' => [7 * 24 + 1, 1]]);

it('writes and reads as before until the migration ran', function () {
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    Schema::table(ReceiptTimes::TABLE, static fn (Blueprint $t) => $t->dropColumn(['received_ts', 'quarantined_ts', 'replayed_ts',
        'dismissed_ts', 'day_zone', 'day_zone_from']));
    $id = ($this->orphan)();
    ($this->quarantine)()->dismiss($id, 'manager:7', 'not ours');
    $listed = ($this->quarantine)()->list(withDismissed: true)['receipts'][0];

    expect([$listed['received_at'], $listed['dismissed_at'], $listed['zone']])->toBe(['2026-12-06T10:00:00.000Z', '2026-12-06T10:00:00.000Z', null]);
});

it('fills the seconds and the assumed zone of older receipts once, and leaves the repeated hour empty', function () {
    ($this->at)('2026-12-06T10:00:00Z', 'Europe/Bratislava');
    ($this->orphan)('evt_a');
    ($this->orphan)('evt_b');
    $rows = DB::table(ReceiptTimes::TABLE)->orderBy('id')->pluck('id')->all();
    $old = ['received_ts' => null, 'quarantined_ts' => null, 'day_zone' => null, 'day_zone_from' => null];
    DB::table(ReceiptTimes::TABLE)->where('id', $rows[0])->update($old + ['received_at' => '2027-01-01 00:30:00', 'quarantined_at' => '2027-01-01 00:30:00']);
    DB::table(ReceiptTimes::TABLE)->where('id', $rows[1])->update($old + ['received_at' => '2026-10-25 02:30:00', 'quarantined_at' => '2026-10-25 02:30:00']);
    $migration = require afinaPath(AFINA_RECEIPT_TIMES_MIGRATION);
    $migration->up();
    afinaSiteZone('Pacific/Auckland');
    $migration->up();
    [$clear, $unclear] = DB::table(ReceiptTimes::TABLE)->orderBy('id')->get()->all();

    expect([(int) $clear->received_ts, (int) $clear->quarantined_ts, $clear->day_zone, $clear->day_zone_from])
        ->toBe([1798759800, 1798759800, 'Europe/Bratislava', EventTime::ASSUMED])
        ->and([$unclear->received_ts, $unclear->quarantined_ts, $unclear->day_zone])->toBe([null, null, 'Europe/Bratislava']);
});

it('keeps the text of UTC times when they become DATETIME', function () {
    $connection = afinaFinanceConnectionFor('test');
    $types = static fn (): array => [Schema::getColumnType('afina_connections', 'throttled_until'), Schema::getColumnType('afina_facts', 'occurred_at')];
    $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    $migration = require afinaPath('database/migrations/2027_01_22_000002_change_afina_utc_timestamps_to_datetime.php');
    // As an install before this version.
    $migration->down();

    if ($mysql) {
        expect($types())->toBe(['timestamp', 'timestamp']);
    }

    // A time the clocks of no zone skip.
    DB::table('afina_connections')->where('id', $connection->id())->update(['throttled_until' => '2027-01-15 12:30:00.000']);
    $migration->up();
    $migration->up();

    expect((string) DB::table('afina_connections')->where('id', $connection->id())->value('throttled_until'))->toStartWith('2027-01-15 12:30:00');

    if ($mysql) {
        expect($types())->toBe(['datetime', 'datetime']);
    }
});
