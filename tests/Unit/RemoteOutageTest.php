<?php

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Delivery\ServiceUnavailableException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Transport\EventBatch;
use Elcreator\aFina\Transport\EventReceipt;
use Elcreator\aFina\Transport\RemoteDeliverySubscriber;
use Elcreator\aFina\Transport\RemoteTransportInterface;
use Elcreator\aFina\Transport\TransportAcknowledgement;
use Elcreator\aFina\Transport\TransportCapabilities;
use Elcreator\aFina\Transport\TransportHealth;
use Illuminate\Support\Facades\DB;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** A transport whose answer is switched by the test: inactive, deferred, accepted, rejected or an exception. */
final class AfinaOutageTransport implements RemoteTransportInterface
{
    /** @var list<list<string>> pushed event ids per push */
    public array $pushed = [];

    public string $mode = 'inactive';

    public ?int $retryAfter = null;

    public string $reason = 'busy';

    /** Seconds the test clock moves during each push, like a slow network call. */
    public int $pushSeconds = 0;

    /** @var list<int> test clock at each push */
    public array $pushedAt = [];

    public function capabilities(): TransportCapabilities
    {
        return new TransportCapabilities(true, 10, ['events.push']);
    }

    public function push(EventBatch $batch): TransportAcknowledgement
    {
        $this->pushed[] = $batch->eventIds();
        $this->pushedAt[] = Carbon::now()->getTimestamp();

        if ($this->pushSeconds > 0) {
            afinaAdvance($this->pushSeconds);
        }
        $receipts = fn (string $status) => new TransportAcknowledgement(true, array_map(
            fn (string $id) => new EventReceipt($id, $status, $this->reason, 1, 'sha256:a', $this->retryAfter),
            $batch->eventIds(),
        ));

        return match ($this->mode) {
            'inactive' => TransportAcknowledgement::inactive(),
            'deferred' => $receipts(EventReceipt::DEFERRED),
            'rejected' => $receipts(EventReceipt::REJECTED),
            'throws' => throw new RetryableIntegrationException('connection reset'),
            default => $receipts(EventReceipt::ACCEPTED),
        };
    }

    public function health(): TransportHealth
    {
        return new TransportHealth(TransportHealth::OK);
    }
}

/** Keeps every log record for assertions. */
final class AfinaRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /** @return list<array{level: string, message: string, context: array<string, mixed>}> */
    public function matching(string $message): array
    {
        return array_values(array_filter($this->records, static fn (array $r) => $r['message'] === $message));
    }
}

/** A connector whose answer per event comes from the test's callback. */
final class AfinaScriptedSubscriber implements EventSubscriberInterface
{
    /** @var list<string> source entity ids in call order */
    public array $calls = [];

    /** @param \Closure(IntegrationEvent): DeliveryOutcome $answer may throw */
    public function __construct(public \Closure $answer)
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
        $this->calls[] = $event->source_entity_id;

        return ($this->answer)($event);
    }
}

function afinaOutageEvent(int $n, string $entityId): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => sprintf('0192a4f0-7c1e-7d3a-9b1e-%012x', $n),
        'event_type' => 'PaymentCaptured',
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => 'order',
        'source_entity_id' => $entityId,
        'occurred_at' => '2026-12-07T10:00:00.000Z',
        'recorded_at' => '2026-12-07T10:00:00.000Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => ['status' => 'paid', 'customer_email' => 'jana@example.com'],
    ]);
}

function afinaOutageRow(string $eventId, string $consumer = 'remote'): object
{
    return DB::table('afina_deliveries')->where('event_id', $eventId)->where('consumer_id', $consumer)->first();
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-07 10:00:00');
    $this->transport = new AfinaOutageTransport();
    $this->logger = new AfinaRecordingLogger();
    $this->subscriptions = new SubscriptionRegistry();
    $this->subscriptions->register(new RemoteDeliverySubscriber($this->transport), '', SubscriptionRegistry::ALL);
    $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
    $this->heartbeat = new Heartbeat();
    $this->pauses = fn (int $afterWaits = 3) => new ConsumerPauses($afterWaits, 300, 300, $this->logger);
    // Three attempts: a delivery that spent them on waits would go dead quickly.
    $this->worker = fn (?ConsumerPauses $pauses = null, int $maxWaits = 50, int $maxWaitSeconds = 86400) => new DeliveryWorker(
        $this->subscriptions,
        new EventStore(),
        new Backoff(3, 30, 3600, static fn (int $min, int $max) => $max),
        $this->heartbeat,
        60,
        10,
        null,
        null,
        null,
        $pauses ?? ($this->pauses)(),
        null,
        $maxWaits,
        $maxWaitSeconds,
    );
    $this->publish = fn (int $n, string $entity = '1001') => $this->publisher->publish(afinaOutageEvent($n, $entity))->record->event->event_id;
});

afterEach(function () {
    Carbon::setTestNow();
});

it('keeps a delivery pending through 100 inactive and deferred answers without using attempts, then delivers it', function () {
    $id = ($this->publish)(1);
    $worker = ($this->worker)(null, 0);

    for ($i = 0; $i < 100; $i++) {
        $this->transport->mode = $i % 2 === 0 ? 'inactive' : 'deferred';
        $worker->run();
        $row = afinaOutageRow($id);

        expect($row->status)->toBe(DeliveryStatus::RETRY)
            ->and((int) $row->attempts)->toBe(0);

        afinaAdvance(300);
    }

    $this->transport->mode = 'accepted';
    $worker->run();
    $row = afinaOutageRow($id);

    expect($row->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and((int) $row->attempts)->toBe(1)
        ->and($this->transport->pushed)->toHaveCount(101)
        ->and($this->logger->matching('aFina delivery consumer paused'))->toHaveCount(1)
        ->and($this->logger->matching('aFina delivery consumer resumed'))->toHaveCount(1)
        ->and($this->logger->matching('aFina delivery dead'))->toBe([])
        ->and(DB::table('afina_consumer_pauses')->value('paused_at'))->toBeNull();
});

it('takes no remote deliveries while paused, keeps other consumers going and probes once per interval', function () {
    $erpSeen = new ArrayObject();
    $this->subscriptions->register(new class ($erpSeen) implements EventSubscriberInterface {
        public function __construct(private ArrayObject $seen)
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
            $this->seen[] = $event->event_id;

            return DeliveryOutcome::succeeded();
        }
    });
    $ids = [($this->publish)(1, 'A'), ($this->publish)(2, 'A'), ($this->publish)(3, 'B')];
    $worker = ($this->worker)();
    $other = ($this->worker)();

    $worker->run();

    // The first push pauses the consumer; the remote rows read in the same round are not claimed.
    expect($this->transport->pushed)->toBe([[$ids[0]]])
        // Event 2 waits for event 1 of its aggregate in the next round.
        ->and($erpSeen->getArrayCopy())->toBe([$ids[0], $ids[2], $ids[1]])
        ->and(afinaOutageRow($ids[2])->status)->toBe(DeliveryStatus::QUEUED)
        ->and((int) afinaOutageRow($ids[2])->attempts)->toBe(0)
        ->and($worker->claimNext())->toBeNull();

    $stats = $this->heartbeat->last(DeliveryWorker::WORKER)['stats'];
    expect($stats)->toMatchArray(['paused' => 1, 'paused_pending' => 3, 'waiting' => 1, 'probes' => 0]);

    afinaAdvance(299);
    expect($worker->run()->claimed)->toBe(0)->and($this->transport->pushed)->toHaveCount(1);

    // Due: exactly one of two workers gets the probe, and it is the oldest delivery.
    afinaAdvance(1);
    $worker->run();
    $other->run();

    expect($this->transport->pushed)->toBe([[$ids[0]], [$ids[0]]])
        ->and($this->heartbeat->last(DeliveryWorker::WORKER)['stats']['paused'])->toBe(1);

    afinaAdvance(300);
    $this->transport->mode = 'accepted';
    $report = $worker->run();

    // The probe succeeds, the pause lifts and the rest goes in the same run, in stream order.
    expect($this->transport->pushed)->toBe([[$ids[0]], [$ids[0]], [$ids[0]], [$ids[1]], [$ids[2]]])
        ->and($report->succeeded)->toBe(3)
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'remote')->pluck('status')->unique()->all())->toBe(['succeeded'])
        ->and($this->heartbeat->last(DeliveryWorker::WORKER)['stats'])->toMatchArray(['paused' => 0, 'paused_pending' => 0, 'probes' => 1]);

    $probes = $this->logger->matching('aFina delivery probe');
    $resumed = $this->logger->matching('aFina delivery consumer resumed');

    expect(array_column($probes, 'level'))->toBe(['debug', 'debug'])
        ->and($probes[0]['context'])->toBe(['consumer_id' => 'remote', 'delivery_id' => afinaOutageRow($ids[0])->id,
            'event_id' => $ids[0], 'result' => 'retry', 'code' => 'inactive'])
        ->and($probes[1]['context']['result'])->toBe('succeeded')
        ->and($resumed)->toHaveCount(1)
        ->and($resumed[0]['level'])->toBe('info')
        ->and($resumed[0]['context'])->toBe(['consumer_id' => 'remote', 'reason' => 'inactive', 'paused_seconds' => 600, 'via' => 'probe']);
});

it('probes once per interval even when a push takes time and workers poll in between', function () {
    $this->transport->pushSeconds = 30;
    ($this->publish)(1);
    $worker = ($this->worker)();

    // 45 s polling puts a pass between a probe's slot time and its delivery's due time.
    for ($i = 0; $i < 40; $i++) {
        $worker->run();
        afinaAdvance(45);
    }

    $at = $this->transport->pushedAt;
    $gaps = array_map(static fn (int $a, int $b) => $b - $a, array_slice($at, 0, -1), array_slice($at, 1));

    // Every probe is due 300 s after the previous one; a pass lands at most one polling step (plus a push) later.
    expect(count($at))->toBeGreaterThanOrEqual(5)
        ->and(max($gaps))->toBeLessThanOrEqual(300 + 45 + 30)
        ->and(min($gaps))->toBeGreaterThanOrEqual(300);
});

it('probes a batch consumer with one record and pushes the rest in batches after the pause', function () {
    $this->subscriptions->register(new RemoteDeliverySubscriber($this->transport, 10), '', SubscriptionRegistry::ALL);
    $ids = array_map(fn (int $n) => ($this->publish)($n, "order-{$n}"), [1, 2, 3]);
    $worker = ($this->worker)();

    $worker->run();
    afinaAdvance(300);
    $worker->run();
    $this->transport->mode = 'accepted';
    afinaAdvance(300);
    $worker->run();

    expect($this->transport->pushed)->toBe([$ids, [$ids[0]], [$ids[0]], [$ids[1], $ids[2]]])
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::SUCCEEDED)->count())->toBe(3)
        ->and(DB::table('afina_deliveries')->where('attempts', '>', 1)->count())->toBe(0)
        ->and($this->logger->matching('aFina delivery consumer paused'))->toHaveCount(1);
});

it('pauses after the configured number of waits in a row, and a success resets the count', function () {
    $this->transport->mode = 'deferred';
    $this->transport->retryAfter = 1;
    $ids = array_map(fn (int $n) => ($this->publish)($n, "order-{$n}"), [1, 2, 3, 4]);
    $worker = ($this->worker)(($this->pauses)(3));

    // Two deferrals, then a success: no pause.
    $worker->complete($worker->claimNext(), DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'x', 1));
    $worker->complete($worker->claimNext(), DeliveryOutcome::wait(DeliveryOutcome::NO_RECEIPT, 'x'));
    $worker->complete($worker->claimNext(), DeliveryOutcome::succeeded());

    expect((int) DB::table('afina_consumer_pauses')->value('waits'))->toBe(0)
        ->and($this->logger->matching('aFina delivery consumer paused'))->toBe([]);

    afinaAdvance(400);
    $worker->run();

    expect($this->logger->matching('aFina delivery consumer paused'))->toHaveCount(1)
        ->and($this->logger->matching('aFina delivery consumer paused')[0])->toBe(['level' => 'warning',
            'message' => 'aFina delivery consumer paused', 'context' => ['consumer_id' => 'remote', 'reason' => 'deferred',
                'waits' => 3, 'probe_seconds' => 300, 'event_id' => $this->transport->pushed[2][0]]])
        ->and(DB::table('afina_deliveries')->where('attempts', '>', 0)->count())->toBe(1)
        ->and($ids)->toHaveCount(4);
});

it('buries a rejected event at once and logs the code and attempts', function () {
    $this->transport->mode = 'rejected';
    $this->transport->reason = 'schema_invalid for jana@example.com';
    $id = ($this->publish)(1);

    $report = ($this->worker)()->run();
    $row = afinaOutageRow($id);
    $dead = $this->logger->matching('aFina delivery dead');

    expect($report->dead)->toBe(1)
        ->and($row->status)->toBe(DeliveryStatus::DEAD)
        ->and((int) $row->attempts)->toBe(1)
        ->and($dead)->toHaveCount(1)
        ->and($dead[0]['level'])->toBe('warning')
        ->and($dead[0]['context'])->toBe(['consumer_id' => 'remote', 'delivery_id' => $row->id, 'event_id' => $id, 'code' => 'rejected', 'attempts' => 1])
        ->and(DB::table('afina_consumer_pauses')->count())->toBe(0);
});

it('pauses a connector at once when its service is unavailable, spends no attempts and resumes on a successful probe', function () {
    $state = new ArrayObject(['down' => true]);
    $this->subscriptions->register(new class ($state) implements EventSubscriberInterface {
        public function __construct(private ArrayObject $state)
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
            if ($this->state['down']) {
                throw new ServiceUnavailableException('CONNECTION_UNREACHABLE: the ERP cannot be reached.');
            }

            return DeliveryOutcome::succeeded();
        }
    });
    $this->transport->mode = 'accepted';
    $ids = [($this->publish)(1, 'A'), ($this->publish)(2, 'B')];
    $worker = ($this->worker)();

    $worker->run();
    $first = afinaOutageRow($ids[0], 'erp');
    $paused = $this->logger->matching('aFina delivery consumer paused');

    expect([$first->status, (int) $first->attempts, $first->error_code])->toBe(['retry', 0, 'CONNECTION_UNREACHABLE'])
        ->and(afinaOutageRow($ids[1], 'erp')->status)->toBe(DeliveryStatus::QUEUED)
        ->and(DB::table('afina_consumer_pauses')->where('consumer_id', 'erp')->value('paused_at'))->not->toBeNull()
        ->and($paused)->toHaveCount(1)
        ->and($paused[0]['context'])->toMatchArray(['consumer_id' => 'erp', 'reason' => 'inactive', 'waits' => 1])
        ->and(afinaOutageRow($ids[0])->status)->toBe(DeliveryStatus::SUCCEEDED);

    // Still down at four probes, more than the three attempts: the delivery spends none.
    for ($i = 0; $i < 4; $i++) {
        afinaAdvance(300);
        $worker->run();
    }

    expect([afinaOutageRow($ids[0], 'erp')->status, (int) afinaOutageRow($ids[0], 'erp')->attempts])->toBe(['retry', 0]);

    $state['down'] = false;
    afinaAdvance(300);
    $worker->run();

    expect(DB::table('afina_deliveries')->where('consumer_id', 'erp')->pluck('status')->unique()->all())->toBe([DeliveryStatus::SUCCEEDED])
        ->and($this->logger->matching('aFina delivery consumer resumed')[0]['context'])->toMatchArray(['consumer_id' => 'erp', 'via' => 'probe']);
});

it('retries a push that throws with the normal attempts, then buries it, never pausing', function () {
    $this->transport->mode = 'throws';
    $id = ($this->publish)(1);
    $worker = ($this->worker)();
    $seen = [];

    for ($i = 0; $i < 3; $i++) {
        $worker->run();
        $seen[] = [afinaOutageRow($id)->status, (int) afinaOutageRow($id)->attempts];
        afinaAdvance(3600);
    }

    expect($seen)->toBe([['retry', 1], ['retry', 2], ['dead', 3]])
        ->and(array_column($this->logger->matching('aFina delivery dead'), 'context'))->toBe([[
            'consumer_id' => 'remote', 'delivery_id' => afinaOutageRow($id)->id, 'event_id' => $id, 'code' => 'attempts_exhausted', 'attempts' => 3,
        ]])
        ->and($this->logger->matching('aFina delivery consumer paused'))->toBe([]);
});

it('logs a lease that expired on the final attempt as dead', function () {
    $this->transport->mode = 'accepted';
    $id = ($this->publish)(1);
    DB::table('afina_deliveries')->update(['attempts' => 2]);
    $worker = ($this->worker)();
    $worker->claimNext();

    afinaAdvance(61);
    $worker->run();

    expect(array_column($this->logger->matching('aFina delivery dead'), 'context'))->toBe([[
        'consumer_id' => 'remote', 'delivery_id' => afinaOutageRow($id)->id, 'event_id' => $id, 'code' => 'lease_expired', 'attempts' => 3,
    ]]);
});

it('ignores a wait through a lease that was taken over', function () {
    $id = ($this->publish)(1);
    $first = ($this->worker)();
    $second = ($this->worker)();
    $stale = $first->claimNext();
    afinaAdvance(61);
    $current = $second->claimNext();

    expect($first->complete($stale, DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, 'off')))->toBe(DeliveryWorker::FENCED)
        ->and(DB::table('afina_consumer_pauses')->count())->toBe(0)
        ->and(afinaOutageRow($id)->lease_token)->toBe($current->token)
        ->and((int) afinaOutageRow($id)->attempts)->toBe(2);

    expect($second->complete($current, DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, 'off')))->toBe(DeliveryStatus::RETRY)
        ->and((int) afinaOutageRow($id)->attempts)->toBe(1)
        ->and(Carbon::parse(afinaOutageRow($id)->next_at)->equalTo(Carbon::now()->addSeconds(300)))->toBeTrue()
        ->and(DB::table('afina_consumer_pauses')->whereNotNull('paused_at')->count())->toBe(1);
});

it('summarises deferrals at most once per interval, without the service text or personal data', function () {
    $this->transport->mode = 'deferred';
    $this->transport->retryAfter = 1;
    $this->transport->reason = 'Busy for jana@example.com, token=sk_live_123';
    foreach (range(1, 4) as $n) {
        ($this->publish)($n, "order-{$n}");
    }
    $worker = ($this->worker)(($this->pauses)(1000));

    for ($i = 0; $i < 10; $i++) {
        $worker->run();
        afinaAdvance(30);
    }

    afinaAdvance(30);
    $worker->run();
    $summaries = $this->logger->matching('aFina delivery deferred by the service');

    expect($this->transport->pushed)->toHaveCount(44)
        ->and(array_column($summaries, 'level'))->toBe(['info', 'info'])
        ->and($summaries[0]['context'])->toBe(['consumer_id' => 'remote', 'deferred' => 1, 'since_seconds' => 0, 'retry_after_seconds' => 1])
        ->and($summaries[1]['context'])->toBe(['consumer_id' => 'remote', 'deferred' => 40, 'since_seconds' => 330, 'retry_after_seconds' => 1])
        ->and($this->logger->matching('aFina delivery consumer paused'))->toBe([]);

    $dump = json_encode($this->logger->records);

    foreach (['jana@example.com', 'sk_live_123', 'Busy', 'customer'] as $leak) {
        expect($dump)->not->toContain($leak);
    }

    foreach ($this->logger->records as $record) {
        expect(array_diff(array_keys($record['context']), [
            'consumer_id', 'delivery_id', 'event_id', 'code', 'attempts', 'reason', 'waits', 'probe_seconds',
            'paused_seconds', 'via', 'deferred', 'since_seconds', 'retry_after_seconds', 'result',
        ]))->toBe([]);
    }
});

it('keeps delivering when the logger throws', function () {
    $logger = new class extends AbstractLogger {
        public function log($level, string|\Stringable $message, array $context = []): void
        {
            throw new RuntimeException('log disk full');
        }
    };
    $id = ($this->publish)(1);

    ($this->worker)(new ConsumerPauses(3, 300, 300, $logger))->run();

    expect(afinaOutageRow($id)->status)->toBe(DeliveryStatus::RETRY)
        ->and(DB::table('afina_consumer_pauses')->whereNotNull('paused_at')->count())->toBe(1);
});

it('lets an operator resume a paused consumer, recorded in afina_delivery_actions', function () {
    $id = ($this->publish)(1);
    $pauses = ($this->pauses)();
    $worker = ($this->worker)($pauses);
    $operations = new DeliveryOperations(null, $pauses);
    $worker->run();

    expect(fn () => $operations->resume('remote', ' ', 'why'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $operations->resume('erp', 'operator:7', 'why'))->toThrow(DeliveryException::class, 'not paused');

    afinaAdvance(60);
    $operations->resume('remote', 'operator:7', 'Service restored by the provider');
    $action = DB::table('afina_delivery_actions')->first();
    $resumed = $this->logger->matching('aFina delivery consumer resumed');

    expect(DB::table('afina_delivery_actions')->count())->toBe(1)
        ->and((array) $action)->toMatchArray(['delivery_id' => '', 'consumer_id' => 'remote', 'action' => 'resume',
            'from_status' => 'paused', 'actor_id' => 'operator:7', 'reason' => 'Service restored by the provider'])
        ->and($resumed[0]['context'])->toBe(['consumer_id' => 'remote', 'reason' => 'inactive', 'paused_seconds' => 60, 'via' => 'operator'])
        ->and(json_encode($resumed))->not->toContain('operator:7')
        ->and(fn () => $operations->resume('remote', 'operator:7', 'again'))->toThrow(DeliveryException::class, 'not paused');

    // Its own wait time still applies to the delivery; once due it goes without waiting for a probe.
    $this->transport->mode = 'accepted';
    afinaAdvance(240);
    $worker->run();

    expect(afinaOutageRow($id)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($pauses->all())->toBe([['consumer_id' => 'remote', 'paused' => false, 'reason' => null, 'paused_at' => null, 'probe_at' => null, 'waits' => 0]]);
});

it('records the consumer with operator actions on a delivery', function () {
    $this->transport->mode = 'rejected';
    $id = ($this->publish)(1);
    ($this->worker)()->run();

    (new DeliveryOperations())->redeliver(afinaOutageRow($id)->id, 'operator:7', 'Schema fixed');

    expect(DB::table('afina_delivery_actions')->value('consumer_id'))->toBe('remote');
});

/** An ERP connector whose service is down while $state['down'], and otherwise answers $up for event A. */
function afinaScriptedErp(object $test, ArrayObject $state, \Closure $up): AfinaScriptedSubscriber
{
    $erp = new AfinaScriptedSubscriber(static function (IntegrationEvent $event) use ($state, $up): DeliveryOutcome {
        if ($state['down']) {
            throw new ServiceUnavailableException('TIMEOUT: the ERP did not answer in time.');
        }

        return $event->source_entity_id === 'A' ? $up() : DeliveryOutcome::succeeded();
    });
    $test->subscriptions->register($erp, '', SubscriptionRegistry::ALL);
    $test->transport->mode = 'accepted';

    return $erp;
}

function afinaErpPausedAt(): ?string
{
    return DB::table('afina_consumer_pauses')->where('consumer_id', 'erp')->value('paused_at');
}

it('lifts the pause when a probe reaches the service but fails on its own event, and the other deliveries go on', function (string $kind, string $status) {
    $state = new ArrayObject(['down' => true]);
    $erp = afinaScriptedErp($this, $state, static fn () => throw ($kind === 'permanent'
        ? new PermanentIntegrationException('UNMAPPED_PRODUCT: HOME-VASE is not mapped.')
        : new RetryableIntegrationException('UNMAPPED_PRODUCT: HOME-VASE is not mapped.')));
    $ids = [($this->publish)(1, 'A'), ($this->publish)(2, 'B'), ($this->publish)(3, 'C')];
    $worker = ($this->worker)();

    $worker->run();
    expect(afinaErpPausedAt())->not->toBeNull()->and($erp->calls)->toBe(['A']);

    $state['down'] = false;
    afinaAdvance(300);
    $worker->run();
    $row = afinaOutageRow($ids[0], 'erp');
    $probes = $this->logger->matching('aFina delivery probe');

    // The probe delivery settles with the normal attempt accounting; the rest goes in the same run.
    expect($erp->calls)->toBe(['A', 'A', 'B', 'C'])
        ->and([$row->status, (int) $row->attempts, $row->error_code])->toBe([$status, 1, 'UNMAPPED_PRODUCT'])
        ->and(afinaOutageRow($ids[1], 'erp')->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaOutageRow($ids[2], 'erp')->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaErpPausedAt())->toBeNull()
        ->and($probes)->toHaveCount(1)
        ->and($probes[0]['context'])->toMatchArray(['consumer_id' => 'erp', 'event_id' => $ids[0], 'result' => $status])
        ->and(array_column($this->logger->matching('aFina delivery consumer resumed'), 'context'))
        ->toBe([['consumer_id' => 'erp', 'reason' => 'inactive', 'paused_seconds' => 300, 'via' => 'probe']]);
})->with([
    'a retryable error' => ['retryable', DeliveryStatus::RETRY],
    'a permanent error' => ['permanent', DeliveryStatus::DEAD],
]);

it('keeps the pause when the probe finds the service still unavailable', function (\Closure $answer, string $code, int $waits) {
    $state = new ArrayObject(['down' => true]);
    $erp = afinaScriptedErp($this, $state, $answer);
    $ids = [($this->publish)(1, 'A'), ($this->publish)(2, 'B')];
    $worker = ($this->worker)();

    $worker->run();
    $state['down'] = false;
    afinaAdvance(300);
    $worker->run();
    $row = afinaOutageRow($ids[0], 'erp');

    // Only a wait of this one delivery counts for its wait limit, never an outage.
    expect($erp->calls)->toBe(['A', 'A'])
        ->and([$row->status, (int) $row->attempts, (int) $row->waits])->toBe([DeliveryStatus::RETRY, 0, $waits])
        ->and(afinaOutageRow($ids[1], 'erp')->status)->toBe(DeliveryStatus::QUEUED)
        ->and(afinaErpPausedAt())->not->toBeNull()
        ->and($this->logger->matching('aFina delivery probe')[0]['context'])->toMatchArray(['result' => DeliveryStatus::RETRY, 'code' => $code])
        ->and($this->logger->matching('aFina delivery consumer resumed'))->toBe([]);
})->with([
    'unavailable' => [static fn () => throw new ServiceUnavailableException('CONNECTION_UNREACHABLE: no route.'), 'inactive', 0],
    'deferred' => [static fn () => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'busy', 60), 'deferred', 1],
]);

it('never buries a delivery nor spends its attempts through a three-day outage with many probes', function () {
    $state = new ArrayObject(['down' => true]);
    $erp = afinaScriptedErp($this, $state, static fn () => DeliveryOutcome::succeeded());
    $ids = [($this->publish)(1, 'A'), ($this->publish)(2, 'B'), ($this->publish)(3, 'C')];
    // The default wait limit: 50 waits and 24 hours.
    $worker = ($this->worker)();

    for ($elapsed = 0; $elapsed < 3 * 86400; $elapsed += 300) {
        $worker->run();
        afinaAdvance(300);
    }

    $rows = DB::table('afina_deliveries')->where('consumer_id', 'erp')->orderBy('event_id')->get();

    expect(count($erp->calls))->toBe(864)
        ->and($rows->map(static fn ($r) => [$r->status, (int) $r->attempts, (int) $r->waits])->all())
        ->toBe([[DeliveryStatus::RETRY, 0, 0], [DeliveryStatus::QUEUED, 0, 0], [DeliveryStatus::QUEUED, 0, 0]])
        ->and((int) $rows[0]->sends)->toBe(864)
        ->and($this->logger->matching('aFina delivery dead'))->toBe([])
        ->and(afinaErpPausedAt())->not->toBeNull();

    $state['down'] = false;
    $worker->run();

    expect(DB::table('afina_deliveries')->where('consumer_id', 'erp')->pluck('status')->unique()->all())->toBe([DeliveryStatus::SUCCEEDED])
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'erp')->pluck('attempts')->map(static fn ($a) => (int) $a)->all())->toBe([1, 1, 1])
        ->and($ids)->toHaveCount(3);
});

it('spends attempts once a delivery used up its waits while the others succeed, and buries it as waits_exhausted', function () {
    $erp = afinaScriptedErp($this, new ArrayObject(['down' => false]), static fn () => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'busy', 60));
    $ids = [($this->publish)(1, 'A'), ($this->publish)(2, 'B')];
    $worker = ($this->worker)(null, 2, 0);
    $state = static fn () => [afinaOutageRow($ids[0], 'erp')->status, (int) afinaOutageRow($ids[0], 'erp')->attempts, (int) afinaOutageRow($ids[0], 'erp')->waits];
    $start = Carbon::now()->getTimestamp();

    // Two free waits; the others go meanwhile, so the consumer never pauses.
    $worker->run();
    afinaAdvance(60);
    ($this->publish)(3, 'C');
    $worker->run();

    expect($state())->toBe([DeliveryStatus::RETRY, 0, 2])
        ->and(Carbon::parse(afinaOutageRow($ids[0], 'erp')->first_wait_at)->getTimestamp())->toBe($start)
        ->and($erp->calls)->toBe(['A', 'B', 'A', 'C']);

    // Past the limit each wait is a plain retry after its Retry-After, until the attempts run out.
    $seen = [];

    for ($i = 0; $i < 3; $i++) {
        afinaAdvance(60);
        $report = $worker->run();
        $seen[] = $state();
    }
    $row = afinaOutageRow($ids[0], 'erp');

    expect($seen)->toBe([[DeliveryStatus::RETRY, 1, 3], [DeliveryStatus::RETRY, 2, 4], [DeliveryStatus::DEAD, 3, 5]])
        ->and($report->dead)->toBe(1)
        ->and($row->last_error)->toEndWith('Gave up after 3 attempts and 5 waits.')
        ->and(array_column($this->logger->matching('aFina delivery dead'), 'context'))->toBe([[
            'consumer_id' => 'erp', 'delivery_id' => $row->id, 'event_id' => $ids[0], 'code' => 'waits_exhausted', 'attempts' => 3,
        ]])
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'erp')->where('status', DeliveryStatus::SUCCEEDED)->count())->toBe(2)
        ->and(DB::table('afina_consumer_pauses')->whereNotNull('paused_at')->count())->toBe(0);

    // A redelivery restores the wait limit with the attempts.
    (new DeliveryOperations())->redeliver($row->id, 'operator:7', 'Order fixed in the ERP');
    expect([(int) afinaOutageRow($ids[0], 'erp')->waits, afinaOutageRow($ids[0], 'erp')->first_wait_at])->toBe([0, null]);

    $worker->run();
    expect($state())->toBe([DeliveryStatus::RETRY, 0, 1]);
});

it('lifts the pause when the probe gets a wait past the limit', function () {
    $state = new ArrayObject(['down' => true]);
    $erp = afinaScriptedErp($this, $state, static fn () => DeliveryOutcome::wait(DeliveryOutcome::NO_RECEIPT, 'no receipt'));
    $ids = [($this->publish)(1, 'A'), ($this->publish)(2, 'B')];
    DB::table('afina_deliveries')->where('consumer_id', 'erp')->update(['waits' => 2]);
    $worker = ($this->worker)(null, 2, 0);

    $worker->run();
    $state['down'] = false;
    afinaAdvance(300);
    $worker->run();

    expect([afinaOutageRow($ids[0], 'erp')->status, (int) afinaOutageRow($ids[0], 'erp')->attempts, (int) afinaOutageRow($ids[0], 'erp')->waits])
        ->toBe([DeliveryStatus::RETRY, 1, 3])
        ->and(afinaOutageRow($ids[1], 'erp')->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaErpPausedAt())->toBeNull()
        ->and($erp->calls)->toBe(['A', 'A', 'B']);
});

it('spends attempts once the wait time since the first counted wait has passed', function () {
    afinaScriptedErp($this, new ArrayObject(['down' => false]), static fn () => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'busy', 300));
    $id = ($this->publish)(1, 'A');
    $worker = ($this->worker)(null, 0, 600);
    $firstWait = Carbon::now()->getTimestamp();

    $worker->run();
    afinaAdvance(300);
    $worker->run();
    $row = afinaOutageRow($id, 'erp');

    expect([(int) $row->attempts, (int) $row->waits, Carbon::parse($row->first_wait_at)->getTimestamp()])->toBe([0, 2, $firstWait]);

    afinaAdvance(300);
    $worker->run();
    $row = afinaOutageRow($id, 'erp');

    expect([$row->status, (int) $row->attempts, (int) $row->waits, Carbon::parse($row->first_wait_at)->getTimestamp()])->toBe([DeliveryStatus::RETRY, 1, 3, $firstWait])
        ->and(afinaErpPausedAt())->toBeNull();
});

it('counts no wait for the pause when a batch push waits past the wait limit, and never limits an outage', function () {
    $this->subscriptions->register(new RemoteDeliverySubscriber($this->transport, 10), '', SubscriptionRegistry::ALL);
    $ids = array_map(fn (int $n) => ($this->publish)($n, "order-{$n}"), [1, 2, 3]);
    DB::table('afina_deliveries')->update(['waits' => 2]);
    $this->transport->mode = 'deferred';
    $worker = ($this->worker)(null, 2, 0);
    $rows = static fn () => DB::table('afina_deliveries')->orderBy('event_id')->get(['attempts', 'waits', 'status'])
        ->map(static fn ($r) => [(int) $r->attempts, (int) $r->waits, $r->status])->all();

    $worker->run();

    expect($this->transport->pushed)->toBe([$ids])
        ->and($rows())->toBe(array_fill(0, 3, [1, 3, DeliveryStatus::RETRY]))
        ->and(DB::table('afina_consumer_pauses')->whereNotNull('paused_at')->count())->toBe(0)
        ->and($this->heartbeat->last(DeliveryWorker::WORKER)['stats']['waiting'])->toBe(0);

    // An inactive push past the limit still waits for free and pauses the consumer.
    $this->transport->mode = 'inactive';
    afinaAdvance(3600);
    $worker->run();

    expect($rows())->toBe(array_fill(0, 3, [1, 3, DeliveryStatus::RETRY]))
        ->and(DB::table('afina_consumer_pauses')->whereNotNull('paused_at')->count())->toBe(1);
});

it('reads the wait limit from the delivery settings', function () {
    $limits = static fn (DeliveryWorker $w) => [
        (new ReflectionProperty(DeliveryWorker::class, 'maxWaits'))->getValue($w),
        (new ReflectionProperty(DeliveryWorker::class, 'maxWaitSeconds'))->getValue($w),
    ];
    (new aFinaServiceProvider($this->app))->register();

    expect($limits($this->app->make(DeliveryWorker::class)))->toBe([50, 86400]);

    $this->app->forgetInstance(DeliveryWorker::class);
    $this->app['config']->set('cms.settings.aFina.delivery.wait_limit', ['waits' => 0, 'hours' => 0.5]);

    expect($limits($this->app->make(DeliveryWorker::class)))->toBe([0, 1800])
        ->and(fn () => new DeliveryWorker($this->subscriptions, new EventStore(), new Backoff(), $this->heartbeat, maxWaits: -1))
        ->toThrow(InvalidArgumentException::class);
});

it('validates the wait code and the pause settings', function () {
    expect(fn () => DeliveryOutcome::wait('later', 'x'))->toThrow(InvalidArgumentException::class)
        ->and(DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, 'x', 5))->toMatchObject(['kind' => DeliveryOutcome::RETRY, 'waits' => true, 'code' => 'deferred', 'retryAfterSeconds' => 5])
        ->and(DeliveryOutcome::retry('x')->waits)->toBeFalse()
        ->and(fn () => new ConsumerPauses(0))->toThrow(InvalidArgumentException::class)
        ->and(ConsumerPauses::fromConfig(['probe_minutes' => 2])->probeSeconds())->toBe(120)
        ->and(ConsumerPauses::fromConfig([])->probeSeconds())->toBe(300);
});

it('uses the site logger when one is bound and a NullLogger otherwise', function () {
    (new aFinaServiceProvider($this->app))->register();

    expect($this->app->make(ConsumerPauses::class)->logger())->toBeInstanceOf(NullLogger::class);

    $this->app->forgetInstance(ConsumerPauses::class);
    $this->app->instance(LoggerInterface::class, $this->logger);

    expect($this->app->make(ConsumerPauses::class)->logger())->toBe($this->logger)
        ->and((new ReflectionProperty(DeliveryWorker::class, 'pauses'))->getValue($this->app->make(DeliveryWorker::class)))
        ->toBe($this->app->make(ConsumerPauses::class))
        ->and((new ReflectionProperty(DeliveryOperations::class, 'pauses'))->getValue($this->app->make(DeliveryOperations::class)))
        ->toBe($this->app->make(ConsumerPauses::class));
});

it('uses the configured log channel of the site logger', function () {
    $channel = new AfinaRecordingLogger();
    $manager = new class ($channel) extends AbstractLogger {
        public array $asked = [];

        public function __construct(private LoggerInterface $channel)
        {
        }

        public function channel(string $name): LoggerInterface
        {
            $this->asked[] = $name;

            return $this->channel;
        }

        public function log($level, string|\Stringable $message, array $context = []): void
        {
        }
    };
    (new aFinaServiceProvider($this->app))->register();
    $this->app['config']->set('cms.settings.aFina.delivery.log_channel', 'afina');
    $this->app['config']->set('cms.settings.aFina.delivery.pause', ['after_waits' => 2, 'probe_minutes' => 1]);
    $this->app->instance(LoggerInterface::class, $manager);
    $pauses = $this->app->make(ConsumerPauses::class);

    expect($pauses->logger())->toBe($channel)
        ->and($manager->asked)->toBe(['afina'])
        ->and($pauses->probeSeconds())->toBe(60);
});

it('falls back to a NullLogger when the bound logger cannot be built', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->bind(LoggerInterface::class, static fn () => throw new RuntimeException('no log config'));

    expect($this->app->make(ConsumerPauses::class)->logger())->toBeInstanceOf(NullLogger::class);
});
