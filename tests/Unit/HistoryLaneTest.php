<?php

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Console\DeliverCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryAnswer;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryLane;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\HistoryLane;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Transport\EventBatch;
use Elcreator\aFina\Transport\EventReceipt;
use Elcreator\aFina\Transport\HistoryAlreadyDecidedException;
use Elcreator\aFina\Transport\HistoryDecision;
use Elcreator\aFina\Transport\RemoteBackfill;
use Elcreator\aFina\Transport\RemoteDeliverySubscriber;
use Elcreator\aFina\Transport\RemoteTransportInterface;
use Elcreator\aFina\Transport\TransportAcknowledgement;
use Elcreator\aFina\Transport\TransportCapabilities;
use Elcreator\aFina\Transport\TransportHealth;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Records each push with its lane and the test clock; answers through a closure, accepting by default. */
final class AfinaLaneTransport implements RemoteTransportInterface
{
    /** @var list<array{lane: string, ids: list<string>, at: int}> */
    public array $pushes = [];

    public ?Closure $answer = null;

    public function capabilities(): TransportCapabilities
    {
        return new TransportCapabilities(true, 500, ['events.push']);
    }

    public function push(EventBatch $batch): TransportAcknowledgement
    {
        $this->pushes[] = ['lane' => $batch->lane, 'ids' => $batch->eventIds(), 'at' => Carbon::now()->getTimestamp()];

        return $this->answer !== null
            ? ($this->answer)($batch)
            : new TransportAcknowledgement(true, array_map(static fn (string $id) => new EventReceipt($id, EventReceipt::ACCEPTED, '', 1, 'sha256:a'), $batch->eventIds()));
    }

    public function health(): TransportHealth
    {
        return new TransportHealth(TransportHealth::OK);
    }

    /** @return list<int> records per push of the lane */
    public function sizes(string $lane): array
    {
        return array_values(array_map(static fn (array $p) => count($p['ids']), array_filter($this->pushes, static fn (array $p) => $p['lane'] === $lane)));
    }
}

final class AfinaLaneLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /** @return list<array<string, mixed>> contexts of the message */
    public function contexts(string $message): array
    {
        return array_values(array_map(static fn (array $r) => $r['context'], array_filter($this->records, static fn (array $r) => $r['message'] === $message)));
    }
}

function afinaLaneEvent(int $n, ?string $entityId = null): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => sprintf('0192a4f0-7c1e-7d3a-9b1e-%012x', $n),
        'event_type' => 'OrderPlaced',
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => 'order',
        'source_entity_id' => $entityId ?? "order-{$n}",
        'occurred_at' => '2026-12-07T10:00:00.000Z',
        'recorded_at' => '2026-12-07T10:00:00.000Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => ['status' => 'paid'],
    ]);
}

function afinaLaneRow(string $eventId): ?object
{
    return DB::table('afina_deliveries')->where('event_id', $eventId)->where('consumer_id', 'remote')->first();
}

/** Remote rows by lane and status, e.g. ['history' => ['queued' => 3]]. */
function afinaLaneCounts(): array
{
    $counts = [];

    foreach (DB::table('afina_deliveries')->where('consumer_id', 'remote')->get(['lane', 'status']) as $row) {
        $counts[$row->lane][$row->status] = ($counts[$row->lane][$row->status] ?? 0) + 1;
    }

    ksort($counts);

    return $counts;
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-07 10:00:00');
    $this->transport = new AfinaLaneTransport();
    $this->logger = new AfinaLaneLogger();
    $this->checkpoints = new CheckpointRepository();
    // Before the connection: no remote consumer, so events get no remote rows.
    $this->offline = new OutboxPublisher(new SubscriptionRegistry(), 'eu');
    $this->subscriptions = new SubscriptionRegistry();
    $this->subscriber = fn (int $batch = 100, int $linger = 30) => $this->subscriptions->register(new RemoteDeliverySubscriber($this->transport, $batch, $linger), '', SubscriptionRegistry::ALL);
    ($this->subscriber)();
    $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
    $this->backfill = fn (int $chunk = 200, int $maxEvents = 10000) => new RemoteBackfill(
        $this->subscriptions, $this->transport, $this->checkpoints, $maxEvents, 30, null, $chunk, 30, $this->logger, 300,
    );
    $this->pauses = new ConsumerPauses(3, 300, 300, $this->logger);
    $this->lane = fn (int $perMinute = 60) => new HistoryLane($perMinute, $this->logger);
    $this->worker = fn (?RemoteBackfill $backfill = null, ?HistoryLane $lane = null) => new DeliveryWorker(
        $this->subscriptions,
        new EventStore(),
        new Backoff(3, 30, 3600, static fn (int $min, int $max) => $max),
        new Heartbeat(),
        60,
        50,
        null,
        null,
        $backfill ?? ($this->backfill)(),
        $this->pauses,
        $lane ?? ($this->lane)(),
    );
    $this->old = function (int $from, int $to, int $daysAgo): array {
        $ids = [];

        foreach (range($from, $to) as $n) {
            $ids[] = $this->offline->publish(afinaLaneEvent($n))->record->event->event_id;
        }

        DB::table('afina_events')->whereIn('event_id', $ids)->update(['created_at' => Carbon::now()->subDays($daysAgo)]);

        return $ids;
    };
    $this->live = fn (int $n, ?string $entity = null) => $this->publisher->publish(afinaLaneEvent($n, $entity))->record->event->event_id;
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates no history before a decision, while current events go', function () {
    ($this->old)(1, 5, 2);
    $worker = ($this->worker)();
    $live = ($this->live)(6);

    $worker->run();

    expect($this->transport->pushes)->toHaveCount(1)
        ->and($this->transport->pushes[0])->toMatchArray(['lane' => 'live', 'ids' => [$live]])
        ->and(afinaLaneCounts())->toBe(['live' => ['succeeded' => 1]])
        ->and(($this->backfill)()->history())->toBeNull()
        ->and(DB::table('afina_checkpoints')->count())->toBe(0);
});

it('sends no older event after none, and records who decided what and when', function () {
    ($this->old)(1, 5, 2);
    $backfill = ($this->backfill)();

    expect($backfill->decideHistory(HistoryDecision::none('operator:7', 'Not lawful for us')))->toBe(['from_seq' => 5, 'to_seq' => 5, 'events' => 0]);

    $live = ($this->live)(6);
    ($this->worker)($backfill)->run();
    $action = DB::table('afina_delivery_actions')->first();
    $decided = $this->logger->contexts('aFina history decided');

    expect(array_merge(...array_column($this->transport->pushes, 'ids')))->toBe([$live])
        ->and(afinaLaneCounts())->toBe(['live' => ['succeeded' => 1]])
        ->and((array) $action)->toMatchArray(['delivery_id' => '', 'consumer_id' => 'remote', 'action' => 'history', 'from_status' => '',
            'actor_id' => 'operator:7', 'reason' => 'none: Not lawful for us'])
        ->and(Carbon::parse($action->created_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and($backfill->history())->toMatchArray(['decision' => 'none', 'days' => null, 'to_seq' => 5, 'decided_by' => 'operator:7',
            'decided_at' => '2026-12-07 10:00:00', 'running' => false])
        ->and($decided)->toBe([['consumer_id' => 'remote', 'decision' => 'none', 'days' => null, 'from_seq' => 5, 'to_seq' => 5, 'events' => 0, 'cancelled' => 0]])
        ->and(json_encode($this->logger->records))->not->toContain('operator:7');
});

it('sends only the events of the chosen days, created in portions through the history lane', function () {
    ($this->old)(1, 4, 10);
    $recent = ($this->old)(5, 16, 3);
    $backfill = ($this->backfill)(5);

    expect($backfill->decideHistory(HistoryDecision::days(7, 'operator:7')))->toBe(['from_seq' => 4, 'to_seq' => 16, 'events' => 12])
        ->and($backfill->catchUp())->toBe(5)
        // The portion is not sent yet: no more rows.
        ->and($backfill->catchUp())->toBe(0)
        ->and(afinaLaneCounts())->toBe(['history' => ['queued' => 5]])
        ->and($this->checkpoints->watermark(RemoteBackfill::scope()))->toBe(9);

    $worker = ($this->worker)($backfill, ($this->lane)(1000));

    for ($i = 0; $i < 5; $i++) {
        $worker->run();
        afinaAdvance(60);
    }

    $sent = array_merge(...array_column($this->transport->pushes, 'ids'));
    sort($sent);
    $started = $this->logger->contexts('aFina history catch-up started');
    $finished = $this->logger->contexts('aFina history catch-up finished');

    expect($sent)->toBe($recent)
        ->and(array_unique(array_column($this->transport->pushes, 'lane')))->toBe(['history'])
        ->and(afinaLaneCounts())->toBe(['history' => ['succeeded' => 12]])
        ->and($started)->toBe([['consumer_id' => 'remote', 'kind' => 'history', 'from_seq' => 4, 'to_seq' => 16, 'events' => 12,
            'since' => '2026-12-04 10:00:00', 'until' => '2026-12-04 10:00:00']])
        ->and($finished)->toHaveCount(1)
        ->and($finished[0])->toMatchArray(['kind' => 'history', 'created' => 12, 'from_seq' => 4, 'to_seq' => 16, 'stopped' => false])
        ->and($backfill->history())->toMatchArray(['decision' => 'days', 'days' => 7, 'since' => '2026-11-30 10:00:00', 'running' => false]);
});

it('refuses a period beyond the limit and an empty actor', function () {
    $backfill = ($this->backfill)();

    expect(fn () => $backfill->decideHistory(HistoryDecision::days(31, 'operator:7')))->toThrow(InvalidArgumentException::class, '30 days')
        ->and(fn () => HistoryDecision::days(0, 'operator:7'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => HistoryDecision::none(' '))->toThrow(InvalidArgumentException::class)
        ->and(HistoryDecision::days(30, 'operator:7')->code())->toBe('days:30')
        ->and(DB::table('afina_delivery_actions')->count())->toBe(0)
        ->and(fn () => new EventBatch([], EventBatch::HISTORY))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new EventBatch([EventRecord::forEvent(afinaLaneEvent(1), 1, 'eu', 1)], 'slow'))->toThrow(InvalidArgumentException::class, 'lane');
});

it('takes no more than max_per_minute history rows a minute, while a live event goes at once', function () {
    ($this->old)(1, 150, 1);
    $backfill = ($this->backfill)();
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));
    $worker = ($this->worker)($backfill);
    $other = ($this->worker)($backfill);

    $worker->run(1000);
    $other->run(1000);
    afinaAdvance(10);
    $live = ($this->live)(151);
    $worker->run(1000);
    $other->run(1000);

    // History batches stay within the per-minute limit, below the batch size of 100.
    expect($this->transport->sizes('history'))->toBe([60])
        ->and($this->transport->pushes[1])->toMatchArray(['lane' => 'live', 'ids' => [$live]]);

    for ($i = 0; $i < 6; $i++) {
        afinaAdvance(25);
        $worker->run(1000);
        $other->run(1000);
    }

    $perMinute = [];

    foreach ($this->transport->pushes as $push) {
        if ($push['lane'] === 'history') {
            $perMinute[intdiv($push['at'] - Carbon::parse('2026-12-07 10:00:00')->getTimestamp(), 60)][] = count($push['ids']);
        }
    }

    expect($this->transport->sizes('history'))->toBe([60, 60, 30])
        ->and(array_map('array_sum', $perMinute))->toBe([60, 60, 30])
        ->and(afinaLaneCounts()['history'])->toBe(['succeeded' => 150]);
});

it('pushes 250 ready live events as 100, 100 and 50', function () {
    foreach (range(1, 250) as $n) {
        ($this->live)($n);
    }

    $report = ($this->worker)()->run(1000);

    expect($this->transport->sizes('live'))->toBe([100, 100, 50])
        ->and($report->succeeded)->toBe(250);
});

it('claims a batch only when it is sent, so a slow single delivery of another consumer cannot run its lease out', function () {
    $slow = new class () implements EventSubscriberInterface {
        /** @var list<int> remote rows running past their lease, seen at the end of each call */
        public array $expired = [];

        public function id(): string
        {
            return 'slow';
        }

        public function eventTypes(): array
        {
            return [SubscriptionRegistry::ALL];
        }

        public function handle(IntegrationEvent $event): DeliveryOutcome
        {
            // Longer than the worker's 60 s lease.
            afinaAdvance(120);
            $this->expired[] = DB::table('afina_deliveries')->where('consumer_id', 'remote')->where('status', DeliveryStatus::RUNNING)->where('lease_until', '<', Carbon::now())->count();

            return DeliveryOutcome::succeeded();
        }
    };
    $this->subscriptions->register($slow, '', SubscriptionRegistry::ALL);
    $ids = [($this->live)(1), ($this->live)(2)];
    $leases = [];
    $this->transport->answer = function (EventBatch $batch) use (&$leases) {
        $leases[] = DB::table('afina_deliveries')->where('consumer_id', 'remote')->where('lease_until', '<', Carbon::now())->count();

        return new TransportAcknowledgement(true, array_map(static fn (string $id) => new EventReceipt($id, EventReceipt::ACCEPTED, '', 1, 'sha256:a'), $batch->eventIds()));
    };

    $report = ($this->worker)()->run(100);

    expect($this->transport->sizes('live'))->toBe([2])
        ->and($leases)->toBe([0])
        ->and($slow->expired)->toBe([0, 0])
        ->and($report->succeeded)->toBe(4)
        ->and(afinaLaneRow($ids[1])->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('holds a lone live event for linger_seconds in a lingering run, then sends it; a full batch goes at once', function () {
    $id = ($this->live)(1);
    $worker = ($this->worker)();

    expect($worker->run(100, null, true)->claimed)->toBe(0);
    afinaAdvance(29);
    expect($worker->run(100, null, true)->claimed)->toBe(0)
        ->and(afinaLaneRow($id)->attempts)->toBe(0);

    afinaAdvance(1);
    $worker->run(100, null, true);

    expect($this->transport->pushes)->toHaveCount(1)
        ->and(afinaLaneRow($id)->status)->toBe(DeliveryStatus::SUCCEEDED);

    foreach (range(2, 101) as $n) {
        ($this->live)($n);
    }

    $worker->run(1000, null, true);

    expect($this->transport->sizes('live'))->toBe([1, 100]);
});

it('lingers in afina:deliver', function () {
    ($this->live)(1);
    $command = new DeliverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput([], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    $command->handle(($this->worker)());
    afinaAdvance(30);
    $command->handle(($this->worker)());

    expect(preg_split('/\R/', trim($output->fetch())))->toBe([
        '[afina:deliver] claimed 0, succeeded 0, retried 0, dead 0, fenced 0.',
        '[afina:deliver] claimed 1, succeeded 1, retried 0, dead 0, fenced 0.',
    ]);
});

it('catches up a reconnection gap through the history lane; live events of the same aggregate do not wait', function () {
    $backfill = ($this->backfill)();
    $backfill->decideHistory(HistoryDecision::none('operator:7'));
    // The transport was off: these get no remote rows when published.
    $gap = array_map(fn (int $n) => $this->offline->publish(afinaLaneEvent($n, 'A'))->record->event->event_id, [1, 2, 3]);
    $live = ($this->live)(4, 'A');
    $this->transport->answer = fn (EventBatch $b) => $b->lane === EventBatch::HISTORY
        ? new TransportAcknowledgement(true, array_map(static fn (string $id) => new EventReceipt($id, EventReceipt::DEFERRED, 'later', retryAfterSeconds: 3600), $b->eventIds()))
        : new TransportAcknowledgement(true, array_map(static fn (string $id) => new EventReceipt($id, EventReceipt::ACCEPTED, '', 1, 'sha256:a'), $b->eventIds()));
    $worker = ($this->worker)($backfill);

    $worker->run();
    $live2 = ($this->live)(5, 'A');
    afinaAdvance(60);
    $worker->run();

    expect(array_map(static fn (array $p) => [$p['lane'], $p['ids']], $this->transport->pushes))->toBe([
        ['live', [$live]],
        ['history', $gap],
        ['live', [$live2]],
    ])
        ->and(afinaLaneRow($gap[0])->lane)->toBe(DeliveryLane::HISTORY)
        ->and(afinaLaneRow($gap[0])->status)->toBe(DeliveryStatus::RETRY)
        ->and($this->logger->contexts('aFina history catch-up started')[0])->toMatchArray(['kind' => 'reconnect', 'from_seq' => 0, 'to_seq' => 4, 'events' => 4]);

    $this->transport->answer = null;
    afinaAdvance(3600);
    $worker->run();

    expect(afinaLaneCounts())->toBe(['history' => ['succeeded' => 3], 'live' => ['succeeded' => 2]])
        ->and($this->logger->contexts('aFina history catch-up finished')[0])->toMatchArray(['kind' => 'reconnect', 'created' => 3, 'stopped' => false]);
});

it('never lets a dead history delivery hold back live, nor a stuck live one hold back history', function () {
    $backfill = ($this->backfill)();
    $backfill->decideHistory(HistoryDecision::none('operator:7'));
    $gap = $this->offline->publish(afinaLaneEvent(1, 'A'))->record->event->event_id;
    $backfill->catchUp();
    DB::table('afina_deliveries')->where('event_id', $gap)->update(['status' => DeliveryStatus::DEAD]);
    $first = ($this->live)(2, 'A');
    $second = ($this->live)(3, 'A');
    $gap2 = $this->offline->publish(afinaLaneEvent(4, 'A'))->record->event->event_id;
    DB::table('afina_deliveries')->where('event_id', $first)->update(['status' => DeliveryStatus::DEAD]);

    ($this->worker)($backfill)->run();

    expect(afinaLaneRow($second)->status)->toBe(DeliveryStatus::QUEUED)
        ->and(afinaLaneRow($gap2)->status)->toBe(DeliveryStatus::SUCCEEDED);

    DB::table('afina_deliveries')->where('event_id', $first)->update(['status' => DeliveryStatus::IGNORED]);
    ($this->worker)($backfill)->run();

    expect(afinaLaneRow($second)->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('counts a batch push as one wait, and lets a partly deferred push slow the consumer down without pausing it', function () {
    $ids = array_map(fn (int $n) => ($this->live)($n), range(1, 10));
    $this->transport->answer = fn (EventBatch $b) => new TransportAcknowledgement(true, array_map(
        static fn (string $id) => new EventReceipt($id, EventReceipt::DEFERRED, 'busy', retryAfterSeconds: 60),
        $b->eventIds(),
    ));
    $worker = ($this->worker)();

    $worker->run();

    expect((int) DB::table('afina_consumer_pauses')->value('waits'))->toBe(1)
        ->and(DB::table('afina_consumer_pauses')->value('paused_at'))->toBeNull()
        ->and($this->logger->contexts('aFina delivery deferred by the service')[0])->toMatchArray(['deferred' => 10]);

    // The service takes the first five and defers the rest with Retry-After 120.
    $this->transport->answer = fn (EventBatch $b) => new TransportAcknowledgement(true, array_map(
        static fn (string $id) => in_array($id, array_slice($ids, 0, 5), true)
            ? new EventReceipt($id, EventReceipt::ACCEPTED, '', 1, 'sha256:a')
            : new EventReceipt($id, EventReceipt::DEFERRED, 'busy', retryAfterSeconds: 120),
        $b->eventIds(),
    ));
    afinaAdvance(60);
    $worker->run();
    $state = DB::table('afina_consumer_pauses')->first();

    expect((int) $state->waits)->toBe(0)
        ->and($state->paused_at)->toBeNull()
        ->and(Carbon::parse($state->slow_until)->equalTo(Carbon::now()->addSeconds(120)))->toBeTrue()
        ->and($this->logger->contexts('aFina delivery consumer paused'))->toBe([]);

    // Slowed down: a new event waits for the Retry-After too.
    $new = ($this->live)(11);
    afinaAdvance(60);
    $worker->run();

    expect(afinaLaneRow($new)->status)->toBe(DeliveryStatus::QUEUED);

    $this->transport->answer = null;
    afinaAdvance(60);
    $worker->run();

    expect(array_map('count', array_column(array_slice($this->transport->pushes, 2), 'ids')))->toBe([6])
        ->and(afinaLaneCounts())->toBe(['live' => ['succeeded' => 11]]);
});

it('holds only the history lane after a partly deferred history push; live goes at once', function () {
    $old = ($this->old)(1, 4, 1);
    $backfill = ($this->backfill)();
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));
    $this->transport->answer = fn (EventBatch $b) => new TransportAcknowledgement(true, array_map(
        static fn (string $id) => $id === $old[0] || $b->lane === EventBatch::LIVE
            ? new EventReceipt($id, EventReceipt::ACCEPTED, '', 1, 'sha256:a')
            : new EventReceipt($id, EventReceipt::DEFERRED, 'busy', retryAfterSeconds: 600),
        $b->eventIds(),
    ));
    $worker = ($this->worker)($backfill);

    $worker->run();
    $state = DB::table('afina_consumer_pauses')->first();
    $live = ($this->live)(5);
    afinaAdvance(5);
    $worker->run();

    expect($state->slow_until)->toBeNull()
        ->and(Carbon::parse($state->history_next_at)->equalTo(Carbon::now()->subSeconds(5)->addSeconds(600)))->toBeTrue()
        ->and($state->paused_at)->toBeNull()
        ->and(afinaLaneRow($live)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(array_column($this->transport->pushes, 'lane'))->toBe(['history', 'live']);
});

it('sends no partial history batch when the run limit leaves no room for a full one', function () {
    ($this->old)(1, 80, 1);
    $backfill = ($this->backfill)();
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));
    foreach (range(81, 130) as $n) {
        ($this->live)($n);
    }
    $worker = ($this->worker)($backfill);

    $worker->run(100);

    expect($this->transport->sizes('live'))->toBe([50])
        ->and($this->transport->sizes('history'))->toBe([])
        ->and(DB::table('afina_consumer_pauses')->value('history_next_at'))->toBeNull();

    $worker->run(100);

    expect($this->transport->sizes('history'))->toBe([60]);
});

it('stops history while the consumer is paused, and lets an operator pause only the history lane', function () {
    ($this->old)(1, 3, 1);
    $backfill = ($this->backfill)();
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));
    $lane = ($this->lane)();
    $worker = ($this->worker)($backfill, $lane);
    $operations = new DeliveryOperations(null, $this->pauses, $lane);
    $this->transport->answer = fn () => TransportAcknowledgement::inactive();

    $worker->run();
    afinaAdvance(60);
    $worker->run();

    // The inactive push paused the consumer; no further history batch went in the next minute.
    expect($this->transport->sizes('history'))->toBe([3])
        ->and(DB::table('afina_consumer_pauses')->whereNotNull('paused_at')->count())->toBe(1);

    $this->transport->answer = null;
    $operations->resume('remote', 'operator:7', 'Back');
    $operations->pauseHistory('remote', 'operator:7', 'Shop sale today');
    afinaAdvance(300);
    $live = ($this->live)(4);
    $worker->run();

    expect($this->transport->sizes('history'))->toBe([3])
        ->and(afinaLaneRow($live)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($worker->claimNext())->toBeNull()
        ->and(fn () => $operations->pauseHistory('remote', 'operator:7', 'again'))->toThrow(DeliveryException::class, 'paused already');

    afinaAdvance(60);
    $operations->resumeHistory('remote', 'operator:7', 'Sale over');
    $worker->run();

    expect($this->transport->sizes('history'))->toBe([3, 3])
        ->and(afinaLaneCounts()['history'])->toBe(['succeeded' => 3])
        ->and(DB::table('afina_delivery_actions')->pluck('action')->all())->toEqualCanonicalizing(['history', 'resume', 'pause_history', 'resume_history'])
        ->and($this->logger->contexts('aFina delivery history lane paused'))->toBe([['consumer_id' => 'remote']])
        ->and($this->logger->contexts('aFina delivery history lane resumed'))->toBe([['consumer_id' => 'remote', 'paused_seconds' => 360]])
        ->and(fn () => $operations->resumeHistory('remote', 'operator:7', 'again'))->toThrow(DeliveryException::class, 'not paused');
});

it('stops a running catch-up on a none decision and starts again on a later days decision', function () {
    $ids = ($this->old)(1, 10, 1);
    $backfill = ($this->backfill)(4);
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));
    $backfill->catchUp();
    // One is being sent right now: its completion is fenced after the stop.
    $worker = ($this->worker)($backfill);
    $lease = $worker->claimNext();

    afinaAdvance(60);
    $backfill->decideHistory(HistoryDecision::none('operator:7', 'Changed my mind'));

    expect(afinaLaneCounts())->toBe(['history' => ['cancelled' => 4]])
        ->and($backfill->catchUp())->toBe(0)
        ->and($this->logger->contexts('aFina history catch-up finished'))->toBe([['consumer_id' => 'remote', 'kind' => 'history',
            'from_seq' => 0, 'to_seq' => 10, 'created' => 4, 'seconds' => 60, 'stopped' => true]])
        ->and($this->logger->contexts('aFina history decided')[1])->toMatchArray(['decision' => 'none', 'cancelled' => 4])
        ->and(DB::table('afina_delivery_actions')->orderBy('created_at')->pluck('from_status')->all())->toBe(['', 'days:7'])
        ->and($lease->lane)->toBe(DeliveryLane::HISTORY)
        ->and($worker->complete($lease, DeliveryOutcome::retry('timeout')))->toBe(DeliveryWorker::FENCED);

    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));

    expect($backfill->catchUp())->toBe(4)
        ->and(afinaLaneCounts())->toBe(['history' => ['queued' => 4]])
        ->and(afinaLaneRow($ids[0])->status)->toBe(DeliveryStatus::QUEUED);
});

it('keeps the late answer and receipt of a history delivery that none cancelled in flight', function () {
    $ids = ($this->old)(1, 3, 1);
    $backfill = ($this->backfill)();
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));
    $backfill->catchUp();
    $worker = ($this->worker)($backfill);
    $leases = [$worker->claimNext(), $worker->claimNext(), $worker->claimNext()];
    $byEvent = array_combine(array_map(static fn ($l) => $l->eventId, $leases), $leases);

    afinaAdvance(5);
    $backfill->decideHistory(HistoryDecision::none('operator:7'));
    $cancelledAt = afinaLaneRow($ids[0])->completed_at;

    // In flight: cancelled, but the lease still runs.
    expect(afinaLaneRow($ids[0]))->toMatchArray(['status' => DeliveryStatus::CANCELLED, 'sends' => 1, 'answer' => DeliveryAnswer::UNKNOWN])
        ->and(afinaLaneRow($ids[0])->lease_token)->toBe($byEvent[$ids[0]]->token)
        ->and(Carbon::parse(afinaLaneRow($ids[0])->lease_until)->isFuture())->toBeTrue();

    afinaAdvance(5);

    expect($worker->complete($byEvent[$ids[0]], DeliveryOutcome::succeeded(['status' => 'accepted'], 41, 'sha256:' . str_repeat('ab', 32))))->toBe(DeliveryWorker::FENCED)
        ->and($worker->complete($byEvent[$ids[1]], DeliveryOutcome::permanent('Rejected by the service: schema', '', 'rejected')))->toBe(DeliveryWorker::FENCED)
        ->and($worker->complete($byEvent[$ids[2]], DeliveryOutcome::retry('timeout')))->toBe(DeliveryWorker::FENCED)
        ->and(afinaLaneRow($ids[0]))->toMatchArray(['status' => DeliveryStatus::CANCELLED, 'answer' => DeliveryAnswer::HELD, 'ledger_index' => 41,
            'entry_hash' => 'sha256:' . str_repeat('ab', 32), 'lease_token' => null, 'lease_until' => null, 'completed_at' => $cancelledAt])
        ->and(json_decode(afinaLaneRow($ids[0])->remote_receipt, true))->toBe(['status' => 'accepted'])
        ->and(afinaLaneRow($ids[1]))->toMatchArray(['status' => DeliveryStatus::CANCELLED, 'answer' => DeliveryAnswer::NOT_HELD, 'ledger_index' => null, 'lease_token' => null])
        ->and(afinaLaneRow($ids[2]))->toMatchArray(['status' => DeliveryStatus::CANCELLED, 'answer' => DeliveryAnswer::UNKNOWN, 'last_error' => 'timeout', 'lease_token' => null])
        // A second answer under the same lease changes nothing.
        ->and($worker->complete($byEvent[$ids[1]], DeliveryOutcome::succeeded(null, 9)))->toBe(DeliveryWorker::FENCED)
        ->and(afinaLaneRow($ids[1])->answer)->toBe(DeliveryAnswer::NOT_HELD);

    // A later period sends again only what the service does not hold.
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));

    expect($backfill->catchUp())->toBe(2)
        ->and(afinaLaneRow($ids[0])->status)->toBe(DeliveryStatus::CANCELLED)
        ->and(afinaLaneRow($ids[1]))->toMatchArray(['status' => DeliveryStatus::QUEUED, 'lease_token' => null, 'sends' => 1])
        ->and(afinaLaneRow($ids[2])->status)->toBe(DeliveryStatus::QUEUED);
});

it('gives a history delivery that waited, was cancelled and is queued again a fresh wait budget', function () {
    $ids = ($this->old)(1, 2, 1);
    $backfill = ($this->backfill)();
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));
    $backfill->catchUp();
    $this->transport->answer = fn (EventBatch $b) => new TransportAcknowledgement(true, array_map(
        static fn (string $id) => new EventReceipt($id, EventReceipt::DEFERRED, 'busy', retryAfterSeconds: 60),
        $b->eventIds(),
    ));
    $worker = ($this->worker)($backfill);
    $worker->run();

    expect(afinaLaneRow($ids[0]))->toMatchArray(['status' => DeliveryStatus::RETRY, 'waits' => 1])
        ->and(afinaLaneRow($ids[0])->first_wait_at)->not->toBeNull();

    $backfill->decideHistory(HistoryDecision::none('operator:7'));
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));

    expect($backfill->catchUp())->toBe(2)
        ->and(afinaLaneRow($ids[0]))->toMatchArray(['status' => DeliveryStatus::QUEUED, 'attempts' => 0, 'waits' => 0, 'first_wait_at' => null,
            'park_code' => null, 'parked_at' => null, 'park_checks' => 0])
        ->and($worker->claimNext()->waits)->toBe(0);
});

it('counts sends apart from attempts: a wait gives the attempt back, not the send', function () {
    $answers = [EventReceipt::DEFERRED, EventReceipt::DEFERRED, EventReceipt::ACCEPTED];
    $this->transport->answer = function (EventBatch $batch) use (&$answers) {
        $status = array_shift($answers);

        return new TransportAcknowledgement(true, [new EventReceipt($batch->eventIds()[0], $status, $status === EventReceipt::ACCEPTED ? '' : 'busy', 1, 'sha256:a')]);
    };
    $id = ($this->live)(1);
    $worker = ($this->worker)();
    $worker->run();
    $deferred = afinaLaneRow($id);
    afinaAdvance(3600);
    $worker->run();
    afinaAdvance(3600);
    $worker->run();

    expect($deferred)->toMatchArray(['status' => DeliveryStatus::RETRY, 'attempts' => 0, 'sends' => 1, 'answer' => DeliveryAnswer::NOT_HELD])
        ->and(afinaLaneRow($id))->toMatchArray(['status' => DeliveryStatus::SUCCEEDED, 'attempts' => 1, 'sends' => 3, 'answer' => DeliveryAnswer::HELD]);
});

it('maps each outcome to the answer of its send', function () {
    expect(array_map(DeliveryAnswer::of(...), [
        DeliveryOutcome::succeeded(),
        DeliveryOutcome::permanent('rejected'),
        DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'busy'),
        DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, 'off'),
        DeliveryOutcome::wait(DeliveryOutcome::NO_RECEIPT, 'no receipt'),
        DeliveryOutcome::retry('timeout'),
    ]))->toBe(['held', 'not_held', 'not_held', 'not_held', 'unknown', 'unknown']);
});

it('never creates history at or below the floor, keeping the highest floor of all decisions', function () {
    $ids = ($this->old)(1, 10, 1);
    $backfill = ($this->backfill)();

    expect(fn () => $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'), -1))->toThrow(InvalidArgumentException::class, 'floor')
        ->and($backfill->decideHistory(HistoryDecision::days(7, 'operator:7'), 6))->toBe(['from_seq' => 6, 'to_seq' => 10, 'events' => 4])
        ->and($backfill->history())->toMatchArray(['floor' => 6, 'watermark' => 6])
        ->and($backfill->catchUp())->toBe(4)
        ->and(DB::table('afina_deliveries')->where('lane', DeliveryLane::HISTORY)->orderBy('event_id')->pluck('event_id')->all())->toBe(array_slice($ids, 6));

    $backfill->decideHistory(HistoryDecision::none('operator:7'));

    // Without a floor of its own, a later period still stops at the earlier one.
    expect($backfill->decideHistory(HistoryDecision::days(3, 'operator:7')))->toBe(['from_seq' => 6, 'to_seq' => 10, 'events' => 4])
        ->and($backfill->history())->toMatchArray(['floor' => 6, 'watermark' => 6])
        // A floor past the head stops at the head.
        ->and($backfill->decideHistory(HistoryDecision::days(3, 'operator:7'), 99))->toBe(['from_seq' => 10, 'to_seq' => 10, 'events' => 0])
        ->and($backfill->history()['floor'])->toBe(10);
});

it('takes a period only as the first decision when asked to, and none always', function () {
    ($this->old)(1, 3, 1);
    $backfill = ($this->backfill)();

    expect($backfill->decideHistory(HistoryDecision::days(7, 'operator:7'), firstOnly: true))->toMatchArray(['events' => 3])
        ->and(fn () => $backfill->decideHistory(HistoryDecision::days(3, 'operator:7'), firstOnly: true))->toThrow(HistoryAlreadyDecidedException::class)
        ->and($backfill->history())->toMatchArray(['decision' => 'days', 'days' => 7])
        ->and(DB::table('afina_delivery_actions')->count())->toBe(1)
        ->and($backfill->decideHistory(HistoryDecision::none('operator:7'), firstOnly: true))->toMatchArray(['events' => 0])
        ->and(fn () => $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'), firstOnly: true))->toThrow(HistoryAlreadyDecidedException::class)
        ->and($backfill->history()['decision'])->toBe('none')
        ->and(DB::table('afina_delivery_actions')->count())->toBe(2);
});

it('logs catch-up progress at most once per log interval', function () {
    ($this->old)(1, 30, 1);
    $backfill = new RemoteBackfill($this->subscriptions, $this->transport, $this->checkpoints, 10000, 30, null, 2, 30, $this->logger, 300);
    $backfill->decideHistory(HistoryDecision::days(7, 'operator:7'));
    $worker = ($this->worker)($backfill, ($this->lane)(2));

    for ($i = 0; $i < 7; $i++) {
        $worker->run();
        afinaAdvance(60);
    }

    $progress = $this->logger->contexts('aFina history catch-up progress');

    expect($progress)->toHaveCount(1)
        ->and($progress[0])->toMatchArray(['kind' => 'history', 'seconds' => 300])
        ->and($this->logger->contexts('aFina history catch-up finished'))->toBe([]);

    for ($i = 0; $i < 10; $i++) {
        $worker->run();
        afinaAdvance(60);
    }

    expect(count($this->logger->contexts('aFina history catch-up progress')))->toBeGreaterThanOrEqual(2)
        ->and($this->logger->contexts('aFina history catch-up finished'))->toHaveCount(1)
        ->and(afinaLaneCounts()['history'])->toBe(['succeeded' => 30]);
});

it('wires batches, linger, the history rate and the catch-up from config', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->instance(RemoteTransportInterface::class, $this->transport);
    $this->app['config']->set('cms.settings.aFina.transport.history', ['max_per_minute' => 30, 'chunk' => 50, 'max_days' => 7]);
    $remote = $this->app->make(SubscriptionRegistry::class)->subscriber('remote');
    $backfill = $this->app->make(RemoteBackfill::class);

    expect($remote->maxBatchSize())->toBe(100)
        ->and($remote->lingerSeconds())->toBe(30)
        ->and($this->app->make(HistoryLane::class)->maxPerMinute())->toBe(30)
        ->and($this->app->make(HistoryLane::class)->batchSize(100))->toBe(30)
        ->and($backfill->historyMaxDays())->toBe(7)
        ->and((new ReflectionProperty(RemoteBackfill::class, 'chunk'))->getValue($backfill))->toBe(50)
        ->and((new ReflectionProperty(DeliveryWorker::class, 'history'))->getValue($this->app->make(DeliveryWorker::class)))
        ->toBe($this->app->make(HistoryLane::class))
        ->and((new ReflectionProperty(DeliveryOperations::class, 'history'))->getValue($this->app->make(DeliveryOperations::class)))
        ->toBe($this->app->make(HistoryLane::class))
        ->and((new RemoteDeliverySubscriber($this->transport, 1, 30))->lingerSeconds())->toBe(0);
});
