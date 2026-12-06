<?php

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;

function afinaRegistryEvent(string $type): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => $type,
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => 'order',
        'source_entity_id' => '1',
        'occurred_at' => '2026-10-19T10:00:00.000Z',
        'recorded_at' => '2026-10-19T10:00:00.000Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => [],
    ]);
}

it('matches consumers by event type or wildcard, in a stable order', function () {
    $registry = new SubscriptionRegistry();
    $registry->subscribe('b.orders', ['OrderCreated']);
    $registry->subscribe('a.all', [SubscriptionRegistry::ALL]);
    $registry->subscribe('c.payments', ['PaymentCaptured']);

    expect($registry->consumersFor(afinaRegistryEvent('OrderCreated')))->toBe(['a.all', 'b.orders'])
        ->and($registry->consumersFor(afinaRegistryEvent('PaymentCaptured')))->toBe(['a.all', 'c.payments']);
});

it('replaces a repeated registration and forgets an unsubscribed consumer', function () {
    $registry = new SubscriptionRegistry();
    $registry->subscribe('erp.c1.v1', ['OrderCreated', 'OrderCreated'], 'c1');
    $registry->subscribe('erp.c1.v1', ['OrderUpdated'], 'c1');

    expect($registry->get('erp.c1.v1'))->toBe(['connection_id' => 'c1', 'event_types' => ['OrderUpdated']])
        ->and($registry->consumersFor(afinaRegistryEvent('OrderCreated')))->toBe([]);

    $registry->unsubscribe('erp.c1.v1');

    expect($registry->get('erp.c1.v1'))->toBeNull();
});

it('rejects a consumer id that does not fit the delivery column', function (string $id) {
    expect(fn () => (new SubscriptionRegistry())->subscribe($id, ['OrderCreated']))->toThrow(InvalidArgumentException::class);
})->with(['empty' => '', 'too long' => str_repeat('x', 129)]);

it('registers a handler under its own id and event types', function () {
    $handler = new class implements EventSubscriberInterface {
        public function id(): string
        {
            return 'erp.c1.v1';
        }

        public function eventTypes(): array
        {
            return ['OrderCreated'];
        }

        public function handle(IntegrationEvent $event): DeliveryOutcome
        {
            return DeliveryOutcome::succeeded();
        }
    };
    $registry = new SubscriptionRegistry();
    $registry->subscribe('remote.v1', [SubscriptionRegistry::ALL]);
    $registry->register($handler, 'c1');

    expect($registry->get('erp.c1.v1'))->toBe(['connection_id' => 'c1', 'event_types' => ['OrderCreated']])
        ->and($registry->consumersFor(afinaRegistryEvent('OrderCreated')))->toBe(['erp.c1.v1', 'remote.v1'])
        ->and($registry->subscriber('erp.c1.v1'))->toBe($handler)
        ->and($registry->subscriber('remote.v1'))->toBeNull()
        ->and($registry->handledConsumers())->toBe(['erp.c1.v1']);

    // A plain subscription replaces the binding and drops the handler.
    $registry->subscribe('erp.c1.v1', ['OrderCreated']);
    expect($registry->handledConsumers())->toBe([]);

    $registry->register($handler);
    $registry->unsubscribe('erp.c1.v1');
    expect($registry->subscriber('erp.c1.v1'))->toBeNull();
});
