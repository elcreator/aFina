<?php

require_once __DIR__ . '/../Support/FakeModels.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\Commerce\ElectronicReasons;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderQuery;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\ShippingMethod;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\SCommerce\ElectronicDelivery;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;

/** K86: an order with nothing to ship is delivered electronically, with a reason per line. */

/** What sCommerce stores for a cart without shipped lines. */
const AFINA_K86_NO_DELIVERY = ['method' => '', 'required' => false, 'cost' => 0];

/**
 * OrderSnapshot::fingerprint() before K86 by afinaK86Row() arguments, and the hash of what aZoho keeps of an order to tell
 * a changed one (`lines`, `shipping_method`, `delivery_required`).
 */
const AFINA_PRE_K86 = [
    'physical' => [['method' => 'courier', 'cost' => 3.9], ['requires_shipping' => true, 'tracks_inventory' => true],
        'sha256:a9449a1bce52a4725c6760a996cae5ee966e9e34bfbf021f951270f224bd1c65', '1f272b229e73b7810fdfe717642efc4319acfc03e97efadcba081618ca7e9e73'],
    'virtual' => [AFINA_K86_NO_DELIVERY, ['requires_shipping' => false, 'tracks_inventory' => false],
        'sha256:34012e04b640233858535d369d7ad5dc4f2a3d4b4a4a0e98dcc214f62922f216', 'fd72542a8207f82d70cf590a6d2966c6eeddbcd3fb2a68fa2c733874bdb21f71'],
    'virtual without delivery info' => [[], ['requires_shipping' => false, 'tracks_inventory' => false],
        'sha256:80faafb5b953b56f96b7d5f5aec0204845944b8b077f613be7db8ea7ade93811', 'fd72542a8207f82d70cf590a6d2966c6eeddbcd3fb2a68fa2c733874bdb21f71'],
    'line without flags' => [[], [],
        'sha256:a3c4416d14e926c1b815a5f267a133f3052aec9280a764eb7dbf180a7267558b', '24d8685fae6e9ac1c24877c83f1539e2c2543591ec3a697583d335b0bbe45f60'],
    "the shop's own method named electronic" => [['method' => 'electronic', 'cost' => 0], [],
        'sha256:220af98a5f02d7ff83c38554a33a910d7c79d3ea23292f39753b7c30df209adb', '9f76ec3f7ca85c05ad98ae4fcf69065411f9a8852b20378c5ef46910a02c0131'],
];

/**
 * The same for orders with a method of the shop's own named `electronic`, without aFina's mark: delivery info,
 * whether a shipped line follows the license, both hashes before K86 and `deliveryRequired`.
 */
const AFINA_PRE_K86_OWN = [
    'nothing shipped' => [['method' => 'electronic', 'cost' => 0], false,
        'sha256:692ff9d55431cb6e944463d6f599dbf64646638dabd9c36c0e46c8c86f041d7f', '8d2e66287c3e8b172129f6c48c0e272b93df20f447e13110e54d030146491caa', true],
    'with a title, nothing shipped' => [['method' => 'electronic', 'title' => 'E-mail', 'cost' => 0], false,
        'sha256:bf7f1b13f11f1c70ef23d7c19c1235c9e6c981a274bc94dc4a6b9d01452caa77', 'cacd8b8f8874ab8dd209f466f7a3cd15f5a07e3dbd954cba6fa5b628ebfb166f', true],
    'with a shipped line' => [['method' => 'electronic', 'cost' => 0], true,
        'sha256:def8cd2f0047b4ca56a0a0d1abf14a5cd97d55b2ad7d97eadb0f7457ab191919', '415171345b09ca83aa6d43b1a911e420276190e3eb6bdb9331f68c9785be0cbb', true],
    'with a shipped line, stored as not required' => [['method' => 'electronic', 'cost' => 0, 'required' => false], true,
        'sha256:a2831a4d34b96ff26a2e1e3b34f5cbecb3f91915870bca06c512fe04afbd2125', 'c75767779b156e782d49700811a2a3c5ee36ad31e57cda76f158e4a701b99131', false],
];

/** Products: 1 a book (simple), 2 an installation (Service), 3 a license and 4 a gift card (Virtual), 5 a plan (Service). */
function afinaK86Line(int $product, array $override = []): array
{
    $ships = $product === 1;

    return array_replace(['line_key' => $product . ':0', 'product_id' => $product, 'option_id' => 0, 'sku' => 'P-' . $product, 'product_sku' => 'P-' . $product,
        'title' => 'Product ' . $product, 'quantity' => 1, 'priceAsFloat' => 15.5, 'sumAsFloat' => 15.5,
        'requires_shipping' => $ships, 'tracks_inventory' => $ships], $override);
}

function afinaK86Row(array $delivery, array $line): array
{
    return ['id' => 86, 'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e86', 'user_id' => 9,
        'user_info' => json_encode(['id' => 9, 'first_name' => 'Jana', 'email' => 'jana@example.com', 'address' => ['country' => 'sk', 'city' => 'Nitra']]),
        'delivery_info' => json_encode($delivery),
        'products' => json_encode([array_replace(['line_key' => '3:0', 'product_id' => 3, 'option_id' => 0, 'sku' => 'LICENSE', 'product_sku' => 'LICENSE',
            'title' => 'License', 'quantity' => 1, 'priceAsFloat' => 15.0, 'sumAsFloat' => 15.0], $line)]),
        'totals' => null, 'payment_info' => json_encode(['method' => 'card']), 'meta' => null, 'cost' => '15.00', 'currency' => 'EUR',
        'payment_status' => 0, 'status' => 1, 'lang' => 'en', 'domain' => 'default',
        'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00', 'deleted_at' => null];
}

function afinaK86ConsumerHash(OrderSnapshot $snapshot): string
{
    $data = $snapshot->toArray();

    return hash('sha256', json_encode([$data['lines'], $data['shipping_method'], $snapshot->deliveryRequired]));
}

/** The site with the adapter; $settings go to `scommerce` of config/aFina.php. */
function afinaK86Boot(array $settings = []): Container
{
    $app = afinaBoot();
    $app->instance('config', new Repository(['app' => ['fallback_locale' => 'en'], 'cms' => ['settings' => ['aFina' => ['scommerce' => $settings]]]]));
    $loader = new ArrayLoader();
    $loader->addMessages('en', 'global', require afinaPath('lang/en/global.php'), 'aFina');
    $loader->addMessages('sk', 'global', ['delivery_electronic' => 'Elektronicky', 'delivery_reason_gift_card' => 'kód e-mailom'], 'aFina');
    $translator = new Translator($loader, 'en');
    $translator->setFallback('en');
    $app->instance('translator', $translator);

    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('uuid')->nullable();
        $t->unsignedBigInteger('user_id')->default(0);
        $t->text('user_info')->nullable();
        $t->text('delivery_info')->nullable();
        $t->text('payment_info')->nullable();
        $t->text('products')->nullable();
        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->string('lang')->nullable();
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->json('meta')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_order_payments', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->timestamps();
    });
    Schema::create('s_products', function (Blueprint $t) {
        $t->id();
        $t->string('sku');
        $t->smallInteger('mode')->default(0);
    });
    DB::table('s_products')->insert([['id' => 1, 'sku' => 'P-1', 'mode' => 0], ['id' => 2, 'sku' => 'P-2', 'mode' => 7], ['id' => 3, 'sku' => 'P-3', 'mode' => 6],
        ['id' => 4, 'sku' => 'P-4', 'mode' => 6], ['id' => 5, 'sku' => 'P-5', 'mode' => 7]]);

    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    FakeOrder::setEventDispatcher(new Dispatcher($app));
    FakeOrderPayment::setEventDispatcher(new Dispatcher($app));
    $app->instance('events', new Dispatcher($app));
    $app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);

    return $app;
}

/** As aVoucher and aFinaSubscriptions declare their lines. */
function afinaK86Declare(Container $app): void
{
    $reasons = $app->make(ElectronicReasons::class);
    $reasons->declare('aVoucher', static fn (OrderLine $line): ?string => $line->sku === 'P-4' ? ElectronicReason::GIFT_CARD : null);
    $reasons->declare('aFinaSubscriptions', static fn (OrderLine $line): ?string => $line->productId === 5 ? ElectronicReason::SUBSCRIPTION : null);
}

/** An unsaved order as sCommerce's checkout passes it to the last hook before the save. */
function afinaK86Checkout(Container $app, array $lines, ?array $delivery = AFINA_K86_NO_DELIVERY, array $attributes = []): FakeOrder
{
    $order = new FakeOrder($attributes + ['user_info' => ['email' => 'a@example.com', 'address' => ['country' => 'SK', 'street' => 'Hlavna 1', 'city' => 'Kosice', 'zip' => '04001']], 'products' => $lines, 'cost' => 15, 'currency' => 'EUR', 'lang' => 'en']
        + ($delivery === null ? [] : ['delivery_info' => $delivery]));
    $app['events']->dispatch('sCommerce.BeforeOrderCreate', [['order' => $order, 'data' => [], 'source' => 'storefront']]);

    return $order;
}

/** @return array<string, ?string> reason by line key */
function afinaK86Reasons(OrderSnapshot $snapshot): array
{
    return array_column(array_map(static fn (OrderLine $line) => [$line->lineKey, $line->electronicReason], $snapshot->lines), 1, 0);
}

afterEach(function () {
    Artisan::forgetBootstrappers();
});

it('stores the electronic delivery of an order with nothing to ship, with the reason on its line', function (?array $delivery) {
    $app = afinaK86Boot();
    $order = afinaK86Checkout($app, [afinaK86Line(3)], $delivery);

    expect($order->delivery_info)->toBe(['method' => 'electronic', 'title' => 'Electronically', 'required' => false, 'cost' => 0])
        ->and($order->products)->toBe([afinaK86Line(3) + ['electronic_reason' => 'digital']])
        ->and($order->exists)->toBeFalse();

    $order->save();
    $snapshot = $app->make(SCommerceAdapter::class)->get((string) $order->id);

    expect($snapshot->shippingMethod)->toEqual(new ShippingMethod('electronic', 'Electronically'))
        ->and($snapshot->deliveryRequired)->toBeFalse()
        ->and($snapshot->lines[0]->requiresShipping)->toBeFalse()
        ->and($snapshot->toArray()['shipping_method'])->toBe(['code' => 'electronic', 'name' => 'Electronically', 'tax_code' => null])
        ->and($snapshot->toArray()['lines'][0]['electronic_reason'])->toBe('digital')
        ->and($snapshot->toArray()['electronic_delivery'])->toBe(['method' => ['code' => 'electronic', 'name' => 'Electronically'],
            'country' => 'SK', 'lines' => [['line_key' => '3:0', 'reason' => 'digital']]])
        ->and(DB::table('afina_events')->pluck('event_type')->all())->toBe(['OrderCreated']);
})->with(['checkout' => [AFINA_K86_NO_DELIVERY], 'deliveries switched off' => [[]], 'quick order' => [null]]);

it('names the method in the language of the order', function () {
    $app = afinaK86Boot();

    expect(afinaK86Checkout($app, [afinaK86Line(3)], attributes: ['lang' => 'sk'])->delivery_info['title'])->toBe('Elektronicky')
        ->and(afinaK86Checkout($app, [afinaK86Line(3)], attributes: ['lang' => 'base'])->delivery_info['title'])->toBe('Electronically');
});

it('takes the reasons packages declare, several in one order', function () {
    $app = afinaK86Boot();
    afinaK86Declare($app);
    $order = afinaK86Checkout($app, [afinaK86Line(4), afinaK86Line(5), afinaK86Line(3)]);

    // The plan is a Service: the package's word is enough.
    expect(array_column($order->products, 'electronic_reason'))->toBe(['gift_card', 'subscription', 'digital'])
        ->and($order->delivery_info['method'])->toBe('electronic')
        ->and($app->make(ElectronicDelivery::class)->orderLabel($order))
            ->toBe('Electronically: gift card code by e-mail, access for the paid period, digital product or online service');
});

it('keeps the chosen method of an order that ships something, and marks its electronic lines', function () {
    $app = afinaK86Boot();
    afinaK86Declare($app);
    $courier = ['method' => 'courier', 'cost' => 5, 'courier' => ['city' => 'Nitra']];
    $order = afinaK86Checkout($app, [afinaK86Line(1), afinaK86Line(4)], $courier);
    $order->save();
    $snapshot = $app->make(SCommerceAdapter::class)->get((string) $order->id);

    expect($order->delivery_info)->toBe($courier)
        ->and($order->products[0])->not->toHaveKey('electronic_reason')
        ->and($order->products[1]['electronic_reason'])->toBe('gift_card')
        ->and($snapshot->shippingMethod->code)->toBe('courier')
        ->and($snapshot->deliveryRequired)->toBeTrue()
        ->and($snapshot->toArray()['electronic_delivery'])->toBe(['method' => null, 'country' => 'SK', 'lines' => [['line_key' => '4:0', 'reason' => 'gift_card']]]);
});

it('does not call an on-site service or a shipped line electronic', function () {
    $app = afinaK86Boot();
    $app->make(ElectronicReasons::class)->declare('demo', static fn (OrderLine $line): string => $line->requiresShipping ? ElectronicReason::DIGITAL : 'unknown');
    $service = afinaK86Checkout($app, [afinaK86Line(2)]);
    $quick = afinaK86Checkout($app, [afinaK86Line(1)], null);
    $service->save();

    expect($service->delivery_info)->toBe(AFINA_K86_NO_DELIVERY)
        ->and($service->products)->toBe([afinaK86Line(2)])
        ->and($app->make(SCommerceAdapter::class)->get((string) $service->id)->shippingMethod)->toBeNull()
        ->and($quick->delivery_info)->toBeNull()
        ->and($quick->products)->toBe([afinaK86Line(1)])
        // With a license the order is electronic; the service line still is not.
        ->and(array_key_exists('electronic_reason', afinaK86Checkout($app, [afinaK86Line(2), afinaK86Line(3)])->products[0]))->toBeFalse();
});

it('counts services as electronic when the shop says so, and nothing when switched off', function () {
    $app = afinaK86Boot(['electronic_services' => true]);

    expect(afinaK86Checkout($app, [afinaK86Line(2)])->delivery_info['method'])->toBe('electronic');

    $app = afinaK86Boot(['electronic_delivery' => 'off']);
    afinaK86Declare($app);
    $order = afinaK86Checkout($app, [afinaK86Line(4)]);
    $order->save();
    $snapshot = $app->make(SCommerceAdapter::class)->get((string) $order->id);

    expect($order->delivery_info)->toBe(AFINA_K86_NO_DELIVERY)
        ->and($order->products)->toBe([afinaK86Line(4)])
        ->and($snapshot->shippingMethod)->toBeNull()
        ->and($snapshot->toArray())->not->toHaveKey('electronic_delivery')
        ->and($app->make(ElectronicDelivery::class)->cartLabel([afinaK86Line(4)], 'EUR'))->toBe('');

    // A reason a package stored on its line is read as any stored value, but no method is worked out of it.
    $marked = $app->make(OrderMapper::class)->snapshot(afinaK86Row([], ['requires_shipping' => false, 'electronic_reason' => 'subscription']));
    expect($marked->shippingMethod)->toBeNull()
        ->and($marked->toArray()['electronic_delivery'])->toBe(['method' => null, 'country' => 'SK', 'lines' => [['line_key' => '3:0', 'reason' => 'subscription']]]);
});

it('places the order when a package or the marking fails', function () {
    $app = afinaK86Boot();
    $app->make(ElectronicReasons::class)->declare('broken', static fn () => throw new RuntimeException('No settings'));
    afinaK86Declare($app);

    expect(afinaK86Checkout($app, [afinaK86Line(4)])->products[0]['electronic_reason'])->toBe('gift_card');

    Schema::drop('s_products');
    expect(afinaK86Checkout($app, [afinaK86Line(3)])->delivery_info)->toBe(AFINA_K86_NO_DELIVERY);

    // No currency: the lines cannot be read.
    expect(afinaK86Checkout($app, [afinaK86Line(4)], attributes: ['currency' => '?'])->delivery_info)->toBe(AFINA_K86_NO_DELIVERY);
});

it('reads an older order as electronic without changing what consumers compare', function (array $delivery, array $line, string $fingerprint, string $consumerHash) {
    $app = afinaK86Boot();
    afinaK86Declare($app);
    $row = afinaK86Row($delivery, $line);
    $snapshot = $app->make(OrderMapper::class)->snapshot($row);
    $electronic = ($line['requires_shipping'] ?? true) === false;

    expect($snapshot->fingerprint())->toBe($fingerprint)
        ->and(afinaK86ConsumerHash($snapshot))->toBe($consumerHash)
        ->and($snapshot->priorFingerprints())->toBe((new OrderMapper())->snapshot($row)->priorFingerprints())
        ->and($snapshot->deliveryRequired)->toBe(!$electronic)
        ->and($snapshot->electronicCountry())->toBe($electronic ? 'SK' : null)
        ->and($snapshot->toArray()['electronic_delivery'] ?? null)->toBe($electronic
            ? ['method' => ['code' => 'electronic', 'name' => 'Electronically'], 'country' => 'SK', 'lines' => [['line_key' => '3:0', 'reason' => 'digital']]] : null)
        ->and($snapshot->shippingMethod?->derived)->toBe(match (true) {
            $electronic => true,
            ($delivery['method'] ?? '') !== '' => false,
            default => null,
        });
})->with(AFINA_PRE_K86);

it("keeps the shop's own method named electronic as stored", function (array $delivery, bool $ships, string $fingerprint, string $consumerHash, bool $required) {
    $row = afinaK86Row($delivery, ['requires_shipping' => false, 'tracks_inventory' => false]);
    $row['products'] = json_encode([...json_decode($row['products'], true), ...($ships ? [afinaK86Line(1)] : [])]);
    $snapshot = afinaK86Boot()->make(OrderMapper::class)->snapshot($row);

    // The license is Virtual, so its line has a derived reason: no mark of aFina's on the order.
    expect($snapshot->lines[0]->reasonDerived)->toBeTrue()
        ->and($snapshot->fingerprint())->toBe($fingerprint)
        ->and(afinaK86ConsumerHash($snapshot))->toBe($consumerHash)
        ->and($snapshot->deliveryRequired)->toBe($required)
        ->and($snapshot->shipping)->toBe($delivery)
        ->and($snapshot->shippingMethod)->toEqual(new ShippingMethod('electronic', $delivery['title'] ?? null));
})->with(AFINA_PRE_K86_OWN);

it('publishes nothing for an unchanged older order, also when settings or the catalogue change later', function () {
    $app = afinaK86Boot();
    $row = afinaK86Row(AFINA_K86_NO_DELIVERY, ['requires_shipping' => false, 'tracks_inventory' => false]);
    // As the release before K86 sent it.
    (new OrderIngest($app->make(EventPublisher::class), new OrderMapper()))->ingest($row);

    expect($app->make(OrderIngest::class)->ingest($row))->toBeNull();

    DB::table('s_products')->where('id', 3)->update(['mode' => 0]);
    expect($app->make(OrderIngest::class)->ingest($row))->toBeNull()
        ->and($app->make(OrderIngest::class)->revision('live', '86'))->toBe(1)
        ->and(DB::table('afina_events')->count())->toBe(1);
});

it('reads a page of older orders with one look at the catalogue and does not write to them', function () {
    $app = afinaK86Boot();
    foreach ([3, 2, 4, 1] as $product) {
        FakeOrder::withoutEvents(static fn () => FakeOrder::query()->create(['products' => [afinaK86Line($product)], 'delivery_info' => [], 'user_info' => [], 'currency' => 'EUR']));
    }
    $stored = DB::table('s_orders')->get()->toArray();
    DB::connection()->enableQueryLog();
    $orders = $app->make(SCommerceAdapter::class)->list(new OrderQuery())->items;
    $reads = array_filter(DB::getQueryLog(), static fn (array $query) => str_contains($query['query'], 's_products') && str_contains($query['query'], ' in ('));

    expect(array_map(static fn (OrderSnapshot $order) => $order->shippingMethod?->code, $orders))->toBe(['electronic', null, 'electronic', null])
        ->and($reads)->toHaveCount(1)
        ->and(DB::table('s_orders')->get()->toArray())->toEqual($stored);
});

it('follows a repeated or edited order', function () {
    $app = afinaK86Boot();
    $mapper = $app->make(OrderMapper::class);
    $marked = ['requires_shipping' => false, 'electronic_reason' => 'digital'];
    // sCommerce's repeat keeps the method and the lines, not `required` and the title.
    $repeated = $mapper->snapshot(afinaK86Row(['method' => 'electronic', 'electronic' => [], 'cost' => 0], $marked));
    $with = static function (array $delivery) use ($marked): array {
        $row = afinaK86Row($delivery, $marked);

        return ['products' => json_encode([...json_decode($row['products'], true), afinaK86Line(1)])] + $row;
    };

    expect($repeated->deliveryRequired)->toBeFalse()
        ->and($repeated->shipping['required'])->toBeFalse()
        ->and($repeated->shippingMethod)->toEqual(new ShippingMethod('electronic'));

    foreach ([['method' => 'electronic', 'electronic' => [], 'cost' => 0], ['method' => 'electronic', 'title' => 'Electronically', 'required' => false, 'cost' => 0]] as $delivery) {
        $snapshot = $mapper->snapshot($with($delivery));
        expect($snapshot->deliveryRequired)->toBeTrue()
            ->and($snapshot->shippingMethod)->toBeNull()
            // The flat fields say the same.
            ->and($snapshot->shipping)->toBe(['required' => true, 'cost' => 0])
            ->and($snapshot->toArray()['electronic_delivery'])->toBe(['method' => null, 'country' => 'SK', 'lines' => [['line_key' => '3:0', 'reason' => 'digital']]]);
    }

    // The electronic line was replaced: only `delivery_info` still holds the mark.
    $replaced = $mapper->snapshot(['products' => json_encode([afinaK86Line(1)])]
        + afinaK86Row(['method' => 'electronic', 'title' => 'Electronically', 'required' => false, 'cost' => 0], []));

    expect($replaced->deliveryRequired)->toBeTrue()
        ->and($replaced->shippingMethod)->toBeNull()
        ->and($replaced->shipping)->toBe(['required' => true, 'cost' => 0]);
});

it('lets a package mark the orders it creates itself', function () {
    $app = afinaK86Boot();
    $order = new FakeOrder(['user_info' => ['id' => 9], 'delivery_info' => [], 'currency' => 'EUR',
        'products' => [['product_id' => 0, 'line_key' => 'afsub:pro', 'sku' => 'PRO', 'title' => 'Pro', 'quantity' => 1, 'priceAsFloat' => 9.0, 'sumAsFloat' => 9.0,
            'requires_shipping' => false, 'electronic_reason' => ElectronicReason::SUBSCRIPTION]]]);
    $app->make(ElectronicDelivery::class)->applyTo($order);

    expect($order->delivery_info)->toBe(['method' => 'electronic', 'title' => 'Electronically', 'required' => false, 'cost' => 0])
        ->and(afinaK86Reasons($app->make(OrderMapper::class)->snapshot(['id' => 1, 'created_at' => '2026-12-01'] + $order->getAttributes())))->toBe(['afsub:pro' => 'subscription']);
});

it('gives templates a text for the cart and the order', function () {
    $app = afinaK86Boot();
    afinaK86Declare($app);
    $electronic = $app->make(ElectronicDelivery::class);
    $order = new FakeOrder(['products' => [afinaK86Line(4)], 'delivery_info' => [], 'currency' => 'EUR', 'lang' => 'sk']);

    expect($electronic->cartLabel([afinaK86Line(4), afinaK86Line(4, ['line_key' => '4:1'])], 'eur'))->toBe('Electronically: gift card code by e-mail')
        ->and($electronic->cartLabel([afinaK86Line(1), afinaK86Line(3)], 'EUR'))->toBe('Electronically: digital product or online service')
        ->and($electronic->cartLabel([afinaK86Line(1)], 'EUR'))->toBe('')
        ->and($electronic->cartLabel([], 'EUR'))->toBe('')
        ->and($electronic->cartLabel([afinaK86Line(4)], 'nope'))->toBe('')
        ->and($electronic->orderLabel($order))->toBe('Elektronicky: kód e-mailom')
        ->and($electronic->orderLabel($order->fill(['delivery_info' => ['method' => 'electronic', 'title' => 'E-mailom']])))->toBe('E-mailom: kód e-mailom')
        ->and($electronic->orderLabel($order->fill(['products' => [afinaK86Line(1)], 'delivery_info' => ['method' => 'courier']])))->toBe('');
});
