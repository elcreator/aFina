<?php

require_once __DIR__ . '/../Support/FakeModels.php';
require_once __DIR__ . '/../finance.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * K45: the payment method the buyer chose (`payment_info.method` of sCommerce) on the order snapshot, its kind
 * from `commerce.payment_kinds`, the aFina provider behind an aFina method, the fingerprint of stored orders and
 * the views of every consumer.
 */

/** OrderSnapshot::fingerprint() of afinaK45Row() as main computed it before K45 (0.1.4), whatever its method. */
const AFINA_PRE_K45_FINGERPRINT = 'sha256:e09c57b3432f7402ab861f48010bf4786a49dde8c4dea1177b39a9690a8de054';

/** A sCommerce checkout of a Czech buyer, unpaid, with the given `payment_info`. */
function afinaK45Row(array $payment = ['method' => 'bank_invoice'], array $override = []): array
{
    return array_replace([
        'id' => 31,
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e31',
        'user_id' => 9,
        'user_info' => json_encode(['id' => 9, 'first_name' => 'Jana', 'last_name' => 'Novakova', 'email' => 'jana@example.com',
            'address' => ['country' => 'CZ', 'city' => 'Brno', 'street' => 'Masarykova 1', 'zip' => '60200']]),
        'delivery_info' => json_encode(['method' => 'courier', 'cost' => 3.9]),
        'products' => json_encode([
            ['line_key' => '7:0', 'product_id' => 7, 'option_id' => 0, 'sku' => 'A-1', 'product_sku' => 'A-1', 'title' => 'Chair',
                'quantity' => 2, 'priceAsFloat' => 10.5, 'sumAsFloat' => 21.0, 'requires_shipping' => true, 'tracks_inventory' => true],
        ]),
        'payment_info' => json_encode($payment),
        'meta' => json_encode(['integration' => ['environment' => 'live', 'source' => 'storefront']]),
        'cost' => '24.90000',
        'currency' => 'czk',
        'payment_status' => 0,
        'status' => 1,
        'lang' => 'cs',
        'domain' => 'shop-cz',
        'created_at' => '2026-12-01 10:00:00',
        'updated_at' => '2026-12-01 10:00:00',
        'deleted_at' => null,
    ], $override);
}

function afinaK45OrderTables(): void
{
    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('uuid')->nullable();
        $t->unsignedBigInteger('user_id')->default(0);
        foreach (['user_info', 'delivery_info', 'payment_info', 'products', 'totals', 'meta'] as $column) {
            $t->text($column)->nullable();
        }
        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->string('lang', 10)->default('base');
        $t->string('domain', 50)->default('default');
        $t->string('identifier')->nullable();
        $t->string('reference')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_order_payments', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->string('status')->default('');
        $t->timestamps();
    });
}

/** The sCommerce adapter on the Finance test boot (mock provider, a test and a live connection). */
function afinaK45Register(array $settings = []): SCommerceAdapter
{
    $app = afinaFinanceBoot();
    $app['config']->set('cms.settings.aFina', $settings);
    afinaK45OrderTables();
    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    FakeOrder::setEventDispatcher(new Dispatcher($app));
    FakeOrderPayment::setEventDispatcher(new Dispatcher($app));
    $app->instance('events', new Dispatcher($app));
    $app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);

    return $app->make(SCommerceAdapter::class);
}

/** The checkout key sCommerce stores for an aFina method row of this connection. */
function afinaK45AfinaCode(string $publicId, string $method): string
{
    return CheckoutPayments::NAME . CheckoutPayments::identifier($publicId, $method);
}

it('maps the code and kind of the sCommerce core methods and no other payment_info key', function () {
    $mapper = new OrderMapper();
    $bank = $mapper->snapshot(afinaK45Row(['method' => 'bank_invoice', 'token' => 'private-token', 'redirectTo' => 'https://pay.example/r/secret']));
    $cash = $mapper->snapshot(afinaK45Row(['method' => ' cash ']));

    expect($bank->paymentMethod)->toEqual(new PaymentMethod('bank_invoice', PaymentMethod::BANK_TRANSFER))
        ->and($bank->toArray()['payment_method'])->toBe(['code' => 'bank_invoice', 'kind' => 'bank_transfer', 'provider' => null, 'label' => null])
        ->and(json_encode($bank->toArray()))->not->toContain('private-token')->not->toContain('pay.example')
        ->and($cash->paymentMethod)->toEqual(new PaymentMethod('cash', PaymentMethod::CASH));
});

it('keeps an unknown code with a null kind, and has no method without a stored one', function () {
    $mapper = new OrderMapper();

    expect($mapper->snapshot(afinaK45Row(['method' => 'bank_invoice2']))->paymentMethod)->toEqual(new PaymentMethod('bank_invoice2'))
        ->and($mapper->snapshot(afinaK45Row(['method' => 'liqpay']))->paymentMethod?->kind)->toBeNull()
        ->and($mapper->snapshot(afinaK45Row([]))->paymentMethod)->toBeNull()
        ->and($mapper->snapshot(afinaK45Row(['method' => '  ']))->paymentMethod)->toBeNull()
        ->and($mapper->snapshot(afinaK45Row(['method' => ['cash']]))->paymentMethod)->toBeNull()
        ->and($mapper->snapshot(afinaK45Row(['schedule' => []]))->toArray()['payment_method'])->toBeNull()
        ->and($mapper->snapshot(afinaK45Row([], ['payment_info' => null]))->paymentMethod)->toBeNull();
});

it('takes kinds from commerce.payment_kinds over the defaults, and never one outside the list', function () {
    $mapper = OrderMapper::fromSettings(['commerce' => ['payment_kinds' => [
        'cash' => 'cash_on_delivery',
        'bank_invoice2' => 'bank_transfer',
        'bank_invoice' => null,
        'liqpay' => 'bank-transfer',
        'card' => 'wallet',
    ]]]);
    $kind = static fn (string $code) => $mapper->snapshot(afinaK45Row(['method' => $code]))->paymentMethod->kind;

    expect($kind('cash'))->toBe('cash_on_delivery')
        ->and($kind('bank_invoice2'))->toBe('bank_transfer')
        ->and($kind('bank_invoice'))->toBeNull()
        ->and($kind('liqpay'))->toBeNull()
        ->and(OrderMapper::fromSettings(['commerce' => ['payment_kinds' => 'cash']])->snapshot(afinaK45Row())->paymentMethod->kind)->toBe('bank_transfer')
        // The shipped config lists the defaults, so a site edits what is in force.
        ->and((require afinaPath('config/aFina.php'))['commerce']['payment_kinds'])->toBe(OrderMapper::PAYMENT_KINDS);
});

it('tells the kind of an aFina method by its method code and the provider by its connection', function () {
    $publicId = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e40';
    $providers = [];
    $mapper = new OrderMapper([], [], static function (string $id) use (&$providers): ?string {
        $providers[] = $id;

        return 'stripe';
    });
    $card = $mapper->snapshot(afinaK45Row(['method' => afinaK45AfinaCode($publicId, 'card')]))->paymentMethod;
    $sepa = $mapper->snapshot(afinaK45Row(['method' => afinaK45AfinaCode($publicId, 'sepa_debit')]))->paymentMethod;
    $byCode = new OrderMapper([], [afinaK45AfinaCode($publicId, 'card') => 'other', 'sepa_debit' => 'other']);

    expect($card)->toEqual(new PaymentMethod(afinaK45AfinaCode($publicId, 'card'), PaymentMethod::CARD, 'stripe'))
        ->and($sepa->kind)->toBeNull()
        ->and($sepa->provider)->toBe('stripe')
        ->and($providers)->toBe([$publicId, $publicId])
        ->and((new OrderMapper())->snapshot(afinaK45Row(['method' => afinaK45AfinaCode($publicId, 'card')]))->paymentMethod->provider)->toBeNull()
        ->and($byCode->snapshot(afinaK45Row(['method' => afinaK45AfinaCode($publicId, 'card')]))->paymentMethod->kind)->toBe('other')
        ->and($byCode->snapshot(afinaK45Row(['method' => afinaK45AfinaCode($publicId, 'sepa_debit')]))->paymentMethod->kind)->toBe('other')
        // Not an aFina row: no lookup, and the method code is not read out of it.
        ->and((new OrderMapper())->snapshot(afinaK45Row(['method' => 'afina_card']))->paymentMethod->kind)->toBeNull()
        ->and($providers)->toHaveCount(2);
});

it('resolves the provider of an aFina method from the stored connection for ingest and reads alike', function () {
    $adapter = afinaK45Register(['commerce' => ['payment_kinds' => ['cash' => 'cash_on_delivery']]]);
    $live = afinaFinanceConnectionFor('live');
    DB::table('s_orders')->insert(afinaK45Row(['method' => afinaK45AfinaCode($live->publicId(), 'card')]));
    DB::table('s_orders')->insert(afinaK45Row(['method' => afinaK45AfinaCode('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99', 'card')], ['id' => 32]));
    DB::table('s_orders')->insert(afinaK45Row(['method' => 'cash'], ['id' => 33]));
    $ingest = Container::getInstance()->make(OrderIngest::class);

    $payload = $ingest->ingest($adapter->row('31'))->record->event->payload;

    expect($payload['payment_method'])->toBe(['code' => afinaK45AfinaCode($live->publicId(), 'card'), 'kind' => 'card', 'provider' => 'mock', 'label' => null])
        ->and($adapter->get('31')->paymentMethod->provider)->toBe('mock')
        ->and($adapter->get('32')->paymentMethod->provider)->toBeNull()
        ->and($adapter->get('33')->paymentMethod->kind)->toBe('cash_on_delivery')
        ->and($ingest->ingest($adapter->row('33'))->record->event->payload['payment_method']['kind'])->toBe('cash_on_delivery');
});

it('validates the payment method and keeps snapshots built without it valid', function () {
    $snapshot = new OrderSnapshot('erp', '1', null, 0, 'live', null, null, [], [], 1, 0, '2026-12-01T10:00:00.000Z',
        '2026-12-01T10:00:00.000Z', 'EUR', new Money(100, 'EUR'), [], false);
    $withMethod = new OrderSnapshot('erp', '1', null, 0, 'live', null, null, [], [], 1, 0, '2026-12-01T10:00:00.000Z',
        '2026-12-01T10:00:00.000Z', 'EUR', new Money(100, 'EUR'), [], false, paymentMethod: new PaymentMethod('transfer', 'bank_transfer', null, 'Bank transfer'));

    expect($snapshot->paymentMethod)->toBeNull()
        ->and(array_key_last($snapshot->toArray()))->toBe('shipping_method')
        ->and($withMethod->withRevision(4)->paymentMethod)->toEqual($withMethod->paymentMethod)
        ->and($withMethod->withRevision(4)->toArray()['payment_method'])->toBe(['code' => 'transfer', 'kind' => 'bank_transfer', 'provider' => null, 'label' => 'Bank transfer'])
        ->and(PaymentMethod::KINDS)->toBe(['bank_transfer', 'card', 'cash_on_delivery', 'cash', 'wallet', 'other'])
        ->and(fn () => new PaymentMethod(' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new PaymentMethod('x', 'transfer'))->toThrow(InvalidArgumentException::class);
});

it('moves an order stored before K45 without a method once, as OrderUpdated for its shipping method', function () {
    $adapter = afinaK45Register();
    DB::table('s_orders')->insert(afinaK45Row([]));
    $ingest = Container::getInstance()->make(OrderIngest::class);
    $ingest->ingest($adapter->row('31'));
    DB::table('afina_source_state')->where('local_id', '31')->update(['last_fingerprint' => AFINA_PRE_K45_FINGERPRINT]);
    $before = DB::table('afina_events')->count();

    // The order carries a K51 field (the shipping method): no prior fingerprint, one OrderUpdated, then silence.
    expect((new OrderMapper())->snapshot(afinaK45Row([]))->olderFingerprints())->toContain(AFINA_PRE_K45_FINGERPRINT)
        ->and($ingest->ingest($adapter->row('31'))?->record->event->event_type)->toBe('OrderUpdated')
        ->and(DB::table('afina_source_state')->where('local_id', '31')->value('last_fingerprint'))->toBe((new OrderMapper())->snapshot(afinaK45Row([]))->fingerprint())
        ->and(DB::table('afina_events')->count())->toBe($before + 1)
        ->and($ingest->ingest($adapter->row('31')))->toBeNull();
});

it('publishes one OrderUpdated when the first change after the K51 upgrade only adds a gtin', function () {
    $adapter = afinaK45Register();
    $row = afinaK45Row([], ['delivery_info' => json_encode(['cost' => 3.9])]);
    DB::table('s_orders')->insert($row);
    $ingest = Container::getInstance()->make(OrderIngest::class);
    $ingest->ingest($adapter->row('31'));
    $plain = (new OrderMapper())->snapshot($row)->priorFingerprints();
    // The fingerprint stored before K51 is the newest prior of the order without the new fields.
    DB::table('afina_source_state')->where('local_id', '31')->update(['last_fingerprint' => end($plain)]);

    $products = json_decode($row['products'], true);
    $products[0]['gtin'] = '4006381333931';
    DB::table('s_orders')->where('id', 31)->update(['products' => json_encode($products)]);
    $event = $ingest->ingest($adapter->row('31'))?->record->event;

    expect($event?->event_type)->toBe('OrderUpdated')
        ->and($ingest->ingest($adapter->row('31')))->toBeNull();
});

it('publishes the method of an order stored before K45 once, as OrderUpdated', function () {
    $adapter = afinaK45Register();
    DB::table('s_orders')->insert(afinaK45Row());
    $ingest = Container::getInstance()->make(OrderIngest::class);
    $ingest->ingest($adapter->row('31'));
    // A no-op save after the deploy: the stored fingerprint never saw the method.
    DB::table('afina_source_state')->where('local_id', '31')->update(['last_fingerprint' => AFINA_PRE_K45_FINGERPRINT]);

    $event = $ingest->ingest($adapter->row('31'))?->record->event;

    expect((new OrderMapper())->snapshot(afinaK45Row())->olderFingerprints())->toHaveCount(1)
        ->and($event?->event_type)->toBe('OrderUpdated')
        ->and($event->payload['payment_method'])->toMatchArray(['code' => 'bank_invoice', 'kind' => 'bank_transfer'])
        ->and($ingest->ingest($adapter->row('31')))->toBeNull();
});

it('publishes OrderUpdated when the method of an order becomes known or its kind changes', function () {
    $adapter = afinaK45Register();
    DB::table('s_orders')->insert(afinaK45Row([]));
    $ingest = Container::getInstance()->make(OrderIngest::class);
    $ingest->ingest($adapter->row('31'));
    DB::table('s_orders')->where('id', 31)->update(['payment_info' => json_encode(['method' => 'bank_invoice'])]);

    $known = $ingest->ingest($adapter->row('31'))?->record->event;
    $reclassified = (new OrderIngest(Container::getInstance()->make(EventPublisher::class), new OrderMapper([], ['bank_invoice' => 'other'])))
        ->ingest($adapter->row('31'))?->record->event;

    expect($known?->event_type)->toBe('OrderUpdated')
        ->and($known->payload['payment_method']['kind'])->toBe('bank_transfer')
        ->and($reclassified?->event_type)->toBe('OrderUpdated')
        ->and($reclassified->payload['payment_method']['kind'])->toBe('other');
});

it('gives the payment method to observe and analytics consumers, and to an allowlist that names it', function () {
    $adapter = afinaK45Register();
    DB::table('s_orders')->insert(afinaK45Row(['method' => 'bank_invoice', 'token' => 'private-token']));
    $record = Container::getInstance()->make(OrderIngest::class)->ingest($adapter->row('31'))->record;
    $minimiser = new Minimiser([
        'stats' => ['mode' => Minimiser::ANALYTICS],
        'narrow' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/status']],
        'invoices' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/payment_method', '/payment_status']],
    ]);
    $method = ['code' => 'bank_invoice', 'kind' => 'bank_transfer', 'provider' => null, 'label' => null];
    $observe = $minimiser->project($record, 'anyone');
    $stats = $minimiser->project($record, 'stats');
    // As the delivery worker reads it back from the outbox: canonical bytes (sorted keys), decoded.
    $stored = $minimiser->project(EventRecord::forEvent(IntegrationEvent::fromJson($record->event->toJson()), 1, 'eu', 1), 'anyone');

    expect($stored->event->payload['payment_method'] ?? null)->toEqual($observe->event->payload['payment_method']);

    expect(array_keys($observe->event->payload))->toBe(['id', 'status', 'occurred_at', 'environment', 'payment_method'])
        ->and($observe->event->payload['payment_method'])->toBe($method)
        ->and(array_column($observe->redactions, 'path'))->not->toContain('/payment_method')->toContain('/customer', '/contact')
        ->and($stats->event->payload['payment_method'])->toBe($method)
        // Allowlists keep the containers they prune, empty.
        ->and(json_encode($minimiser->project($record, 'narrow')->event->payload))->not->toContain('bank_invoice')->not->toContain('bank_transfer')
        ->and($minimiser->project($record, 'invoices')->event->payload)->toMatchArray(['payment_status' => 0, 'payment_method' => $method]);

    foreach ([$observe, $stats] as $view) {
        expect(json_encode($view->event->payload))->not->toContain('jana')->not->toContain('Novakova')->not->toContain('Brno')->not->toContain('private-token');
    }
});

it('keeps only the four known strings of a payment method in the observe view', function () {
    $event = new IntegrationEvent(IntegrationEvent::newId(), 'OrderCreated', 1, 'erp', 'order', '7', null, '2026-12-01T10:00:00.000Z',
        '2026-12-01T10:00:00.000Z', IntegrationEvent::newId(), null, ['environment' => 'live', 'payment_method' => [
            'code' => 'transfer', 'kind' => 'bank_transfer', 'provider' => null, 'label' => 'Bank transfer',
            'iban' => 'CZ6508000000192000145399', 'note' => ['x'],
        ]]);
    $view = (new Minimiser())->project(EventRecord::forEvent($event, 1, 'eu', 1), 'anyone');
    $broken = (new Minimiser())->project(EventRecord::forEvent($event->withPayload(['payment_method' => ['kind' => 'card']]), 1, 'eu', 1), 'anyone');
    $badKind = (new Minimiser())->project(EventRecord::forEvent($event->withPayload(['payment_method' => ['code' => 'x', 'kind' => 'barter', 'label' => 5]]), 1, 'eu', 1), 'anyone');

    expect($view->event->payload['payment_method'])->toBe(['code' => 'transfer', 'kind' => 'bank_transfer', 'provider' => null, 'label' => 'Bank transfer'])
        ->and(array_column($view->redactions, 'path'))->toContain('/payment_method/iban', '/payment_method/note')
        ->and($broken->event->payload)->not->toHaveKey('payment_method')
        ->and(array_column($broken->redactions, 'path'))->toContain('/payment_method')
        ->and($badKind->event->payload['payment_method'])->toBe(['code' => 'x'])
        ->and(array_column($badKind->redactions, 'path'))->toContain('/payment_method/kind', '/payment_method/label');
});

it('keeps payment_method only in the views of order events', function () {
    $method = ['code' => 'transfer', 'kind' => 'bank_transfer', 'provider' => 'acme_pay', 'label' => 'Bank transfer'];
    $view = static function (string $type, string $entity) use ($method): EventRecord {
        $event = new IntegrationEvent(IntegrationEvent::newId(), $type, 1, 'erp', $entity, '7', null, '2026-12-01T10:00:00.000Z',
            '2026-12-01T10:00:00.000Z', IntegrationEvent::newId(), null, ['environment' => 'live', 'payment_method' => $method]);

        return (new Minimiser(['stats' => ['mode' => Minimiser::ANALYTICS]]))->project(EventRecord::forEvent($event, 1, 'eu', 1), 'stats');
    };

    expect($view('OrderUpdated', 'order')->event->payload['payment_method'])->toBe($method);

    foreach ([['PaymentCaptured', 'payment'], ['InvoiceIssued', 'invoice'], ['OrderCreated', 'invoice']] as [$type, $entity]) {
        $other = $view($type, $entity);

        expect($other->event->payload)->not->toHaveKey('payment_method')
            ->and(array_column($other->redactions, 'path'))->toContain('/payment_method');
    }
});

it('reads the provider of an aFina method from the connection as it is now, also in a long-running process', function () {
    $adapter = afinaK45Register();
    $live = afinaFinanceConnectionFor('live');
    DB::table('s_orders')->insert(afinaK45Row(['method' => afinaK45AfinaCode($live->publicId(), 'card')]));
    $mapper = Container::getInstance()->make(OrderMapper::class);

    expect($mapper->snapshot($adapter->row('31'))->paymentMethod->provider)->toBe('mock');

    Container::getInstance()->make(Elcreator\aFina\Connections\ConnectionRepository::class)->delete($live->id(), $live->configRevision());

    // The same mapper instance a worker keeps: a fresh process would see no provider, so this one must not either.
    expect($mapper->snapshot($adapter->row('31'))->paymentMethod->provider)->toBeNull();
});
