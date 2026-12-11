<?php

require_once __DIR__ . '/../Support/FakeModels.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Commerce\IdentityConflictException;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\ProductMatch;
use Elcreator\aFina\Commerce\SkuQuery;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\OrderScanner;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\SCommerce\Console\BackfillCommand;
use Elcreator\aFina\SCommerce\Console\ScanCommand;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Illuminate\Console\Application as Artisan;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function afinaOrderRow(array $override = []): array
{
    return array_replace([
        'id' => 15,
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'user_id' => 0,
        'user_info' => json_encode(['name' => 'Ann Guest', 'email' => ' Ann@Example.com ', 'phone' => '+421900', 'nested' => ['x' => 1]]),
        'delivery_info' => json_encode(['method' => 'post', 'city' => 'Bratislava']),
        'products' => json_encode([
            ['line_key' => '7:0', 'product_id' => 7, 'option_id' => 0, 'sku' => 'A-1', 'product_sku' => 'A-1', 'title' => 'Chair',
                'quantity' => 2, 'priceAsFloat' => 10.5, 'sumAsFloat' => 21.0, 'requires_shipping' => true, 'tracks_inventory' => true],
            ['product_id' => 9, 'option_id' => 3, 'sku' => 'B-1-RED', 'product_sku' => 'B-1', 'title' => 'Lamp',
                'quantity' => 1, 'priceAsFloat' => 4.999, 'sumAsFloat' => 4.999, 'requires_shipping' => false, 'tracks_inventory' => false],
            ['product_id' => 9, 'option_id' => 3, 'sku' => 'B-1-RED', 'product_sku' => 'B-1', 'title' => 'Lamp',
                'quantity' => 1, 'priceAsFloat' => 5, 'sumAsFloat' => 5],
        ]),
        'cost' => '30.00000',
        'currency' => 'eur',
        'payment_status' => 0,
        'status' => 1,
        'meta' => null,
        'created_at' => '2026-10-19 10:00:00',
        'updated_at' => '2026-10-19 10:00:00',
        'deleted_at' => null,
    ], $override);
}

function afinaSourceTables(): void
{
    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('uuid')->nullable();
        $t->unsignedBigInteger('user_id')->default(0);
        $t->text('user_info')->nullable();
        $t->text('delivery_info')->nullable();
        $t->text('products')->nullable();
        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->text('meta')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_order_payments', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->string('status')->default('');
        $t->timestamps();
    });
    Schema::create('s_products', function (Blueprint $t) {
        $t->id();
        $t->string('sku');
    });
    Schema::create('s_product_modifications', function (Blueprint $t) {
        $t->unsignedBigInteger('product');
        $t->string('sku');
    });
    Schema::create('users', function (Blueprint $t) {
        $t->id();
        $t->string('username');
    });
    Schema::create('user_attributes', function (Blueprint $t) {
        $t->unsignedBigInteger('internalKey');
        $t->string('fullname')->default('');
        $t->string('email')->default('');
        $t->string('phone')->default('');
    });
}

function afinaNewOrder(array $attributes = []): FakeOrder
{
    $row = array_diff_key(afinaOrderRow($attributes), ['id' => 1, 'created_at' => 1, 'updated_at' => 1, 'deleted_at' => 1]);

    // The model casts encode the JSON columns itself.
    foreach (['user_info', 'delivery_info', 'products'] as $column) {
        $row[$column] = json_decode($row[$column], true);
    }

    return FakeOrder::query()->create($row);
}

/** @return list<string> */
function afinaEventTypes(): array
{
    return DB::table('afina_events')->orderBy('stream_seq')->pluck('event_type')->all();
}

beforeEach(function () {
    $this->app = afinaBoot();
    afinaSourceTables();
    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    FakeOrder::setEventDispatcher(new Dispatcher($this->app));
    FakeOrderPayment::setEventDispatcher(new Dispatcher($this->app));

    $this->app->instance('events', new Dispatcher($this->app));
    $this->app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    SCommerceBootstrap::register($this->app, FakeOrder::class, FakeOrderPayment::class);
    $this->adapter = $this->app->make(SCommerceAdapter::class);
});

afterEach(function () {
    // register() adds an artisan bootstrapper, which is static.
    Artisan::forgetBootstrappers();
});

function afinaFireHook(object $order): void
{
    \Illuminate\Container\Container::getInstance()['events']->dispatch('evolution.sCommerceAfterOrderSave', [['item' => $order]]);
}

it('maps an order row to a snapshot with line identity and minor-unit money', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaOrderRow());

    expect($snapshot->localId)->toBe('15')
        ->and($snapshot->environment)->toBe('live')
        ->and($snapshot->customerId)->toBeNull()
        ->and($snapshot->guestIdentity)->toBe(OrderMapper::guestIdentity('ann@example.com', 'live'))
        ->and($snapshot->contact)->not->toHaveKey('nested')
        ->and($snapshot->currency)->toBe('EUR')
        ->and($snapshot->total->toArray())->toBe(['amount_minor' => 3000, 'currency' => 'EUR'])
        ->and($snapshot->createdAt)->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/');

    [$a, $b, $c] = $snapshot->lines;
    expect($a->lineKey)->toBe('7:0')
        ->and($a->sku)->toBe('A-1')
        ->and($a->unitPrice->toArray())->toBe(['amount_minor' => 1050, 'currency' => 'EUR'])
        ->and($a->lineTotal->toArray())->toBe(['amount_minor' => 2100, 'currency' => 'EUR'])
        ->and($b->lineKey)->toBe('9:3')
        ->and($b->sku)->toBe('B-1-RED')
        ->and($b->productSku)->toBe('B-1')
        ->and($b->unitPrice->amount_minor)->toBe(500)
        ->and($b->requiresShipping)->toBeFalse()
        ->and($c->lineKey)->toBe('9:3#2')
        ->and($c->requiresShipping)->toBeTrue();
});

/** A sCommerce 1.4.2 row whose tax listener stored line tax data, totals and a business number. */
function afinaTaxedOrderRow(): array
{
    $products = json_decode(afinaOrderRow()['products'], true);
    $products[0] += ['tax_rate' => 23.0, 'tax_code' => 'VAT23', 'tax_amount' => 3.9268, 'prices_include_tax' => true, 'unit_price_net' => 8.54];
    $products[1] += ['tax_rate' => 8.5, 'tax_code' => str_repeat('X', 33), 'tax_amount' => 'n/a', 'prices_include_tax' => 1];
    $products[2] += ['tax_rate' => 0, 'prices_include_tax' => 'yes'];

    return afinaOrderRow(['reference' => ' DEMO-1001 ', 'products' => json_encode($products), 'totals' => json_encode([
        'subtotal_net' => 24.39, 'subtotal_gross' => 30.999, 'shipping_net' => 4.07, 'shipping_gross' => 5.0, 'shipping_tax_rate' => 23,
        'discount_gross' => 1.0, 'tax_total' => 5.6, 'grand_total' => 30.0, 'retail_excise_total' => 0.5, 'prices_include_tax' => true,
    ])]);
}

/** Pinned output of OrderSnapshot::fingerprint() before K22 for afinaOrderRow(): what existing stores hold. */
const AFINA_PRE_K22_FINGERPRINT = 'sha256:d929bcdb02a5dc0cca8ba6a6fc522513d50572b702585ece4e44ee172e4adcaa';

it('maps the business number, totals and line tax data in minor units', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaTaxedOrderRow());
    [$a, $b, $c] = $snapshot->lines;

    expect($snapshot->reference)->toBe('DEMO-1001')
        ->and($snapshot->totals->toArray())->toBe([
            'subtotal_net' => ['amount_minor' => 2439, 'currency' => 'EUR'],
            'subtotal_gross' => ['amount_minor' => 3100, 'currency' => 'EUR'],
            'shipping_net' => ['amount_minor' => 407, 'currency' => 'EUR'],
            'shipping_gross' => ['amount_minor' => 500, 'currency' => 'EUR'],
            'shipping_tax_rate' => '23',
            'discount_gross' => ['amount_minor' => 100, 'currency' => 'EUR'],
            'tax_total' => ['amount_minor' => 560, 'currency' => 'EUR'],
            'grand_total' => ['amount_minor' => 3000, 'currency' => 'EUR'],
            'prices_include_tax' => true,
            'discount_net' => null,
        ])
        ->and([$a->taxRate, $a->taxCode, $a->taxAmount?->toArray(), $a->pricesIncludeTax, $a->discountAmount])
        ->toBe(['23', 'VAT23', ['amount_minor' => 393, 'currency' => 'EUR'], true, null])
        ->and([$b->taxRate, $b->taxCode, $b->taxAmount, $b->pricesIncludeTax])->toBe(['8.5', null, null, true])
        ->and([$c->taxRate, $c->taxCode, $c->taxAmount, $c->pricesIncludeTax])->toBe(['0', null, null, null])
        ->and($snapshot->toArray()['lines'][0])->toMatchArray(['tax_rate' => '23', 'tax_code' => 'VAT23', 'prices_include_tax' => true])
        ->and($snapshot->toArray()['reference'])->toBe('DEMO-1001');
});

it('leaves tax data, totals and the number null when the order has none', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaOrderRow(['identifier' => 'id0123456789abcdef', 'totals' => '{"grand_total":"n/a"}']));
    $line = $snapshot->toArray()['lines'][0];

    expect($snapshot->reference)->toBeNull()
        ->and($snapshot->totals)->toBeNull()
        ->and($snapshot->toArray())->toHaveKeys(['reference', 'totals'])
        ->and($snapshot->toArray()['totals'])->toBeNull()
        ->and([$line['tax_rate'], $line['tax_code'], $line['tax_amount'], $line['prices_include_tax'], $line['discount_amount']])->toBe([null, null, null, null, null])
        ->and(json_encode($snapshot->toArray()))->not->toContain('id0123456789abcdef');
});

it('lifts a delivery address sCommerce nests under the method, without names, phones or carrier refs', function () {
    $shipping = (new OrderMapper())->snapshot(afinaOrderRow(['delivery_info' => json_encode([
        'method' => 'courier', 'cost' => 3.9,
        'courier' => ['first_name' => 'Jana', 'last_name' => 'Test', 'recipient_phone' => '+421900', 'city_ref' => 'private-city-uuid',
            'street' => ' Obchodna ', 'build' => '12', 'room' => '3', 'city' => 'Bratislava', 'zip' => 81106, 'country' => 'SK', 'note' => ['x' => 1]],
    ])]))->shipping;

    expect($shipping)->toBe(['method' => 'courier', 'cost' => '3.9', 'street' => 'Obchodna', 'build' => '12', 'room' => '3',
        'city' => 'Bratislava', 'zip' => 81106, 'country' => 'SK', 'address' => 'Obchodna 12']);
});

it('lifts a nested address object and recipient fields, and lets flat fields win', function () {
    $snapshot = static fn (array $delivery) => (new OrderMapper())->snapshot(afinaOrderRow(['delivery_info' => json_encode($delivery)]))->shipping;

    expect($snapshot(['method' => 'courier', 'city' => 'Kosice', 'address' => ['street' => 'Hlavna', 'house' => '5', 'city' => 'Bratislava', 'postcode' => '04001']]))
        ->toBe(['method' => 'courier', 'city' => 'Kosice', 'street' => 'Hlavna', 'house' => '5', 'postcode' => '04001', 'address' => 'Hlavna 5'])
        ->and($snapshot(['method' => 'courier', 'courier' => ['recipient_street' => 'Hlavna', 'recipient_city' => 'Kosice', 'recipient_zip' => '04001',
            'recipient_region' => 'KE', 'recipient_person' => 'Jana Test', 'address' => '']]))
        ->toBe(['method' => 'courier', 'street' => 'Hlavna', 'city' => 'Kosice', 'region' => 'KE', 'zip' => '04001', 'address' => 'Hlavna'])
        ->and($snapshot(['method' => 'pickup', 'cost' => 0, 'pickup' => 'Store 1']))->toBe(['method' => 'pickup', 'cost' => 0, 'pickup' => 'Store 1']);
});

it('keeps the fingerprint of orders whose delivery fields are flat', function () {
    $row = afinaOrderRow(['products' => json_encode([])]);
    $fingerprint = static fn (array $delivery) => (new OrderMapper())->snapshot(['delivery_info' => json_encode($delivery)] + $row)->olderFingerprints()[0];

    // Pinned before nested addresses were lifted; K40 fields are outside the fingerprint stored then.
    expect($fingerprint(['method' => 'courier', 'address' => 'Obchodna 12', 'city' => 'Bratislava', 'zip' => '81106', 'country' => 'SK', 'cost' => 3.9]))
        ->toBe('sha256:39973a9ff3df1e00da93bcd47538f4266cebf6b39495f36b21e1fa66417fc823')
        ->and($fingerprint(['method' => 'courier', 'street' => 'Obchodna', 'house' => '12', 'cost' => 3.9]))
        ->toBe('sha256:72e85206d227d117a4374c510b14ee32f0eb9b0e3bcb9a2ec19ec9cee9d1ace5');
});

it('keeps the pre-K22 fingerprint as the legacy fingerprint, whatever tax data the order gained', function () {
    $mapper = new OrderMapper();

    expect($mapper->snapshot(afinaOrderRow())->legacyFingerprint())->toBe(AFINA_PRE_K22_FINGERPRINT)
        ->and($mapper->snapshot(afinaTaxedOrderRow())->legacyFingerprint())->toBe(AFINA_PRE_K22_FINGERPRINT)
        ->and($mapper->snapshot(afinaOrderRow())->fingerprint())->not->toBe(AFINA_PRE_K22_FINGERPRINT);
});

it('moves orders stored before K22 to the new fingerprint without events, and still publishes real changes', function () {
    $ingest = $this->app->make(OrderIngest::class);
    $ingest->ingest(afinaOrderRow());
    $ingest->ingest(afinaOrderRow(['id' => 16]));
    // As a pre-K22 store left them.
    DB::table('afina_source_state')->update(['last_fingerprint' => AFINA_PRE_K22_FINGERPRINT]);
    $state = static fn (string $id) => DB::table('afina_source_state')->where('local_id', $id)->first();

    // These orders carry a shipping method (K51): the first ingest after the upgrade publishes once.
    expect($ingest->ingest(afinaTaxedOrderRow())?->record->event->event_type)->toBe('OrderUpdated')
        ->and($ingest->ingest(afinaOrderRow(['id' => 16, 'status' => 5]))?->record->event->event_type)->toBe('OrderUpdated')
        ->and($state('15')->last_fingerprint)->toBe((new OrderMapper())->snapshot(afinaTaxedOrderRow())->fingerprint())
        ->and((int) $state('15')->revision)->toBe(2)
        ->and(json_decode($state('15')->last_snapshot, true)['reference'])->toBe('DEMO-1001')
        ->and($ingest->ingest(afinaTaxedOrderRow()))->toBeNull()
        ->and((int) $state('16')->revision)->toBe(2)
        ->and(afinaEventTypes())->toBe(['OrderCreated', 'OrderCreated', 'OrderUpdated', 'OrderUpdated']);

    expect($ingest->ingest(array_replace(afinaTaxedOrderRow(), ['status' => 4]))?->record->event->payload['revision'])->toBe(3);
});

it('marks test-context orders and registered customers', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaOrderRow([
        'user_id' => 4,
        'meta' => ['integration' => ['environment' => 'sandbox']],
    ]));

    expect($snapshot->environment)->toBe('test')
        ->and($snapshot->customerId)->toBe('4')
        ->and($snapshot->guestIdentity)->toBeNull();
});

it('publishes exactly one OrderCreated when the observer and the legacy hook both fire', function () {
    $order = afinaNewOrder();
    afinaFireHook($order);
    afinaFireHook($order);
    $this->app->make(OrderScanner::class)->scan();

    expect(afinaEventTypes())->toBe(['OrderCreated'])
        ->and(DB::table('afina_source_journal')->pluck('mutation_key')->all())->toBe(['scommerce:live:order:' . $order->id . ':1'])
        ->and(DB::table('afina_deliveries')->count())->toBe(0);

    $event = DB::table('afina_events')->first();
    expect(DB::table('afina_source_journal')->value('event_id'))->toBe($event->event_id)
        ->and($event->source)->toBe('scommerce')
        ->and($event->source_entity_id)->toBe((string) $order->id)
        ->and(json_decode($event->payload, true)['total'])->toBe(['amount_minor' => 3000, 'currency' => 'EUR']);
});

it('publishes one OrderUpdated per content change, none for a no-op save, and follows payments', function () {
    $order = afinaNewOrder();
    $order->touch();
    $order->save();

    $order->status = 3;
    $order->save();
    afinaFireHook($order);

    FakeOrder::query()->whereKey($order->id)->update(['payment_status' => 3]);
    FakeOrderPayment::query()->create(['order_id' => $order->id, 'status' => 'captured']);

    FakeOrderPayment::query()->create(['order_id' => $order->id, 'status' => 'noop']);

    expect(afinaEventTypes())->toBe(['OrderCreated', 'OrderUpdated', 'OrderUpdated'])
        ->and(DB::table('afina_source_journal')->orderBy('revision')->pluck('revision')->map(fn ($r) => (int) $r)->all())->toBe([1, 2, 3])
        ->and($this->adapter->get((string) $order->id)->revision)->toBe(3)
        ->and($this->adapter->get((string) $order->id)->paymentStatus)->toBe(3);
});

it('records a soft delete as a change and still reads the order', function () {
    $order = afinaNewOrder();
    $order->delete();

    expect(afinaEventTypes())->toBe(['OrderCreated', 'OrderUpdated'])
        ->and($this->adapter->get((string) $order->id)->deleted)->toBeTrue();
});

it('leaves no event behind when the order transaction rolls back', function () {
    try {
        DB::transaction(function () {
            afinaNewOrder();

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect(afinaEventTypes())->toBe([])
        ->and(DB::table('afina_source_state')->count())->toBe(0)
        ->and(DB::table('afina_source_journal')->count())->toBe(0);
});

it('does not let a failing capture break the order write', function () {
    DB::statement('DROP TABLE afina_source_state');

    $order = afinaNewOrder();

    expect($order->exists)->toBeTrue()
        ->and(DB::table('afina_events')->count())->toBe(0);
});

it('recovers query-builder writes by scan and does not repeat them, from a cursor saved before baselines', function () {
    DB::table('s_orders')->insert(array_diff_key(afinaOrderRow(['id' => 41, 'created_at' => '2026-10-19 10:00:00']), ['id' => 1]) + ['id' => 41]);
    DB::table('s_orders')->insert(array_diff_key(afinaOrderRow(['id' => 42, 'created_at' => '2026-10-19 10:00:00']), ['id' => 1]) + ['id' => 42]);
    // The cursor as K29 saved it: no baseline, so the scan keeps reading from where it stood.
    DB::table('afina_checkpoints')->insert(['id' => (string) Str::uuid(), 'connection_id' => '', 'source' => 'scommerce', 'environment' => '',
        'consumer_id' => 'scommerce.order-scan', 'cursor_type' => 'updated_at_id', 'cursor' => json_encode(['updated_at' => '1970-01-01 00:00:00', 'id' => 0]),
        'revision' => 3, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
    $scanner = new OrderScanner($this->adapter, $this->app->make(OrderIngest::class), 300);

    expect($scanner->scan(1))->toBe(1)
        ->and($scanner->scan(10))->toBe(1)
        ->and($scanner->scan(10))->toBe(0)
        ->and(afinaEventTypes())->toBe(['OrderCreated', 'OrderCreated'])
        ->and(DB::table('afina_checkpoints')->count())->toBe(1);

    DB::table('s_orders')->where('id', 41)->update(['status' => 6, 'updated_at' => date('Y-m-d H:i:s', time() + 5)]);

    expect($scanner->scan(10))->toBe(1)
        ->and(afinaEventTypes())->toBe(['OrderCreated', 'OrderCreated', 'OrderUpdated']);
});

it('publishes a query-builder update through afina:scommerce:scan once', function () {
    $order = afinaNewOrder();
    $scanner = $this->app->make(OrderScanner::class);
    // A first run moves the cursor past the existing orders, so the update below is what the next run finds.
    $warm = afinaRunCommand(new ScanCommand(), [], $scanner);

    DB::table('s_orders')->where('id', $order->id)->update(['status' => 6, 'updated_at' => date('Y-m-d H:i:s', time() + 5)]);
    $run = afinaRunCommand(new ScanCommand(), ['--limit' => '50'], $scanner);
    $again = afinaRunCommand(new ScanCommand(), [], $scanner);

    expect($warm)->toBe([0, '[afina:scommerce:scan] published 0.'])
        ->and($run)->toBe([0, '[afina:scommerce:scan] published 1.'])
        ->and($again)->toBe([0, '[afina:scommerce:scan] published 0.'])
        ->and(afinaEventTypes())->toBe(['OrderCreated', 'OrderUpdated']);
});

it('schedules afina:scommerce:scan every minute, once, and registers it with artisan', function () {
    Artisan::forgetBootstrappers();
    $app = afinaBoot();
    $app->instance('events', new Dispatcher($app));
    $app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    afinaSchedule($app);

    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);
    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);

    $artisan = new class {
        public array $commands = [];

        public function resolveCommands(array $commands): void
        {
            array_push($this->commands, ...$commands);
        }
    };

    foreach ((new ReflectionProperty(Artisan::class, 'bootstrappers'))->getValue() as $bootstrapper) {
        $bootstrapper($artisan);
    }

    Artisan::forgetBootstrappers();
    $events = afinaScheduled($app, 'afina:scommerce:scan');

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('* * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($artisan->commands)->toBe([ScanCommand::class, BackfillCommand::class]);
});

it('reports not found and the stored revision', function () {
    expect(fn () => $this->adapter->get('999'))->toThrow(NotFoundException::class)
        ->and(fn () => $this->adapter->get('abc'))->toThrow(NotFoundException::class);

    $order = afinaNewOrder();

    expect($this->adapter->get((string) $order->id)->revision)->toBe(1)
        ->and($this->adapter->get((string) $order->id)->total)->toEqual(new Money(3000, 'EUR'));
});

it('reads customers and guests', function () {
    DB::table('users')->insert(['id' => 3, 'username' => 'ann']);
    DB::table('user_attributes')->insert(['internalKey' => 3, 'fullname' => 'Ann Smith', 'email' => 'ann@x.test', 'phone' => '1']);
    $order = afinaNewOrder();
    $token = $this->adapter->get((string) $order->id)->guestIdentity;

    $customer = $this->adapter->getCustomer('3');
    $guest = $this->adapter->getGuest($token);

    expect($customer->localId)->toBe('3')
        ->and($customer->name)->toBe('Ann Smith')
        ->and($customer->email)->toBe('ann@x.test')
        ->and($customer->phone)->toBe('1')
        ->and($guest->localId)->toBeNull()
        ->and($guest->email)->toBe('ann@example.com')
        ->and(fn () => $this->adapter->getCustomer('77'))->toThrow(NotFoundException::class)
        ->and(fn () => $this->adapter->getGuest('guest_unknown'))->toThrow(NotFoundException::class);
});

it('resolves a SKU to a product or a variant and refuses ambiguity', function () {
    DB::table('s_products')->insert([['id' => 1, 'sku' => 'A-1'], ['id' => 2, 'sku' => 'B-1'], ['id' => 3, 'sku' => 'DUP'], ['id' => 4, 'sku' => 'DUP']]);
    DB::table('s_product_modifications')->insert(['product' => 2, 'sku' => 'B-1-RED']);

    $product = $this->adapter->resolveSku(new SkuQuery('A-1'));
    $variant = $this->adapter->resolveSku(new SkuQuery('B-1-RED'));

    expect($product->matchedOn)->toBe(ProductMatch::PRODUCT)
        ->and($product->productId)->toBe('1')
        ->and($variant->matchedOn)->toBe(ProductMatch::VARIANT)
        ->and($variant->productId)->toBe('2')
        ->and($variant->productSku)->toBe('B-1')
        ->and($this->adapter->resolveSku(new SkuQuery('a-1'))->found())->toBeFalse()
        ->and(fn () => $this->adapter->resolveSku(new SkuQuery('DUP')))->toThrow(IdentityConflictException::class);
});

it('probes integration features through the engine facade when present', function () {
    expect($this->adapter->supportsIntegration('line-identity'))->toBeFalse()
        ->and($this->adapter->source())->toBe('scommerce');
})->skip(fn () => afinaRealSCommerce(), 'needs the sCommerce stubs: the real sCommerce is on the autoload path');

it('registers once per container', function () {
    SCommerceBootstrap::register($this->app, FakeOrder::class, FakeOrderPayment::class);

    afinaNewOrder();

    expect(afinaEventTypes())->toBe(['OrderCreated']);
});

it('binds OrderProviderInterface to the adapter', function () {
    expect($this->app->bound(OrderProviderInterface::class))->toBeTrue()
        ->and($this->app->make(OrderProviderInterface::class))->toBe($this->adapter);
});

it('keeps an order source bound to OrderProviderInterface before it', function () {
    Artisan::forgetBootstrappers();
    $app = afinaBoot();
    $app->instance('events', new Dispatcher($app));
    $app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    $other = new class implements OrderProviderInterface {
        public function get(string $localId): OrderSnapshot
        {
            throw new NotFoundException($localId);
        }
    };
    $app->instance(OrderProviderInterface::class, $other);

    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);

    expect($app->make(OrderProviderInterface::class))->toBe($other)
        ->and($app->make(SCommerceAdapter::class))->toBeInstanceOf(SCommerceAdapter::class);
});

it('does not load the adapter or touch boot without sCommerce', function () {
    $app = afinaBoot();
    $app->instance('events', new Dispatcher($app));
    afinaSchedule($app);
    $provider = new aFinaServiceProvider($app);
    $provider->register();
    $provider->boot();

    expect($app->bound(SCommerceAdapter::class))->toBeFalse()
        ->and($app->bound(OrderProviderInterface::class))->toBeFalse()
        ->and($app['events']->hasListeners('evolution.sCommerceAfterOrderSave'))->toBeFalse()
        ->and(class_exists(SCommerceBootstrap::ORDER_MODEL, false))->toBeFalse()
        ->and(afinaScheduled($app, 'afina:scommerce:scan'))->toBe([])
        ->and(afinaScheduled($app, 'afina:jobs:drain'))->toHaveCount(1);
})->skip(fn () => afinaRealSCommerce(), 'needs the sCommerce stubs: the real sCommerce is on the autoload path');

it('keeps an order stored under live in live when its context without an environment now reads as test', function () {
    $ingest = $this->app->make(OrderIngest::class);
    $ingest->ingest(afinaOrderRow());
    // As an earlier version stored it: live, though the context names no environment.
    $damaged = ['meta' => json_encode(['integration' => ['actorId' => 4]])];

    $result = $ingest->ingest(afinaOrderRow($damaged + ['status' => 5]));

    expect($result?->record->event->event_type)->toBe('OrderUpdated')
        ->and(DB::table('afina_source_journal')->pluck('environment')->all())->toBe(['live', 'live'])
        ->and(DB::table('afina_source_state')->pluck('environment')->all())->toBe(['live'])
        ->and(afinaEventTypes())->toBe(['OrderCreated', 'OrderUpdated']);
});
