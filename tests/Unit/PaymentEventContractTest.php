<?php

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentAllocation;
use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Payments\PaymentFact;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Payments\PaymentLine;
use Elcreator\aFina\Events\Payments\PaymentReference;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Events\PaymentFailed;
use Elcreator\aFina\Finance\Events\PaymentRefunded;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Support\Facades\DB;

final class AfinaK38Recorder implements EventSubscriberInterface
{
    /** @var list<PaymentFact> */
    public array $facts = [];

    public function id(): string
    {
        return 'tests/k38.payments';
    }

    public function eventTypes(): array
    {
        return PaymentContract::TYPES;
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $this->facts[] = PaymentFact::fromEvent($event, lenient: true);

        return DeliveryOutcome::succeeded();
    }
}

/** A donation as a connector without orders publishes it. */
function afinaK38Donation(array $override = []): IntegrationEvent
{
    return PaymentEvents::captured(...$override + [
        'source' => 'donations',
        'entityId' => 'donation:77:captured',
        'occurredAt' => '2026-12-06T10:00:00.000Z',
        'money' => new Money(500, 'USD'),
        'ledgerKind' => 'final',
        'provider' => 'donations',
        'providerRef' => 'donation:77:captured',
        'environment' => 'live',
        'fees' => [new PaymentFee(new Money(25, 'USD'), PaymentFee::PLATFORM)],
        'factId' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e70',
        'extras' => ['family' => 'donation', 'supporter_id' => '9001'],
        'recordedAt' => '2026-12-06T10:00:00.100Z',
    ]);
}

/** Finance's three events for one payment of order 813. */
function afinaK38Finance(string $commerceSource = 'scommerce'): array
{
    $payment = (object) ['uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e20', 'order_local_id' => '813', 'commerce_source' => $commerceSource,
        'connection_id' => '', 'provider' => 'mock', 'account_key' => 'acct_demo', 'ledger_kind' => 'final', 'amount_minor' => 4990,
        'currency' => 'EUR', 'method_code' => 'card'];
    $capture = (object) ['fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e21', 'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e22',
        'provider_fact_id' => 'cap_1', 'amount_minor' => 4990, 'currency' => 'EUR', 'method_code' => 'card'];
    $refund = (object) ['fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e23', 'parent_fact_id' => $capture->fact_id,
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e24', 'provider_fact_id' => 're_1', 'parent_provider_ref' => 'cap_1',
        'amount_minor' => 1000, 'currency' => 'EUR', 'method_code' => 'card', 'refund_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e25', 'reason' => ''];
    $context = new ExecutionContext('test', '', '', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'evo-web-user:42');
    $at = '2026-12-06T10:00:00.000Z';
    $fee = [new PaymentFee(new Money(120, 'EUR'))];
    $failure = new ProviderFact(FactKind::FAILURE, 'failure:pi_1', 'pi_1', $payment->uuid, null, $at, 'card', reason: 'insufficient_funds');

    return [
        PaymentCaptured::event($payment, $capture, $context, IntegrationEvent::newId(), $at, $at, $fee),
        PaymentRefunded::event($payment, $refund, $context, IntegrationEvent::newId(), $at, $at),
        PaymentFailed::event($payment, $failure, 'insufficient_funds', $context, IntegrationEvent::newId(), $at),
        PaymentFailed::rejected($payment, 'declined', $context, IntegrationEvent::newId(), $at),
    ];
}

/** Stores an event as an earlier version did, without the contract check, with one queued delivery. */
function afinaK38StoreRaw(IntegrationEvent $event, string $consumer): void
{
    $now = Carbon::now();
    $seq = (int) DB::table('afina_sequences')->where('name', OutboxPublisher::STREAM)->value('value') + 1;
    DB::table('afina_sequences')->where('name', OutboxPublisher::STREAM)->update(['value' => $seq]);
    $record = EventRecord::forEvent($event, $seq, 'eu', 1);
    DB::table('afina_events')->insert([
        'event_id' => $event->event_id, 'event_type' => $event->event_type, 'schema_version' => 1, 'source' => $event->source,
        'source_entity_type' => $event->source_entity_type, 'source_entity_id' => $event->source_entity_id, 'connection_id' => $event->connection_id,
        'occurred_at' => '2026-12-06 10:00:00.000', 'recorded_at' => '2026-12-06 10:00:00.000', 'correlation_id' => $event->correlation_id,
        'causation_id' => null, 'payload' => Jcs::encode($event->toArray()['payload']), 'stream_seq' => $seq, 'aggregate_key' => $record->aggregate_key,
        'aggregate_seq' => 1, 'payload_hash' => $record->payload_hash, 'residency' => 'eu', 'redactions' => null,
        'canonical_bytes' => $event->toJson(), 'canonical_hash' => 'sha256:' . hash('sha256', $event->toJson()), 'created_at' => $now,
    ]);
    DB::table('afina_deliveries')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'event_id' => $event->event_id, 'consumer_id' => $consumer,
        'status' => 'queued', 'attempts' => 0, 'next_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
}

/** The payload aFinaBuymeacoffee published before the contract. */
const AFINA_K38_OLD_BMC = [
    'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e80', 'ledger_kind' => 'refund', 'provider' => 'buymeacoffee',
    'provider_ref' => 'extra_purchase:55:refunded', 'family' => 'extra_purchase', 'amount_minor' => 300, 'currency' => 'USD',
    'fee_amount_minor' => 15, 'supporter_id' => '9001', 'extras' => [['id' => '7', 'quantity' => '1']],
    'refund_of_fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e81',
];

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->subscriptions = new SubscriptionRegistry();
    $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lets every payment event Finance builds pass the contract, and publishes them', function () {
    foreach (afinaK38Finance() as $event) {
        expect(PaymentContract::errors($event->event_type, $event->payload))->toBe([])
            ->and(PaymentFact::fromEvent($event)->toPayload())->toBe($event->payload);

        $this->publisher->publish($event);
    }

    [$captured, $refunded, $failed, $rejected] = afinaK38Finance();

    expect(DB::table('afina_events')->count())->toBe(4)
        ->and(array_keys($captured->payload))->toBe(['fact_id', 'parent_fact_id', 'payment_id', 'transaction_id', 'provider', 'provider_ref',
            'provider_account', 'amount_minor', 'currency', 'captured_at', 'ledger_kind', 'method_code', 'environment', 'context', 'allocations', 'fees'])
        ->and($captured->payload['fees'])->toBe([['amount_minor' => 120, 'currency' => 'EUR', 'kind' => 'processing']])
        ->and($refunded->payload['refund_of'])->toBe(['fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e21', 'provider_ref' => 'cap_1'])
        ->and($refunded->payload['fees'])->toBe([])
        ->and($failed->payload['status'])->toBe('failed')
        ->and($rejected->payload['provider_ref'])->toBeNull();
});

it('refuses a payment event without a required member, naming every member, and stores nothing', function () {
    $payload = afinaK38Donation()->payload;
    unset($payload['environment'], $payload['fees']);
    $event = afinaK38Donation()->withPayload($payload);

    try {
        $this->publisher->publish($event);
        $this->fail('The publisher accepted a payload that breaks the contract.');
    } catch (InvalidEventException $e) {
        expect($e->pointers)->toBe(['/payload/environment', '/payload/fees'])
            ->and($e->getMessage())->toBe('PaymentCaptured breaks the payment event contract v1: /payload/environment is required; /payload/fees is required.');
    }

    expect(DB::table('afina_events')->count())->toBe(0)
        ->and((int) DB::table('afina_sequences')->where('name', OutboxPublisher::STREAM)->value('value'))->toBe(0);
});

it('refuses source-specific members outside extras and wrong values, whatever the source', function () {
    $event = afinaK38Donation();
    $bad = $event->withPayload(['family' => 'donation', 'ledger_kind' => 'refund', 'environment' => 'sandbox', 'amount_minor' => 0,
        'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => -1]],
        'fees' => [['amount_minor' => 25, 'currency' => 'USD']], 'extras' => []] + $event->payload);

    expect(fn () => $this->publisher->publish($bad))->toThrow(InvalidEventException::class, '/payload/family is not a member of PaymentCaptured; source-specific data goes into extras')
        ->and(array_keys(PaymentContract::errors('PaymentCaptured', $bad->payload)))
        ->toBe(['/family', '/ledger_kind', '/environment', '/amount_minor', '/allocations/0/amount_minor', '/fees/0/kind', '/extras'])
        ->and(PaymentContract::errors('PaymentCaptured', $event->payload + ['refund_of' => ['fact_id' => 'x']]))->toHaveKey('/refund_of')
        ->and(PaymentContract::errors('PaymentRefunded', ['refund_of' => []] + $event->payload))
        ->toBe(['/refund_of' => 'must name the capture by fact_id or provider_ref'])
        ->and(PaymentContract::errors('PaymentCaptured', ['allocations' => [['commerce_source' => 's', 'order_local_id' => '1', 'amount_minor' => 501]]] + $event->payload))
        ->toBe(['/allocations' => 'must not allocate more than amount_minor'])
        ->and(PaymentContract::errors('PaymentCaptured', ['provider_ref' => null] + $event->payload))->toHaveKey('/provider_ref')
        ->and(PaymentContract::errors('PaymentFailed', ['provider_ref' => null] + $event->payload))->toBe([])
        ->and(PaymentContract::errors('PaymentCaptured', ['parent_fact_id' => 'f'] + $event->payload))->toBe(['/parent_fact_id' => 'must be null on a capture'])
        ->and(PaymentContract::errors('PaymentCaptured', []))->toHaveCount(8)
        ->and(PaymentContract::errors('OrderCreated', $event->payload))->toBe(['' => 'is not a payment event type']);
});

it('refuses a payment event of another schema version and leaves other event types alone', function () {
    $v2 = IntegrationEvent::fromArray(['schema_version' => 2] + afinaK38Donation()->toArray());
    $order = IntegrationEvent::fromArray(['event_type' => 'OrderCreated', 'payload' => ['family' => 'x']] + afinaK38Donation()->toArray());

    expect(fn () => $this->publisher->publish($v2))->toThrow(InvalidEventException::class, '/schema_version must be 1')
        ->and($this->publisher->publish($order)->duplicate)->toBeFalse();
});

it('builds valid events for a connector: a donation without orders, its refund and a failure', function () {
    $captured = afinaK38Donation();
    $refunded = PaymentEvents::refunded(
        source: 'donations',
        entityId: 'donation:77:refunded',
        occurredAt: '2026-12-06T11:00:00.000Z',
        money: new Money(500, 'USD'),
        ledgerKind: 'final',
        provider: 'donations',
        providerRef: 'donation:77:refunded',
        environment: 'live',
        refundOf: new PaymentReference(providerRef: 'donation:77:captured'),
        lines: [new PaymentLine('line-1', 500, '1')],
    );
    $failed = PaymentEvents::failed(source: 'donations', entityId: 'donation:78', occurredAt: '2026-12-06T11:00:00.000Z', money: new Money(500, 'USD'),
        ledgerKind: 'final', provider: 'donations', providerRef: null, environment: 'test', details: ['outcome' => 'rejected']);

    expect($captured->payload)->toBe([
        'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e70', 'provider' => 'donations', 'provider_ref' => 'donation:77:captured',
        'amount_minor' => 500, 'currency' => 'USD', 'ledger_kind' => 'final', 'environment' => 'live', 'allocations' => [],
        'fees' => [['amount_minor' => 25, 'currency' => 'USD', 'kind' => 'platform']], 'extras' => ['family' => 'donation', 'supporter_id' => '9001'],
    ])
        ->and([$captured->source, $captured->source_entity_type, $captured->schema_version, $captured->connection_id])->toBe(['donations', 'payment', 1, null])
        ->and($refunded->payload['refund_of'])->toBe(['provider_ref' => 'donation:77:captured'])
        ->and($refunded->payload['lines'])->toBe([['line_key' => 'line-1', 'quantity' => '1', 'amount_minor' => 500]])
        ->and($refunded->recorded_at)->toBe('2026-12-06T11:00:00.000Z')
        ->and($failed->payload['status'])->toBe('failed')
        ->and($failed->payload['provider_ref'])->toBeNull()
        ->and(fn () => afinaK38Donation(['ledgerKind' => 'refund']))->toThrow(InvalidEventException::class, '/payload/ledger_kind must be deposit, final or manual')
        ->and(fn () => new PaymentFee(new Money(5, 'USD'), 'Bank Fee'))->toThrow(InvalidEventException::class, '/kind')
        ->and(fn () => new PaymentAllocation('scommerce', ''))->toThrow(InvalidEventException::class, '/order_local_id')
        ->and(fn () => new PaymentReference())->toThrow(InvalidEventException::class, 'must name the capture');

    foreach ([$captured, $refunded, $failed] as $event) {
        $this->publisher->publish($event);
    }

    expect(DB::table('afina_events')->count())->toBe(3);
});

it('keeps extras through the outbox, a wire round trip and the typed read', function () {
    $event = afinaK38Donation(['extras' => ['family' => 'extra_purchase', 'items' => [['id' => '7', 'quantity' => '1']]]]);
    $this->publisher->publish($event);
    $stored = (new EventStore())->find($event->event_id)->event;
    $wire = IntegrationEvent::fromJson($event->toJson());

    foreach ([$stored, $wire] as $read) {
        $fact = PaymentFact::fromEvent($read);

        expect($fact->extras)->toBe(['family' => 'extra_purchase', 'items' => [['id' => '7', 'quantity' => '1']]])
            ->and($fact->allocations)->toBe([])
            ->and($fact->money())->toEqual(new Money(500, 'USD'))
            ->and($fact->fees[0]->toArray())->toBe(['amount_minor' => 25, 'currency' => 'USD', 'kind' => 'platform'])
            ->and($fact->feesIn('USD'))->toBe(25)
            ->and($fact->factId)->toBe('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e70')
            ->and($fact->violations)->toBe([]);
    }
});

it('round-trips the typed payload of every type', function () {
    foreach ([...afinaK38Finance(), afinaK38Donation()] as $event) {
        $fact = PaymentFact::fromPayload($event->event_type, $event->payload);
        $again = PaymentFact::fromPayload($fact->type, $fact->toPayload());

        expect($again)->toEqual($fact)
            ->and($again->toPayload())->toBe($event->payload)
            ->and($fact->errors())->toBe([]);
    }

    $refund = PaymentFact::fromEvent(afinaK38Finance()[1]);

    expect($refund->refundOf)->toEqual(new PaymentReference('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e21', 'cap_1'))
        ->and($refund->allocations[0])->toEqual(new PaymentAllocation('scommerce', '813', 1000, PaymentCaptured::uuidFrom('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e23/allocation/0')))
        ->and($refund->details['refund_id'])->toBe('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e25')
        ->and(fn () => new PaymentFact('PaymentCaptured', 1, 'EUR', 'final', 'p1', 'r', 'live', details: ['currency' => 'USD']))
        ->toThrow(InvalidArgumentException::class);
});

it('carries the direction of a returned fee and leaves a charged fee as it was', function () {
    $returned = new PaymentFee(new Money(40, 'USD'), PaymentFee::PROCESSING, PaymentFee::RETURNED);
    $item = ['amount_minor' => 40, 'currency' => 'USD', 'kind' => 'processing'];

    expect($returned->toArray())->toBe($item + ['direction' => 'returned'])
        ->and(PaymentFee::fromArray($returned->toArray()))->toEqual($returned)
        ->and((new PaymentFee(new Money(40, 'USD')))->toArray())->toBe($item)
        ->and(PaymentFee::fromArray($item)->direction)->toBe(PaymentFee::CHARGED)
        ->and(PaymentFee::fromArray($item + ['direction' => 'charged'])->toArray())->toBe($item)
        ->and(PaymentContract::feeErrors($item + ['direction' => 'refund'], '/fees/0'))->toBe(['/fees/0/direction' => 'must be charged or returned'])
        ->and(PaymentContract::feeErrors($item + ['direction' => null]))->toHaveKey('/direction')
        ->and(fn () => new PaymentFee(new Money(40, 'USD'), PaymentFee::PROCESSING, 'refund'))->toThrow(InvalidEventException::class);
});

it('nets returned fees per currency and gives both sums', function () {
    $returned = static fn (int $minor, string $currency) => new PaymentFee(new Money($minor, $currency), direction: PaymentFee::RETURNED);
    $event = afinaK38Donation(['fees' => [new PaymentFee(new Money(90, 'USD')), new PaymentFee(new Money(25, 'USD'), PaymentFee::PLATFORM),
        $returned(40, 'USD'), $returned(7, 'EUR')]]);
    $this->publisher->publish($event);
    $fact = PaymentFact::fromEvent((new EventStore())->find($event->event_id)->event);

    expect($fact->fees[2]->direction)->toBe(PaymentFee::RETURNED)
        ->and([$fact->feesIn('USD'), $fact->chargedFeesIn('USD'), $fact->returnedFeesIn('USD')])->toBe([75, 115, 40])
        ->and([$fact->feesIn('EUR'), $fact->chargedFeesIn('EUR'), $fact->returnedFeesIn('EUR')])->toBe([-7, 0, 7])
        ->and($fact->feesIn('GBP'))->toBe(0);
});

it('reads fees of history without a direction as charged and skips an unknown direction leniently', function () {
    $payload = afinaK38Donation()->payload;
    $fee = ['amount_minor' => 25, 'currency' => 'USD', 'kind' => 'platform'];
    unset($payload['environment']);
    $old = PaymentFact::fromPayload('PaymentCaptured', ['fees' => [$fee]] + $payload, lenient: true);
    $broken = PaymentFact::fromPayload('PaymentCaptured', ['fees' => [$fee, $fee + ['direction' => 'refund']]] + $payload, lenient: true);

    expect($old->fees[0]->direction)->toBe(PaymentFee::CHARGED)
        ->and([$old->feesIn('USD'), $old->returnedFeesIn('USD')])->toBe([25, 0])
        ->and($broken->fees)->toHaveCount(1)
        ->and($broken->violations)->toContain('/fees/1/direction');
});

it('reads an old-shape payload leniently: defaults, extras for unknown members, violations listed', function () {
    expect(fn () => PaymentFact::fromPayload('PaymentRefunded', AFINA_K38_OLD_BMC))->toThrow(InvalidEventException::class, 'PaymentRefunded breaks');

    $fact = PaymentFact::fromPayload('PaymentRefunded', AFINA_K38_OLD_BMC, lenient: true);

    expect([$fact->amountMinor, $fact->currency, $fact->provider, $fact->providerRef, $fact->ledgerKind, $fact->environment])
        ->toBe([300, 'USD', 'buymeacoffee', 'extra_purchase:55:refunded', 'refund', 'live'])
        ->and($fact->allocations)->toBe([])
        ->and($fact->fees)->toBe([])
        ->and($fact->refundOf)->toBeNull()
        ->and($fact->extras)->toBe(['family' => 'extra_purchase', 'fee_amount_minor' => 15, 'supporter_id' => '9001',
            'extras' => [['id' => '7', 'quantity' => '1']], 'refund_of_fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e81'])
        ->and($fact->violations)->toBe(['/environment', '/allocations', '/fees', '/ledger_kind', '/family', '/fee_amount_minor', '/supporter_id',
            '/extras', '/refund_of_fact_id']);

    // Finance refunds and failures stored before the contract had no fees.
    $old = afinaK38Finance()[1]->payload;
    unset($old['fees'], $old['refund_of']);
    $read = PaymentFact::fromPayload('PaymentRefunded', $old, lenient: true);

    expect($read->fees)->toBe([])
        ->and($read->violations)->toBe(['/fees'])
        ->and($read->details['parent_provider_ref'])->toBe('cap_1');
});

it('delivers a payment event stored in the old shape and reads it leniently, never failing the delivery', function () {
    $recorder = new AfinaK38Recorder();
    $this->subscriptions->register($recorder, '', SubscriptionRegistry::ALL);
    $old = new IntegrationEvent(IntegrationEvent::newId(), 'PaymentRefunded', 1, 'buymeacoffee', 'payment', 'extra_purchase:55:refunded', null,
        '2026-12-06T10:00:00.000Z', '2026-12-06T10:00:00.000Z', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', null, AFINA_K38_OLD_BMC);
    afinaK38StoreRaw($old, $recorder->id());

    $report = (new DeliveryWorker($this->subscriptions, new EventStore(), new Backoff(3, 30, 3600), new Heartbeat(),
        minimiser: new Minimiser([$recorder->id() => ['mode' => Minimiser::FULL]])))->run();

    expect($report->succeeded)->toBe(1)
        ->and($recorder->facts[0]->amountMinor)->toBe(300)
        ->and($recorder->facts[0]->extras['family'])->toBe('extra_purchase')
        ->and($recorder->facts[0]->violations)->toContain('/fees');
});

it('reads a minimised allowlist view leniently', function () {
    $record = EventRecord::forEvent(afinaK38Finance()[0], 1, 'eu', 1);
    $view = (new Minimiser(['erp' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/allocations/*/order_local_id', '/ledger_kind', '/environment']]]))
        ->project($record, 'erp')->event;
    $fact = PaymentFact::fromEvent($view, lenient: true);

    expect($fact->ledgerKind)->toBe('final')
        ->and($fact->environment)->toBe('test')
        ->and($fact->amountMinor)->toBe(0)
        ->and($fact->allocations)->toBe([])
        ->and($fact->violations)->toContain('/amount_minor')
        ->and(fn () => PaymentFact::fromEvent($view))->toThrow(InvalidEventException::class);
});

it('keeps extras and fees out of the observe and analytics views and out of wildcard allowlists', function () {
    $record = EventRecord::forEvent(afinaK38Donation(), 1, 'eu', 1);
    $minimiser = new Minimiser([
        'analytics' => ['mode' => Minimiser::ANALYTICS],
        'wild' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/*']],
        'named' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/extras/family', '/fees']],
    ]);

    $observe = $minimiser->project($record, 'anyone');
    $analytics = $minimiser->project($record, 'analytics');
    $wild = $minimiser->project($record, 'wild');
    $named = $minimiser->project($record, 'named')->event->payload;

    expect(array_keys($observe->event->payload))->toBe(['id', 'status', 'amount_minor', 'currency', 'occurred_at', 'environment'])
        ->and(array_column($observe->redactions, 'path'))->toContain('/extras')->toContain('/fees')
        ->and($analytics->event->payload)->not->toHaveKey('extras')->not->toHaveKey('fees')
        ->and($analytics->event->payload['allocations'])->toBe([])
        ->and($wild->event->payload)->not->toHaveKey('extras')
        ->and($wild->event->payload['fees'])->toHaveCount(1)
        ->and(array_column($wild->redactions, 'path'))->toBe(['/extras'])
        ->and($named)->toBe(['fees' => [['amount_minor' => 25, 'currency' => 'USD', 'kind' => 'platform']], 'extras' => ['family' => 'donation']]);
});

it('keeps the JSON Schema and the PHP contract in step', function () {
    $schema = json_decode((string) file_get_contents(afinaPath('resources/schemas/payment-events.v1.json')), true, 512, JSON_THROW_ON_ERROR);
    $defs = $schema['$defs'];

    expect($schema['properties']['event_type']['enum'])->toBe(PaymentContract::TYPES)
        ->and($schema['properties']['schema_version']['const'])->toBe(PaymentContract::VERSION)
        ->and($defs['ledger_kind']['enum'])->toBe(PaymentContract::LEDGER_KINDS)
        ->and($defs['environment']['enum'])->toBe(PaymentContract::ENVIRONMENTS)
        ->and(array_keys($defs['allocations']['items']['properties']))->toBe(PaymentContract::ALLOCATION_MEMBERS)
        ->and(array_keys($defs['fees']['items']['properties']))->toBe(PaymentContract::FEE_MEMBERS)
        ->and(array_keys($defs['line']['properties']))->toBe(PaymentContract::LINE_MEMBERS)
        ->and(array_keys($defs['reference']['properties']))->toBe(PaymentContract::REFERENCE_MEMBERS)
        ->and($defs['fees']['items']['required'])->toBe(['amount_minor', 'currency', 'kind'])
        ->and($defs['fees']['items']['properties']['direction']['enum'])->toBe(PaymentContract::FEE_DIRECTIONS)
        ->and('/' . $defs['fees']['items']['properties']['kind']['pattern'] . '/D')->toBe(PaymentContract::FEE_KIND)
        ->and('/' . $defs['provider']['pattern'] . '/D')->toBe(PaymentContract::PROVIDER)
        ->and(array_keys($defs['treatment']['properties']))->toBe(PaymentContract::TREATMENT_MEMBERS)
        ->and($defs['treatment']['required'])->toBe(PaymentContract::TREATMENT_MEMBERS)
        ->and($defs['treatment']['properties']['role']['enum'])->toBe(PaymentContract::TREATMENT_ROLES)
        ->and($defs['treatment']['properties']['voucher_treatment']['enum'])->toBe(PaymentContract::VOUCHER_TREATMENTS);

    foreach (PaymentContract::TYPES as $type) {
        expect($defs[$type]['required'])->toBe(PaymentContract::REQUIRED)
            ->and(array_keys($defs[$type]['properties']))->toBe(PaymentContract::MEMBERS[$type])
            ->and($defs[$type]['additionalProperties'])->toBeFalse();
    }
});

it('checks the treatment of a capture and takes none on a refund', function (mixed $treatment, array $pointers) {
    $payload = ['amount_minor' => 2500, 'currency' => 'EUR', 'ledger_kind' => 'final', 'provider' => 'giftcard', 'provider_ref' => 'r1',
        'environment' => 'live', 'allocations' => [], 'fees' => [], 'treatment' => $treatment];

    expect(array_keys(PaymentContract::errors(PaymentContract::CAPTURED, $payload)))->toBe($pointers)
        ->and(array_keys(PaymentContract::errors(PaymentContract::REFUNDED, $payload + ['parent_fact_id' => 'f1'])))->toContain('/treatment');
})->with([
    'valid' => [['role' => 'discount', 'voucher_treatment' => 'promotional', 'movement_ref' => 'm1'], []],
    'unknown, waiting' => [['role' => 'review', 'voucher_treatment' => 'unknown', 'movement_ref' => 'm1'], []],
    'unknown booked' => [['role' => 'payment', 'voucher_treatment' => 'unknown', 'movement_ref' => 'm1'], ['/treatment/role']],
    'other role' => [['role' => 'refund', 'voucher_treatment' => 'multi_purpose', 'movement_ref' => 'm1'], ['/treatment/role']],
    'other treatment' => [['role' => 'payment', 'voucher_treatment' => 'gift', 'movement_ref' => 'm1'], ['/treatment/voucher_treatment']],
    'no movement' => [['role' => 'payment', 'voucher_treatment' => 'multi_purpose'], ['/treatment/movement_ref']],
    'other member' => [['role' => 'payment', 'voucher_treatment' => 'multi_purpose', 'movement_ref' => 'm1', 'rate' => '23'], ['/treatment/rate']],
    'null' => [null, ['/treatment']],
]);

it('masks with a wildcard inside extras a policy allows', function () {
    $record = EventRecord::forEvent(afinaK38Donation(['extras' => ['family' => 'donation', 'email' => 'jana.novak@example.com']]), 1, 'eu', 1);
    $view = (new Minimiser(['crm' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/extras'], 'mask' => ['/*/email']]]))->project($record, 'crm');

    expect($view->event->payload['extras'])->toBe(['family' => 'donation', 'email' => str_repeat('*', 18) . '.com'])
        ->and($view->redactions)->toContain(['path' => '/extras/email', 'method' => 'mask']);
});

it('builds Finance events for a stored payment whose order has no commerce source, keeping the order in extras', function () {
    [$captured, $refunded, $failed] = afinaK38Finance('');
    $unallocated = ['unallocated_order' => ['order_local_id' => '813', 'reason' => 'no_commerce_source']];

    foreach ([$captured, $refunded, $failed] as $event) {
        expect($event->payload['allocations'])->toBe([])
            ->and($event->payload['extras'])->toBe($unallocated)
            ->and(PaymentContract::errors($event->event_type, $event->payload))->toBe([]);
    }
});
