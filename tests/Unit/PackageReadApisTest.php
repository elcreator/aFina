<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Facts\FactCandidate;
use Elcreator\aFina\Facts\FactQueries;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The read APIs packages use instead of querying `afina_*` tables: deliveries and pauses, facts, external
 * references and payments, each on fixtures.
 */

/** A subscriber that answers every event with the given outcome. */
final class AfinaReadApiSubscriber implements EventSubscriberInterface
{
    public function __construct(private string $id, private DeliveryOutcome $outcome)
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
        return $this->outcome;
    }
}

/**
 * Publishes an event and returns its id; every consumer subscribed to all types gets a queued delivery.
 * A payment event gets the members the payment event contract requires around the given ones.
 */
function afinaReadEvent(OutboxPublisher $publisher, string $type, string $entityType, string $entityId, string $source = 'shop', array $payload = []): string
{
    if (PaymentContract::applies($type)) {
        $payload = array_replace(['amount_minor' => 1200, 'currency' => 'EUR', 'ledger_kind' => 'final', 'provider' => 'mock',
            'provider_ref' => 'cap-' . $entityId, 'environment' => 'live', 'allocations' => [], 'fees' => []], $payload);
        $payload['allocations'] = array_map(static fn (array $a) => $a + ['commerce_source' => 'scommerce'], $payload['allocations']);
    }

    return $publisher->publish(IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => $type,
        'schema_version' => 1,
        'source' => $source,
        'source_entity_type' => $entityType,
        'source_entity_id' => $entityId,
        'occurred_at' => '2026-12-06T10:00:00.000Z',
        'recorded_at' => '2026-12-06T10:00:00.000Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => $payload,
    ]))->record->event->event_id;
}

/** Moves the consumer's delivery of the event into a state; the clock moves on so every change has its own time. */
function afinaReadSet(string $consumer, string $eventId, array $values): void
{
    afinaAdvance(1);
    DB::table('afina_deliveries')->where('consumer_id', $consumer)->where('event_id', $eventId)->update($values + ['updated_at' => Carbon::now()]);
}

/** @param list<DeliveryRecord> $records @return list<string> */
function afinaReadEvents(array $records): array
{
    return array_map(static fn (DeliveryRecord $r) => $r->eventId, $records);
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->registry = new SubscriptionRegistry();
    $this->registry->subscribe('erp', [SubscriptionRegistry::ALL]);
    $this->registry->subscribe('ledger', [SubscriptionRegistry::ALL]);
    $this->publisher = new OutboxPublisher($this->registry, 'eu');
    $this->queries = new DeliveryQueries(new Minimiser(['erp' => ['mode' => Minimiser::FULL]]));
});

afterEach(function () {
    Carbon::setTestNow();
});

// ---------------------------------------------------------------- deliveries

it('counts the consumer deliveries by status, with every status present', function () {
    $a = afinaReadEvent($this->publisher, 'OrderCreated', 'order', '1');
    $b = afinaReadEvent($this->publisher, 'OrderCreated', 'order', '2');
    afinaReadEvent($this->publisher, 'OrderCreated', 'order', '3');
    afinaReadSet('erp', $a, ['status' => DeliveryStatus::DEAD]);
    afinaReadSet('erp', $b, ['status' => DeliveryStatus::PARKED]);

    expect($this->queries->statusCounts('erp'))->toBe([
        'queued' => 1, 'running' => 0, 'retry' => 0, 'parked' => 1, 'succeeded' => 0, 'dead' => 1, 'ignored' => 0, 'cancelled' => 0,
    ])->and(array_sum($this->queries->statusCounts('nobody')))->toBe(0);
});

it('finds one delivery by consumer and event with error, remedy, receipt and event identity, and only the status for another consumer', function () {
    $event = afinaReadEvent($this->publisher, 'PaymentCaptured', 'payment', 'p-1', 'afina');
    afinaReadSet('erp', $event, ['status' => DeliveryStatus::DEAD, 'attempts' => 5, 'last_error' => 'UNMAPPED_PRODUCT: SKU A-1 has no product. [product:A-1]',
        'error_code' => 'UNMAPPED_PRODUCT', 'remedy' => 'aExample::global.remedy_map', 'remote_receipt' => json_encode(['exports' => [['order_id' => '813']]]),
        'completed_at' => Carbon::now()]);
    afinaReadSet('ledger', $event, ['status' => DeliveryStatus::SUCCEEDED, 'remote_receipt' => json_encode(['secret_ish' => 'x'])]);
    $record = $this->queries->find('erp', $event);

    expect($record)->toBeInstanceOf(DeliveryRecord::class)
        ->and($record)->toMatchObject([
            'consumerId' => 'erp', 'eventId' => $event, 'eventType' => 'PaymentCaptured', 'source' => 'afina', 'entityType' => 'payment', 'entityId' => 'p-1',
            'status' => DeliveryStatus::DEAD, 'attempts' => 5, 'errorCode' => 'UNMAPPED_PRODUCT', 'remedy' => 'aExample::global.remedy_map',
            'receipt' => ['exports' => [['order_id' => '813']]], 'nextAt' => null, 'park' => null, 'payload' => null,
        ])
        ->and($record->error)->toContain('[product:A-1]')
        ->and($record->completedAt?->format('Y-m-d H:i:s'))->toBe('2026-12-06 10:00:00')
        ->and($this->queries->find('erp', IntegrationEvent::newId()))->toBeNull()
        ->and($this->queries->statusOf('ledger', $event))->toBe(DeliveryStatus::SUCCEEDED)
        ->and($this->queries->statusOf('nobody', $event))->toBeNull();
});

it('splits a legacy remedy from the error and parses the code of a row from before the error_code column', function () {
    $event = afinaReadEvent($this->publisher, 'OrderCreated', 'order', '1');
    afinaReadSet('erp', $event, ['status' => DeliveryStatus::DEAD, 'last_error' => 'REJECTED: refused by the ERP. Remedy: Fix the customer.', 'error_code' => null]);
    $record = $this->queries->find('erp', $event);

    expect($record->errorCode)->toBe('REJECTED')
        ->and($record->error)->toBe('REJECTED: refused by the ERP.')
        ->and($record->remedy)->toBe('Fix the customer.');
});

it('lists by status, event type, entity ids, source and error text, newest first, with limit and offset', function () {
    $p1 = afinaReadEvent($this->publisher, 'PaymentCaptured', 'payment', 'p-1', 'afina');
    $p2 = afinaReadEvent($this->publisher, 'PaymentCaptured', 'payment', 'p-2', 'afina');
    $p3 = afinaReadEvent($this->publisher, 'PaymentCaptured', 'payment', 'p-3', 'afina');
    $own = afinaReadEvent($this->publisher, 'OrderUpdated', 'order', '813', 'adolibarr');
    $shop = afinaReadEvent($this->publisher, 'OrderUpdated', 'order', '813', 'scommerce');
    afinaReadSet('erp', $p2, ['status' => DeliveryStatus::DEAD, 'last_error' => 'UNMAPPED_SKU: [sku:A_1] missing']);
    afinaReadSet('erp', $p1, ['status' => DeliveryStatus::RETRY, 'last_error' => 'UNMAPPED_SKU: [sku:AX1] missing', 'next_at' => Carbon::now()->addMinute()]);
    afinaReadSet('erp', $p3, ['status' => DeliveryStatus::SUCCEEDED]);

    $captures = $this->queries->list(new DeliveryFilter(consumerId: 'erp', eventType: 'PaymentCaptured', entityType: 'payment', entityIds: ['p-1', 'p-2', 'p-9']));
    $failing = $this->queries->list(new DeliveryFilter(consumerId: 'erp', statuses: [DeliveryStatus::DEAD, DeliveryStatus::RETRY]));
    $cancels = $this->queries->list(new DeliveryFilter(consumerId: 'erp', eventType: 'OrderUpdated', exceptSource: 'adolibarr', entityType: 'order', entityIds: ['813']));

    expect(afinaReadEvents($captures))->toBe([$p1, $p2])
        ->and($captures[0]->nextAt?->format('H:i:s'))->toBe('10:01:01')
        ->and($captures[1]->nextAt)->toBeNull()
        ->and(afinaReadEvents($failing))->toBe([$p1, $p2])
        ->and(afinaReadEvents($cancels))->toBe([$shop])
        ->and(afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp', source: 'adolibarr'))))->toBe([$own])
        // `_` is a literal here, not a LIKE wildcard that would also match AX1.
        ->and(afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp', errorContains: '[sku:A_1]'))))->toBe([$p2])
        ->and(afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp', errorContains: '[SKU:a_1]'))))->toBe([$p2])
        ->and(afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp', errorContains: '100%'))))->toBe([])
        ->and(afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp'), 2)))->toBe([$p3, $p1])
        // The two untouched order events tie on time; their order is the delivery id's.
        ->and(afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp'), 3, 2)))->toHaveCount(3)
        ->and(afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp'), 1, 2)))->toBe([$p2])
        ->and(count($this->queries->list(new DeliveryFilter(consumerId: 'erp'), 0)))->toBe(1)
        ->and($this->queries->list(new DeliveryFilter(consumerId: 'erp', entityIds: [])))->toBe([])
        ->and(count($this->queries->list(new DeliveryFilter(consumerId: 'ledger'))))->toBe(5);
});

it('breaks ties of the same time by creation and id, so pages do not overlap', function () {
    $ids = [];

    foreach (range(1, 4) as $n) {
        $ids[] = afinaReadEvent($this->publisher, 'OrderCreated', 'order', (string) $n);
    }

    $first = afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp'), 2));
    $second = afinaReadEvents($this->queries->list(new DeliveryFilter(consumerId: 'erp'), 2, 2));

    expect(array_merge($first, $second))->toHaveCount(4)
        ->and(array_unique(array_merge($first, $second)))->toEqualCanonicalizing($ids);
});

it('refuses an unknown status, an empty consumer, a non-string entity id and an empty error text', function () {
    expect(fn () => new DeliveryFilter(consumerId: 'erp', statuses: ['failed']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DeliveryFilter(consumerId: ''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DeliveryFilter(consumerId: 'erp', entityIds: [42]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DeliveryFilter(consumerId: 'erp', errorContains: ''))->toThrow(InvalidArgumentException::class);
});

it('reads the payload only when asked, through the consumer minimisation policy, and gives null for an unreadable event', function () {
    $payload = ['amount_minor' => 1200, 'currency' => 'EUR', 'allocations' => [['order_local_id' => '813', 'amount_minor' => 1200]]];
    $event = afinaReadEvent($this->publisher, 'PaymentCaptured', 'payment', 'p-1', 'afina', $payload);
    $broken = afinaReadEvent($this->publisher, 'PaymentCaptured', 'payment', 'p-2', 'afina', $payload);
    DB::table('afina_events')->where('event_id', $broken)->update(['canonical_bytes' => '{not json']);

    $full = $this->queries->list(new DeliveryFilter(consumerId: 'erp', entityIds: ['p-1', 'p-2'], withPayload: true));
    $observed = $this->queries->find('ledger', $event, true);
    $unreadable = array_combine(afinaReadEvents($full), array_map(static fn (DeliveryRecord $r) => $r->payload === null, $full));

    expect($this->queries->find('erp', $event)->payload)->toBeNull()
        ->and($this->queries->find('erp', $event, true)->payload['allocations'][0]['order_local_id'])->toBe('813')
        ->and($unreadable)->toHaveCount(2)
        ->and($unreadable[$event])->toBeFalse()
        ->and($unreadable[$broken])->toBeTrue()
        // The ledger consumer has the default observe policy: no allocations.
        ->and($observed->payload)->not->toHaveKey('allocations')
        ->and($observed->payload['amount_minor'] ?? null)->toBe(1200);
});

it('takes the site minimisation policy from the container when built without one', function () {
    $this->app->instance(Minimiser::class, new Minimiser(['erp' => ['mode' => Minimiser::FULL]]));
    $event = afinaReadEvent($this->publisher, 'PaymentCaptured', 'payment', 'p-1', 'afina', ['allocations' => [['order_local_id' => '813']]]);

    expect((new DeliveryQueries())->find('erp', $event, true)->payload['allocations'][0]['order_local_id'])->toBe('813');
});

it('shows the park of a parked delivery and of one that expired', function () {
    $event = afinaReadEvent($this->publisher, 'PaymentCaptured', 'payment', 'p-1', 'afina');
    afinaReadSet('erp', $event, ['status' => DeliveryStatus::PARKED, 'park_code' => 'AWAITING_PAYMENT_RECORD', 'park_reason' => 'The shop has not recorded it.',
        'error_code' => 'AWAITING_PAYMENT_RECORD', 'remedy' => 'aExample::global.remedy_resend_ledger', 'next_at' => Carbon::now()->addHour(),
        'wake_on' => json_encode([['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813']]),
        'parked_at' => Carbon::now()->subDay(), 'parked_until' => Carbon::now()->addDays(89), 'park_checks' => 3]);
    $record = $this->queries->find('erp', $event);

    expect($record->status)->toBe(DeliveryStatus::PARKED)
        ->and($record->errorCode)->toBe('AWAITING_PAYMENT_RECORD')
        ->and($record->remedy)->toBe('aExample::global.remedy_resend_ledger')
        ->and($record->nextAt?->format('Y-m-d H:i'))->toBe('2026-12-06 11:00')
        ->and($record->park)->toMatchObject(['code' => 'AWAITING_PAYMENT_RECORD', 'reason' => 'The shop has not recorded it.', 'rechecks' => 3])
        ->and(array_map(static fn (Subject $s) => $s->key(), $record->park->waitsFor))->toBe(['scommerce/order/813'])
        ->and($record->park->since?->format('Y-m-d'))->toBe('2026-12-05')
        ->and($record->park->until?->format('Y-m-d'))->toBe('2027-03-05');

    afinaReadSet('erp', $event, ['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED']);

    expect($this->queries->find('erp', $event)->park?->code)->toBe('AWAITING_PAYMENT_RECORD')
        ->and($this->queries->find('erp', $event)->nextAt)->toBeNull();
});

it('reads the pause state of a consumer', function () {
    expect($this->queries->pause('erp'))->toMatchObject(['consumerId' => 'erp', 'paused' => false, 'reason' => null, 'pausedAt' => null, 'nextProbeAt' => null, 'waits' => 0]);

    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp', 'waits' => 3, 'reason' => 'inactive', 'paused_at' => Carbon::now(),
        'probe_at' => Carbon::now()->addMinutes(5), 'deferred' => 0]);
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'ledger', 'waits' => 2, 'reason' => null, 'paused_at' => null, 'probe_at' => null, 'deferred' => 0]);
    $pause = $this->queries->pause('erp');

    expect($pause)->toMatchObject(['paused' => true, 'reason' => 'inactive', 'waits' => 3])
        ->and($pause->pausedAt?->format('H:i'))->toBe('10:00')
        ->and($pause->nextProbeAt?->format('H:i'))->toBe('10:05')
        ->and($this->queries->pause('ledger'))->toMatchObject(['paused' => false, 'reason' => null, 'nextProbeAt' => null, 'waits' => 2]);
});

// ---------------------------------------------------------------- park remedy

it('keeps the remedy of a park while the delivery is parked and drops it when the park ends or parks again without one', function () {
    $outcome = DeliveryOutcome::park('AWAITING_PAYMENT_RECORD', 'The shop ledger has not recorded the payment.', ['source' => 'shop', 'entity_type' => 'order', 'entity_id' => '1'],
        remedy: 'aExample::global.remedy_resend_ledger');
    $registry = new SubscriptionRegistry();
    $subscriber = new AfinaReadApiSubscriber('erp', $outcome);
    $registry->register($subscriber);
    $publisher = new OutboxPublisher($registry, 'eu');
    $event = afinaReadEvent($publisher, 'OrderCreated', 'order', '1');
    $worker = static fn (EventSubscriberInterface $s) => new DeliveryWorker(
        (static function () use ($s): SubscriptionRegistry {
            $r = new SubscriptionRegistry();
            $r->register($s);

            return $r;
        })(),
        new EventStore(), new Backoff(3, 30, 3600, static fn (int $min, int $max) => $max), new Heartbeat(), 60, 10, null, null, null,
        new ConsumerPauses(2, 300, 300), null, 1, 3600, new Parking(90, 21600),
    );
    $queries = new DeliveryQueries();
    $due = static fn () => DB::table('afina_deliveries')->where('event_id', $event)->update(['next_at' => Carbon::now()]);

    $worker($subscriber)->run();

    expect($outcome->remedy)->toBe('aExample::global.remedy_resend_ledger')
        ->and(DeliveryOutcome::park('AWAITING_X', 'x', [])->remedy)->toBe('')
        ->and($queries->find('erp', $event))->toMatchObject(['status' => DeliveryStatus::PARKED, 'remedy' => 'aExample::global.remedy_resend_ledger']);

    $due();
    $worker(new AfinaReadApiSubscriber('erp', DeliveryOutcome::park('AWAITING_PAYMENT_RECORD', 'Still waiting.', [])))->run();

    expect($queries->find('erp', $event))->toMatchObject(['status' => DeliveryStatus::PARKED, 'remedy' => '']);

    $due();
    $worker($subscriber)->run();
    $due();
    $worker(new AfinaReadApiSubscriber('erp', DeliveryOutcome::retry('ERP_BUSY: try later')))->run();

    expect($queries->find('erp', $event))->toMatchObject(['status' => DeliveryStatus::RETRY, 'remedy' => '', 'park' => null]);
});

it('keeps the kernel remedy on a park that expired', function () {
    $registry = new SubscriptionRegistry();
    $registry->register(new AfinaReadApiSubscriber('erp', DeliveryOutcome::park('AWAITING_X', 'Waiting.', [], new DateTimeImmutable('2026-12-06 09:00:00'), 'aExample::global.remedy_x')));
    $event = afinaReadEvent(new OutboxPublisher($registry, 'eu'), 'OrderCreated', 'order', '1');

    (new DeliveryWorker($registry, new EventStore(), new Backoff(3, 30, 3600, static fn (int $min, int $max) => $max), new Heartbeat(), 60, 10))->run();

    expect((new DeliveryQueries())->find('erp', $event))->toMatchObject(['status' => DeliveryStatus::DEAD, 'errorCode' => 'PARKED_EXPIRED', 'remedy' => 'aFina::global.remedy_parked_expired']);
});

// ---------------------------------------------------------------- facts

it('finds an accepted fact by its identity and by an alias, never a quarantined one', function () {
    $registry = new DatabaseFactRegistry();
    $candidate = static fn (int $amount, string $receipt = 'r-1', array $aliases = []) => new FactCandidate('captured', 'abmc', 'bmc', 'acct', 'live', $receipt,
        new Money($amount, 'EUR'), '2026-12-01T10:00:00.000Z', aliases: $aliases);
    $created = $registry->record($candidate(500, aliases: ['support_id' => 's-9']));
    $registry->record($candidate(700));
    $facts = new FactQueries();
    $fact = $facts->find('bmc', 'acct', 'live', 'captured', 'r-1');

    expect($fact)->toMatchObject(['factId' => $created->factId, 'eventId' => $created->eventId, 'kind' => 'captured', 'provider' => 'bmc', 'accountKey' => 'acct',
        'environment' => 'live', 'receiptId' => 'r-1', 'occurredAt' => '2026-12-01T10:00:00.000Z'])
        ->and($fact->money)->toEqual(new Money(500, 'EUR'))
        ->and(DB::table('afina_facts')->count())->toBe(2)
        ->and($facts->find('bmc', 'acct', 'test', 'captured', 'r-1'))->toBeNull()
        ->and($facts->find('bmc', 'acct', 'live', 'refunded', 'r-1'))->toBeNull()
        ->and($facts->findByAlias('bmc', 'acct', 'live', 'captured', 'support_id', 's-9')?->factId)->toBe($created->factId)
        ->and($facts->findByAlias('bmc', 'acct', 'live', 'captured', 'receipt', 'r-1')?->factId)->toBe($created->factId)
        ->and($facts->findByAlias('bmc', 'other', 'live', 'captured', 'support_id', 's-9'))->toBeNull();

    // A quarantined row of its own receipt is never answered.
    DB::table('afina_facts')->where('fact_id', $created->factId)->delete();

    expect($facts->find('bmc', 'acct', 'live', 'captured', 'r-1'))->toBeNull()
        ->and($facts->findByAlias('bmc', 'acct', 'live', 'captured', 'support_id', 's-9'))->toBeNull();
});

// ---------------------------------------------------------------- external references

it('reverses many remote ids at once and tells whether a connection holds references', function () {
    $refs = new ExternalReferenceRepository();
    $bind = static fn (string $local, string $remote, string $connection = 'c-1', string $type = 'customer') => $refs->attach(new ReferenceBinding(
        new ReferenceQuery('dolibarr', $type, 'customer', $local, $connection, 'live'), $remote));
    $bind('u-1', '11');
    afinaAdvance(1);
    $bind('u-2', '12');
    afinaAdvance(1);
    $bind('u-3', '11');
    $bind('u-4', '13', 'c-2');
    $bind('u-5', '14', 'c-1', 'invoice');
    $ids = range(1, 1200);
    $ids[] = '11';

    $found = $refs->reverseMany('dolibarr', 'customer', ['11', '12', '13', '99', '11'], 'c-1', 'live');

    expect(array_map(static fn ($r) => [$r->local->localId, $r->externalId], $found))->toBe([['u-1', '11'], ['u-2', '12'], ['u-3', '11']])
        ->and($refs->reverseMany('dolibarr', 'customer', [], 'c-1', 'live'))->toBe([])
        ->and($refs->reverseMany('dolibarr', 'customer', ['11'], 'c-1', 'live', 'billing'))->toBe([])
        ->and(count($refs->reverseMany('dolibarr', 'customer', array_map('strval', $ids), 'c-1', 'live')))->toBe(3)
        ->and($refs->existsForConnection('c-2'))->toBeTrue()
        ->and($refs->existsForConnection('c-2', 'zoho'))->toBeFalse()
        ->and($refs->existsForConnection('c-9'))->toBeFalse();
});

// ---------------------------------------------------------------- payments

it('tells the stage of the pending payments of an order', function () {
    foreach ([['p-1', 'pending', 'awaiting_customer'], ['p-2', 'pending', 'processing'], ['p-3', 'captured', 'processing'], ['p-4', 'pending', null]] as [$uuid, $status, $stage]) {
        DB::table('afina_payments')->insert([
            'uuid' => $uuid, 'connection_id' => 'c-1', 'provider' => 'stripe', 'environment' => 'live', 'commerce_source' => 'scommerce', 'order_local_type' => 'order',
            'order_local_id' => '813', 'context' => '{}', 'amount_minor' => 1500, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => $status,
            'pending_stage' => $stage, 'create_operation_key' => 'k-' . $uuid, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
    }

    expect(array_map(static fn ($p) => [rtrim($p->id), $p->pendingStage], (new PaymentQueries())->forOrder('813', 'live')))
        ->toBe([['p-4', null], ['p-3', null], ['p-2', 'processing'], ['p-1', 'awaiting_customer']]);
});

it('lists the payments of an order in one environment, newest first, and none without Finance tables', function () {
    $row = static fn (string $uuid, string $order, string $environment, string $source = 'scommerce', string $type = 'order') => DB::table('afina_payments')->insert([
        'uuid' => $uuid, 'connection_id' => 'c-1', 'provider' => 'stripe', 'environment' => $environment, 'commerce_source' => $source, 'order_local_type' => $type,
        'order_local_id' => $order, 'context' => '{}', 'amount_minor' => 1500, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured',
        'captured_minor' => 1500, 'refunded_minor' => 500, 'create_operation_key' => 'k-' . $uuid, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $row('p-1', '813', 'live');
    $row('p-2', '813', 'test');
    $row('p-3', '813', 'live', 'other-shop');
    $row('p-4', '814', 'live');
    $payments = new PaymentQueries();
    $live = $payments->forOrder('813', 'live');

    expect(array_map(static fn ($p) => rtrim($p->id), $live))->toBe(['p-3', 'p-1'])
        ->and($live[1])->toMatchObject(['connectionId' => 'c-1', 'provider' => 'stripe', 'environment' => 'live', 'commerceSource' => 'scommerce', 'orderLocalType' => 'order',
            'orderLocalId' => '813', 'amountMinor' => 1500, 'currency' => 'EUR', 'status' => 'captured', 'capturedMinor' => 1500, 'refundedMinor' => 500])
        ->and(array_map(static fn ($p) => rtrim($p->id), $payments->forOrder('813', 'live', 'scommerce')))->toBe(['p-1'])
        ->and(array_map(static fn ($p) => rtrim($p->id), $payments->forOrder('813', 'live', limit: 1)))->toBe(['p-3'])
        ->and($payments->forOrder('', 'live'))->toBe([]);
});

it('tells orders of another type apart and pages past the limit', function () {
    $row = static fn (string $uuid, string $type) => DB::table('afina_payments')->insert([
        'uuid' => $uuid, 'connection_id' => 'c-1', 'provider' => 'stripe', 'environment' => 'live', 'commerce_source' => 'scommerce', 'order_local_type' => $type,
        'order_local_id' => '813', 'context' => '{}', 'amount_minor' => 1500, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured',
        'captured_minor' => 1500, 'refunded_minor' => 0, 'create_operation_key' => 'k-' . $uuid, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $row('p-1', 'order');
    $row('p-2', 'subscription');
    $row('p-3', 'order');
    $row('p-4', 'order');
    $payments = new PaymentQueries();
    $ids = static fn (array $list) => array_map(static fn ($p) => rtrim($p->id), $list);

    expect($ids($payments->forOrder('813', 'live', 'scommerce', 'order')))->toBe(['p-4', 'p-3', 'p-1'])
        ->and($ids($payments->forOrder('813', 'live', 'scommerce', 'subscription')))->toBe(['p-2'])
        ->and($ids($payments->forOrder('813', 'live', 'scommerce', 'order', limit: 2)))->toBe(['p-4', 'p-3'])
        ->and($ids($payments->forOrder('813', 'live', 'scommerce', 'order', limit: 2, offset: 2)))->toBe(['p-1']);

    Schema::drop('afina_payments');

    expect($payments->forOrder('813', 'live'))->toBe([]);
});

it('tells whether the kernel tables are installed without an encryption key, as registration code asks', function () {
    expect(ConnectionRepository::installed())->toBeTrue();

    Schema::drop('afina_connections');

    expect(ConnectionRepository::installed())->toBeFalse();
});

it('filters deliveries by error text on a site with a table prefix', function () {
    // Evolution CMS names the alias of afina_deliveries evo_d: raw SQL naming d.last_error failed there.
    afinaWithTablePrefix('evo_', function () {
        afinaBoot();
        $registry = new SubscriptionRegistry();
        $registry->subscribe('erp', [SubscriptionRegistry::ALL]);
        $publisher = new OutboxPublisher($registry, 'eu');
        $queries = new DeliveryQueries(new Minimiser(['erp' => ['mode' => Minimiser::FULL]]));
        $failed = afinaReadEvent($publisher, 'PaymentCaptured', 'payment', 'p-1', 'afina');
        $other = afinaReadEvent($publisher, 'PaymentCaptured', 'payment', 'p-2', 'afina');
        afinaReadSet('erp', $failed, ['status' => DeliveryStatus::DEAD, 'last_error' => 'UNMAPPED_SKU: [sku:A_1] missing']);
        afinaReadSet('erp', $other, ['status' => DeliveryStatus::DEAD, 'last_error' => 'REJECTED: refused']);

        expect(Illuminate\Support\Facades\DB::connection()->getTablePrefix())->toBe('evo_')
            ->and(afinaReadEvents($queries->list(new DeliveryFilter(consumerId: 'erp', errorContains: '[sku:A_1]'))))->toBe([$failed]);
    });
});
