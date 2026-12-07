<?php

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Transport\EnrollmentRequest;
use Elcreator\aFina\Transport\EventBatch;
use Elcreator\aFina\Transport\EventReceipt;
use Elcreator\aFina\Transport\NullRemoteTransport;
use Elcreator\aFina\Transport\RemoteDeliverySubscriber;
use Elcreator\aFina\Transport\RemoteTransportInterface;
use Elcreator\aFina\Transport\TransportAcknowledgement;
use Elcreator\aFina\Transport\TransportCapabilities;
use Elcreator\aFina\Transport\TransportHealth;
use Illuminate\Support\Facades\DB;

/** Records every batch and answers with receipts built by a closure. */
final class AfinaFakeTransport implements RemoteTransportInterface
{
    /** @var list<EventBatch> */
    public array $batches = [];

    public function __construct(private ?Closure $answer = null, private bool $enabled = true)
    {
    }

    public function capabilities(): TransportCapabilities
    {
        return new TransportCapabilities($this->enabled, 10, ['events.push']);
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
        'event_type' => 'PaymentCaptured',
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
        ->and(json_decode($row->remote_receipt, true))->toBe(['status' => 'accepted', 'ledger_index' => 7, 'entry_hash' => 'sha256:abc']);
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
