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
        'event_type' => 'OrderPaid',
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

/** The analytics view of a real Finance event, its redactions and its payload hash. */
function afinaK30Analytics(\Elcreator\aFina\Events\IntegrationEvent $event): EventRecord
{
    return (new Minimiser(['aanalytics/conversions.v1' => ['mode' => Minimiser::ANALYTICS]]))
        ->project(EventRecord::forEvent($event, 1, 'eu', 1), 'aanalytics/conversions.v1');
}

it('passes exactly the observe view, method_code and the order link of each allocation to an analytics consumer', function () {
    $context = new \Elcreator\aFina\Finance\Data\ExecutionContext('live', 'c0a8012e-0000-4000-8000-000000000001', 'acct_secret_k30',
        '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'evo-web-user:42');
    $payment = (object) ['uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e20', 'connection_id' => 'c0a8012e-0000-4000-8000-000000000001',
        'provider' => 'stripe', 'account_key' => 'acct_secret_k30', 'commerce_source' => 'scommerce', 'order_local_id' => '813',
        'ledger_kind' => 'final', 'method_code' => 'card', 'amount_minor' => 4990, 'currency' => 'EUR'];
    $capture = (object) ['fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e21', 'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e22',
        'provider_fact_id' => 'ch_k30', 'amount_minor' => 4990, 'currency' => 'EUR', 'method_code' => 'card'];
    $refund = (object) ['fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e23', 'parent_fact_id' => $capture->fact_id,
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e24', 'refund_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e25',
        'provider_fact_id' => 're_k30', 'parent_provider_ref' => 'ch_k30', 'amount_minor' => 1000, 'currency' => 'EUR',
        'reason' => 'customer asked', 'method_code' => 'card'];
    $at = '2026-12-07T10:00:00.000Z';

    $captured = afinaK30Analytics(\Elcreator\aFina\Finance\Events\PaymentCaptured::event($payment, $capture, $context, IntegrationEvent::newId(), $at, $at));
    $refunded = afinaK30Analytics(\Elcreator\aFina\Finance\Events\PaymentRefunded::event($payment, $refund, $context, IntegrationEvent::newId(), $at, $at));
    $failed = afinaK30Analytics(\Elcreator\aFina\Finance\Events\PaymentFailed::rejected($payment, 'declined', $context, IntegrationEvent::newId(), $at));
    $link = [['commerce_source' => 'scommerce', 'order_local_id' => '813']];

    expect($captured->event->payload)->toBe(['id' => $captured->event->event_id, 'status' => 'PaymentCaptured', 'amount_minor' => 4990,
        'currency' => 'EUR', 'occurred_at' => $at, 'environment' => 'live', 'method_code' => 'card', 'allocations' => $link])
        ->and($refunded->event->payload)->toBe(['id' => $refunded->event->event_id, 'status' => 'PaymentRefunded', 'amount_minor' => 1000,
            'currency' => 'EUR', 'occurred_at' => $at, 'environment' => 'live', 'method_code' => 'card', 'allocations' => $link])
        ->and($failed->event->payload)->toBe(['id' => $failed->event->event_id, 'status' => 'failed', 'amount_minor' => 4990,
            'currency' => 'EUR', 'occurred_at' => $at, 'environment' => 'live', 'method_code' => 'card', 'allocations' => $link])
        ->and($captured->payload_hash)->toBe(\Elcreator\aFina\Events\EventValidator::payloadHash($captured->event->payload))
        ->and(array_column($captured->redactions, 'path'))->toBe(['/fact_id', '/parent_fact_id', '/payment_id', '/transaction_id', '/provider',
            '/provider_ref', '/provider_account', '/captured_at', '/ledger_kind', '/context', '/fees', '/allocations/0/allocation_id',
            '/allocations/0/amount_minor']);

    foreach ([$captured, $refunded, $failed] as $view) {
        expect(json_encode($view->event->payload))->not->toContain('acct_secret_k30')->not->toContain('evo-web-user')
            ->not->toContain('customer asked')->not->toContain('ch_k30');
    }
});

it('keeps an analytics view of an event without allocations or method to the observe fields', function () {
    $record = afinaK10Record(afinaK10Event(AFINA_K10_PAYLOAD + ['allocations' => ['not-an-allocation']]));
    $view = (new Minimiser(['a' => ['mode' => 'analytics']]))->project($record, 'a');

    expect(array_keys($view->event->payload))->toBe(['id', 'status', 'amount_minor', 'currency', 'occurred_at', 'allocations'])
        ->and($view->event->payload['allocations'])->toBe([])
        ->and(array_column($view->redactions, 'path'))->toBe(['/customer', '/note', '/allocations/0']);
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

function afinaQa05Mask(array $payload, array $mask): EventRecord
{
    $minimiser = new Minimiser(['erp' => ['mode' => 'allowlist', 'allow' => ['/customer'], 'mask' => $mask]]);

    return $minimiser->project(afinaK10Record(afinaK10Event($payload)), 'erp');
}

it('masks by characters so a multibyte value is never split', function () {
    $view = afinaQa05Mask(['customer' => ['name' => "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442} \u{43C}\u{438}\u{440}", 'tag' => "ab\u{1F600}\u{1F600}cd", 'short' => "\u{44F}\u{436}"]], ['/customer/name', '/customer/tag', '/customer/short']);

    expect($view->event->payload['customer'])->toBe(['name' => "****** \u{43C}\u{438}\u{440}", 'tag' => '**' . "\u{1F600}\u{1F600}cd", 'short' => '**'])
        ->and(json_decode($view->toJson(), true, 512, JSON_THROW_ON_ERROR))->toBeArray();
});

it('masks an int or float on a masked path as a string', function () {
    $view = afinaQa05Mask(['customer' => ['pin' => 1234567, 'rate' => 12.5, 'flag' => true, 'none' => null]], ['/customer/pin', '/customer/rate', '/customer/flag', '/customer/none']);

    expect($view->event->payload['customer'])->toBe(['pin' => '***4567', 'rate' => '****', 'flag' => true, 'none' => null])
        ->and(array_column($view->redactions, 'path'))->toBe(['/customer/pin', '/customer/rate']);
});

it('lists every observe-view drop, also of malformed kept-looking keys', function () {
    $payload = ['status' => 7, 'amount_minor' => '500', 'currency' => 'EUR', 'environment' => 'prod', 'backfill' => false, 'money' => ['amount_minor' => 5, 'currency' => 'EUR', 'fx' => 1]];
    $view = (new Minimiser())->project(afinaK10Record(afinaK10Event($payload)), 'anyone');

    expect(array_column($view->redactions, 'path'))->toBe(['/status', '/amount_minor', '/currency', '/environment', '/backfill', '/money/fx']);

    $flat = (new Minimiser())->project(afinaK10Record(afinaK10Event(['status' => 'paid', 'amount_minor' => '500', 'currency' => 'EUR', 'money' => 'x'])), 'anyone');

    expect(array_column($flat->redactions, 'path'))->toBe(['/amount_minor', '/currency', '/money']);
});
