<?php

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Transport\EnrollmentRequest;
use Elcreator\aFina\Transport\EventBatch;
use Elcreator\aFina\Transport\EventReceipt;
use Elcreator\aFina\Transport\HistoryDecision;
use Elcreator\aFina\Transport\NullRemoteTransport;
use Elcreator\aFina\Transport\RemoteBackfill;
use Elcreator\aFina\Transport\RemoteDeliverySubscriber;
use Elcreator\aFina\Transport\RemoteTransportInterface;
use Elcreator\aFina\Transport\TransportAcknowledgement;
use Elcreator\aFina\Transport\TransportCapabilities;
use Elcreator\aFina\Transport\TransportHealth;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** Records every batch and answers with receipts built by a closure. */
final class AfinaFakeTransport implements RemoteTransportInterface
{
    /** @var list<EventBatch> */
    public array $batches = [];

    public function __construct(private ?Closure $answer = null, private bool $enabled = true, private int $maxBatchSize = 10)
    {
    }

    public function capabilities(): TransportCapabilities
    {
        return new TransportCapabilities($this->enabled, $this->maxBatchSize, ['events.push']);
    }

    public function push(EventBatch $batch): TransportAcknowledgement
    {
        $this->batches[] = $batch;

        return $this->answer !== null
            ? ($this->answer)($batch)
            : new TransportAcknowledgement(true, array_map(
                static fn (string $id) => new EventReceipt($id, EventReceipt::ACCEPTED, '', 7, 'sha256:abc'),
                $batch->eventIds(),
            ));
    }

    public function health(): TransportHealth
    {
        return new TransportHealth(TransportHealth::OK);
    }
}

/** A fixed id: the observe view carries it, so it is card-scanned like the payload. */
function afinaTransportEvent(array $payload = [], string $eventId = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01'): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => $eventId,
        'event_type' => 'OrderPaid',
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => 'order',
        'source_entity_id' => '1001',
        'occurred_at' => '2026-12-06T10:00:00.000Z',
        'recorded_at' => '2026-12-06T10:00:00.000Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => $payload,
    ]);
}

function afinaTransportRecord(): EventRecord
{
    return EventRecord::forEvent(afinaTransportEvent(['status' => 'paid']), 1, 'local', 1);
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('binds the null transport by default and registers no remote consumer', function () {
    (new aFinaServiceProvider($this->app))->register();
    $transport = $this->app->make(RemoteTransportInterface::class);
    $registry = $this->app->make(SubscriptionRegistry::class);

    expect($transport)->toBeInstanceOf(NullRemoteTransport::class)
        ->and($transport->capabilities()->enabled)->toBeFalse()
        ->and($transport->health()->status)->toBe(TransportHealth::DISABLED)
        ->and($transport->push(new EventBatch([afinaTransportRecord()]))->active)->toBeFalse()
        ->and($transport->push(new EventBatch([afinaTransportRecord()]))->receipts())->toBe([])
        ->and($registry->get(RemoteDeliverySubscriber::CONSUMER))->toBeNull()
        ->and($registry->handledConsumers())->toBe([]);
});

it('fans out and delivers as before without a transport, leaving remote rows untouched', function () {
    (new aFinaServiceProvider($this->app))->register();
    $registry = $this->app->make(SubscriptionRegistry::class);
    $seen = new ArrayObject();
    $registry->register(new class ($seen) implements EventSubscriberInterface {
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

    $result = $this->app->make(EventPublisher::class)->publish(afinaTransportEvent(['status' => 'paid']));
    // A row left from an earlier hosted period must wait for reconnection, not be sent or settled.
    DB::table('afina_deliveries')->insert([
        'id' => 'remote-left-over', 'event_id' => $result->record->event->event_id, 'consumer_id' => 'remote',
        'status' => 'queued', 'attempts' => 0, 'next_at' => Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);

    $report = $this->app->make(DeliveryWorker::class)->run();
    $left = DB::table('afina_deliveries')->where('id', 'remote-left-over')->first();

    expect($result->consumers)->toBe(['erp'])
        ->and($report->succeeded)->toBe(1)
        ->and($seen->getArrayCopy())->toBe([$result->record->event->event_id])
        ->and($left->status)->toBe('queued')
        ->and((int) $left->attempts)->toBe(0);
});

it('keeps a transport bound before or after its own registration', function (bool $before) {
    $fake = new AfinaFakeTransport();
    $bind = fn () => $this->app->instance(RemoteTransportInterface::class, $fake);

    if ($before) {
        $bind();
    }
    (new aFinaServiceProvider($this->app))->register();
    if (!$before) {
        $bind();
    }

    expect($this->app->make(RemoteTransportInterface::class))->toBe($fake)
        ->and($this->app->make(SubscriptionRegistry::class)->subscriber('remote'))->toBeInstanceOf(RemoteDeliverySubscriber::class);
})->with(['bound before' => [true], 'bound after' => [false]]);

it('registers no remote consumer while a bound transport is not enabled', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->instance(RemoteTransportInterface::class, new AfinaFakeTransport(null, false));

    expect($this->app->make(SubscriptionRegistry::class)->get('remote'))->toBeNull();
});

it('pushes the minimised record through the worker and keeps the durable receipt', function () {
    $fake = new AfinaFakeTransport();
    (new aFinaServiceProvider($this->app))->register();
    $this->app->instance(RemoteTransportInterface::class, $fake);

    $event = afinaTransportEvent([
        'status' => 'captured',
        'amount_minor' => 4200,
        'currency' => 'EUR',
        'customer' => ['email' => 'jana@example.com', 'name' => 'Jana Novak'],
        'note' => 'ring twice',
    ]);
    $result = $this->app->make(EventPublisher::class)->publish($event);
    $report = $this->app->make(DeliveryWorker::class)->run();
    $row = DB::table('afina_deliveries')->where('consumer_id', 'remote')->first();

    expect($result->consumers)->toBe(['remote'])
        ->and($report->succeeded)->toBe(1)
        ->and($fake->batches)->toHaveCount(1);

    $pushed = $fake->batches[0]->records[0];

    expect($pushed->event->event_id)->toBe($event->event_id)
        ->and($pushed->event->payload)->toBe([
            'id' => $event->event_id, 'status' => 'captured', 'amount_minor' => 4200, 'currency' => 'EUR',
            'occurred_at' => '2026-12-06T10:00:00.000Z',
        ])
        ->and($pushed->stream_seq)->toBe($result->record->stream_seq)
        ->and($pushed->aggregate_seq)->toBe(1)
        ->and($pushed->payload_hash)->toBe(EventValidator::payloadHash($pushed->event->payload))
        ->and($pushed->payload_hash)->not->toBe($result->record->payload_hash)
        ->and(array_column($pushed->redactions, 'path'))->toContain('/customer', '/note')
        ->and($pushed->toJson())->not->toContain('jana@example.com')
        ->and($row->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaCanon(json_decode($row->remote_receipt, true)))->toBe(afinaCanon(['status' => 'accepted', 'ledger_index' => 7, 'entry_hash' => 'sha256:abc']));
});

it('settles a delivery only on a durable receipt', function (Closure $answer, string $kind, string $error) {
    $outcome = (new RemoteDeliverySubscriber(new AfinaFakeTransport($answer)))->handleRecord(afinaTransportRecord());

    expect($outcome->kind)->toBe($kind)
        ->and($outcome->error)->toContain($error);
})->with([
    'duplicate' => [fn (EventBatch $b) => new TransportAcknowledgement(true, [new EventReceipt($b->eventIds()[0], EventReceipt::DUPLICATE)]), DeliveryOutcome::SUCCEEDED, ''],
    'deferred' => [fn (EventBatch $b) => new TransportAcknowledgement(true, [new EventReceipt($b->eventIds()[0], EventReceipt::DEFERRED, 'busy', retryAfterSeconds: 90)]), DeliveryOutcome::RETRY, 'busy'],
    'rejected' => [fn (EventBatch $b) => new TransportAcknowledgement(true, [new EventReceipt($b->eventIds()[0], EventReceipt::REJECTED, 'schema')]), DeliveryOutcome::PERMANENT, 'schema'],
    'no receipt' => [fn (EventBatch $b) => new TransportAcknowledgement(true, []), DeliveryOutcome::RETRY, 'no receipt'],
    'inactive' => [fn (EventBatch $b) => TransportAcknowledgement::inactive(), DeliveryOutcome::RETRY, 'not active'],
]);

it('passes the deferral hint on to the backoff', function () {
    $answer = fn (EventBatch $b) => new TransportAcknowledgement(true, [new EventReceipt($b->eventIds()[0], EventReceipt::DEFERRED, 'later', retryAfterSeconds: 90)]);

    expect((new RemoteDeliverySubscriber(new AfinaFakeTransport($answer)))->handleRecord(afinaTransportRecord())->retryAfterSeconds)->toBe(90);
});

it('refuses the envelope-only entry point', function () {
    expect(fn () => (new RemoteDeliverySubscriber(new NullRemoteTransport()))->handle(afinaTransportEvent()))
        ->toThrow(LogicException::class);
});

it('validates batches and acknowledgements', function () {
    $record = afinaTransportRecord();

    expect(fn () => new EventBatch([]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new EventBatch([$record, $record]))->toThrow(InvalidArgumentException::class, 'twice')
        ->and(fn () => new TransportAcknowledgement(false, [new EventReceipt($record->event->event_id, EventReceipt::ACCEPTED)]))
        ->toThrow(InvalidArgumentException::class, 'inactive')
        ->and(fn () => new EventReceipt('x', 'delivered'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new TransportCapabilities(true, 0))->toThrow(InvalidArgumentException::class)
        ->and((new EventBatch([$record]))->eventIds())->toBe([$record->event->event_id]);
});

it('keeps the enrolment token out of dumps', function () {
    $request = new EnrollmentRequest('https://sync.example', 'one-time-grant-123', 'Shop');

    expect(print_r($request, true))->not->toContain('one-time-grant-123');
});

/** Event n of an aggregate; ids keep letters between digit runs, so the card scan never matches them. */
function afinaRemoteEvent(int $n, string $entityId, array $payload = ['status' => 'paid']): IntegrationEvent
{
    return IntegrationEvent::fromArray(array_replace(afinaTransportEvent($payload)->toArray(), [
        'event_id' => sprintf('0192a4f0-7c1e-7d3a-9b1e-%012x', $n),
        'source_entity_id' => $entityId,
    ]));
}

/** @return list<list<string>> pushed event ids per push */
function afinaPushedIds(AfinaFakeTransport $fake): array
{
    return array_map(static fn (EventBatch $b) => $b->eventIds(), $fake->batches);
}

function afinaRemoteRow(string $eventId): ?object
{
    return DB::table('afina_deliveries')->where('event_id', $eventId)->where('consumer_id', 'remote')->first();
}

/** Registers the provider with an enabled fake transport and optional config overrides. */
function afinaRemoteKernel(Container $app, AfinaFakeTransport $fake, array $config = []): void
{
    (new aFinaServiceProvider($app))->register();
    $app->instance(RemoteTransportInterface::class, $fake);

    foreach ($config as $key => $value) {
        $app['config']->set('cms.settings.aFina.' . $key, $value);
    }
}

it('gives test and sandbox events to the remote consumer, never to a live consumer', function () {
    afinaRemoteKernel($this->app, new AfinaFakeTransport());
    $registry = $this->app->make(SubscriptionRegistry::class);
    $registry->subscribe('erp', [SubscriptionRegistry::ALL]);
    $publisher = $this->app->make(EventPublisher::class);

    $test = $publisher->publish(afinaRemoteEvent(1, '1001', ['status' => 'paid', 'environment' => 'test']));
    $sandbox = $publisher->publish(afinaRemoteEvent(2, '1002', ['status' => 'paid', 'environment' => 'sandbox']));
    $live = $publisher->publish(afinaRemoteEvent(3, '1003', ['status' => 'paid', 'environment' => 'live']));

    expect($test->consumers)->toBe(['remote'])
        ->and($sandbox->consumers)->toBe(['remote'])
        ->and($live->consumers)->toBe(['erp', 'remote'])
        ->and($registry->environment('remote'))->toBe(SubscriptionRegistry::ALL)
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'erp')->pluck('event_id')->all())->toBe([$live->record->event->event_id]);
});

it('stores the ledger position and hash from the receipt with the ack, and the optional receipt fields', function () {
    $hash = 'sha256:' . str_repeat('ab', 32);
    $fake = new AfinaFakeTransport(fn (EventBatch $b) => new TransportAcknowledgement(true, [new EventReceipt(
        $b->eventIds()[0], EventReceipt::ACCEPTED, '', 41, $hash, null, '2026-12-06T10:00:01.000Z', 'rcpt_9', '1.0',
    )]));
    afinaRemoteKernel($this->app, $fake);
    $id = $this->app->make(EventPublisher::class)->publish(afinaRemoteEvent(1, '1001'))->record->event->event_id;

    $this->app->make(DeliveryWorker::class)->run();
    $row = afinaRemoteRow($id);

    expect(strlen($hash))->toBe(71)
        ->and($row->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and((int) $row->ledger_index)->toBe(41)
        ->and($row->entry_hash)->toBe($hash)
        ->and(afinaCanon(json_decode($row->remote_receipt, true)))->toBe(afinaCanon([
            'status' => 'accepted', 'ledger_index' => 41, 'entry_hash' => $hash,
            'received_at' => '2026-12-06T10:00:01.000Z', 'remote_identity' => 'rcpt_9', 'protocol_version' => '1.0',
        ]));
});

it('acknowledges a receipt whose ledger values the columns cannot hold, keeping them in the receipt only', function (?int $index, ?string $hash) {
    $fake = new AfinaFakeTransport(fn (EventBatch $b) => new TransportAcknowledgement(true, [
        new EventReceipt($b->eventIds()[0], EventReceipt::DUPLICATE, '', $index, $hash),
    ]));
    afinaRemoteKernel($this->app, $fake);
    $id = $this->app->make(EventPublisher::class)->publish(afinaRemoteEvent(1, '1001'))->record->event->event_id;

    $this->app->make(DeliveryWorker::class)->run();
    $row = afinaRemoteRow($id);

    expect($row->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and($row->ledger_index)->toBeNull()
        ->and($row->entry_hash)->toBeNull()
        ->and(json_decode($row->remote_receipt, true)['status'])->toBe('duplicate');
})->with([
    'none' => [null, null],
    'negative index, overlong hash' => [-1, 'sha256:' . str_repeat('a', 65)],
    'hash with spaces' => [null, 'sha256 abc'],
]);

it('omits the optional receipt fields that are not set, keeping the key order', function () {
    expect((new EventReceipt('e', EventReceipt::ACCEPTED, '', 1, 'sha256:x', protocolVersion: '1.0'))->toArray())
        ->toBe(['status' => 'accepted', 'ledger_index' => 1, 'entry_hash' => 'sha256:x', 'protocol_version' => '1.0']);
});

it('hands out the same minimised view the worker pushes', function () {
    $fake = new AfinaFakeTransport();
    afinaRemoteKernel($this->app, $fake, ['minimisation.recipients' => ['remote' => ['mode' => 'allowlist', 'allow' => ['/status', '/note']]]]);
    $event = afinaRemoteEvent(1, '1001', ['status' => 'paid', 'note' => 'ring', 'email' => 'jana@example.com']);
    $this->app->make(EventPublisher::class)->publish($event);
    $worker = $this->app->make(DeliveryWorker::class);

    $view = $worker->view($event->event_id, 'remote');
    $worker->run();

    expect($view->event->payload)->toBe(['note' => 'ring', 'status' => 'paid'])
        ->and($fake->batches[0]->records[0]->toJson())->toBe($view->toJson())
        ->and($this->app->make(Minimiser::class)->project($this->app->make(EventStore::class)->find($event->event_id), 'remote')->toJson())
        ->toBe($view->toJson())
        ->and($worker->view('0192a4f0-7c1e-7d3a-9b1e-ffffffffffff', 'remote'))->toBeNull();
});

it('pushes each event alone with a batch size of 1', function () {
    $fake = new AfinaFakeTransport();
    afinaRemoteKernel($this->app, $fake, ['transport.batch_size' => 1]);
    $publisher = $this->app->make(EventPublisher::class);
    $publisher->publish(afinaRemoteEvent(1, '1001'));
    $publisher->publish(afinaRemoteEvent(2, '1002'));

    $this->app->make(DeliveryWorker::class)->run();

    expect(afinaPushedIds($fake))->toHaveCount(2);
});

it('pushes ready remote deliveries in one batch, an aggregate never twice in one push', function () {
    $fake = new AfinaFakeTransport();
    afinaRemoteKernel($this->app, $fake, ['transport.batch_size' => 50]);
    $publisher = $this->app->make(EventPublisher::class);
    $ids = [];

    foreach ([[1, 'A'], [2, 'B'], [3, 'A'], [4, 'C'], [5, 'A']] as [$n, $entity]) {
        $ids[$n] = $publisher->publish(afinaRemoteEvent($n, $entity))->record->event->event_id;
    }

    $report = $this->app->make(DeliveryWorker::class)->run();

    expect(afinaPushedIds($fake))->toBe([[$ids[1], $ids[2], $ids[4]], [$ids[3]], [$ids[5]]])
        ->and($report->claimed)->toBe(5)
        ->and($report->succeeded)->toBe(5)
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::SUCCEEDED)->count())->toBe(5);
});

it('caps a batch at the transport maximum', function () {
    $fake = new AfinaFakeTransport(null, true, 3);
    afinaRemoteKernel($this->app, $fake, ['transport.batch_size' => 50]);
    $publisher = $this->app->make(EventPublisher::class);

    foreach (range(1, 7) as $n) {
        $publisher->publish(afinaRemoteEvent($n, "order-{$n}"));
    }

    $this->app->make(DeliveryWorker::class)->run();

    expect(array_map('count', afinaPushedIds($fake)))->toBe([3, 3, 1]);
});

it('settles each delivery of a batch by its own receipt', function () {
    $fake = new AfinaFakeTransport(function (EventBatch $b) {
        [$accepted, $deferred, $rejected] = $b->eventIds();

        // The fourth event gets no receipt at all.
        return new TransportAcknowledgement(true, [
            new EventReceipt($accepted, EventReceipt::ACCEPTED, '', 1, 'sha256:a'),
            new EventReceipt($deferred, EventReceipt::DEFERRED, 'busy', retryAfterSeconds: 90),
            new EventReceipt($rejected, EventReceipt::REJECTED, 'schema'),
        ]);
    });
    afinaRemoteKernel($this->app, $fake, ['transport.batch_size' => 10]);
    $publisher = $this->app->make(EventPublisher::class);
    $ids = array_map(fn (int $n) => $publisher->publish(afinaRemoteEvent($n, "order-{$n}"))->record->event->event_id, [1, 2, 3, 4]);

    $report = $this->app->make(DeliveryWorker::class)->run();
    $status = fn (string $id) => afinaRemoteRow($id)->status;

    expect($fake->batches)->toHaveCount(1)
        ->and([$status($ids[0]), $status($ids[1]), $status($ids[2]), $status($ids[3])])
        ->toBe([DeliveryStatus::SUCCEEDED, DeliveryStatus::RETRY, DeliveryStatus::DEAD, DeliveryStatus::RETRY])
        ->and(Carbon::parse(afinaRemoteRow($ids[1])->next_at)->diffInSeconds(Carbon::now(), true))->toBeGreaterThanOrEqual(90.0)
        ->and(afinaRemoteRow($ids[3])->last_error)->toContain('no receipt')
        ->and($report->succeeded)->toBe(1)
        ->and($report->retried)->toBe(2)
        ->and($report->dead)->toBe(1);
});

it('retries every delivery of a batch whose push throws', function () {
    $fake = new AfinaFakeTransport(fn () => throw new RetryableIntegrationException('connection reset', 120));
    afinaRemoteKernel($this->app, $fake, ['transport.batch_size' => 10]);
    $publisher = $this->app->make(EventPublisher::class);
    $publisher->publish(afinaRemoteEvent(1, 'A'));
    $publisher->publish(afinaRemoteEvent(2, 'B'));

    $report = $this->app->make(DeliveryWorker::class)->run();

    expect($fake->batches)->toHaveCount(1)
        ->and($report->retried)->toBe(2)
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::RETRY)->pluck('last_error')->unique()->all())
        ->toBe(['RetryableIntegrationException: connection reset']);
});

it('pushes the deliveries it already claimed when asked to stop', function () {
    $fake = new AfinaFakeTransport();
    afinaRemoteKernel($this->app, $fake, ['transport.batch_size' => 10]);
    $publisher = $this->app->make(EventPublisher::class);

    foreach (range(1, 4) as $n) {
        $publisher->publish(afinaRemoteEvent($n, "order-{$n}"));
    }

    $checks = 0;
    $report = $this->app->make(DeliveryWorker::class)->run(100, function () use (&$checks) {
        return ++$checks > 2;
    });

    expect(array_map('count', afinaPushedIds($fake)))->toBe([2])
        ->and($report->succeeded)->toBe(2)
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::RUNNING)->count())->toBe(0)
        ->and(DB::table('afina_deliveries')->where('status', DeliveryStatus::QUEUED)->count())->toBe(2);
});

it('creates remote history deliveries for events published while the transport was off, once it is on', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->make(RemoteBackfill::class)->decideHistory(HistoryDecision::none('operator:7'));
    $publisher = $this->app->make(EventPublisher::class);
    $early = [
        $publisher->publish(afinaRemoteEvent(1, 'A'))->record->event->event_id,
        $publisher->publish(afinaRemoteEvent(2, 'A', ['status' => 'paid', 'environment' => 'test']))->record->event->event_id,
    ];

    expect(DB::table('afina_deliveries')->count())->toBe(0);

    // A later process finds the transport enabled and wires the remote consumer.
    $fake = new AfinaFakeTransport();
    $this->app->instance(RemoteTransportInterface::class, $fake);
    foreach ([SubscriptionRegistry::class, EventPublisher::class, DeliveryWorker::class, RemoteBackfill::class] as $abstract) {
        $this->app->forgetInstance($abstract);
    }

    $later = $this->app->make(EventPublisher::class)->publish(afinaRemoteEvent(3, 'A'))->record->event->event_id;
    $worker = $this->app->make(DeliveryWorker::class);
    $report = $worker->run();
    $checkpoints = $this->app->make(CheckpointRepository::class);

    // Live first; the caught-up events follow in one history push, without aggregate order.
    expect(afinaPushedIds($fake))->toBe([[$later], [$early[0], $early[1]]])
        ->and(array_map(fn (EventBatch $b) => $b->lane, $fake->batches))->toBe([EventBatch::LIVE, EventBatch::HISTORY])
        ->and(afinaRemoteRow($early[0])->lane)->toBe('history')
        ->and(afinaRemoteRow($later)->lane)->toBe('live')
        ->and($report->succeeded)->toBe(3)
        ->and($checkpoints->watermark(RemoteBackfill::scope()))->toBe(3);

    $publisher = $this->app->make(EventPublisher::class);
    $publisher->publish(afinaRemoteEvent(4, 'B'));

    expect($this->app->make(RemoteBackfill::class)->catchUp())->toBe(0)
        ->and($checkpoints->watermark(RemoteBackfill::scope()))->toBe(4)
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'remote')->count())->toBe(4);
});

it('bounds the catch-up by event count and age', function (array $config, array $expected) {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->make(RemoteBackfill::class)->decideHistory(HistoryDecision::none('operator:7'));
    $publisher = $this->app->make(EventPublisher::class);
    $ids = array_map(fn (int $n) => $publisher->publish(afinaRemoteEvent($n, "order-{$n}"))->record->event->event_id, [1, 2, 3, 4]);
    DB::table('afina_events')->whereIn('event_id', [$ids[0], $ids[1]])->update(['created_at' => Carbon::now()->subDays(40)]);

    foreach ($config as $key => $value) {
        $this->app['config']->set('cms.settings.aFina.transport.backfill.' . $key, $value);
    }
    $this->app->instance(RemoteTransportInterface::class, new AfinaFakeTransport());
    foreach ([SubscriptionRegistry::class, RemoteBackfill::class] as $abstract) {
        $this->app->forgetInstance($abstract);
    }

    $created = $this->app->make(RemoteBackfill::class)->catchUp();
    $rows = DB::table('afina_deliveries')->where('consumer_id', 'remote')->pluck('event_id')->sort()->values()->all();

    expect($created)->toBe(count($expected))
        ->and($rows)->toBe(array_map(fn (int $i) => $ids[$i], $expected))
        ->and($this->app->make(CheckpointRepository::class)->watermark(RemoteBackfill::scope()))->toBe(4);
})->with([
    'defaults skip events older than 30 days' => [[], [2, 3]],
    'one event back' => [['max_events' => 1], [3]],
    'no age limit' => [['max_days' => 0], [0, 1, 2, 3]],
    'off' => [['max_events' => 0], []],
]);

it('leaves events that already have a remote delivery alone', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->make(RemoteBackfill::class)->decideHistory(HistoryDecision::none('operator:7'));
    $publisher = $this->app->make(EventPublisher::class);
    $ids = array_map(fn (int $n) => $publisher->publish(afinaRemoteEvent($n, "order-{$n}"))->record->event->event_id, [1, 2, 3]);
    // Left from an earlier hosted period.
    DB::table('afina_deliveries')->insert([
        'id' => 'earlier', 'event_id' => $ids[1], 'consumer_id' => 'remote', 'status' => DeliveryStatus::SUCCEEDED,
        'attempts' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $this->app->instance(RemoteTransportInterface::class, new AfinaFakeTransport());
    $this->app->forgetInstance(SubscriptionRegistry::class);
    $this->app->forgetInstance(RemoteBackfill::class);

    expect($this->app->make(RemoteBackfill::class)->catchUp())->toBe(2)
        ->and(afinaRemoteRow($ids[0])->status)->toBe(DeliveryStatus::QUEUED)
        ->and(rtrim(afinaRemoteRow($ids[1])->id))->toBe('earlier')
        ->and(afinaRemoteRow($ids[1])->status)->toBe(DeliveryStatus::SUCCEEDED)
        ->and(afinaRemoteRow($ids[2])->status)->toBe(DeliveryStatus::QUEUED);
});

it('creates nothing while the transport is off or the remote consumer is not wired', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->make(EventPublisher::class)->publish(afinaRemoteEvent(1, 'A'));
    $registry = new SubscriptionRegistry();
    $registry->register(new RemoteDeliverySubscriber(new NullRemoteTransport()));
    $checkpoints = new CheckpointRepository();

    expect((new RemoteBackfill($registry, new NullRemoteTransport(), $checkpoints))->catchUp())->toBe(0)
        ->and((new RemoteBackfill(new SubscriptionRegistry(), new AfinaFakeTransport(), $checkpoints))->catchUp())->toBe(0)
        ->and(DB::table('afina_deliveries')->count())->toBe(0)
        ->and(DB::table('afina_checkpoints')->count())->toBe(0);
});
