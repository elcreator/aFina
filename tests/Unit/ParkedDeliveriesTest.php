<?php

use Carbon\Carbon;
use Elcreator\aFina\Console\DeliveriesCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\BatchRecordSubscriberInterface;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Delivery\DeliveryAnswer;
use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A subscriber driven by a closure that gets the event and the 1-based call number. */
final class AfinaParkSubscriber implements EventSubscriberInterface
{
    /** @var list<string> event ids in call order */
    public array $seen = [];

    public function __construct(private string $id, private Closure $handler)
    {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $this->seen[] = $event->event_id;

        return ($this->handler)($event, count($this->seen));
    }
}

/** A batch subscriber that parks every record. */
final class AfinaParkBatchSubscriber implements BatchRecordSubscriberInterface
{
    public int $batches = 0;

    public function id(): string
    {
        return 'erp-batch';
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        return self::outcome();
    }

    public function handleRecord(EventRecord $record): DeliveryOutcome
    {
        return self::outcome();
    }

    public function maxBatchSize(): int
    {
        return 10;
    }

    public function handleBatch(array $records): array
    {
        $this->batches++;
        $out = [];

        foreach ($records as $record) {
            $out[$record->event->event_id] = self::outcome();
        }

        return $out;
    }

    private static function outcome(): DeliveryOutcome
    {
        return DeliveryOutcome::park('AWAITING_PAYMENT_RECORD', 'The shop has not recorded the payment yet.', ['source' => 'shop', 'entity_type' => 'payment', 'entity_id' => 'p-1']);
    }
}

function afinaParkEvent(string $entityId = '1001', string $entityType = 'order', string $type = 'OrderCreated'): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => $type,
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => $entityType,
        'source_entity_id' => $entityId,
        'occurred_at' => '2026-12-06T10:00:00.000Z',
        'recorded_at' => '2026-12-06T10:00:00.000Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => [],
    ]);
}

function afinaParkRow(string $consumerId, string $eventId): object
{
    return DB::table('afina_deliveries')->where('consumer_id', $consumerId)->where('event_id', $eventId)->first();
}

/** @return array{source: string, entity_type: string, entity_id: string} */
function afinaParkSubject(string $id = 'p-1', string $type = 'payment'): array
{
    return ['source' => 'shop', 'entity_type' => $type, 'entity_id' => $id];
}

function afinaParkOutcome(array|string $wakeOn = [], ?DateTimeInterface $until = null): DeliveryOutcome
{
    return DeliveryOutcome::park('AWAITING_PAYMENT_RECORD', 'The shop has not recorded the payment yet.', is_array($wakeOn) ? $wakeOn : afinaParkSubject($wakeOn), $until);
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->subscriptions = new SubscriptionRegistry();
    $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
    $this->pauses = new ConsumerPauses(2, 300, 300);
    $this->parking = new Parking(90, 21600);
    // Three attempts and a wait limit of one wait: anything that cost attempts or counted as a wait would show at once.
    $this->worker = fn (?Parking $parking = null) => new DeliveryWorker(
        $this->subscriptions,
        new EventStore(),
        new Backoff(3, 30, 3600, static fn (int $min, int $max) => $max),
        new Heartbeat(),
        60,
        10,
        null,
        null,
        null,
        $this->pauses,
        null,
        1,
        3600,
        $parking ?? $this->parking,
    );
    $this->subscribe = function (string $id, Closure $handler): AfinaParkSubscriber {
        $subscriber = new AfinaParkSubscriber($id, $handler);
        $this->subscriptions->register($subscriber);

        return $subscriber;
    };
    $this->publish = fn (string $entityId = '1001', string $entityType = 'order') => $this->publisher->publish(afinaParkEvent($entityId, $entityType))->record->event->event_id;
    $this->ops = new DeliveryOperations();
});

afterEach(fn () => afinaSiteZone(null));

// ---------------------------------------------------------------- the outcome

it('builds a park outcome from one subject or a list, and refuses a bad code, reason or subject', function () {
    $until = new DateTime('2027-01-01 00:00:00');
    $one = afinaParkOutcome('p-1', $until);
    $two = DeliveryOutcome::park('AWAITING_INVOICE', ' no invoice yet ', [afinaParkSubject('p-1'), ['source' => 'shop', 'entity_type' => 'order', 'entity_id' => 42], afinaParkSubject('p-1')]);

    expect($one)->toMatchObject(['kind' => DeliveryOutcome::PARKED, 'code' => 'AWAITING_PAYMENT_RECORD', 'waits' => false])
        ->and($one->until?->format('Y-m-d'))->toBe('2027-01-01')
        ->and(array_map(static fn (Subject $s) => $s->key(), $one->wakeOn))->toBe(['shop/payment/p-1'])
        ->and(array_map(static fn (Subject $s) => $s->key(), $two->wakeOn))->toBe(['shop/payment/p-1', 'shop/order/42'])
        ->and($two->error)->toBe('no invoice yet')
        ->and(DeliveryOutcome::park('AWAITING_X', 'timer only', [])->wakeOn)->toBe([])
        ->and(DeliveryAnswer::of($one))->toBe(DeliveryAnswer::NOT_HELD)
        ->and(Subject::parse('scommerce:order:a:b')->toArray())->toBe(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => 'a:b'])
        ->and(fn () => DeliveryOutcome::park('awaiting', 'x', []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DeliveryOutcome::park('AWAITING', '  ', []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DeliveryOutcome::park('AWAITING', 'x', ['source' => 'Shop', 'entity_type' => 'order', 'entity_id' => '1']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DeliveryOutcome::park('AWAITING', 'x', [['source' => 'shop', 'entity_type' => 'order']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Subject::parse('shop:order'))->toThrow(InvalidArgumentException::class);
});

// ---------------------------------------------------------------- the worker

it('parks without spending attempts or waits, keeps the delivery alive after 60 days and buries it as parked_expired after 91', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();

    $report = $worker->run();
    $row = afinaParkRow('erp', $eventId);

    expect($report->toArray())->toMatchArray(['claimed' => 1, 'parked' => 1, 'retried' => 0, 'dead' => 0])
        ->and($row)->toMatchObject(['status' => DeliveryStatus::PARKED, 'attempts' => 0, 'waits' => 0, 'sends' => 1, 'answer' => DeliveryAnswer::NOT_HELD,
            'park_code' => 'AWAITING_PAYMENT_RECORD', 'park_reason' => 'The shop has not recorded the payment yet.', 'error_code' => 'AWAITING_PAYMENT_RECORD',
            'park_checks' => 1, 'remedy' => null])
        ->and($row->first_wait_at)->toBeNull()
        ->and($row->last_error)->toBe('AWAITING_PAYMENT_RECORD: The shop has not recorded the payment yet.')
        ->and(afinaCanon(json_decode($row->wake_on, true)))->toBe(afinaCanon([afinaParkSubject('p-1')]))
        ->and(Carbon::parse($row->parked_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(Carbon::parse($row->parked_until)->equalTo(Carbon::now()->addDays(90)))->toBeTrue()
        ->and(Carbon::parse($row->next_at)->equalTo(Carbon::now()->addMinute()))->toBeTrue()
        ->and(DB::table('afina_delivery_wakes')->get(['subject_key', 'delivery_id'])->map(fn ($r) => (array) $r)->all())
        ->toBe([['subject_key' => 'shop/payment/p-1', 'delivery_id' => $row->id]]);

    // Far more rechecks than attempts (3) and the wait limit (1 wait) allow.
    for ($i = 0; $i < 12; $i++) {
        Carbon::setTestNow(Carbon::parse(afinaParkRow('erp', $eventId)->next_at));
        expect($worker->run()->parked)->toBe(1);
    }

    afinaAdvance(60 * 86400 - (int) Carbon::parse('2026-12-06 10:00:00')->diffInSeconds(Carbon::now()));
    $worker->run();
    $alive = afinaParkRow('erp', $eventId);

    expect($alive)->toMatchObject(['status' => DeliveryStatus::PARKED, 'attempts' => 0, 'waits' => 0, 'park_checks' => 14])
        ->and(Carbon::parse($alive->parked_at)->toDateTimeString())->toBe('2026-12-06 10:00:00')
        ->and(Carbon::parse($alive->parked_until)->toDateTimeString())->toBe('2027-03-06 10:00:00');

    Carbon::setTestNow('2027-03-07 10:00:00');
    $report = $worker->run();
    $dead = afinaParkRow('erp', $eventId);

    expect($report->dead)->toBe(1)
        ->and($dead)->toMatchObject(['status' => DeliveryStatus::DEAD, 'attempts' => 0, 'error_code' => 'PARKED_EXPIRED', 'remedy' => 'aFina::global.remedy_parked_expired',
            'park_code' => 'AWAITING_PAYMENT_RECORD'])
        ->and($dead->last_error)->toStartWith('PARKED_EXPIRED: parked as AWAITING_PAYMENT_RECORD since 2026-12-06 10:00 UTC until 2027-03-06 10:00 UTC')
        ->and($dead->completed_at)->not->toBeNull()
        // It keeps what it waited on, rows included, so an operator finds it by that subject.
        ->and(DB::table('afina_delivery_wakes')->count())->toBe(1);
});

it('wakes at the deadline, not after it, and goes dead when the consumer still parks', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1', Carbon::now()->addMinutes(30)));
    $eventId = ($this->publish)();
    $worker = ($this->worker)(new Parking(90, 21600));

    for ($i = 0; $i < 5; $i++) {
        $worker->run();
        Carbon::setTestNow(Carbon::parse(afinaParkRow('erp', $eventId)->next_at));
    }

    // 1 + 2 + 4 + 8 minutes, then the recheck would be 16 minutes later: capped at the deadline.
    expect(Carbon::now()->toDateTimeString())->toBe('2026-12-06 10:30:00')
        ->and(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED);

    $worker->run();

    expect(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::DEAD)
        ->and(afinaParkRow('erp', $eventId)->error_code)->toBe('PARKED_EXPIRED');
});

it('keeps the times a consumer names in another zone, and its deadline when the website changes its zone', function (string $from, string $to) {
    Carbon::setTestNow('2026-12-31T23:30:00Z');
    afinaSiteZone($from);
    $now = Carbon::now()->getTimestamp();
    $utc = static fn (int $seconds) => new DateTimeImmutable('@' . ($now + $seconds));
    ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_PAYMENT_RECORD', 'Not yet.', afinaParkSubject(), $utc(7200), wakeAt: $utc(1800)));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $worker->run();
    $row = afinaParkRow('erp', $eventId);
    $times = static fn (object $r) => [Carbon::parse($r->parked_at)->getTimestamp() - $now, Carbon::parse($r->parked_until)->getTimestamp() - $now];

    // The older columns are in the website's local time, whatever zone the consumer used.
    expect($times($row))->toBe([0, 7200])
        ->and(Carbon::parse($row->next_at)->getTimestamp() - $now)->toBe(1800)
        ->and([(int) $row->parked_ts - $now, (int) $row->parked_until_ts - $now])->toBe([0, 7200]);

    afinaSiteZone($to);
    afinaAdvance(3600);
    DB::table('afina_deliveries')->update(['next_at' => Carbon::now()]);
    $worker->run();
    $park = (new DeliveryQueries())->find('erp', $eventId)->park;

    expect(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED)
        ->and([$park->since->getTimestamp() - $now, $park->until->getTimestamp() - $now])->toBe([0, 7200])
        ->and($times(afinaParkRow('erp', $eventId)))->toBe([0, 7200]);

    afinaAdvance(3601);
    DB::table('afina_deliveries')->update(['next_at' => Carbon::now()]);
    $worker->run();

    expect(afinaParkRow('erp', $eventId))->toMatchObject(['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED']);
})->with([
    'east' => ['Europe/Bratislava', 'Asia/Tokyo'],
    'further east' => ['America/New_York', 'Pacific/Auckland'],
    'west' => ['Asia/Tokyo', 'Europe/Bratislava'],
    'further west' => ['Pacific/Auckland', 'America/New_York'],
]);

it('gives a running delivery to no second worker when the website moves east, and gives it on once its lease ended', function () {
    afinaSiteZone('Europe/Bratislava');
    ($this->subscribe)('erp', fn () => DeliveryOutcome::succeeded());
    ($this->publish)();
    $first = ($this->worker)()->claimNext();
    $row = DB::table('afina_deliveries')->first();

    afinaSiteZone('Asia/Tokyo');
    afinaAdvance(59);
    $live = ($this->worker)()->claimNext();
    afinaAdvance(2);
    $next = ($this->worker)()->claimNext();

    expect($first)->not->toBeNull()
        ->and((int) $row->lease_until_ts)->toBe($first->until->getTimestamp())
        ->and($live)->toBeNull()
        ->and($next?->deliveryId)->toBe($first->deliveryId)
        ->and(($this->worker)()->complete($next, DeliveryOutcome::succeeded()))->toBe(DeliveryStatus::SUCCEEDED)
        ->and(DB::table('afina_deliveries')->first())->toMatchObject(['lease_until' => null, 'lease_until_ts' => null]);
});

it('never lets a later until move the deadline set at the first park, and honours per-consumer max days', function () {
    $parking = new Parking(90, 21600, ['azoho:*' => 120, 'azoho:special' => 10, 'az*' => 5]);
    $subscriber = ($this->subscribe)('azoho:c1', fn (IntegrationEvent $e, int $call) => afinaParkOutcome('p-1', Carbon::now()->addDays(200)));
    $eventId = ($this->publish)();
    $worker = ($this->worker)($parking);

    $worker->run();
    afinaAdvance(86400);
    $worker->run();

    expect(Carbon::parse(afinaParkRow('azoho:c1', $eventId)->parked_until)->toDateTimeString())->toBe('2027-04-05 10:00:00')
        ->and(count($subscriber->seen))->toBe(2)
        ->and($parking->maxDays('azoho:special'))->toBe(10)
        ->and($parking->maxDays('azoho:other'))->toBe(120)
        ->and($parking->maxDays('azure'))->toBe(5)
        ->and($parking->maxDays('erp'))->toBe(90)
        ->and(Parking::fromConfig(['max_days' => 30, 'recheck_max_minutes' => 10, 'max_days_by_consumer' => ['x' => 2, 'bad' => 'n']])->maxDays('x'))->toBe(2)
        ->and(Parking::fromConfig([])->recheckSeconds(40))->toBe(21600);
});

it('grows the safety recheck from one minute, doubling up to the maximum', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)(new Parking(90, 600));
    $intervals = [];

    for ($i = 0; $i < 7; $i++) {
        $worker->run();
        $next = Carbon::parse(afinaParkRow('erp', $eventId)->next_at);
        $intervals[] = (int) Carbon::now()->diffInSeconds($next);
        Carbon::setTestNow($next);
    }

    expect($intervals)->toBe([60, 120, 240, 480, 600, 600, 600]);
});

it('wakes exactly the deliveries parked on the subject of a new event, all of them, and no others', function () {
    $erp = ($this->subscribe)('erp', fn (IntegrationEvent $e) => $e->source_entity_type === 'order'
        ? afinaParkOutcome($e->source_entity_id === '1001' ? 'p-1' : 'p-2') : DeliveryOutcome::succeeded());
    $crm = ($this->subscribe)('crm', fn (IntegrationEvent $e) => $e->source_entity_type === 'order'
        ? afinaParkOutcome($e->source_entity_id === '1001' ? 'p-1' : 'p-2') : DeliveryOutcome::succeeded());
    $a = ($this->publish)('1001');
    $b = ($this->publish)('1002');
    $worker = ($this->worker)();
    $worker->run();
    afinaAdvance(5);

    ($this->publish)('p-1', 'payment');

    expect(Carbon::parse(afinaParkRow('erp', $a)->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(Carbon::parse(afinaParkRow('crm', $a)->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(Carbon::parse(afinaParkRow('erp', $b)->next_at)->greaterThan(Carbon::now()))->toBeTrue()
        ->and(Carbon::parse(afinaParkRow('crm', $b)->next_at)->greaterThan(Carbon::now()))->toBeTrue();

    $erp->seen = [];
    $crm->seen = [];
    $worker->run();

    // The woken ones ran again (and the payment event was delivered); the one on p-2 slept on.
    expect($erp->seen)->toContain($a)->not->toContain($b)
        ->and($crm->seen)->toContain($a);
});

it('wakes a delivery that parks on a subject whose event came while it was running', function () {
    $publisher = $this->publisher;
    ($this->subscribe)('erp', function (IntegrationEvent $e) use ($publisher) {
        if ($e->source_entity_type !== 'order') {
            return DeliveryOutcome::succeeded();
        }

        // The other consumer records the payment between this check and the park.
        $publisher->publish(afinaParkEvent('p-1', 'payment'));

        return afinaParkOutcome('p-1');
    });
    $eventId = ($this->publish)();

    ($this->worker)()->run();
    $row = afinaParkRow('erp', $eventId);

    expect($row->status)->toBe(DeliveryStatus::PARKED)
        ->and(Carbon::parse($row->next_at)->equalTo(Carbon::now()))->toBeTrue();
});

it('does not let a stale wake index row cut the backoff of a delivery that is no longer parked', function () {
    ($this->subscribe)('erp', fn (IntegrationEvent $e, int $call) => $call === 1 ? afinaParkOutcome('p-1') : DeliveryOutcome::retry('ERP busy'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $worker->run();
    afinaAdvance(60);
    $worker->run();
    $row = afinaParkRow('erp', $eventId);
    DB::table('afina_delivery_wakes')->insert(['subject_key' => 'shop/payment/p-1', 'delivery_id' => $row->id]);

    ($this->publish)('p-1', 'payment');

    expect($row)->toMatchObject(['status' => DeliveryStatus::RETRY, 'attempts' => 1, 'park_code' => null, 'wake_on' => null, 'parked_at' => null, 'park_checks' => 0])
        ->and(afinaParkRow('erp', $eventId)->next_at)->toBe($row->next_at);
});

it('checks the stream for events of its subjects only after the wake rows are in and in-flight publishers have committed', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    ($this->publish)();
    $log = [];
    DB::listen(function ($query) use (&$log) {
        $sql = strtolower(afinaPlainSql($query->sql));
        $log[] = match (true) {
            str_starts_with($sql, 'update afina_deliveries') && end($query->bindings) === DeliveryStatus::RUNNING => 'settled',
            str_starts_with($sql, 'insert') && str_contains($sql, 'afina_delivery_wakes') => 'index',
            str_starts_with($sql, 'select') && str_contains($sql, 'afina_sequences') && $query->bindings === [OutboxPublisher::STREAM] => 'barrier',
            str_starts_with($sql, 'select') && str_contains($sql, 'afina_sequences') && $query->bindings === [Parking::SIGNALS] => 'signal barrier',
            str_starts_with($sql, 'select') && str_contains($sql, 'afina_events') && str_contains($sql, 'stream_seq >') => 'events',
            str_starts_with($sql, 'select') && str_contains($sql, 'afina_wake_signals') => 'signals',
            default => null,
        };
    });
    $worker = ($this->worker)();

    // The stream counter lock is the barrier: a publisher holds it from its first statement to its commit.
    $lease = $worker->claimNext();
    $log = [];
    $worker->complete($lease, afinaParkOutcome('p-1'));
    expect(array_values(array_filter($log)))->toBe(['settled', 'index', 'barrier', 'signal barrier', 'events', 'signals']);

    // A park again on the same subject writes no wake row, but a publisher may still have seen the delivery running.
    afinaAdvance(60);
    $lease = $worker->claimNext();
    $log = [];
    $worker->complete($lease, afinaParkOutcome('p-1'));
    expect(array_values(array_filter($log)))->toBe(['settled', 'barrier', 'signal barrier', 'events', 'signals']);
});

it('completes a park whose wake index sync gives up on a lock wait, and makes it due at once', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $lease = $worker->claimNext();
    $thrown = false;
    DB::listen(function ($query) use (&$thrown) {
        if (!$thrown && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'insert') && str_contains(afinaPlainSql($query->sql), 'afina_delivery_wakes')) {
            $thrown = true;

            throw new Illuminate\Database\QueryException('sqlite', $query->sql, $query->bindings,
                new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        }
    });

    expect($worker->complete($lease, afinaParkOutcome('p-1')))->toBe(DeliveryStatus::PARKED)
        ->and($thrown)->toBeTrue()
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
});

it('keeps the wake rows of a newer park when an older completion of the delivery syncs the index late', function (string $older) {
    ($this->subscribe)('erp', fn (IntegrationEvent $e, int $call) => match (true) {
        $e->source_entity_type !== 'order' => DeliveryOutcome::succeeded(),
        $call === 1 => afinaParkOutcome('p-1'),
        $older === 'retry' => DeliveryOutcome::retry('ERP busy'),
        default => afinaParkOutcome('p-3'),
    });
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $worker->run();
    $id = afinaParkRow('erp', $eventId)->id;
    afinaAdvance(60);
    $newer = false;
    // Between the older completion's row update and its index sync, another worker claims the delivery and parks it on p-2.
    DB::listen(function ($query) use (&$newer, $id) {
        if ($newer || !str_starts_with(strtolower(afinaPlainSql($query->sql)), 'update afina_deliveries')
            || ($query->bindings[0] ?? null) === DeliveryStatus::RUNNING || end($query->bindings) !== DeliveryStatus::RUNNING) {
            return;
        }

        $newer = true;
        DB::table('afina_deliveries')->where('id', $id)->update(['status' => DeliveryStatus::PARKED, 'park_code' => 'AWAITING_PAYMENT_RECORD',
            'wake_on' => json_encode([afinaParkSubject('p-2')]), 'parked_at' => Carbon::now(), 'next_at' => Carbon::now()->addHour()]);
        Parking::remember(DB::connection(), $id, [Subject::of(afinaParkSubject('p-2'))]);
    });

    $worker->run();

    expect($newer)->toBeTrue()
        ->and(DB::table('afina_delivery_wakes')->where('delivery_id', $id)->pluck('subject_key')->all())->toBe(['shop/payment/p-2']);

    afinaAdvance(5);
    ($this->publish)('p-2', 'payment');

    expect(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
})->with(['retry', 'park']);

it('finds a parked_expired delivery by the subject it waited on, which a new event of it does not revive', function () {
    ($this->subscribe)('erp', fn (IntegrationEvent $e) => $e->source_entity_type === 'order' ? afinaParkOutcome('p-1', Carbon::now()->addMinutes(5)) : DeliveryOutcome::succeeded());
    $eventId = ($this->publish)();
    $worker = ($this->worker)();

    for ($i = 0; $i < 6 && afinaParkRow('erp', $eventId)->status !== DeliveryStatus::DEAD; $i++) {
        $worker->run();
        Carbon::setTestNow(max(Carbon::now(), Carbon::parse(afinaParkRow('erp', $eventId)->next_at)));
    }

    expect(afinaParkRow('erp', $eventId))->toMatchObject(['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED'])
        ->and(DB::table('afina_delivery_wakes')->pluck('subject_key')->all())->toBe(['shop/payment/p-1']);

    ($this->publish)('p-1', 'payment');

    expect(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::DEAD)
        ->and($this->ops->retryCode('AWAITING_PAYMENT_RECORD', 'cli', 'paid', null, Subject::parse('shop:payment:p-2')))->toBe(0)
        ->and($this->ops->retryCode('AWAITING_PAYMENT_RECORD', 'cli', 'paid', null, Subject::parse('shop:payment:p-1')))->toBe(1)
        ->and(afinaParkRow('erp', $eventId))->toMatchObject(['status' => DeliveryStatus::QUEUED, 'wake_on' => null])
        ->and(DB::table('afina_delivery_wakes')->count())->toBe(0);
});

it('takes subject ids of up to 191 characters as the event envelope does, not 191 bytes', function () {
    $id = str_repeat('é', 191);
    ($this->subscribe)('erp', fn (IntegrationEvent $e) => $e->source_entity_type === 'order' ? afinaParkOutcome(['source' => 'shop', 'entity_type' => 'payment', 'entity_id' => $id]) : DeliveryOutcome::succeeded());
    $eventId = ($this->publish)();
    ($this->worker)()->run();

    expect(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED)
        ->and(DB::table('afina_delivery_wakes')->pluck('subject_key')->all())->toBe(["shop/payment/{$id}"])
        ->and(fn () => Subject::of(['source' => 'shop', 'entity_type' => 'payment', 'entity_id' => $id . 'é']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Subject::of(['source' => 'shop', 'entity_type' => 'payment', 'entity_id' => "p-\xff"]))->toThrow(InvalidArgumentException::class);

    afinaAdvance(5);
    ($this->publish)($id, 'payment');
    expect(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();

    // The audit scope is cut by characters, so it stays valid UTF-8.
    $this->ops->wake(Subject::parse("shop:payment:{$id}"), 'cli', 'paid');
    $scope = DB::table('afina_delivery_actions')->value('scope');
    expect(mb_check_encoding($scope, 'UTF-8'))->toBeTrue()
        ->and($scope)->toStartWith('subject=shop/payment/é');
});

it('holds the next event of the aggregate while one is parked, lets other aggregates through, and releases it after', function () {
    $ready = new ArrayObject(['paid' => false]);
    $erp = ($this->subscribe)('erp', fn (IntegrationEvent $e) => $e->source_entity_type === 'payment' || $ready['paid'] || $e->source_entity_id !== '1001'
        ? DeliveryOutcome::succeeded() : afinaParkOutcome('p-1'));
    $first = ($this->publish)('1001');
    $second = ($this->publish)('1001');
    $other = ($this->publish)('1002');
    $worker = ($this->worker)();

    $worker->run();

    expect($erp->seen)->toBe([$first, $other])
        ->and(afinaParkRow('erp', $first)->status)->toBe(DeliveryStatus::PARKED)
        ->and(afinaParkRow('erp', $second)->status)->toBe(DeliveryStatus::QUEUED)
        ->and(afinaParkRow('erp', $other)->status)->toBe(DeliveryStatus::SUCCEEDED);

    afinaAdvance(3600);
    $worker->run();
    expect(afinaParkRow('erp', $second)->status)->toBe(DeliveryStatus::QUEUED);

    $ready['paid'] = true;
    afinaAdvance(5);
    ($this->publish)('p-1', 'payment');
    $worker->run();

    expect(afinaParkRow('erp', $first)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaParkRow('erp', $first)->park_code)->toBeNull()
        ->and(afinaParkRow('erp', $second)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(DB::table('afina_delivery_wakes')->count())->toBe(0);
});

it('never pauses the consumer for parks, also as a batch, and still pauses for deferred waits as before', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $batch = new AfinaParkBatchSubscriber();
    $this->subscriptions->register($batch);
    $ids = [($this->publish)('1001'), ($this->publish)('1002'), ($this->publish)('1003')];
    $worker = ($this->worker)();

    for ($i = 0; $i < 6; $i++) {
        $worker->run();
        afinaAdvance(21600);
    }

    expect($this->pauses->paused(['erp', 'erp-batch']))->toBe([])
        ->and((int) DB::table('afina_consumer_pauses')->sum('waits'))->toBe(0)
        ->and($batch->batches)->toBe(6)
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::PARKED)->count())->toBe(6)
        ->and((int) DB::table('afina_deliveries')->max('attempts'))->toBe(0);

    // Backward compatibility: deferred waits keep their K27 behaviour (counted, pausing after two in a row).
    $this->subscriptions = new SubscriptionRegistry();
    ($this->subscribe)('erp', fn () => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'busy', 60));
    $worker = ($this->worker)();
    $worker->run();

    $row = afinaParkRow('erp', $ids[0]);
    expect($row)->toMatchObject(['status' => DeliveryStatus::RETRY, 'park_code' => null, 'waits' => 1])
        ->and(array_keys($this->pauses->paused(['erp'])))->toBe(['erp']);
});

it('keeps a paused consumer paused when its probe delivery parks, since a park says nothing about the service', function () {
    $erp = ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    ($this->publish)('1001');
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp', 'waits' => 2, 'reason' => 'inactive', 'paused_at' => Carbon::now(),
        'probe_at' => Carbon::now(), 'deferred' => 0, 'updated_at' => Carbon::now()]);

    ($this->worker)()->run();

    expect($erp->seen)->toHaveCount(1)
        ->and(array_keys($this->pauses->paused(['erp'])))->toBe(['erp']);
});

// ---------------------------------------------------------------- operator actions

it('retries one delivery now, idempotently and audited, and refuses one that is not waiting', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $parked = ($this->publish)('1001');
    ($this->worker)()->run();
    $id = afinaParkRow('erp', $parked)->id;

    expect($this->ops->retryNow($id, 'manager:5', 'payment recorded by hand'))->toBeTrue()
        ->and(Carbon::parse(afinaParkRow('erp', $parked)->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(afinaParkRow('erp', $parked))->toMatchObject(['status' => DeliveryStatus::PARKED, 'park_code' => 'AWAITING_PAYMENT_RECORD'])
        ->and($this->ops->retryNow($id, 'manager:5', 'again'))->toBeFalse()
        ->and(DB::table('afina_delivery_actions')->orderBy('reason', 'desc')->get(['delivery_id', 'action', 'from_status', 'actor_id', 'affected'])->map(fn ($r) => (array) $r)->all())
        ->toBe([
            ['delivery_id' => $id, 'action' => 'retry_now', 'from_status' => 'parked', 'actor_id' => 'manager:5', 'affected' => 1],
            ['delivery_id' => $id, 'action' => 'retry_now', 'from_status' => 'parked', 'actor_id' => 'manager:5', 'affected' => 0],
        ]);

    DB::table('afina_deliveries')->where('id', $id)->update(['status' => DeliveryStatus::DEAD, 'attempts' => 3, 'waits' => 4]);
    expect($this->ops->retryNow($id, 'cli', 'requeue'))->toBeTrue()
        ->and(afinaParkRow('erp', $parked))->toMatchObject(['status' => DeliveryStatus::QUEUED, 'attempts' => 0, 'waits' => 0, 'park_code' => null, 'parked_at' => null])
        ->and(DB::table('afina_delivery_wakes')->count())->toBe(0);

    DB::table('afina_deliveries')->where('id', $id)->update(['status' => DeliveryStatus::IGNORED]);
    expect(fn () => $this->ops->retryNow($id, 'cli', 'x'))->toThrow(DeliveryException::class, 'is ignored')
        ->and(fn () => $this->ops->retryNow('00000000-0000-4000-8000-000000000000', 'cli', 'x'))->toThrow(DeliveryException::class, 'does not exist')
        ->and(fn () => $this->ops->retryNow($id, 'cli', ' '))->toThrow(InvalidArgumentException::class);
});

it('retries every delivery with an error or park code, with consumer and subject filters, idempotently and audited', function () {
    $events = [];
    foreach (['1001', '1002', '1003', '1004', '1005', '1006'] as $order) {
        $events[$order] = ($this->publish)($order);
    }
    $later = Carbon::now()->addHour();
    $set = fn (string $order, string $consumer, array $values) => DB::table('afina_deliveries')->insert([
        'id' => (string) Illuminate\Support\Str::uuid(), 'event_id' => $events[$order], 'consumer_id' => $consumer, 'attempts' => 2, 'next_at' => $later,
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now(), 'lane' => 'live',
    ] + $values);
    $set('1001', 'erp', ['status' => DeliveryStatus::DEAD, 'error_code' => 'UNMAPPED_PRODUCT', 'waits' => 3]);
    $set('1002', 'erp', ['status' => DeliveryStatus::RETRY, 'error_code' => 'UNMAPPED_PRODUCT']);
    $set('1003', 'erp', ['status' => DeliveryStatus::IGNORED, 'error_code' => 'UNMAPPED_PRODUCT']);
    $set('1004', 'erp', ['status' => DeliveryStatus::DEAD, 'error_code' => 'OTHER_CODE']);
    $set('1005', 'crm', ['status' => DeliveryStatus::DEAD, 'error_code' => 'UNMAPPED_PRODUCT']);
    $set('1006', 'erp', ['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED', 'park_code' => 'UNMAPPED_PRODUCT', 'parked_at' => Carbon::now()]);
    $status = fn (string $order, string $consumer = 'erp') => afinaParkRow($consumer, $events[$order]);

    expect($this->ops->retryCode('unmapped_product', 'manager:5', 'mapping saved', ['erp']))->toBe(3)
        ->and($status('1001'))->toMatchObject(['status' => DeliveryStatus::QUEUED, 'attempts' => 0, 'waits' => 0])
        ->and($status('1002'))->toMatchObject(['status' => DeliveryStatus::RETRY, 'attempts' => 2])
        ->and(Carbon::parse($status('1002')->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and($status('1003')->status)->toBe(DeliveryStatus::IGNORED)
        ->and($status('1004')->status)->toBe(DeliveryStatus::DEAD)
        ->and($status('1005', 'crm')->status)->toBe(DeliveryStatus::DEAD)
        ->and($status('1006'))->toMatchObject(['status' => DeliveryStatus::QUEUED, 'park_code' => null, 'parked_at' => null])
        ->and($this->ops->retryCode('UNMAPPED_PRODUCT', 'manager:5', 'again', ['erp']))->toBe(0)
        // A subject narrows it to the deliveries of that order.
        ->and($this->ops->retryCode('UNMAPPED_PRODUCT', 'cli', 'only 1005', null, Subject::parse('shop:order:1004')))->toBe(0)
        ->and($this->ops->retryCode('UNMAPPED_PRODUCT', 'cli', 'only 1005', null, Subject::parse('shop:order:1005')))->toBe(1)
        ->and($this->ops->retryCode('OTHER_CODE', 'cli', 'nobody', []))->toBe(0)
        ->and(fn () => $this->ops->retryCode('bad code!', 'cli', 'x'))->toThrow(InvalidArgumentException::class);

    expect(DB::table('afina_delivery_actions')->orderBy('created_at')->orderBy('reason')->get(['delivery_id', 'consumer_id', 'action', 'affected', 'scope', 'actor_id'])
        ->map(fn ($r) => (array) $r)->all())->toContain(
            ['delivery_id' => '', 'consumer_id' => 'erp', 'action' => 'retry_code', 'affected' => 3, 'scope' => 'code=UNMAPPED_PRODUCT consumers=erp', 'actor_id' => 'manager:5'],
            ['delivery_id' => '', 'consumer_id' => 'erp', 'action' => 'retry_code', 'affected' => 0, 'scope' => 'code=UNMAPPED_PRODUCT consumers=erp', 'actor_id' => 'manager:5'],
            ['delivery_id' => '', 'consumer_id' => '', 'action' => 'retry_code', 'affected' => 1, 'scope' => 'code=UNMAPPED_PRODUCT subject=shop/order/1005', 'actor_id' => 'cli'],
        );
});

it('wakes deliveries by subject: parked on it and waiting ones of its events, for one consumer or all, idempotently and audited', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    ($this->subscribe)('crm', fn () => afinaParkOutcome('p-1'));
    $order = ($this->publish)('1001');
    $payment = ($this->publish)('p-1', 'payment');
    ($this->worker)()->run();
    // The payment event's own deliveries park too (on themselves); one goes dead and stays so.
    DB::table('afina_deliveries')->where('event_id', $payment)->where('consumer_id', 'crm')->update(['status' => DeliveryStatus::DEAD]);
    afinaAdvance(5);
    $subject = Subject::of(afinaParkSubject('p-1'));

    expect($this->ops->wake($subject, 'manager:5', 'payment recorded', 'erp'))->toBe(2)
        ->and(Carbon::parse(afinaParkRow('erp', $order)->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(Carbon::parse(afinaParkRow('erp', $payment)->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(Carbon::parse(afinaParkRow('crm', $order)->next_at)->greaterThan(Carbon::now()))->toBeTrue()
        ->and($this->ops->wake($subject, 'manager:5', 'again', 'erp'))->toBe(0)
        ->and($this->ops->wake($subject, 'manager:5', 'all'))->toBe(1)
        ->and(afinaParkRow('crm', $payment)->status)->toBe(DeliveryStatus::DEAD)
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake')->orderBy('created_at')->pluck('affected')->all())->toEqualCanonicalizing([2, 0, 1])
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake')->where('affected', 2)->value('scope'))->toBe('subject=shop/payment/p-1 consumers=erp');
});

it('wakes parked deliveries from package code without an audit row', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    ($this->subscribe)('crm', fn () => afinaParkOutcome('p-1'));
    $order = ($this->publish)('1001');
    ($this->worker)()->run();
    afinaAdvance(5);

    expect($this->parking->wake(afinaParkSubject('p-1'), 'crm'))->toBe(1)
        ->and($this->parking->wake(Subject::of(afinaParkSubject('p-1'))))->toBe(1)
        ->and($this->parking->wake(afinaParkSubject('p-2')))->toBe(0)
        ->and(DB::table('afina_delivery_actions')->count())->toBe(0)
        ->and(Carbon::parse(afinaParkRow('crm', $order)->next_at)->equalTo(Carbon::now()))->toBeTrue();
});

it('lets an operator ignore a parked delivery, which releases the aggregate and drops its wake rows', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    ($this->worker)()->run();

    $this->ops->ignore(afinaParkRow('erp', $eventId)->id, 'manager:5', 'paid in cash, booked by hand');

    expect(afinaParkRow('erp', $eventId))->toMatchObject(['status' => DeliveryStatus::IGNORED, 'park_code' => null])
        ->and(DB::table('afina_delivery_wakes')->count())->toBe(0);
});

it('locks the wake rows of a delivery before its row in every operator action, as a publisher does', function (string $action, string $status, array $expected) {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    ($this->worker)()->run();
    $id = afinaParkRow('erp', $eventId)->id;
    // A dead parked_expired delivery keeps its wake rows.
    DB::table('afina_deliveries')->where('id', $id)->update(['status' => $status, 'next_at' => Carbon::now()->addHour()]);
    afinaAdvance(5);
    $log = [];
    DB::listen(function ($query) use (&$log) {
        $sql = strtolower(afinaPlainSql($query->sql));
        $leading = preg_match('/^select .*? from ([a-z_]+)/', $sql, $m) === 1 ? $m[1] : null;
        $log[] = match (true) {
            $leading === 'afina_delivery_wakes' => 'wakes',
            $leading === 'afina_deliveries' && preg_match('/\bid (= \?|in \(\?)/', $sql) === 1 => 'delivery',
            str_starts_with($sql, 'update afina_deliveries') => str_contains($sql, 'afina_delivery_wakes') ? 'update reading wakes' : 'update',
            str_starts_with($sql, 'delete from afina_delivery_wakes') => 'forget',
            default => null,
        };
    });
    $subject = Subject::of(afinaParkSubject('p-1'));

    match ($action) {
        'retry_now' => $this->ops->retryNow($id, 'cli', 'x'),
        'redeliver' => $this->ops->redeliver($id, 'cli', 'x'),
        'ignore' => $this->ops->ignore($id, 'cli', 'x'),
        'retry_code' => $this->ops->retryCode('AWAITING_PAYMENT_RECORD', 'cli', 'x'),
        'retry_code_subject' => $this->ops->retryCode('AWAITING_PAYMENT_RECORD', 'cli', 'x', ['erp'], $subject),
        'wake' => $this->ops->wake($subject, 'cli', 'x'),
    };

    expect(array_values(array_filter($log)))->toBe($expected);
})->with([
    'retry now of a dead one' => ['retry_now', DeliveryStatus::DEAD, ['wakes', 'delivery', 'update', 'forget']],
    'redeliver' => ['redeliver', DeliveryStatus::DEAD, ['wakes', 'delivery', 'update', 'forget']],
    'ignore a parked one' => ['ignore', DeliveryStatus::PARKED, ['wakes', 'delivery', 'update', 'forget']],
    'retry by code' => ['retry_code', DeliveryStatus::DEAD, ['wakes', 'delivery', 'update', 'forget']],
    'retry by code and subject' => ['retry_code_subject', DeliveryStatus::DEAD, ['wakes', 'delivery', 'update', 'forget']],
    // Wakes no wake row: deliveries are changed by id, never by an update that reads the wake index.
    'wake by subject' => ['wake', DeliveryStatus::PARKED, ['update']],
]);

it('waits for locks during the wake index sync at most a few seconds on PostgreSQL, and restores the setting', function () {
    $db = DB::connection();
    $show = fn () => $db->selectOne("select current_setting('lock_timeout') as lock_timeout")->lock_timeout;
    $before = $show();

    $inside = Parking::withLockWait($db, 3, $show);
    $inTransaction = $db->transaction(fn () => [Parking::withLockWait($db, 3, $show), $show()]);

    expect($inside)->toBe('3s')
        ->and($show())->toBe($before)
        ->and($inTransaction)->toBe(['3s', $before]);
})->skip((afinaServerConnection()['driver'] ?? '') !== 'pgsql', 'PostgreSQL only');

it('gives up a wake index lock wait on PostgreSQL after its bound, as a wait the caller may treat as missed', function () {
    afinaBoot(AFINA_TEST_ROOT . '/parked-peer.sqlite'); // on a server database the path only adds the `peer` session
    $peer = DB::connection('peer');
    $peer->beginTransaction();
    $peer->table('afina_sequences')->where('name', OutboxPublisher::STREAM)->lockForUpdate()->value('value');
    $started = microtime(true);
    $gaveUp = null;

    try {
        Parking::withLockWait(DB::connection(), 1, fn () => DB::table('afina_sequences')->where('name', OutboxPublisher::STREAM)->sharedLock()->value('value'));
    } catch (Illuminate\Database\QueryException $e) {
        $gaveUp = Parking::lockWaitGaveUp($e);
    } finally {
        $peer->rollBack();
        DB::disconnect('peer');
    }

    // The test session's own lock_timeout is shorter: waiting the full second shows the bound came from withLockWait().
    expect($gaveUp)->toBeTrue()
        ->and(microtime(true) - $started)->toBeGreaterThan(0.9);
})->skip((afinaServerConnection()['driver'] ?? '') !== 'pgsql', 'PostgreSQL only');

it('gives up a wake index lock wait inside a caller transaction on PostgreSQL without aborting that transaction', function () {
    afinaBoot(AFINA_TEST_ROOT . '/parked-peer.sqlite'); // on a server database the path only adds the `peer` session
    $peer = DB::connection('peer');
    $peer->beginTransaction();
    $peer->table('afina_sequences')->where('name', OutboxPublisher::STREAM)->lockForUpdate()->value('value');

    try {
        $after = DB::transaction(function () {
            try {
                Parking::withLockWait(DB::connection(), 1, fn () => DB::table('afina_sequences')->where('name', OutboxPublisher::STREAM)->sharedLock()->value('value'));
            } catch (Illuminate\Database\QueryException $e) {
                expect(Parking::lockWaitGaveUp($e))->toBeTrue();
            }

            return DB::table('afina_deliveries')->count();
        });
    } finally {
        $peer->rollBack();
        DB::disconnect('peer');
    }

    expect($after)->toBe(0);
})->skip((afinaServerConnection()['driver'] ?? '') !== 'pgsql', 'PostgreSQL only');

it('completes a park on PostgreSQL whose wait for publishers gives up, and makes it due at once', function () {
    afinaBoot(AFINA_TEST_ROOT . '/parked-peer.sqlite'); // on a server database the path only adds the `peer` session
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $lease = $worker->claimNext();
    // An event of the parked subject after the claim: the wait for publishers decides whether the park is due.
    $peer = DB::connection('peer');
    $peer->beginTransaction();
    $peer->table('afina_sequences')->where('name', OutboxPublisher::STREAM)->lockForUpdate()->value('value');

    try {
        $status = $worker->complete($lease, afinaParkOutcome('p-1'));
    } finally {
        $peer->rollBack();
        DB::disconnect('peer');
    }

    expect($status)->toBe(DeliveryStatus::PARKED)
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
})->skip((afinaServerConnection()['driver'] ?? '') !== 'pgsql', 'PostgreSQL only');

it('waits for locks during the wake index sync at most a few seconds on MySQL and MariaDB, and restores the session setting', function () {
    $fake = new class (new PDO('sqlite::memory:')) extends Illuminate\Database\SQLiteConnection {
        /** @var list<string> */
        public array $log = [];

        public function getDriverName()
        {
            return 'mysql';
        }

        public function selectOne($query, $bindings = [], $useReadPdo = true)
        {
            $this->log[] = $query;

            return (object) ['lock_wait' => 50];
        }

        public function statement($query, $bindings = [])
        {
            $this->log[] = $query;

            return true;
        }
    };

    $result = Parking::withLockWait($fake, 3, function () use ($fake) {
        $fake->log[] = 'sync';

        return 'done';
    });
    $thrown = null;

    try {
        Parking::withLockWait($fake, 3, fn () => throw new RuntimeException('lock wait'));
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }

    $sqlite = Parking::withLockWait(DB::connection(), 3, fn () => 'plain');

    expect($result)->toBe('done')
        ->and($thrown)->toBe('lock wait')
        ->and($sqlite)->toBe('plain')
        ->and($fake->log)->toBe([
            'select @@session.innodb_lock_wait_timeout as lock_wait', 'set session innodb_lock_wait_timeout = 3', 'sync', 'set session innodb_lock_wait_timeout = 50',
            'select @@session.innodb_lock_wait_timeout as lock_wait', 'set session innodb_lock_wait_timeout = 3', 'set session innodb_lock_wait_timeout = 50',
        ]);
});

it('runs the barrier of a park completion within the short lock wait', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    ($this->publish)();
    // The same database through a connection that reports MySQL, recording the session setting around the barrier.
    $fake = new class (DB::connection()->getPdo()) extends Illuminate\Database\SQLiteConnection {
        /** @var list<string> */
        public array $log = [];

        public function getDriverName()
        {
            return 'mysql';
        }

        // Laravel 13 has a fourth parameter.
        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
        {
            if (str_contains($query, '"afina_sequences"')) {
                $this->log[] = 'barrier';
            }

            return parent::select(...func_get_args());
        }

        public function selectOne($query, $bindings = [], $useReadPdo = true)
        {
            if (!str_contains($query, 'innodb_lock_wait_timeout')) {
                return parent::selectOne($query, $bindings, $useReadPdo);
            }

            $this->log[] = 'read';

            return (object) ['lock_wait' => 50];
        }

        public function statement($query, $bindings = [])
        {
            if (!str_contains($query, 'innodb_lock_wait_timeout')) {
                return parent::statement($query, $bindings);
            }

            $this->log[] = $query;

            return true;
        }
    };
    (fn () => $this->connections['k42'] = $fake)->call(DB::getFacadeRoot());
    $worker = new DeliveryWorker($this->subscriptions, new EventStore(), new Backoff(3, 30, 3600, static fn (int $min, int $max) => $max), new Heartbeat(),
        60, 10, 'k42', null, null, $this->pauses, null, 1, 3600, $this->parking);

    $lease = $worker->claimNext();
    $fake->log = [];

    expect($worker->complete($lease, afinaParkOutcome('p-1')))->toBe(DeliveryStatus::PARKED)
        ->and($fake->log)->toBe(['read', 'set session innodb_lock_wait_timeout = 3', 'barrier', 'barrier', 'set session innodb_lock_wait_timeout = 50']);
})->skip(afinaOnServer(), 'drives a fake SQLite connection');

it('runs the operator actions from afina:deliveries', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $this->subscriptions->subscribe('test-erp', [SubscriptionRegistry::ALL], '', 'test');
    $eventId = ($this->publish)();
    ($this->worker)()->run();
    $id = afinaParkRow('erp', $eventId)->id;
    $run = fn (array $options) => afinaRunCommand(new DeliveriesCommand(), $options, $this->ops, $this->subscriptions);

    expect($run(['action' => 'retry-now', '--delivery' => $id, '--actor' => 'ops', '--reason' => 'checked']))->toBe([0, '[afina:deliveries] due now.'])
        ->and($run(['action' => 'retry-now', '--delivery' => $id, '--actor' => 'ops', '--reason' => 'checked']))->toBe([0, '[afina:deliveries] already due; nothing changed.'])
        ->and($run(['action' => 'wake', '--subject' => 'shop:payment:p-1', '--actor' => 'ops', '--reason' => 'paid']))->toBe([0, '[afina:deliveries] woke 0.'])
        ->and($run(['action' => 'retry', '--code' => 'AWAITING_PAYMENT_RECORD', '--environment' => 'test', '--actor' => 'ops', '--reason' => 'x']))->toBe([0, '[afina:deliveries] retried 0.'])
        ->and($run(['action' => 'wake', '--actor' => 'ops', '--reason' => 'x'])[0])->toBe(1)
        ->and($run(['action' => 'retry', '--code' => 'X_CODE', '--actor' => '', '--reason' => 'x'])[0])->toBe(1)
        ->and($run(['action' => 'explode', '--actor' => 'ops', '--reason' => 'x'])[1])->toContain('retry-now, retry or wake')
        ->and(DB::table('afina_delivery_actions')->where('actor_id', 'ops')->where('action', 'retry_code')->value('scope'))->toBe('code=AWAITING_PAYMENT_RECORD consumers=test-erp')
        ->and(DeliveryOperations::consumersIn($this->subscriptions, 'live'))->toBe(['erp'])
        ->and(DeliveryOperations::consumersIn($this->subscriptions, 'test', 'erp'))->toBe([]);
});

// ---------------------------------------------------------------- migration

it('migrates up idempotently and down by handing parked deliveries back as retries, keeping the data', function () {
    $migration = require afinaPath('database/migrations/2026_12_14_000001_add_afina_delivery_parking.php');
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    ($this->worker)()->run();
    $this->ops->retryCode('AWAITING_PAYMENT_RECORD', 'cli', 'audit row');

    $migration->up();

    expect(Schema::hasColumns('afina_deliveries', ['park_code', 'park_reason', 'wake_on', 'parked_at', 'parked_until', 'park_checks']))->toBeTrue()
        ->and(Schema::hasColumns('afina_delivery_actions', ['affected', 'scope']))->toBeTrue()
        ->and(array_column(Schema::getIndexes('afina_deliveries'), 'name'))->toContain('afina_deliveries_park_code')
        ->and(DB::table('afina_delivery_wakes')->count())->toBe(1);

    afinaAdvance(5);
    $migration->down();
    $row = afinaParkRow('erp', $eventId);

    expect($row)->toMatchObject(['status' => DeliveryStatus::RETRY, 'attempts' => 0, 'park_code' => 'AWAITING_PAYMENT_RECORD'])
        ->and(Carbon::parse($row->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(Schema::hasTable('afina_delivery_wakes'))->toBeTrue()
        ->and(DB::table('afina_delivery_wakes')->count())->toBe(0)
        ->and(DB::table('afina_delivery_actions')->value('affected'))->toBe(1);

    $migration->up();
    $migration->down();

    expect(Schema::hasColumn('afina_deliveries', 'park_code'))->toBeTrue();
});

// ---------------------------------------------------------------- K51c: context, wake time, release

/** A context-aware subscriber driven by a closure that gets the record and the context. */
final class AfinaContextSubscriber implements Elcreator\aFina\Delivery\ContextAwareSubscriberInterface
{
    /** @var list<Elcreator\aFina\Delivery\DeliveryContext> */
    public array $contexts = [];

    public bool $plainCalled = false;

    public function __construct(private Closure $handler)
    {
    }

    public function id(): string
    {
        return 'ctx';
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $this->plainCalled = true;

        return DeliveryOutcome::succeeded();
    }

    public function handleInContext(EventRecord $record, Elcreator\aFina\Delivery\DeliveryContext $context): DeliveryOutcome
    {
        $this->contexts[] = $context;

        return ($this->handler)($record, $context, count($this->contexts));
    }
}

function afinaOrderStatusEvent(string $orderId, int $status, string $type = 'OrderUpdated'): IntegrationEvent
{
    return IntegrationEvent::fromArray(['payload' => ['status' => $status, 'meta' => ['final' => $status === 5]]] + afinaParkEvent($orderId, 'order', $type)->toArray());
}

function afinaOrderRelease(string $orderId = 'o-1'): Elcreator\aFina\Delivery\ParkRelease
{
    return Elcreator\aFina\Delivery\ParkRelease::when(['source' => 'shop', 'entity_type' => 'order', 'entity_id' => $orderId], ['OrderUpdated'], 'status', [5, '6'], 'ORDER_CLOSED');
}

it('hands a context-aware subscriber its attempts, waits, first wait and park start instead of calling handle()', function () {
    $subscriber = new AfinaContextSubscriber(fn ($record, $context, int $call) => match ($call) {
        1 => DeliveryOutcome::retry('down'),
        2 => afinaParkOutcome('p-1'),
        default => DeliveryOutcome::succeeded(),
    });
    $this->subscriptions->register($subscriber);
    $eventId = ($this->publish)();
    $worker = ($this->worker)();

    $worker->run();
    Carbon::setTestNow(Carbon::parse(afinaParkRow('ctx', $eventId)->next_at));
    $worker->run();
    $parkedAt = Carbon::now();
    Carbon::setTestNow(Carbon::parse(afinaParkRow('ctx', $eventId)->next_at));
    $worker->run();

    [$first, $second, $third] = $subscriber->contexts;

    expect($subscriber->plainCalled)->toBeFalse()
        ->and($first)->toMatchObject(['deliveryId' => afinaParkRow('ctx', $eventId)->id, 'attempts' => 1, 'waits' => 0, 'parkedAt' => null, 'parkChecks' => 0, 'lane' => 'live'])
        ->and($second)->toMatchObject(['attempts' => 2, 'parkedAt' => null])
        ->and($third->attempts)->toBe(2)
        ->and($third->parkChecks)->toBe(1)
        ->and($third->parkedAt?->getTimestamp())->toBe($parkedAt->getTimestamp())
        ->and(afinaParkRow('ctx', $eventId)->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('reports the counted waits and the first wait time in the context', function () {
    $subscriber = new AfinaContextSubscriber(fn ($record, $context, int $call) => $call === 1
        ? DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'later', 30) : DeliveryOutcome::succeeded());
    $this->subscriptions->register($subscriber);
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $waitedAt = Carbon::now();

    $worker->run();
    Carbon::setTestNow(Carbon::parse(afinaParkRow('ctx', $eventId)->next_at));
    $worker->run();

    expect($subscriber->contexts[1])->toMatchObject(['waits' => 1, 'attempts' => 1])
        ->and($subscriber->contexts[1]->firstWaitAt?->getTimestamp())->toBe($waitedAt->getTimestamp());
});

it('wakes a park at its wake time instead of the safety recheck, earlier on an event, never after the deadline', function () {
    $wakeAt = Carbon::now()->addHours(14)->addMinutes(5);
    $calls = 0;
    ($this->subscribe)('erp', function (IntegrationEvent $event) use ($wakeAt, &$calls) {
        $calls += $event->event_type === 'OrderCreated' ? 1 : 0;

        return DeliveryOutcome::park('AWAITING_CUTOFF', 'after the cut-off', afinaParkSubject('p-1'), wakeAt: $wakeAt);
    });
    $eventId = ($this->publish)();
    $worker = ($this->worker)();

    $worker->run();
    $row = afinaParkRow('erp', $eventId);

    expect(Carbon::parse($row->next_at)->equalTo($wakeAt))->toBeTrue()
        ->and($row->park_checks)->toBe(0);

    // Nothing runs it before then: a minute later is not the recheck.
    Carbon::setTestNow(Carbon::now()->addMinutes(1));
    expect($worker->run()->claimed)->toBe(0);

    // An event of the subject still wakes it earlier.
    $this->publisher->publish(afinaParkEvent('p-1', 'payment', 'PaymentRecorded'));
    $worker->run();
    expect($calls)->toBe(2)->and(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED);

    // A wake time after the deadline waits only until the deadline.
    ($this->subscribe)('late', fn () => DeliveryOutcome::park('AWAITING_CUTOFF', 'x', [], Carbon::now()->addHour(), wakeAt: Carbon::now()->addDays(3)));
    $late = ($this->publish)('2002');
    $worker->run();
    expect(Carbon::parse(afinaParkRow('late', $late)->next_at)->equalTo(Carbon::now()->addHour()))->toBeTrue();
});

it('ignores a wake time in the past and falls back to the safety recheck', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_CUTOFF', 'x', [], wakeAt: Carbon::now()->subMinute()));
    $eventId = ($this->publish)();

    ($this->worker)()->run();
    $row = afinaParkRow('erp', $eventId);

    expect(Carbon::parse($row->next_at)->equalTo(Carbon::now()->addMinute()))->toBeTrue()->and($row->park_checks)->toBe(1);
});

it('builds a park release, adds its subject to the wake subjects and refuses a bad one', function () {
    $release = afinaOrderRelease();
    $outcome = DeliveryOutcome::park('AWAITING_INVOICE', 'x', afinaParkSubject('p-1'), release: $release);

    expect(array_map(static fn (Subject $s) => $s->key(), $outcome->wakeOn))->toBe(['shop/payment/p-1', 'shop/order/o-1'])
        ->and($release->values)->toBe(['5', '6'])
        ->and($release->matches(['status' => 5]))->toBeTrue()
        ->and($release->matches(['status' => '6']))->toBeTrue()
        ->and($release->matches(['status' => 4]))->toBeFalse()
        ->and($release->matches([]))->toBeFalse()
        ->and(Elcreator\aFina\Delivery\ParkRelease::when(afinaParkSubject('o', 'order'), ['OrderUpdated'], 'meta.final', [true], 'DONE')->matches(['meta' => ['final' => true]]))->toBeTrue()
        ->and(Elcreator\aFina\Delivery\ParkRelease::fromStored(json_encode($release->toArray())))->toEqual($release)
        ->and(Elcreator\aFina\Delivery\ParkRelease::fromStored('{"code":"x"}'))->toBeNull()
        ->and(fn () => Elcreator\aFina\Delivery\ParkRelease::when(afinaParkSubject(), [], 'status', [1], 'DONE'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Elcreator\aFina\Delivery\ParkRelease::when(afinaParkSubject(), ['OrderUpdated'], 'status', [], 'DONE'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Elcreator\aFina\Delivery\ParkRelease::when(afinaParkSubject(), ['OrderUpdated'], 'a..b', [1], 'DONE'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Elcreator\aFina\Delivery\ParkRelease::when(afinaParkSubject(), ['OrderUpdated'], 'status', [1], 'done'))->toThrow(InvalidArgumentException::class);
});

it('completes a release whose wake row removal gives up on a lock wait, leaving the delivery succeeded', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_INVOICE', 'The order is not invoiced yet.', [], release: afinaOrderRelease()));
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $worker = ($this->worker)();
    $worker->run();
    $this->publisher->publish(afinaOrderStatusEvent('o-1', 5));
    $thrown = false;
    DB::listen(function ($query) use (&$thrown) {
        if (!$thrown && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'delete') && str_contains(afinaPlainSql($query->sql), 'afina_delivery_wakes')) {
            $thrown = true;

            throw new Illuminate\Database\QueryException('sqlite', $query->sql, $query->bindings,
                new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        }
    });

    $worker->run();

    expect($thrown)->toBeTrue()
        ->and(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('releases a parked delivery as done without calling the subscriber once its order reaches a final status', function () {
    $sub = ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_INVOICE', 'The order is not invoiced yet.', [], release: afinaOrderRelease()));
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $worker = ($this->worker)();

    $worker->run();
    expect(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED);

    // A status that is not final wakes it, and it parks again.
    $this->publisher->publish(afinaOrderStatusEvent('o-1', 3));
    $worker->run();
    expect(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED)->and(count(array_keys($sub->seen, $eventId, true)))->toBe(2);

    $closing = $this->publisher->publish(afinaOrderStatusEvent('o-1', 5))->record->event->event_id;
    $report = $worker->run();
    $row = afinaParkRow('erp', $eventId);

    expect($report->succeeded)->toBeGreaterThanOrEqual(1)
        ->and(count(array_keys($sub->seen, $eventId, true)))->toBe(2)
        ->and($row)->toMatchObject(['status' => DeliveryStatus::SUCCEEDED, 'answer' => DeliveryAnswer::NOT_HELD, 'attempts' => 0,
            'last_error' => null, 'error_code' => null, 'park_code' => 'AWAITING_INVOICE'])
        ->and(json_decode($row->remote_receipt, true))->toBe(['released' => ['code' => 'ORDER_CLOSED', 'event_id' => $closing, 'event_type' => 'OrderUpdated']])
        ->and(json_decode($row->park_release, true)['code'])->toBe('ORDER_CLOSED')
        ->and($row->completed_at)->not->toBeNull()
        ->and(DB::table('afina_delivery_wakes')->where('delivery_id', $row->id)->count())->toBe(0);
});

it('releases at the park itself when the order became final while the subscriber ran', function () {
    $calls = 0;
    ($this->subscribe)('erp', function (IntegrationEvent $event) use (&$calls) {
        if ($event->event_type !== 'RefundCreated') {
            return DeliveryOutcome::succeeded();
        }

        if (++$calls === 2) {
            $this->publisher->publish(afinaOrderStatusEvent('o-1', 6));
        }

        return DeliveryOutcome::park('AWAITING_INVOICE', 'x', [], release: afinaOrderRelease());
    });
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $worker = ($this->worker)();

    $worker->run();
    expect(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED);

    Carbon::setTestNow(Carbon::parse(afinaParkRow('erp', $eventId)->next_at));
    $worker->run();
    $row = afinaParkRow('erp', $eventId);

    expect($row->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($calls)->toBe(2)
        ->and(json_decode($row->remote_receipt, true)['released']['code'])->toBe('ORDER_CLOSED');
});

it('does not release when the order was reopened after a final status', function () {
    $sub = ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_INVOICE', 'x', [], release: afinaOrderRelease()));
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $worker = ($this->worker)();
    $worker->run();

    $this->publisher->publish(afinaOrderStatusEvent('o-1', 5));
    $this->publisher->publish(afinaOrderStatusEvent('o-1', 2));
    $worker->run();

    expect(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED)->and(count(array_keys($sub->seen, $eventId, true)))->toBe(2);
});

/** Publishes the event once, right after the first release check reads the order's latest event. */
function afinaReopenAfterReleaseCheck(Closure $publish): Closure
{
    $armed = true;
    DB::listen(function ($query) use (&$armed, $publish) {
        if ($armed && str_contains(afinaPlainSql($query->sql), 'afina_events') && str_contains(afinaPlainSql($query->sql), 'source_entity_type') && str_contains(afinaPlainSql($query->sql), 'stream_seq desc')) {
            $armed = false;
            $publish();
        }
    });

    return static function () use (&$armed): bool {
        return !$armed;
    };
}

it('does not release a parked delivery when the order is reopened between the release check and the release', function () {
    $sub = ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_INVOICE', 'x', [], release: afinaOrderRelease()));
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $worker = ($this->worker)();
    $worker->run();
    $this->publisher->publish(afinaOrderStatusEvent('o-1', 5));
    $fired = afinaReopenAfterReleaseCheck(fn () => $this->publisher->publish(afinaOrderStatusEvent('o-1', 2)));

    $worker->run();

    expect($fired())->toBeTrue()
        ->and(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED)
        ->and(count(array_keys($sub->seen, $eventId, true)))->toBe(2)
        // The reopening event found the delivery running, so the park is due at once.
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->lessThanOrEqualTo(Carbon::now()))->toBeTrue();
});

it('runs the subscriber instead of releasing at the claim when the release recheck gives up on a lock wait', function () {
    $sub = ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_INVOICE', 'x', [], release: afinaOrderRelease()));
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $worker = ($this->worker)();
    $worker->run();
    $this->publisher->publish(afinaOrderStatusEvent('o-1', 5));
    $thrown = false;
    $reads = 0;
    DB::listen(function ($query) use (&$thrown, &$reads) {
        // The claim reads the stream counter first; the second read is the release's lock.
        if (!$thrown && str_contains(afinaPlainSql($query->sql), 'afina_sequences') && $query->bindings === [OutboxPublisher::STREAM] && ++$reads === 2) {
            $thrown = true;

            throw new Illuminate\Database\QueryException('sqlite', $query->sql, $query->bindings,
                new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        }
    });

    $worker->run();

    expect($thrown)->toBeTrue()
        // The subscriber ran again; its park then released at once, the lock being free by then.
        ->and(count(array_keys($sub->seen, $eventId, true)))->toBe(2)
        ->and(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('does not release at the park when the order is reopened between the release check and the release', function () {
    $this->publisher->publish(afinaOrderStatusEvent('o-1', 6));
    $sub = ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_INVOICE', 'x', [], release: afinaOrderRelease()));
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $fired = afinaReopenAfterReleaseCheck(fn () => $this->publisher->publish(afinaOrderStatusEvent('o-1', 2)));

    ($this->worker)()->run();
    $row = afinaParkRow('erp', $eventId);

    expect($fired())->toBeTrue()
        ->and($row->status)->toBe(DeliveryStatus::PARKED)
        ->and($row->remote_receipt)->toBeNull()
        ->and(count(array_keys($sub->seen, $eventId, true)))->toBe(1)
        ->and(Carbon::parse($row->next_at)->lessThanOrEqualTo(Carbon::now()))->toBeTrue();
});

it('releases at the first park when the order was final before the delivery\'s own event', function () {
    $this->publisher->publish(afinaOrderStatusEvent('o-1', 6));
    $sub = ($this->subscribe)('erp', fn () => DeliveryOutcome::park('AWAITING_INVOICE', 'x', [], release: afinaOrderRelease()));
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;

    ($this->worker)()->run();
    $row = afinaParkRow('erp', $eventId);

    expect($row->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($row->park_code)->toBe('AWAITING_INVOICE')
        ->and($row->answer)->toBe(DeliveryAnswer::NOT_HELD)
        ->and(count(array_keys($sub->seen, $eventId, true)))->toBe(1);
});

it('releases parked deliveries of a batch subscriber at the claim without calling it', function () {
    $sub = new class () implements BatchRecordSubscriberInterface {
        public int $batches = 0;

        public function id(): string
        {
            return 'erp-batch-release';
        }

        public function eventTypes(): array
        {
            return ['RefundCreated'];
        }

        public function handle(IntegrationEvent $event): DeliveryOutcome
        {
            return self::outcome();
        }

        public function handleRecord(EventRecord $record): DeliveryOutcome
        {
            return self::outcome();
        }

        public function maxBatchSize(): int
        {
            return 10;
        }

        public function handleBatch(array $records): array
        {
            $this->batches++;

            return array_combine(array_map(static fn (EventRecord $r) => $r->event->event_id, $records), array_map(static fn () => self::outcome(), $records));
        }

        private static function outcome(): DeliveryOutcome
        {
            return DeliveryOutcome::park('AWAITING_INVOICE', 'x', [], release: afinaOrderRelease());
        }
    };
    $this->subscriptions->register($sub);
    $eventId = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $worker = ($this->worker)();
    $worker->run();

    $this->publisher->publish(afinaOrderStatusEvent('o-1', 5));
    $worker->run();

    expect(afinaParkRow('erp-batch-release', $eventId)->status)->toBe(DeliveryStatus::SUCCEEDED)->and($sub->batches)->toBe(1);
});

// ---------------------------------------------------------------- a wake while running (K63)

it('makes a park due at once when the package wakes its subject while the delivery runs again, and clears the mark', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $worker->run();
    afinaAdvance(60);
    $lease = $worker->claimNext();

    expect($this->parking->wake(afinaParkSubject('p-1')))->toBe(0)
        ->and(afinaParkRow('erp', $eventId)->wake_pending_at)->not->toBeNull()
        ->and($worker->complete($lease, afinaParkOutcome('p-1')))->toBe(DeliveryStatus::PARKED);
    $row = afinaParkRow('erp', $eventId);

    expect(Carbon::parse($row->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and($row->wake_pending_at)->toBeNull()
        ->and($row->park_code)->toBe('AWAITING_PAYMENT_RECORD');

    // Without a wake the same park waits for its recheck.
    $lease = $worker->claimNext();
    $worker->complete($lease, afinaParkOutcome('p-1'));

    expect(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->greaterThan(Carbon::now()))->toBeTrue();
});

it('makes a first park due at once after wakeParked found the delivery running, recorded as a deferred wake', function () {
    $ops = $this->ops;
    ($this->subscribe)('erp', function () use ($ops) {
        // A repeat during the same run marks nothing more and records nothing.
        expect($ops->wakeParked('erp'))->toBe(0)
            ->and($ops->wakeParked('erp'))->toBe(0);

        return afinaParkOutcome('p-1');
    });
    $eventId = ($this->publish)();

    ($this->worker)()->run();
    $row = afinaParkRow('erp', $eventId);

    expect($row->status)->toBe(DeliveryStatus::PARKED)
        ->and(Carbon::parse($row->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and($row->wake_pending_at)->toBeNull()
        ->and(DB::table('afina_delivery_actions')->get(['action', 'from_status', 'actor_id', 'affected', 'scope'])->map(fn ($r) => (array) $r)->all())->toBe([
            ['action' => 'wake_deferred', 'from_status' => 'running', 'actor_id' => 'afina', 'affected' => 1, 'scope' => 'consumers=erp'],
        ]);
});

it('marks a running delivery of the subject\'s own event on an operator wake, counted apart from the deliveries made due', function () {
    $ops = $this->ops;
    ($this->subscribe)('erp', function (IntegrationEvent $e) use ($ops) {
        expect($ops->wake(Subject::of(afinaParkSubject('1001', 'order')), 'manager:5', 'order fixed', 'erp'))->toBe(0);

        return afinaParkOutcome('p-1');
    });
    $eventId = ($this->publish)();

    ($this->worker)()->run();

    expect(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(DB::table('afina_delivery_actions')->orderBy('action')->pluck('affected', 'action')->all())->toBe(['wake' => 0, 'wake_deferred' => 1]);
});

it('ends the mark with any other outcome: a retry, a parked_expired death and a release', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $mark = fn () => Parking::markPending(DB::connection(), [afinaParkRow('erp', $eventId)->id], Carbon::now());

    $lease = $worker->claimNext();
    expect($mark())->toBe(1)
        ->and($mark())->toBe(0)
        ->and($worker->complete($lease, DeliveryOutcome::retry('ERP busy')))->toBe(DeliveryStatus::RETRY)
        ->and(afinaParkRow('erp', $eventId)->wake_pending_at)->toBeNull();

    $other = ($this->publish)('2002');
    afinaAdvance(3600);
    DB::table('afina_deliveries')->where('event_id', $eventId)->update(['next_at' => Carbon::now()->addDay()]);
    $lease = $worker->claimNext();
    Parking::markPending(DB::connection(), [$lease->deliveryId], Carbon::now());
    expect($lease->eventId)->toBe($other)
        ->and($worker->complete($lease, DeliveryOutcome::succeeded()))->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaParkRow('erp', $other)->wake_pending_at)->toBeNull();
    DB::table('afina_deliveries')->where('event_id', $eventId)->update(['next_at' => Carbon::now()]);

    afinaAdvance(3600);
    $worker->run();
    afinaAdvance(91 * 86400);
    $lease = $worker->claimNext();
    $mark();
    expect($worker->complete($lease, afinaParkOutcome('p-1')))->toBe(DeliveryStatus::DEAD)
        ->and(afinaParkRow('erp', $eventId))->toMatchObject(['error_code' => 'PARKED_EXPIRED', 'wake_pending_at' => null]);

    $refund = $this->publisher->publish(afinaParkEvent('r-1', 'refund', 'RefundCreated'))->record->event->event_id;
    $this->publisher->publish(afinaOrderStatusEvent('o-1', 6));
    DB::table('afina_deliveries')->where('event_id', '!=', $refund)->where('status', '!=', DeliveryStatus::DEAD)->update(['status' => DeliveryStatus::SUCCEEDED]);
    $lease = $worker->claimNext();
    Parking::markPending(DB::connection(), [$lease->deliveryId], Carbon::now());

    expect($worker->complete($lease, DeliveryOutcome::park('AWAITING_INVOICE', 'x', [], release: afinaOrderRelease())))->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaParkRow('erp', $refund)->wake_pending_at)->toBeNull();
});

it('does not carry a mark over to the next lease when the marked lease ran out', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $first = $worker->claimNext();
    Parking::markPending(DB::connection(), [$first->deliveryId], Carbon::now());
    afinaAdvance(61);

    $second = $worker->claimNext();

    expect($second->token)->not->toBe($first->token)
        ->and(afinaParkRow('erp', $eventId)->wake_pending_at)->toBeNull()
        ->and($worker->complete($first, afinaParkOutcome('p-1')))->toBe(DeliveryWorker::FENCED)
        ->and($worker->complete($second, afinaParkOutcome('p-1')))->toBe(DeliveryStatus::PARKED)
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->greaterThan(Carbon::now()))->toBeTrue();
});

it('keeps a mark set under the current lease when an older lease completes late, and honours it at its park', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $first = $worker->claimNext();
    afinaAdvance(61);
    $second = $worker->claimNext();
    Parking::markPending(DB::connection(), [$second->deliveryId], Carbon::now());

    expect($worker->complete($first, DeliveryOutcome::succeeded()))->toBe(DeliveryWorker::FENCED)
        ->and(afinaParkRow('erp', $eventId)->wake_pending_at)->not->toBeNull()
        ->and($worker->complete($second, afinaParkOutcome('p-1')))->toBe(DeliveryStatus::PARKED)
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
});

it('wakes a delivery that parks between the wake\'s read of running deliveries and its mark', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $lease = $worker->claimNext();
    $parked = false;
    DB::listen(function ($query) use (&$parked, $worker, $lease) {
        // A server grammar wraps the parts of a union in parentheses.
        if (!$parked && str_starts_with(ltrim(strtolower($query->sql), '('), 'select') && in_array(DeliveryStatus::RUNNING, $query->bindings, true)) {
            $parked = true;
            $worker->complete($lease, afinaParkOutcome('p-1'));
        }
    });

    expect($this->ops->wakeParked('erp'))->toBe(1)
        ->and($parked)->toBeTrue()
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
});

it('wakes a delivery that parks between a read of parked and of running candidates', function (string $how) {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $lease = $worker->claimNext();
    $parked = false;
    // Parks right after the first candidate read that looks for parked deliveries, as another worker could.
    DB::listen(function ($query) use (&$parked, $worker, $lease) {
        if (!$parked && str_starts_with(ltrim(strtolower($query->sql), '('), 'select') && str_contains($query->sql, 'afina_deliveries')
            && in_array(DeliveryStatus::PARKED, $query->bindings, true)) {
            $parked = true;
            $worker->complete($lease, afinaParkOutcome('p-1'));
        }
    });

    $woken = $how === 'wakeParked'
        ? $this->ops->wakeParked('erp')
        : $this->ops->wake(Subject::of(afinaParkSubject('1001', 'order')), 'manager:5', 'order fixed', 'erp');

    expect($woken)->toBe(1)
        ->and($parked)->toBeTrue()
        ->and(afinaParkRow('erp', $eventId)->status)->toBe(DeliveryStatus::PARKED)
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
})->with(['wakeParked', 'wake']);

it('marks running deliveries past the first batch when wakeParked is called again', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));

    for ($i = 0; $i <= DeliveryOperations::WAKE_PARKED_BATCH; $i++) {
        ($this->publish)('e-' . $i);
    }

    DB::table('afina_deliveries')->update(['status' => DeliveryStatus::RUNNING, 'lease_token' => 't', 'lease_until' => Carbon::now()->addMinute()]);
    $this->ops->wakeParked('erp');
    $this->ops->wakeParked('erp');

    expect(DB::table('afina_deliveries')->whereNull('wake_pending_at')->count())->toBe(0)
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake_deferred')->pluck('affected')->map(fn ($n) => (int) $n)->all())
        ->toEqualCanonicalizing([DeliveryOperations::WAKE_PARKED_BATCH, 1]); // ids are random: no order
});

it('drains every running and parked batch of a consumer in one automatic wake', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));

    for ($i = 0; $i <= DeliveryOperations::WAKE_PARKED_BATCH; $i++) {
        ($this->publish)('r-' . $i);
    }

    DB::table('afina_deliveries')->update(['status' => DeliveryStatus::RUNNING, 'lease_token' => 't', 'lease_until' => Carbon::now()->addMinute()]);

    for ($i = 0; $i <= DeliveryOperations::WAKE_PARKED_BATCH; $i++) {
        ($this->publish)('p-' . $i);
    }

    DB::table('afina_deliveries')->where('status', '!=', DeliveryStatus::RUNNING)
        ->update(['status' => DeliveryStatus::PARKED, 'next_at' => Carbon::now()->addDay()]);

    expect($this->ops->wakeParkedFor($this->subscriptions, '', 'live', 'mapping_saved'))->toBe(DeliveryOperations::WAKE_PARKED_BATCH + 1)
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::RUNNING)->whereNull('wake_pending_at')->count())->toBe(0)
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::PARKED)->where('next_at', '>', Carbon::now())->count())->toBe(0);
});

it('wakes parked deliveries in the same call when a full batch of running ones is marked', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $parked = ($this->publish)('parked');
    ($this->worker)()->run();

    for ($i = 0; $i < DeliveryOperations::WAKE_PARKED_BATCH; $i++) {
        ($this->publish)('e-' . $i);
    }

    DB::table('afina_deliveries')->where('event_id', '!=', $parked)
        ->update(['status' => DeliveryStatus::RUNNING, 'lease_token' => 't', 'lease_until' => Carbon::now()->addMinute()]);

    expect($this->ops->wakeParked('erp'))->toBe(1)
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::RUNNING)->whereNull('wake_pending_at')->count())->toBe(0);
});

it('leaves running deliveries unmarked by the outbox, whose events the park catches by the stream position', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $worker->run();
    afinaAdvance(60);
    $lease = $worker->claimNext();

    ($this->publish)('p-1', 'payment');

    expect(afinaParkRow('erp', $eventId)->wake_pending_at)->toBeNull()
        ->and($worker->complete($lease, afinaParkOutcome('p-1')))->toBe(DeliveryStatus::PARKED)
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
});

// ---------------------------------------------------------------- non-event wake signals (K63b)
it('makes a first park due at once when its subject is woken during the run, before the index has the delivery', function (string $at) {
    $parking = $this->parking;
    $woken = null;
    $wake = function () use ($parking, &$woken) {
        $woken ??= $parking->wake(afinaParkSubject('rv-1', 'review'));
    };
    ($this->subscribe)('erp', function () use ($at, $wake) {
        if ($at === 'during the run') {
            $wake();
        }

        return afinaParkOutcome(afinaParkSubject('rv-1', 'review'));
    });
    $eventId = ($this->publish)();
    DB::listen(function ($query) use ($at, $wake, &$woken) {
        $sql = afinaPlainSql(strtolower($query->sql));

        if ($woken === null && match ($at) {
            // After the PARKED update, before the wake rows are written (Parking::remember() reads the stored ones first).
            'after the park update' => str_starts_with($sql, 'select') && str_contains($sql, 'afina_delivery_wakes') && str_contains($sql, 'delivery_id = ?'),
            // After the wake rows are written, before the barrier and the signal check.
            'after the wake rows' => str_starts_with($sql, 'insert') && str_contains($sql, 'afina_delivery_wakes'),
            default => false,
        }) {
            $wake();
        }
    });

    expect(($this->worker)()->run()->parked)->toBe(1)
        ->and($woken)->toBe($at === 'after the wake rows' ? 1 : 0)
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
})->with(['during the run', 'after the park update', 'after the wake rows']);

it('numbers the signal under the counter row before it reads the wake rows', function () {
    $log = [];
    DB::listen(function ($query) use (&$log) {
        $sql = afinaPlainSql(strtolower($query->sql));
        $log[] = match (true) {
            str_starts_with($sql, 'update afina_sequences') => 'counter',
            str_starts_with($sql, 'insert into afina_wake_signals') => 'signal',
            str_starts_with($sql, 'select') && str_contains($sql, 'afina_delivery_wakes') => 'index',
            default => null,
        };
    });

    $this->parking->wake(afinaParkSubject('rv-1', 'review'));

    expect(array_values(array_filter($log)))->toBe(['counter', 'signal', 'index']);
});

it('numbers a signal in a transaction of its own, so concurrent wakes outside one never take the same number', function () {
    $levels = [];
    DB::listen(function ($query) use (&$levels) {
        $sql = afinaPlainSql(strtolower($query->sql));

        if (str_starts_with($sql, 'update afina_sequences') || str_starts_with($sql, 'select value from afina_sequences')
            || str_starts_with($sql, 'insert into afina_wake_signals')) {
            $levels[] = $query->connection->transactionLevel();
        }
    });

    $this->parking->wake(afinaParkSubject('rv-1', 'review'));

    expect($levels)->toBe([1, 1, 1])
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('makes a first park due at once after an operator woke its subject during the run', function () {
    $ops = $this->ops;
    ($this->subscribe)('erp', function () use ($ops) {
        $ops->wake(Subject::of(afinaParkSubject('rv-1', 'review')), 'op-1', 'Review closed');

        return afinaParkOutcome(afinaParkSubject('rv-1', 'review'));
    });
    $eventId = ($this->publish)();
    ($this->worker)()->run();

    expect(DB::table('afina_wake_signals')->count())->toBe(1)
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBeTrue();
});

it('ignores a wake signal committed before the claim, which the run has seen', function () {
    ($this->subscribe)('erp', fn () => afinaParkOutcome('p-1'));
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $worker->run();
    expect($this->parking->wake(afinaParkSubject('rv-1', 'review')))->toBe(0);
    afinaAdvance(60);

    $lease = $worker->claimNext();

    expect($worker->complete($lease, afinaParkOutcome(afinaParkSubject('rv-1', 'review'))))->toBe(DeliveryStatus::PARKED)
        ->and(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->greaterThan(Carbon::now()))->toBeTrue();
});

it('honours the consumer of a wake signal', function (?string $consumer, bool $due) {
    $parking = $this->parking;
    ($this->subscribe)('erp', function () use ($parking, $consumer) {
        $parking->wake(afinaParkSubject('rv-1', 'review'), $consumer);

        return afinaParkOutcome(afinaParkSubject('rv-1', 'review'));
    });
    $eventId = ($this->publish)();
    ($this->worker)()->run();

    expect(Carbon::parse(afinaParkRow('erp', $eventId)->next_at)->equalTo(Carbon::now()))->toBe($due);
})->with([
    'any consumer' => [null, true],
    'this consumer' => ['erp', true],
    'another consumer' => ['crm', false],
]);

it('numbers a signal for each non-event wake, and none for an outbox event, whose park check is the stream position', function () {
    ($this->publish)('p-1', 'payment');
    expect(DB::table('afina_wake_signals')->count())->toBe(0);

    $this->parking->wake(afinaParkSubject('rv-1', 'review'));
    $this->parking->wake(afinaParkSubject('rv-2', 'review'), 'erp');

    expect(DB::table('afina_wake_signals')->orderBy('seq')->get(['seq', 'subject_key', 'consumer_id'])->map(fn ($r) => (array) $r)->all())->toBe([
        ['seq' => 1, 'subject_key' => Subject::of(afinaParkSubject('rv-1', 'review'))->key(), 'consumer_id' => null],
        ['seq' => 2, 'subject_key' => Subject::of(afinaParkSubject('rv-2', 'review'))->key(), 'consumer_id' => 'erp'],
    ])->and((int) DB::table('afina_sequences')->where('name', Parking::SIGNALS)->value('value'))->toBe(2);
});

it('prunes wake signals older than a lease plus a day from the worker, at most hourly and in batches', function () {
    $signal = fn (int $seq, int $ageSeconds) => DB::table('afina_wake_signals')->insert(['seq' => $seq, 'subject_key' => 'shop|review|rv-' . $seq,
        'consumer_id' => null, 'woken_at' => Carbon::now()->subSeconds($ageSeconds)]);
    $seqs = fn () => DB::table('afina_wake_signals')->orderBy('seq')->pluck('seq')->map(fn ($s) => (int) $s)->all();
    // The test worker's lease is 60 seconds.
    $signal(1, 86400 + 61);
    $signal(2, 86400 + 59);
    $worker = ($this->worker)();

    $worker->run();
    expect($seqs())->toBe([2]);

    $signal(3, 86400 * 3);
    afinaAdvance(3599);
    $worker->run();
    expect($seqs())->toBe([2, 3]);

    afinaAdvance(1);
    $worker->run();
    expect($seqs())->toBe([]);

    foreach ([4, 5, 6] as $seq) {
        $signal($seq, 10);
    }

    expect(Parking::pruneSignals(DB::connection(), Carbon::now(), 2))->toBe(2)
        ->and($seqs())->toBe([6]);
});

it('prunes a backlog of expired wake signals in several batches per run, and continues at the next run past the cap', function () {
    $old = Carbon::now()->subDays(2);
    $insert = function (int $from, int $to) use ($old) {
        foreach (array_chunk(range($from, $to), 400) as $chunk) {
            DB::table('afina_wake_signals')->insert(array_map(fn (int $seq) => ['seq' => $seq, 'subject_key' => 'shop|review|rv-' . $seq,
                'consumer_id' => null, 'woken_at' => $old], $chunk));
        }
    };
    $worker = ($this->worker)();

    $insert(1, 2500);
    $worker->run();
    expect(DB::table('afina_wake_signals')->count())->toBe(0);

    // Ten batches of 1,000 per run: the rest goes at the next run, not an hour later.
    afinaAdvance(3600);
    $insert(2501, 12505);
    $worker->run();
    expect(DB::table('afina_wake_signals')->count())->toBe(5);

    $worker->run();
    expect(DB::table('afina_wake_signals')->count())->toBe(0);
});

it('migrates the wake signals idempotently, keeping the counter', function () {
    $migration = require afinaPath('database/migrations/2026_12_24_000064_create_afina_wake_signals.php');
    $this->parking->wake(afinaParkSubject('rv-1', 'review'));

    $migration->up();
    $migration->down();

    expect(Schema::hasTable('afina_wake_signals'))->toBeTrue()
        ->and(DB::table('afina_wake_signals')->count())->toBe(1)
        ->and((int) DB::table('afina_sequences')->where('name', Parking::SIGNALS)->value('value'))->toBe(1);
});
