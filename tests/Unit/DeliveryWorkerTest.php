<?php

use Carbon\Carbon;
use Elcreator\aFina\Console\DeliverCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A subscriber driven by a closure that gets the event and the 1-based call number. */
final class AfinaTestSubscriber implements EventSubscriberInterface
{
    /** @var list<string> event ids in call order */
    public array $seen = [];

    /** @param list<string> $types */
    public function __construct(private string $id, private Closure $handler, private array $types = [SubscriptionRegistry::ALL])
    {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function eventTypes(): array
    {
        return $this->types;
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $this->seen[] = $event->event_id;

        return ($this->handler)($event, count($this->seen));
    }
}

function afinaDeliveryEvent(string $entityId = '1001', string $type = 'OrderCreated'): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => $type,
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => 'order',
        'source_entity_id' => $entityId,
        'occurred_at' => '2026-12-06T10:00:00.000Z',
        'recorded_at' => '2026-12-06T10:00:00.000Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => [],
    ]);
}

function afinaDeliveryRow(string $consumerId, string $eventId): object
{
    return DB::table('afina_deliveries')->where('consumer_id', $consumerId)->where('event_id', $eventId)->first();
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->subscriptions = new SubscriptionRegistry();
    $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
    $this->heartbeat = new Heartbeat();
    // The random source returns the top of the jitter range, so delays are exact.
    $this->worker = fn (int $maxAttempts = 3) => new DeliveryWorker(
        $this->subscriptions,
        new EventStore(),
        new Backoff($maxAttempts, 30, 3600, static fn (int $min, int $max) => $max),
        $this->heartbeat,
        60,
        10,
    );
    $this->subscribe = function (string $id, Closure $handler, array $types = [SubscriptionRegistry::ALL]): AfinaTestSubscriber {
        $subscriber = new AfinaTestSubscriber($id, $handler, $types);
        $this->subscriptions->register($subscriber);

        return $subscriber;
    };
    $this->publish = fn (string $entityId = '1001') => $this->publisher->publish(afinaDeliveryEvent($entityId))->record->event->event_id;
});

afterEach(function () {
    Carbon::setTestNow();
});

it('retries a transient failure after the backoff and then succeeds', function () {
    ($this->subscribe)('erp', function (IntegrationEvent $event, int $call) {
        if ($call === 1) {
            throw new RetryableIntegrationException('ERP is busy');
        }

        return DeliveryOutcome::succeeded(['invoice' => 'INV-7']);
    });
    $eventId = ($this->publish)();
    $worker = ($this->worker)();

    $report = $worker->run();
    $row = afinaDeliveryRow('erp', $eventId);

    expect($report->toArray())->toBe(['claimed' => 1, 'succeeded' => 0, 'retried' => 1, 'dead' => 0, 'fenced' => 0, 'parked' => 0])
        ->and($row->status)->toBe(DeliveryStatus::RETRY)
        ->and((int) $row->attempts)->toBe(1)
        ->and($row->lease_token)->toBeNull()
        ->and(Carbon::parse($row->next_at)->equalTo(Carbon::now()->addSeconds(30)))->toBeTrue()
        ->and($row->last_error)->toBe('RetryableIntegrationException: ERP is busy');

    // Not due yet.
    afinaAdvance(29);
    expect($worker->run()->claimed)->toBe(0);

    afinaAdvance(1);
    $report = $worker->run();
    $row = afinaDeliveryRow('erp', $eventId);

    expect($report->succeeded)->toBe(1)
        ->and($row->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and((int) $row->attempts)->toBe(2)
        ->and($row->last_error)->toBeNull()
        ->and($row->completed_at)->not->toBeNull()
        ->and(json_decode($row->remote_receipt, true))->toBe(['invoice' => 'INV-7']);
});

it('honours a retry-after hint from the outcome', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::retry('Rate limited', 120));
    $eventId = ($this->publish)();

    ($this->worker)()->run();

    expect(Carbon::parse(afinaDeliveryRow('erp', $eventId)->next_at)->equalTo(Carbon::now()->addSeconds(120)))->toBeTrue();
});

it('buries a permanent failure at once with its remedy', function (Closure $handler) {
    $subscriber = ($this->subscribe)('erp', $handler);
    $eventId = ($this->publish)();

    $report = ($this->worker)()->run();
    $row = afinaDeliveryRow('erp', $eventId);

    expect($report->dead)->toBe(1)
        ->and($row->status)->toBe(DeliveryStatus::DEAD)
        ->and((int) $row->attempts)->toBe(1)
        ->and($row->completed_at)->not->toBeNull()
        ->and($row->last_error)->toContain('Account 4711 is not mapped')
        ->and($row->last_error)->not->toContain('Remedy')
        ->and($row->remedy)->toBe('Map the account in the connection settings.');

    afinaAdvance(86400);
    expect(($this->worker)()->run()->claimed)->toBe(0)
        ->and($subscriber->seen)->toHaveCount(1);
})->with([
    'exception' => [fn () => throw new PermanentIntegrationException('Account 4711 is not mapped', 'Map the account in the connection settings.')],
    'outcome' => [fn () => DeliveryOutcome::permanent('Account 4711 is not mapped', 'Map the account in the connection settings.')],
]);

it('goes dead when the attempts run out', function (Closure $handler) {
    $subscriber = ($this->subscribe)('erp', $handler);
    $eventId = ($this->publish)();
    $worker = ($this->worker)(3);

    $statuses = [];

    for ($i = 0; $i < 5; $i++) {
        $worker->run();
        $statuses[] = afinaDeliveryRow('erp', $eventId)->status;
        afinaAdvance(3600);
    }

    $row = afinaDeliveryRow('erp', $eventId);

    expect($statuses)->toBe(['retry', 'retry', 'dead', 'dead', 'dead'])
        ->and($subscriber->seen)->toHaveCount(3)
        ->and((int) $row->attempts)->toBe(3)
        ->and($row->last_error)->toContain('Gave up after 3 attempts');
})->with([
    'unexpected throwable' => [fn () => throw new TypeError('bad argument')],
    'retry outcome' => [fn () => DeliveryOutcome::retry('Timeout')],
]);

it('spaces retries exponentially within the jitter bounds and caps them', function () {
    $drawn = [];
    $backoff = new Backoff(10, 30, 3600, function (int $min, int $max) use (&$drawn) {
        $drawn[] = [$min, $max];

        return $min;
    });

    expect($backoff->bounds(1))->toBe([15, 30])
        ->and($backoff->bounds(2))->toBe([30, 60])
        ->and($backoff->bounds(3))->toBe([60, 120])
        ->and($backoff->bounds(8))->toBe([1800, 3600])
        ->and($backoff->bounds(40))->toBe([1800, 3600])
        ->and($backoff->delay(2))->toBe(30)
        ->and($drawn)->toBe([[30, 60]])
        ->and($backoff->delay(2, 7200))->toBe(3600)
        ->and($backoff->delay(2, 0))->toBe(1)
        ->and($backoff->exhausted(9))->toBeFalse()
        ->and($backoff->exhausted(10))->toBeTrue();

    $real = new Backoff(10, 30, 3600);

    for ($i = 0; $i < 50; $i++) {
        expect($real->delay(3))->toBeGreaterThanOrEqual(60)->toBeLessThanOrEqual(120);
    }

    expect(fn () => new Backoff(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Backoff(3, 60, 30))->toThrow(InvalidArgumentException::class);
});

it('rejects completion through a lease that was taken over', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::succeeded());
    $eventId = ($this->publish)();
    $first = ($this->worker)();
    $second = ($this->worker)();

    $stale = $first->claimNext();

    expect($stale->attempts)->toBe(1)
        ->and($second->claimNext())->toBeNull();

    afinaAdvance(61);
    $current = $second->claimNext();

    expect($current->token)->not->toBe($stale->token)
        ->and($current->attempts)->toBe(2)
        ->and($first->complete($stale, DeliveryOutcome::succeeded()))->toBe(DeliveryWorker::FENCED)
        ->and($first->complete($stale, DeliveryOutcome::retry('late')))->toBe(DeliveryWorker::FENCED)
        ->and($first->complete($stale, DeliveryOutcome::permanent('late')))->toBe(DeliveryWorker::FENCED);

    $row = afinaDeliveryRow('erp', $eventId);
    expect($row->status)->toBe(DeliveryStatus::RUNNING)
        ->and($row->lease_token)->toBe($current->token)
        ->and($row->last_error)->toBeNull();

    expect($second->complete($current, DeliveryOutcome::succeeded()))->toBe(DeliveryStatus::SUCCEEDED)
        ->and($first->complete($stale, DeliveryOutcome::succeeded()))->toBe(DeliveryWorker::FENCED)
        ->and($second->complete($current, DeliveryOutcome::retry('twice')))->toBe(DeliveryWorker::FENCED)
        ->and(afinaDeliveryRow('erp', $eventId)->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('buries a delivery whose final attempt lost its lease instead of running it again', function () {
    $subscriber = ($this->subscribe)('erp', fn () => DeliveryOutcome::succeeded());
    $eventId = ($this->publish)();
    DB::table('afina_deliveries')->update(['attempts' => 2]);
    $worker = ($this->worker)(3);

    expect($worker->claimNext()->attempts)->toBe(3);

    // The worker died mid-call; the lease runs out.
    afinaAdvance(61);
    $report = $worker->run();
    $row = afinaDeliveryRow('erp', $eventId);

    expect($report->dead)->toBe(1)
        ->and($subscriber->seen)->toBe([])
        ->and($row->status)->toBe(DeliveryStatus::DEAD)
        ->and($row->lease_token)->toBeNull()
        ->and($row->last_error)->toContain('lease expired during attempt 3 of 3');
});

it('holds later events of an aggregate behind a failing one, for that consumer only', function () {
    $first = ($this->publish)('1001');
    $second = ($this->publish)('1001');
    $other = ($this->publish)('1002');
    $erp = ($this->subscribe)('erp', fn (IntegrationEvent $event) => $event->event_id === $first
        ? throw new RuntimeException('cannot post')
        : DeliveryOutcome::succeeded());
    $audit = ($this->subscribe)('audit', fn () => DeliveryOutcome::succeeded());

    // Subscribed after publishing: register the rows the outbox would have written.
    foreach ([$first, $second, $other] as $eventId) {
        foreach (['audit', 'erp'] as $consumer) {
            DB::table('afina_deliveries')->insert([
                'id' => substr("{$consumer}-{$eventId}", 0, 36), 'event_id' => $eventId, 'consumer_id' => $consumer,
                'status' => 'queued', 'attempts' => 0, 'next_at' => Carbon::now(),
            ]);
        }
    }

    $worker = ($this->worker)(2);
    $worker->run();

    expect($audit->seen)->toBe([$first, $other, $second])
        ->and($erp->seen)->toBe([$first, $other])
        ->and(afinaDeliveryRow('erp', $first)->status)->toBe(DeliveryStatus::RETRY)
        ->and(afinaDeliveryRow('erp', $second)->status)->toBe(DeliveryStatus::QUEUED)
        ->and((int) afinaDeliveryRow('erp', $second)->attempts)->toBe(0);

    afinaAdvance(3600);
    $worker->run();

    // Dead still blocks: n+1 waits for an operator decision on n.
    expect(afinaDeliveryRow('erp', $first)->status)->toBe(DeliveryStatus::DEAD)
        ->and(afinaDeliveryRow('erp', $second)->status)->toBe(DeliveryStatus::QUEUED);

    afinaAdvance(3600);
    expect($worker->run()->claimed)->toBe(0);

    (new DeliveryOperations())->ignore(substr("erp-{$first}", 0, 36), 'operator:7', 'Posted by hand in the ERP');
    $worker->run();

    expect(afinaDeliveryRow('erp', $second)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($erp->seen)->toBe([$first, $other, $first, $second]);
});

it('delivers an aggregate in order within one run', function () {
    $ids = [($this->publish)(), ($this->publish)(), ($this->publish)()];
    $erp = ($this->subscribe)('erp', fn () => DeliveryOutcome::succeeded());
    DB::table('afina_deliveries')->insert(array_map(static fn (string $eventId) => [
        'id' => $eventId, 'event_id' => $eventId, 'consumer_id' => 'erp', 'status' => 'queued', 'attempts' => 0,
    ], array_reverse($ids)));

    $report = ($this->worker)()->run();

    expect($report->succeeded)->toBe(3)
        ->and($erp->seen)->toBe($ids);
});

it('keeps delivering to other subscribers while one keeps failing', function () {
    $broken = ($this->subscribe)('broken', fn () => throw new Error('subscriber bug'));
    $ok = ($this->subscribe)('ok', fn () => DeliveryOutcome::succeeded());
    $events = [($this->publish)('1'), ($this->publish)('2')];

    $report = ($this->worker)()->run();

    expect($report->toArray())->toBe(['claimed' => 4, 'succeeded' => 2, 'retried' => 2, 'dead' => 0, 'fenced' => 0, 'parked' => 0])
        ->and($ok->seen)->toBe($events)
        ->and($broken->seen)->toBe($events)
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'ok')->pluck('status')->unique()->all())->toBe(['succeeded'])
        ->and(afinaDeliveryRow('broken', $events[0])->last_error)->toBe('Error: subscriber bug');
});

it('leaves deliveries of consumers without a handler in this process alone', function () {
    $this->subscriptions->subscribe('afina.remote.v1', [SubscriptionRegistry::ALL]);
    $eventId = ($this->publish)();

    expect(($this->worker)()->run()->claimed)->toBe(0)
        ->and(afinaDeliveryRow('afina.remote.v1', $eventId)->status)->toBe(DeliveryStatus::QUEUED)
        ->and((int) afinaDeliveryRow('afina.remote.v1', $eventId)->attempts)->toBe(0);
});

it('lets an operator redeliver a dead delivery with the same event id', function () {
    $erp = ($this->subscribe)('erp', fn (IntegrationEvent $event, int $call) => $call === 1
        ? DeliveryOutcome::permanent('Missing tax mapping')
        : DeliveryOutcome::succeeded());
    $eventId = ($this->publish)();
    $worker = ($this->worker)();
    $worker->run();
    $id = afinaDeliveryRow('erp', $eventId)->id;

    (new DeliveryOperations())->redeliver($id, 'operator:7', 'Tax mapping added');
    $row = afinaDeliveryRow('erp', $eventId);

    expect($row->status)->toBe(DeliveryStatus::QUEUED)
        ->and((int) $row->attempts)->toBe(0)
        ->and($row->completed_at)->toBeNull()
        ->and(DB::table('afina_deliveries')->count())->toBe(1);

    $worker->run();

    $action = DB::table('afina_delivery_actions')->first();
    expect(afinaDeliveryRow('erp', $eventId)->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($erp->seen)->toBe([$eventId, $eventId])
        ->and($action->delivery_id)->toBe($id)
        ->and($action->action)->toBe('redeliver')
        ->and($action->from_status)->toBe('dead')
        ->and($action->actor_id)->toBe('operator:7')
        ->and($action->reason)->toBe('Tax mapping added');
});

it('lets an operator ignore a delivery and later redeliver it', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::retry('Timeout'));
    $eventId = ($this->publish)();
    ($this->worker)()->run();
    $id = afinaDeliveryRow('erp', $eventId)->id;
    $operations = new DeliveryOperations();

    $operations->ignore($id, 'operator:7', 'Duplicate of INV-7');

    expect(afinaDeliveryRow('erp', $eventId)->status)->toBe(DeliveryStatus::IGNORED);

    afinaAdvance(3600);
    expect(($this->worker)()->run()->claimed)->toBe(0);

    $operations->redeliver($id, 'operator:8', 'Not a duplicate after all');

    expect(afinaDeliveryRow('erp', $eventId)->status)->toBe(DeliveryStatus::QUEUED)
        ->and(DB::table('afina_delivery_actions')->orderBy('created_at')->pluck('action')->all())->toBe(['ignore', 'redeliver']);
});

it('refuses operator actions that do not apply', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::succeeded());
    $eventId = ($this->publish)();
    $id = afinaDeliveryRow('erp', $eventId)->id;
    $operations = new DeliveryOperations();
    $worker = ($this->worker)();

    expect(fn () => $operations->redeliver($id, 'operator:7', 'why'))->toThrow(DeliveryException::class, 'is queued')
        ->and(fn () => $operations->ignore($id, 'operator:7', ' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $operations->ignore($id, '', 'why'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $operations->ignore('nope', 'operator:7', 'why'))->toThrow(DeliveryException::class, 'does not exist');

    $lease = $worker->claimNext();
    expect(fn () => $operations->ignore($id, 'operator:7', 'why'))->toThrow(DeliveryException::class, 'is running');

    $worker->complete($lease, DeliveryOutcome::succeeded());
    expect(fn () => $operations->redeliver($id, 'operator:7', 'why'))->toThrow(DeliveryException::class, 'is succeeded')
        ->and(fn () => $operations->ignore($id, 'operator:7', 'why'))->toThrow(DeliveryException::class, 'is succeeded')
        ->and(DB::table('afina_delivery_actions')->count())->toBe(0);
});

it('stores the last error without secrets', function () {
    ($this->subscribe)('erp', fn () => throw new RuntimeException(
        "POST https://shop:pa55word@erp.example.com/v1/invoices?api_key=sk_live_51abc failed\n"
        . 'Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl client_secret="hunter2" '
        . 'token: tok_123 ' . str_repeat('A1b2', 12) . ' event 0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02'
    ));
    $eventId = ($this->publish)();

    ($this->worker)()->run();
    $error = afinaDeliveryRow('erp', $eventId)->last_error;

    expect($error)->toStartWith('RuntimeException: POST https://********@erp.example.com/v1/invoices?api_key=********')
        ->and($error)->toContain('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02')
        ->and($error)->not->toContain("\n");

    foreach (['pa55word', 'sk_live_51abc', 'eyJhbGciOiJIUzI1NiJ9', 'hunter2', 'tok_123', 'A1b2A1b2'] as $secret) {
        expect($error)->not->toContain($secret);
    }

    ($this->subscribe)('long', fn () => throw new RuntimeException(str_repeat('word ', 1000)));
    ($this->publish)('2');
    ($this->worker)()->run();

    expect(strlen(DB::table('afina_deliveries')->where('consumer_id', 'long')->value('last_error')))->toBeLessThanOrEqual(1000);
});

it('writes a heartbeat with the run counters', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::succeeded());
    ($this->publish)();

    expect($this->heartbeat->last(DeliveryWorker::WORKER))->toBeNull()
        ->and($this->heartbeat->isFresh(DeliveryWorker::WORKER, 60))->toBeFalse();

    ($this->worker)()->run();
    $beat = $this->heartbeat->last(DeliveryWorker::WORKER);

    expect($beat['beat_at']->equalTo(Carbon::now()))->toBeTrue()
        ->and($beat['pid'])->toBe(getmypid())
        ->and($beat['stats'])->toMatchArray(['claimed' => 1, 'succeeded' => 1])
        ->and($this->heartbeat->isFresh(DeliveryWorker::WORKER, 60))->toBeTrue();

    // An idle run beats too, on the same row.
    afinaAdvance(120);
    expect($this->heartbeat->isFresh(DeliveryWorker::WORKER, 60))->toBeFalse();

    ($this->worker)()->run();

    expect($this->heartbeat->isFresh(DeliveryWorker::WORKER, 60))->toBeTrue()
        ->and($this->heartbeat->last(DeliveryWorker::WORKER)['stats']['claimed'])->toBe(0)
        ->and(DB::table('afina_heartbeats')->count())->toBe(1);
});

it('runs from afina:deliver and reports the counters', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::succeeded());
    ($this->subscribe)('bad', fn () => throw new RuntimeException('down'));
    ($this->publish)();
    ($this->publish)('2');

    $command = new DeliverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput(['--limit' => '3'], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    expect($command->handle(($this->worker)()))->toBe(0)
        ->and(trim($output->fetch()))->toBe('[afina:deliver] claimed 3, succeeded 1, retried 2, dead 0, fenced 0.')
        ->and(DB::table('afina_deliveries')->where('status', 'queued')->count())->toBe(1);
});

it('acknowledges a success whose receipt cannot be encoded and carries on', function () {
    ($this->subscribe)('a.bad-receipt', fn () => DeliveryOutcome::succeeded(['ref' => "\xff", 'n' => NAN]));
    $ok = ($this->subscribe)('b.ok', fn () => DeliveryOutcome::succeeded());
    $eventId = ($this->publish)();

    $report = ($this->worker)()->run();

    expect($report->succeeded)->toBe(2)
        ->and($ok->seen)->toBe([$eventId])
        ->and(afinaDeliveryRow('a.bad-receipt', $eventId)->status)->toBe(DeliveryStatus::SUCCEEDED);
});

it('buries a delivery whose stored event cannot be read', function () {
    ($this->subscribe)('erp', fn () => DeliveryOutcome::succeeded());
    $eventId = ($this->publish)();
    DB::table('afina_events')->update(['redactions' => '{broken']);

    ($this->worker)()->run();
    $row = afinaDeliveryRow('erp', $eventId);

    expect($row->status)->toBe(DeliveryStatus::DEAD)
        ->and($row->last_error)->toStartWith('JsonException:')
        ->and($row->remedy)->toBe('Restore the stored event or ignore the delivery.');
})->skip(afinaOnServer(), 'a server json column refuses the malformed text this test stores');

it('keeps an error message that is not valid UTF-8', function () {
    ($this->subscribe)('erp', fn () => throw new RuntimeException("caf\xE9 down, password=s3cret"));
    $eventId = ($this->publish)();

    ($this->worker)()->run();
    $error = afinaDeliveryRow('erp', $eventId)->last_error;

    expect($error)->toBe('RuntimeException: caf? down, password=********')
        ->and(mb_check_encoding($error, 'UTF-8'))->toBeTrue();
});
