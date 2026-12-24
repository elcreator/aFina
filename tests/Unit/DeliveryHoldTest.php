<?php

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\BatchRecordSubscriberInterface;
use Elcreator\aFina\Delivery\CurrentDelivery;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Delivery\DeliveryLane;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\RowLocks;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A subscriber driven by a closure that gets the event and the 1-based call number. */
final class AfinaHoldSubscriber implements EventSubscriberInterface
{
    public int $calls = 0;

    public function __construct(private Closure $handler)
    {
    }

    public function id(): string
    {
        return 'erp';
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        return ($this->handler)($event, ++$this->calls);
    }
}

/** The same in batches: the closure gets the records of one call and its 1-based number. */
final class AfinaHoldBatchSubscriber implements BatchRecordSubscriberInterface
{
    /** @var list<int> the records of each call */
    public array $sizes = [];

    public function __construct(private Closure $handler)
    {
    }

    public function id(): string
    {
        return 'erp';
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        throw new LogicException('Batched.');
    }

    public function handleRecord(EventRecord $record): DeliveryOutcome
    {
        throw new LogicException('Batched.');
    }

    public function maxBatchSize(): int
    {
        return 10;
    }

    public function handleBatch(array $records): array
    {
        $this->sizes[] = count($records);

        return ($this->handler)($records, count($this->sizes));
    }
}

const AFINA_HOLD_REVIEW = ['source' => 'package', 'entity_type' => 'review', 'entity_id' => 'rv-1'];

function afinaHoldRow(string $eventId): object
{
    return DB::table('afina_deliveries')->where('consumer_id', 'erp')->where('event_id', $eventId)->first();
}

/** Parks on the review for ten minutes from the fixed start of each test. */
function afinaHoldPark(): DeliveryOutcome
{
    return DeliveryOutcome::park('AWAITING_REVIEW', 'A person has to decide.', AFINA_HOLD_REVIEW, Carbon::parse('2026-12-06 10:10:00'));
}

function afinaHoldEvent(string $entityId, string $entityType = 'refund', string $source = 'shop'): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => 'RefundCreated',
        'schema_version' => 1,
        'source' => $source,
        'source_entity_type' => $entityType,
        'source_entity_id' => $entityId,
        'occurred_at' => '2026-12-06T09:00:00.000Z',
        'recorded_at' => '2026-12-06T09:00:00.000Z',
        'correlation_id' => IntegrationEvent::newId(),
        'payload' => ['id' => $entityId],
    ]);
}

/**
 * Every claim of these deliveries fails as if another worker got there first, while candidate reads still return
 * them; on any database, without a second session. Returns what ends it.
 *
 * @param list<string> $eventIds
 */
function afinaHoldTaken(array $eventIds): Closure
{
    $ids = DB::table('afina_deliveries')->whereIn('event_id', $eventIds)->pluck('id')->all();
    $on = true;
    DB::listen(function ($query) use (&$on, $ids) {
        // Changed between the claim's locked read of the row and its guarded update.
        if ($on && str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'afina_deliveries')
            && in_array($query->bindings[0] ?? null, $ids, true)) {
            DB::table('afina_deliveries')->where('id', $query->bindings[0])->increment('attempts');
        }
    });

    return function () use (&$on) {
        $on = false;
    };
}

beforeEach(function () {
    $this->setup = function (?string $path = null): void {
        $path === null ? afinaBoot() : afinaBoot($path);
        Carbon::setTestNow('2026-12-06 10:00:00');
        $this->subscriptions = new SubscriptionRegistry();
        $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
        $this->pauses = new ConsumerPauses(2, 300, 300);
        $this->parking = new Parking();
        $this->worker = new DeliveryWorker($this->subscriptions, new EventStore(), new Backoff(3, 30, 3600), new Heartbeat(), 60, 10,
            pauses: $this->pauses, parking: $this->parking);
    };
    ($this->setup)();
    $this->subscribe = function (Closure $handler): AfinaHoldSubscriber {
        $this->subscriptions->register($subscriber = new AfinaHoldSubscriber($handler));

        return $subscriber;
    };
    $this->publish = fn (string $entityId = 'r-1') => $this->publisher->publish(afinaHoldEvent($entityId))->record->event->event_id;
});

afterEach(function () {
    Carbon::setTestNow();
});

it('refuses to hold or wake a held delivery outside a transaction', function () {
    ($this->subscribe)(fn () => afinaHoldPark());
    $eventId = ($this->publish)();
    $record = (new DeliveryQueries())->find('erp', $eventId);

    expect(fn () => $this->parking->hold('erp', $eventId))->toThrow(LogicException::class, 'transaction')
        ->and(fn () => $this->parking->wakeHeld($record))->toThrow(LogicException::class, 'transaction');
});

it('returns null for a delivery the consumer does not have', function () {
    ($this->subscribe)(fn () => afinaHoldPark());
    $eventId = ($this->publish)();

    expect(DB::transaction(fn () => $this->parking->hold('erp', IntegrationEvent::newId())))->toBeNull()
        ->and(DB::transaction(fn () => $this->parking->hold('other', $eventId)))->toBeNull();
});

it('holds a parked delivery with its current state, and runs it once after the holder woke it', function () {
    $decided = false;
    $subscriber = ($this->subscribe)(function () use (&$decided) {
        return $decided ? DeliveryOutcome::succeeded() : afinaHoldPark();
    });
    $eventId = ($this->publish)();
    $this->worker->run();
    $before = afinaHoldRow($eventId);

    $held = DB::transaction(function () use ($eventId, &$decided) {
        $held = $this->parking->hold('erp', $eventId);
        $decided = true;
        expect($this->parking->wakeHeld($held))->toBeTrue();

        return $held;
    });

    expect($held)->toBeInstanceOf(DeliveryRecord::class)
        ->and([$held->id, $held->status, $held->eventType, $held->entityId, $held->park?->code])->toBe([$before->id, DeliveryStatus::PARKED, 'RefundCreated', 'r-1', 'AWAITING_REVIEW'])
        ->and(Carbon::parse($before->next_at)->greaterThan(Carbon::now()))->toBeTrue()
        ->and(Carbon::parse(afinaHoldRow($eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue()
        // Nothing but the held row: no wake signal, so no lock another waker could hold.
        ->and(DB::table('afina_wake_signals')->count())->toBe(0);

    $this->worker->run();

    expect(afinaHoldRow($eventId)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($subscriber->calls)->toBe(2)
        ->and(DB::transaction(fn () => $this->parking->wakeHeld($this->parking->hold('erp', $eventId))))->toBeFalse();
});

it('returns the same record from hold() as from find()', function () {
    ($this->subscribe)(fn () => afinaHoldPark());
    $eventId = ($this->publish)();
    $this->worker->run();

    expect(DB::transaction(fn () => $this->parking->hold('erp', $eventId)))->toEqual((new DeliveryQueries())->find('erp', $eventId));
});

it('runs a parked delivery woken before its deadline also after it, once', function (string $how) {
    $subscriber = ($this->subscribe)(fn () => afinaHoldPark());
    $eventId = ($this->publish)();
    $this->worker->run();
    Carbon::setTestNow('2026-12-06 10:00:30');
    $how === 'holder'
        ? DB::transaction(fn () => $this->parking->wakeHeld($this->parking->hold('erp', $eventId)))
        : $this->parking->wake(AFINA_HOLD_REVIEW);
    Carbon::setTestNow('2026-12-06 12:00:00');

    $this->worker->run();
    $this->worker->run();

    expect($subscriber->calls)->toBe(2)
        ->and(afinaHoldRow($eventId))->toMatchObject(['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED']);
})->with(['holder', 'wake']);

it('runs once more when a run that began before the deadline was woken and parks after it', function (string $how) {
    $subscriber = ($this->subscribe)(fn () => afinaHoldPark());
    $eventId = ($this->publish)();

    // The signal and the event reach a first park, which has no wake row yet; the others a delivery that was parked before.
    if (!in_array($how, ['signal', 'event'], true)) {
        $this->worker->run();
        Carbon::setTestNow('2026-12-06 10:09:00');
    }

    $lease = $this->worker->claimNext();
    match ($how) {
        'holder' => DB::transaction(fn () => $this->parking->wakeHeld($this->parking->hold('erp', $eventId))),
        'mark', 'signal' => $this->parking->wake(AFINA_HOLD_REVIEW),
        'event' => $this->publisher->publish(afinaHoldEvent('rv-1', 'review', 'package')),
        // Marks the running delivery and leaves no signal.
        'mark only' => (new DeliveryOperations())->wakeParked('erp'),
        // Between the check for signals and events and the statement that buries it.
        'late mark' => DB::listen(function ($query) {
            if (str_contains($query->sql, 'afina_wake_signals') && str_starts_with($query->sql, 'select')) {
                Parking::markPending(DB::connection(), DB::table('afina_deliveries')->where('status', DeliveryStatus::RUNNING)->pluck('id')->all(), Carbon::now());
            }
        }),
        'none' => null,
    };
    // Only the first delivery is under test, not the one of the event.
    DB::table('afina_deliveries')->where('event_id', '!=', $eventId)->update(['status' => DeliveryStatus::SUCCEEDED]);
    Carbon::setTestNow('2026-12-06 10:11:00');
    $status = $this->worker->complete($lease, afinaHoldPark());

    if ($how === 'none') {
        expect($status)->toBe(DeliveryStatus::DEAD);

        return;
    }

    $row = afinaHoldRow($eventId);
    $calls = $subscriber->calls;
    expect($status)->toBe(DeliveryStatus::PARKED)
        ->and($row)->toMatchObject(['status' => DeliveryStatus::PARKED, 'error_code' => 'AWAITING_REVIEW', 'completed_at' => null, 'wake_pending_at' => null, 'wake_held_at' => null])
        ->and(Carbon::parse($row->next_at)->lessThanOrEqualTo(Carbon::now()))->toBeTrue()
        ->and(Carbon::parse($row->parked_until)->equalTo('2026-12-06 10:10:00'))->toBeTrue();

    $this->worker->run();
    $this->worker->run();

    expect($subscriber->calls)->toBe($calls + 1)
        ->and(afinaHoldRow($eventId))->toMatchObject(['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED']);
})->with(['holder', 'mark', 'mark only', 'late mark', 'signal', 'event', 'none']);

it('runs once more when the wait for publishers gives up at the deadline, as a wake may have been missed', function () {
    ($this->subscribe)(fn () => afinaHoldPark());
    ($this->publish)();
    $lease = $this->worker->claimNext();
    $thrown = false;
    DB::listen(function ($query) use (&$thrown) {
        if (!$thrown && str_starts_with($query->sql, 'select') && in_array(Parking::SIGNALS, $query->bindings, true)) {
            $thrown = true;
            throw new Illuminate\Database\QueryException('default', $query->sql, [], new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        }
    });
    Carbon::setTestNow('2026-12-06 10:11:00');

    expect($this->worker->complete($lease, afinaHoldPark()))->toBe(DeliveryStatus::PARKED)
        ->and($thrown)->toBeTrue()
        ->and($this->worker->complete($this->worker->claimNext(), afinaHoldPark()))->toBe(DeliveryStatus::DEAD);
});

it('runs once more when its holder wakes it during the last check, which any other wake does not earn', function (bool $holder) {
    $subscriber = ($this->subscribe)(fn () => afinaHoldPark());
    $eventId = ($this->publish)();
    $this->worker->run();
    Carbon::setTestNow('2026-12-06 10:10:00');
    $lease = $this->worker->claimNext();
    $holder
        ? DB::transaction(fn () => $this->parking->wakeHeld($this->parking->hold('erp', $eventId)))
        : $this->parking->wake(AFINA_HOLD_REVIEW);

    expect($this->worker->complete($lease, afinaHoldPark()))->toBe($holder ? DeliveryStatus::PARKED : DeliveryStatus::DEAD);

    $this->worker->run();
    $this->worker->run();

    expect($subscriber->calls)->toBe($holder ? 2 : 1)
        ->and(afinaHoldRow($eventId))->toMatchObject(['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED']);
})->with(['the holder' => [true], 'another wake' => [false]]);

it('does not run for ever when each run holds and wakes its own delivery', function () {
    $subscriber = ($this->subscribe)(function (IntegrationEvent $event) {
        DB::transaction(fn () => $this->parking->wakeHeld($this->parking->hold('erp', $event->event_id)));

        return afinaHoldPark();
    });
    $eventId = ($this->publish)();
    $this->worker->run();
    expect(Carbon::parse(afinaHoldRow($eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
    Carbon::setTestNow('2026-12-06 10:10:00');

    $this->worker->run();
    $this->worker->run();

    expect($subscriber->calls)->toBe(2)
        ->and(afinaHoldRow($eventId)->status)->toBe(DeliveryStatus::DEAD);
});

it('does not run for ever when a batch holds and wakes its own deliveries', function (string $whom) {
    $this->subscriptions->register($subscriber = new AfinaHoldBatchSubscriber(function (array $records) use ($whom) {
        $ids = array_map(static fn (EventRecord $record) => $record->event->event_id, $records);
        // Each delivery wakes itself, or the other one of the same call.
        foreach ($whom === 'itself' ? $ids : array_reverse($ids) as $id) {
            DB::transaction(fn () => $this->parking->wakeHeld($this->parking->hold('erp', $id)));
        }

        return array_combine($ids, array_map(static fn () => afinaHoldPark(), $ids));
    }));
    $events = [($this->publish)('r-1'), ($this->publish)('r-2')];
    $this->worker->run();
    Carbon::setTestNow('2026-12-06 10:10:00');

    $this->worker->run();
    $this->worker->run();

    expect($subscriber->sizes)->toBe([2, 2]);
    foreach ($events as $eventId) {
        expect(afinaHoldRow($eventId))->toMatchObject(['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED']);
    }
})->with(['itself', 'each other']);

it('counts a delivery as woken by its holder again once the batch call is over', function (bool $throws) {
    ($this->subscribe)(fn () => afinaHoldPark());
    $eventId = ($this->publish)();
    $lease = $this->worker->claimNext();
    $wake = fn () => DB::transaction(fn () => $this->parking->wakeHeld($this->parking->hold('erp', $eventId)));

    // A batch of other deliveries is a holder like any other.
    CurrentDelivery::duringBatch(['other'], $wake);
    expect(afinaHoldRow($eventId)->wake_held_at)->not->toBeNull();
    DB::table('afina_deliveries')->where('id', $lease->deliveryId)->update(['wake_held_at' => null]);

    try {
        CurrentDelivery::duringBatch([$lease->deliveryId], function () use ($wake, $throws) {
            $wake();
            $throws && throw new RuntimeException('The call failed.');
        });
    } catch (RuntimeException) {
    }
    expect(afinaHoldRow($eventId)->wake_held_at)->toBeNull();

    $wake();
    expect(afinaHoldRow($eventId)->wake_held_at)->not->toBeNull();
})->with(['returns' => [false], 'throws' => [true]]);

it('keeps the worker from claiming or expiring a held delivery', function () {
    $path = AFINA_TEST_ROOT . '/hold-peer.sqlite';
    file_put_contents($path, '');
    ($this->setup)($path);
    $subscriber = ($this->subscribe)(fn () => afinaHoldPark());
    $eventId = ($this->publish)();
    $this->worker->run();
    Carbon::setTestNow('2026-12-06 10:10:00');
    $peer = DB::connection('peer');
    $peerParking = new Parking(connection: 'peer');

    // Due at its deadline, and held: not claimed.
    $peer->beginTransaction();
    try {
        expect($peerParking->hold('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED)
            ->and($this->worker->claimNext())->toBeNull();
    } finally {
        $peer->rollBack();
    }

    // In its last check, and held: the outcome that would expire it waits for the holder.
    $lease = $this->worker->claimNext();
    $waited = false;
    $peer->beginTransaction();
    try {
        $held = $peerParking->hold('erp', $eventId);

        try {
            $this->worker->complete($lease, afinaHoldPark());
        } catch (Throwable $e) {
            $waited = afinaIsLockTimeout($e);
        }

        $peerParking->wakeHeld($held);
        $peer->commit();
    } finally {
        $peer->transactionLevel() > 0 && $peer->rollBack();
        DB::disconnect('peer');
    }

    expect($held->status)->toBe(DeliveryStatus::RUNNING)
        ->and($waited)->toBeTrue()
        ->and($this->worker->complete($lease, afinaHoldPark()))->toBe(DeliveryStatus::PARKED)
        ->and($subscriber->calls)->toBe(1);
});

it('goes on with other deliveries at once while one is held', function () {
    ($this->setup)(AFINA_TEST_ROOT . '/hold-peer.sqlite'); // on a server database the path only adds the `peer` session
    ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    // An earlier settled event of the other aggregate: its claim locks that delivery too.
    ($this->publish)('r-2');
    $this->worker->run();
    $held = ($this->publish)('r-1');
    $other = ($this->publish)('r-2');
    // Longer than the test may take: only a skipped row lets the pass end in time.
    DB::connection()->statement(DB::connection()->getDriverName() === 'pgsql' ? "set lock_timeout = '10s'" : 'set session innodb_lock_wait_timeout = 10');
    $peer = DB::connection('peer');
    $peer->beginTransaction();
    $started = microtime(true);

    try {
        (new Parking(connection: 'peer'))->hold('erp', $held);
        $this->worker->run();
        $seconds = microtime(true) - $started;
        $status = [afinaHoldRow($held)->status, afinaHoldRow($other)->status];
    } finally {
        $peer->rollBack();
        DB::disconnect('peer');
        DB::connection()->statement(afinaLockTimeoutSql(DB::connection()->getDriverName()));
    }

    $this->worker->run();

    expect($status)->toBe([DeliveryStatus::QUEUED, DeliveryStatus::SUCCEEDED])
        ->and($seconds)->toBeLessThan(8.0)
        ->and(afinaHoldRow($held)->status)->toBe(DeliveryStatus::SUCCEEDED);
})->skip(afinaServerConnection() === null, 'SQLite has no row locks');

it('goes past more held deliveries than a batch and the run limit', function (bool $probe) {
    ($this->setup)(AFINA_TEST_ROOT . '/hold-peer.sqlite');
    ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $held = array_map(fn (int $i) => ($this->publish)("r-{$i}"), range(1, 11)); // the worker reads 10 at a time
    $free = ($this->publish)('r-12');

    if ($probe) {
        DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp', 'paused_at' => Carbon::now(), 'probe_at' => Carbon::now(), 'waits' => 2,
            'reason' => 'inactive', 'updated_at' => Carbon::now()]);
    }

    $peer = DB::connection('peer');
    $peer->beginTransaction();

    try {
        foreach ($held as $eventId) {
            (new Parking(connection: 'peer'))->hold('erp', $eventId);
        }

        $this->worker->run(1);
        $status = [afinaHoldRow($held[0])->status, afinaHoldRow($free)->status];
    } finally {
        $peer->rollBack();
        DB::disconnect('peer');
    }

    expect($status)->toBe([DeliveryStatus::QUEUED, DeliveryStatus::SUCCEEDED]);
})->with(['pass' => [false], 'probe' => [true]])->skip(afinaServerConnection() === null, 'SQLite has no row locks');

it('claims or probes the next due delivery when the first one is taken', function (bool $probe) {
    $subscriber = ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $first = ($this->publish)('r-1');
    $second = ($this->publish)('r-2');

    if ($probe) {
        DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp', 'paused_at' => Carbon::now(), 'probe_at' => Carbon::now(), 'waits' => 2,
            'reason' => 'inactive', 'updated_at' => Carbon::now()]);
    }

    $taken = false;
    DB::listen(function ($query) use (&$taken, $first) {
        // After the candidates are read, before the first is claimed.
        if (!$taken && str_contains($query->sql, 'stream_seq') && str_contains(strtolower($query->sql), 'not exists')) {
            $taken = true;
            DB::table('afina_deliveries')->where('event_id', $first)->update(['next_at' => Carbon::now()->addHour()]);
        }
    });

    if ($probe) {
        // The run's limit does not count the one that was taken.
        $this->worker->run(1);
        expect($taken)->toBeTrue()
            ->and($subscriber->calls)->toBe(1)
            ->and(afinaHoldRow($second)->status)->toBe(DeliveryStatus::SUCCEEDED);

        return;
    }

    expect($this->worker->claimNext()?->eventId)->toBe($second);
})->with(['claim' => [false], 'probe' => [true]]);

it('claims past a whole batch of deliveries it cannot claim', function () {
    ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $taken = array_map(fn (int $i) => ($this->publish)("r-{$i}"), range(1, 11)); // the worker reads 10 at a time
    $free = ($this->publish)('r-12');
    afinaHoldTaken($taken);

    expect($this->worker->claimNext()?->eventId)->toBe($free)
        ->and($this->worker->claimNext())->toBeNull();
});

it('runs the deliveries behind a whole batch it cannot claim', function (int $limit) {
    $subscriber = ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $taken = array_map(fn (int $i) => ($this->publish)("r-{$i}"), range(1, 21)); // the worker reads 10 at a time
    $free = [($this->publish)('r-22'), ($this->publish)('r-23')];
    afinaHoldTaken($taken);

    $report = $this->worker->run($limit);

    // Only claimed deliveries count for the limit, and none is tried twice.
    expect($report->claimed)->toBe(min($limit, 2))
        ->and($subscriber->calls)->toBe(min($limit, 2))
        ->and(afinaHoldRow($free[0])->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaHoldRow($taken[0])->status)->toBe(DeliveryStatus::QUEUED)
        ->and((int) afinaHoldRow($taken[0])->attempts)->toBe(1);
})->with([1, 5, 100]);

it('runs the history deliveries behind a whole batch it cannot claim', function () {
    ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $taken = array_map(fn (int $i) => ($this->publish)("r-{$i}"), range(1, 3)); // history goes one at a time here
    $free = ($this->publish)('r-4');
    DB::table('afina_deliveries')->update(['lane' => DeliveryLane::HISTORY]);
    afinaHoldTaken($taken);

    $this->worker->run(2);

    expect(afinaHoldRow($free)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaHoldRow($taken[0])->status)->toBe(DeliveryStatus::QUEUED);
});

it('serves the history lane when a full round of live deliveries cannot be claimed', function (int $live, int $limit) {
    $subscriber = ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $taken = array_map(fn (int $i) => ($this->publish)("r-{$i}"), range(1, $live)); // the worker reads 10 at a time
    $history = ($this->publish)('h-1');
    DB::table('afina_deliveries')->where('event_id', $history)->update(['lane' => DeliveryLane::HISTORY]);
    afinaHoldTaken($taken);

    $report = $this->worker->run($limit);

    expect($report->claimed)->toBe(1)
        ->and($subscriber->calls)->toBe(1)
        ->and(afinaHoldRow($history)->status)->toBe(DeliveryStatus::SUCCEEDED);
})->with(['one full round' => [10, 100], 'two full rounds' => [20, 100], 'a round as small as the limit' => [1, 1]]);

it('claims a history delivery when no live one can be claimed', function () {
    ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $live = ($this->publish)('r-1');
    $history = ($this->publish)('r-2');
    DB::table('afina_deliveries')->where('event_id', $history)->update(['lane' => DeliveryLane::HISTORY]);
    afinaHoldTaken([$live]);

    $lease = $this->worker->claimNext();

    expect($lease?->eventId)->toBe($history)->and($lease->lane)->toBe(DeliveryLane::HISTORY);
});

it('keeps the probe due when no delivery could be claimed for it', function () {
    $subscriber = ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $eventId = ($this->publish)('r-1');
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp', 'paused_at' => Carbon::now(), 'probe_at' => Carbon::now(), 'waits' => 2,
        'reason' => 'inactive', 'updated_at' => Carbon::now()]);
    $release = afinaHoldTaken([$eventId]);

    $this->worker->run();

    expect($subscriber->calls)->toBe(0)
        ->and($this->pauses->paused(['erp'])['erp']->lessThanOrEqualTo(Carbon::now()))->toBeTrue();

    $release();
    $this->worker->run();

    expect($subscriber->calls)->toBe(1)->and(afinaHoldRow($eventId)->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('probes a delivery behind a whole page it cannot claim, whatever the run limit', function (int $limit) {
    $subscriber = ($this->subscribe)(fn () => DeliveryOutcome::retry('still failing'));
    $taken = array_map(fn (int $i) => ($this->publish)("r-{$i}"), range(1, 6)); // a probe reads 5 at a time
    $free = ($this->publish)('r-7');
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp', 'paused_at' => Carbon::now(), 'probe_at' => Carbon::now(), 'waits' => 2,
        'reason' => 'inactive', 'updated_at' => Carbon::now()]);
    afinaHoldTaken($taken);

    $this->worker->run($limit);

    expect($subscriber->calls)->toBe(1)->and(afinaHoldRow($free)->status)->toBe(DeliveryStatus::RETRY);
})->with([1, 6, 100]);

it('stops looking for a probe delivery when the run has to stop, and keeps the probe due', function () {
    $subscriber = ($this->subscribe)(fn () => DeliveryOutcome::succeeded());
    $taken = [($this->publish)('r-1'), ($this->publish)('r-2')];
    ($this->publish)('r-3');
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp', 'paused_at' => Carbon::now(), 'probe_at' => Carbon::now(), 'waits' => 2,
        'reason' => 'inactive', 'updated_at' => Carbon::now()]);
    afinaHoldTaken($taken);
    $asked = 0;

    $this->worker->run(100, function () use (&$asked) {
        return ++$asked >= 1;
    });

    expect($subscriber->calls)->toBe(0)
        ->and((int) afinaHoldRow($taken[1])->attempts)->toBe(0)
        ->and($this->pauses->paused(['erp'])['erp']->lessThanOrEqualTo(Carbon::now()))->toBeTrue();
});

it('gives back only the probe slot it took', function () {
    $taken = Carbon::now();
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp', 'paused_at' => $taken, 'probe_at' => $taken, 'waits' => 2,
        'reason' => 'inactive', 'updated_at' => $taken]);
    expect($this->pauses->takeProbe('erp', $taken))->toBeTrue();
    // A pause set after the take moves the probe further out.
    $later = $taken->copy()->addSeconds($this->pauses->probeSeconds() + 60);
    DB::table('afina_consumer_pauses')->update(['probe_at' => $later]);

    $this->pauses->releaseProbe('erp', $taken);

    expect($this->pauses->paused(['erp'])['erp']->equalTo($later))->toBeTrue();
});

it('skips held rows only where the server can', function (string $driver, bool $maria, string $version, string|bool $lock) {
    $fake = new class (new PDO('sqlite::memory:'), $driver, $maria, $version) extends Illuminate\Database\SQLiteConnection {
        public function __construct(PDO $pdo, private string $driver, private bool $maria, private string $version)
        {
            parent::__construct($pdo);
        }

        public function getDriverName()
        {
            return $this->driver;
        }

        public function isMaria(): bool
        {
            return $this->maria;
        }

        public function getServerVersion(): string
        {
            return $this->version;
        }
    };

    expect(RowLocks::skippingHeld($fake))->toBe($lock);
})->with([
    ['sqlite', false, '3.45.0', true],
    ['pgsql', false, '16.3', 'for update skip locked'],
    ['pgsql', false, '9.4', true],
    ['mysql', false, '8.4.2', 'for update skip locked'],
    ['mysql', false, '5.7.44', true],
    ['mysql', true, '10.5.9', true],
    ['mysql', true, '10.11.6', 'for update skip locked'],
    ['mariadb', true, '11.4.2', 'for update skip locked'],
    ['mariadb', true, '10.5.9', true],
]);

it('adds the wake_held_at column idempotently and keeps it on the way down', function () {
    $migration = require afinaPath('database/migrations/2027_01_13_000013_add_afina_delivery_wake_held.php');

    $migration->up();
    $migration->down();

    expect(Schema::hasColumn('afina_deliveries', 'wake_held_at'))->toBeTrue();
});
