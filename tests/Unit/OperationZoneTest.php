<?php

use Carbon\Carbon;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\OperationTimes;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

const AFINA_ZONE_MIGRATION = 'database/migrations/2027_01_18_000002_add_afina_lease_and_dispatch_seconds.php';

afterEach(fn () => afinaSiteZone(null));

function afinaZoneRequest(): OperationRequest
{
    return new OperationRequest('zone:1', OperationClass::FINANCIAL_WRITE, ['total' => 100], 'test.zone', target: 'order:1', recovery: RecoveryStrategy::QUERY);
}

/** Runs the operation once more; returns what it did: the state after it, how often it was sent and looked up. */
function afinaZoneRun(DatabaseOperationRunner $runner, array &$log): string
{
    return $runner->run(afinaZoneRequest(), function () use (&$log) {
        $log[] = 'sent';

        return ['id' => 'R-1'];
    }, function (OperationContext $op) use (&$log) {
        $log[] = Carbon::now()->getTimestamp() - $op->lastDispatchedAt->getTimestamp();

        return Recovery::inconclusive('still in flight');
    })->state->value;
}

describe('the runner', function () {
    beforeEach(function () {
        afinaBoot();
        $this->runner = new DatabaseOperationRunner(300);
        $this->log = [];
    });

    it('keeps a lease in force when the website moves east', function () {
        Carbon::setTestNow('2026-12-31T23:30:00Z');
        afinaSiteZone('Europe/Bratislava');
        $states = [];

        $this->runner->run(afinaZoneRequest(), function () use (&$states) {
            afinaSiteZone('Asia/Tokyo');
            afinaAdvance(100);
            // Another process, while the first one waits for the answer.
            $states[] = afinaZoneRun($this->runner, $this->log);

            return ['id' => 'R-1'];
        }, fn () => Recovery::inconclusive('x'));

        expect($states)->toBe(['running'])->and($this->log)->toBe([])
            ->and(DB::table('afina_operations')->first())->toMatchObject(['state' => 'succeeded', 'lease_until' => null, 'lease_until_ts' => null]);
    });

    // Row and clock are given, as a mocked Carbon::now() cannot tell the two passes of the repeated hour apart.
    it('tells how long a dispatch and a lease last across the repeated hour', function (string $zone, string $utc) {
        afinaSiteZone($zone);
        // Two minutes before the clocks go back: the lease ends at an earlier local time than it began.
        $sent = new DateTimeImmutable($utc);
        $row = (object) (['lease_token' => 't'] + array_map(static fn ($v) => $v instanceof Carbon ? $v->format('Y-m-d H:i:s') : $v,
            EventTime::columns('created_at', $sent, EventTime::EARLIER) + EventTime::columns('last_dispatched_at', $sent, EventTime::LATER)
            + EventTime::columns('lease_until', $sent->modify('+300 seconds'), EventTime::LATER)));

        expect($row->lease_until)->toBeLessThan($row->last_dispatched_at)
            ->and(OperationTimes::leaseLive($row, $sent->modify('+299 seconds')))->toBeTrue()
            ->and(OperationTimes::leaseLive($row, $sent->modify('+301 seconds')))->toBeFalse()
            ->and(OperationTimes::lastDispatchedAt($row)->getTimestamp())->toBe($sent->getTimestamp())
            ->and(OperationTimes::createdAt($row)->getTimestamp())->toBe($sent->getTimestamp())
            // Without the seconds the later moment counts for a lease and a dispatch, the earlier one for a search.
            ->and(OperationTimes::lastDispatchedAt((object) (['last_dispatched_ts' => null] + (array) $row))->getTimestamp() - $sent->getTimestamp())->toBe(3600)
            ->and(OperationTimes::createdAt((object) (['created_ts' => null] + (array) $row))->getTimestamp())->toBe($sent->getTimestamp());
    })->with([
        ['Europe/Bratislava', '2026-10-25T00:58:00Z'],
        ['America/New_York', '2026-11-01T05:58:00Z'],
        ['Pacific/Auckland', '2027-04-03T13:58:00Z'],
    ]);

    it('writes the older columns as before, so a package that compares them with the website clock sees the same', function (string $zone) {
        Carbon::setTestNow('2026-12-31T23:30:00Z');
        afinaSiteZone($zone);
        $landing = 300;
        $open = static fn (): bool => DB::table('afina_operations')->whereIn('idempotency_key', ['zone:1'])
            ->whereIn('state', [OperationState::RUNNING->value, OperationState::UNKNOWN->value])
            ->where('last_dispatched_at', '>=', Carbon::now()->subSeconds($landing))->exists();
        $seen = [];

        $this->runner->run(afinaZoneRequest(), function () use (&$seen, $open) {
            $seen = [$open(), DB::table('afina_operations')->first()];
            throw new RuntimeException('timeout');
        }, fn () => Recovery::inconclusive('x'));

        [$running, $row] = $seen;
        $now = Carbon::now()->getTimestamp();
        $unknown = $open();
        afinaAdvance($landing + 1);

        expect([$running, $unknown, $open()])->toBe([true, true, false])
            ->and(Carbon::parse($row->last_dispatched_at)->getTimestamp())->toBe($now)
            ->and(Carbon::parse($row->created_at)->getTimestamp())->toBe($now)
            ->and(Carbon::parse($row->lease_until)->getTimestamp())->toBe($now + 300)
            ->and([(int) $row->created_ts, (int) $row->last_dispatched_ts, (int) $row->lease_until_ts])->toBe([$now, $now, $now + 300]);
    })->with(['Europe/Bratislava', 'America/New_York', 'Pacific/Auckland']);

    it('sends nothing before the migration ran', function () {
        (require afinaPath(AFINA_ZONE_MIGRATION))->down();

        try {
            expect(fn () => afinaZoneRun($this->runner, $this->log))->toThrow(QueryException::class)
                ->and($this->log)->toBe([])
                ->and(DB::table('afina_operations')->count())->toBe(0);
        } finally {
            (require afinaPath(AFINA_ZONE_MIGRATION))->up();
        }
    });

    it('takes the later time when an older worker changed only the older column', function () {
        Carbon::setTestNow('2027-01-01T10:00:00Z');
        afinaSiteZone('Europe/Bratislava');
        $ts = Carbon::now()->getTimestamp();
        $row = static fn (string $local) => (object) ['lease_token' => 't', 'lease_until' => $local, 'lease_until_ts' => $ts,
            'last_dispatched_at' => $local, 'last_dispatched_ts' => $ts, 'created_at' => '2027-01-01 10:59:00', 'created_ts' => $ts - 60];

        expect(OperationTimes::leaseLive($row('2027-01-01 11:05:00'), Carbon::now()->addMinute()))->toBeTrue()
            ->and(OperationTimes::leaseLive($row('2027-01-01 10:55:00'), Carbon::now()))->toBeTrue()
            ->and(OperationTimes::leaseLive($row('2027-01-01 10:55:00'), Carbon::now()->addSecond()))->toBeFalse()
            ->and(OperationTimes::lastDispatchedAt($row('2027-01-01 11:05:00'))->getTimestamp())->toBe($ts + 300)
            ->and(OperationTimes::createdAt($row('2027-01-01 11:00:00'))->getTimestamp())->toBe($ts - 60);
    });
});

it('gives earlier rows their seconds in the present zone, lists those of the repeated hour, and changes nothing twice', function () {
    afinaBoot();
    Carbon::setTestNow('2026-12-31T23:30:00Z');
    afinaSiteZone('Europe/Bratislava');
    $logger = new class extends AbstractLogger {
        public array $rows = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->rows[] = [(string) $message, $context];
        }
    };
    Container::getInstance()->instance(LoggerInterface::class, $logger);
    $insert = static fn (string $id, string $created, ?string $sent, ?string $until) => DB::table('afina_operations')->insert(['id' => $id, 'idempotency_key' => $id,
        'class' => 'NORMAL_WRITE', 'state' => 'unknown', 'created_at' => $created, 'updated_at' => $created, 'last_dispatched_at' => $sent, 'lease_until' => $until]);
    [$plain, $twice] = ['00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002'];
    $insert($plain, '2027-01-01 00:30:00', '2027-01-01 00:31:00', '2027-01-01 00:36:00');
    $insert($twice, '2026-10-25 01:59:00', '2026-10-25 02:30:00', null);
    DB::table('afina_deliveries')->insert(['id' => $plain, 'event_id' => $plain, 'consumer_id' => 'erp', 'status' => 'parked', 'created_at' => '2027-01-01 00:30:00',
        'parked_at' => '2027-01-01 00:30:00', 'parked_until' => '2027-04-01 00:30:00']);
    DB::table('afina_jobs')->insert(['id' => $plain, 'job_type' => 'test', 'schema_version' => 1, 'payload' => '{}', 'context' => '{}', 'retry_policy' => '{}',
        'principal' => '', 'backend' => 'fallback', 'status' => 'running', 'max_attempts' => 3, 'lease_until' => '2027-01-01 00:36:00', 'created_at' => '2027-01-01 00:30:00']);
    $migration = require afinaPath(AFINA_ZONE_MIGRATION);
    $migration->down();
    // A run that stopped after its first column.
    DB::connection()->getSchemaBuilder()->table('afina_operations', fn ($t) => $t->bigInteger('created_ts')->nullable());
    $migration->up();
    $read = static fn () => DB::table('afina_operations')->orderBy('id')->get()->map(static fn (object $r) => array_map(
        static fn ($v) => $v === null ? null : gmdate('Y-m-d H:i:s', (int) $v), [$r->created_ts, $r->last_dispatched_ts, $r->lease_until_ts]))->all();
    $first = $read();
    $listed = array_map(static fn (array $r) => $r[1], $logger->rows);
    afinaSiteZone('Asia/Tokyo');
    $row = DB::table('afina_operations')->where('id', $plain)->first();
    afinaSiteZone('Europe/Bratislava');
    $migration->up();

    expect($first)->toBe([['2026-12-31 23:30:00', '2026-12-31 23:31:00', '2026-12-31 23:36:00'], ['2026-10-24 23:59:00', null, null]])
        ->and($listed)->toBe([['zone' => 'Europe/Bratislava', 'ids' => [$twice]]])
        ->and($read())->toBe($first)
        ->and(DB::table('afina_deliveries')->get(['parked_ts', 'parked_until_ts', 'lease_until_ts'])->map(static fn (object $r) => array_map(
            static fn ($v) => $v === null ? null : gmdate('Y-m-d H:i', (int) $v), array_values((array) $r)))->all())->toBe([['2026-12-31 23:30', '2027-03-31 22:30', null]])
        ->and(gmdate('Y-m-d H:i', (int) DB::table('afina_jobs')->value('lease_until_ts')))->toBe('2026-12-31 23:36')
        ->and(gmdate('Y-m-d H:i:s', (int) $row->last_dispatched_ts))->toBe('2026-12-31 23:31:00')
        // The later of the two moments of 02:30.
        ->and(OperationTimes::lastDispatchedAt(DB::table('afina_operations')->where('id', $twice)->first())->getTimestamp())
        ->toBe((new DateTimeImmutable('2026-10-25T01:30:00Z'))->getTimestamp());
});
