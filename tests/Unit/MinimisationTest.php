<?php

use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\ForbiddenDataException;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Minimisation\PanScanner;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Support\Facades\DB;

/** Keeps the last event a delivery handed it. */
final class AfinaK10Subscriber implements EventSubscriberInterface
{
    public ?IntegrationEvent $seen = null;

    public function __construct(private string $id)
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
        $this->seen = $event;

        return DeliveryOutcome::succeeded();
    }
}

function afinaK10Event(array $payload, string $entityId = '1001'): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => 'PaymentCaptured',
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => 'order',
        'source_entity_id' => $entityId,
        'occurred_at' => '2026-12-06T10:00:00.000Z',
        'recorded_at' => '2026-12-06T10:00:00.250Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => $payload,
    ]);
}

const AFINA_K10_PAYLOAD = [
    'status' => 'paid',
    'amount_minor' => 50000,
    'currency' => 'EUR',
    'customer' => ['name' => 'Jana Novakova', 'email' => 'jana@example.com', 'phone' => '+421900111222'],
    'note' => 'ring twice',
];

beforeEach(function () {
    $this->app = afinaBoot();
    $this->subscriptions = new SubscriptionRegistry();
    $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
});

function afinaK10Record(IntegrationEvent $event): EventRecord
{
    return EventRecord::forEvent($event, 1, 'eu', 1);
}

it('delivers only an opaque id, status, amount, currency and time to an observe-only consumer', function () {
    $sub = new AfinaK10Subscriber('observer');
    $this->subscriptions->register($sub);
    $event = afinaK10Event(AFINA_K10_PAYLOAD);
    $this->publisher->publish($event);

    // No minimiser given: the default is observe-only.
    (new DeliveryWorker($this->subscriptions, new EventStore(), new Backoff(3, 30, 3600), new Heartbeat()))->run();

    expect($sub->seen->payload)->toBe([
        'id' => $event->event_id,
        'status' => 'paid',
        'amount_minor' => 50000,
        'currency' => 'EUR',
        'occurred_at' => '2026-12-06T10:00:00.000Z',
    ])->and(json_encode($sub->seen->toArray()))->not->toContain('jana@example.com')->not->toContain('ring twice');
});

it('keeps the environment in an observe-only view so a consumer can tell test from live', function () {
    $view = (new Minimiser())->project(afinaK10Record(afinaK10Event(AFINA_K10_PAYLOAD + ['environment' => 'test'])), 'anyone');

    expect($view->event->payload['environment'])->toBe('test')
        ->and(array_column($view->redactions, 'path'))->not->toContain('/environment');
});

it('never mistakes a UUID for a card number but still finds real ones', function () {
    mt_srand(20261206);
    $flagged = 0;

    for ($i = 0; $i < 20000; $i++) {
        $hex = bin2hex(random_bytes(16));
        $uuid = vsprintf('%s-%s-%s-%s-%s', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20)]);
        $flagged += PanScanner::hasPan($uuid) || PanScanner::hasPan("order {$uuid} paid") ? 1 : 0;
    }

    expect($flagged)->toBe(0)
        ->and(PanScanner::hasPan('4111111111111111'))->toBeTrue()
        ->and(PanScanner::hasPan('card 4111 1111 1111 1111 ok'))->toBeTrue()
        ->and(PanScanner::hasPan('4111-1111-1111-1111'))->toBeTrue()
        ->and(PanScanner::hasPan('ref:4111111111111111'))->toBeTrue()
        ->and(PanScanner::hasPan('sha256:ab4111111111111111cd'))->toBeFalse();
});

it('lists what an observe-only view dropped and hashes only the view', function () {
    $record = afinaK10Record(afinaK10Event(AFINA_K10_PAYLOAD));

    $view = (new Minimiser())->project($record, 'anyone');

    expect(array_column($view->redactions, 'path'))->toBe(['/customer', '/note'])
        ->and(array_unique(array_column($view->redactions, 'method')))->toBe(['drop'])
        ->and($view->payload_hash)->toBe(EventRecord::forEvent($view->event, 1, 'eu', 1)->payload_hash)
        ->and($view->payload_hash)->not->toBe($record->payload_hash)
        ->and(count(EventRecord::fromJson($view->toJson())->redactions))->toBe(2);
});

it('keeps only allowlisted paths, masks listed ones and records each redaction', function () {
    $minimiser = new Minimiser(['erp' => [
        'mode' => 'allowlist',
        'allow' => ['/amount_minor', '/currency', '/customer/email', '/customer/phone'],
        'mask' => ['/customer/phone'],
    ]]);

    $view = $minimiser->project(afinaK10Record(afinaK10Event(AFINA_K10_PAYLOAD)), 'erp');

    expect($view->event->payload)->toBe([
        'amount_minor' => 50000,
        'currency' => 'EUR',
        'customer' => ['email' => 'jana@example.com', 'phone' => '*********1222'],
    ])->and($view->redactions)->toBe([
        ['path' => '/status', 'method' => 'drop'],
        ['path' => '/customer/name', 'method' => 'drop'],
        ['path' => '/note', 'method' => 'drop'],
        ['path' => '/customer/phone', 'method' => 'mask'],
    ]);
});

it('hands a full-mode consumer the payload unchanged', function () {
    $record = afinaK10Record(afinaK10Event(AFINA_K10_PAYLOAD));

    expect((new Minimiser(['erp' => ['mode' => 'full']]))->project($record, 'erp'))->toBe($record)
        ->and(fn () => new Minimiser(['erp' => ['mode' => 'everything']]))->toThrow(InvalidArgumentException::class);
});

it('recognises card numbers by Luhn and card key names, not look-alikes', function () {
    expect(PanScanner::find(['a' => ['note' => 'card 4111 1111 1111 1111 ok']]))->toBe('/a/note')
        ->and(PanScanner::find(['x' => '5500-0000-0000-0004']))->toBe('/x')
        ->and(PanScanner::find(['card_number' => '1']))->toBe('/card_number')
        ->and(PanScanner::find(['cvv' => '123']))->toBe('/cvv')
        ->and(PanScanner::find(['x' => '4111111111111112']))->toBeNull()
        ->and(PanScanner::find(['x' => '41111111111111111111']))->toBeNull()
        ->and(PanScanner::find(['brand' => 'visa', 'last4' => '1111', 'exp' => '12/2030', 'psp' => 'pm_1MqLiJLkdIwHu7ix', 'id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01', 'company' => 'ACME']))->toBeNull();
});

it('refuses card data before it is serialized, hashed or stored', function () {
    $before = (int) DB::table('afina_sequences')->where('name', 'stream')->value('value');
    $event = afinaK10Event(['note' => 'paid with 4111 1111 1111 1111']);

    try {
        $this->publisher->publish($event);
        $thrown = null;
    } catch (ForbiddenDataException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->pointer)->toBe('/note')
        ->and($thrown->getMessage())->not->toContain('4111')
        ->and(DB::table('afina_events')->count())->toBe(0)
        ->and(DB::table('afina_deliveries')->count())->toBe(0)
        ->and((int) DB::table('afina_sequences')->where('name', 'stream')->value('value'))->toBe($before);
});

it('refuses card data in a view even for a full-mode consumer', function () {
    $record = afinaK10Record(afinaK10Event(['pan' => 'x']));

    expect(fn () => (new Minimiser(['erp' => ['mode' => 'full']]))->project($record, 'erp'))->toThrow(ForbiddenDataException::class);
});
