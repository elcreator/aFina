<?php

require_once __DIR__ . '/../Support/FakeModels.php';
require_once __DIR__ . '/../issuers.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressRequests;
use Elcreator\aFina\Addresses\AddressReviews;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\OrderAddressWriter;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\SCommerce\CheckoutAddressException;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;

const AFINA_CHECKOUT_ADDRESS = ['country' => 'SK', 'street' => 'Hlavna 1', 'city' => 'Kosice', 'zip' => '04001'];

/** The address rules of sCheckout::getValidationRules() in sCommerce 1.4.2 and 1.5; its AddressText fields are left out. */
const AFINA_SHOP_RULES = [
    'user.email' => 'required|email|max:255',
    'user.address.country' => 'sometimes|nullable|string|max:255',
    'user.address.state' => 'sometimes|nullable|string|max:255',
    'user.address.city' => 'sometimes|nullable|string|max:255',
    'user.address.street' => 'sometimes|nullable|string|max:255',
    'user.address.zip' => 'sometimes|nullable|string|max:10',
];

beforeEach(function () {
    $this->app = afinaBoot();
    $this->app->instance('config', new Repository(['app' => ['fallback_locale' => 'en'], 'cms' => ['settings' => ['aFina' => []]]]));
    $loader = new ArrayLoader();
    $loader->addMessages('en', 'global', $this->text = require afinaPath('lang/en/global.php'), 'aFina');
    $this->app->instance('translator', new Translator($loader, 'en'));

    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('user_id')->default(0);

        foreach (['user_info', 'delivery_info', 'payment_info', 'products', 'manager_notes'] as $column) {
            $t->text($column)->nullable();
        }

        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->json('meta')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_order_payments', fn (Blueprint $t) => $t->id());
    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    FakeOrder::setEventDispatcher(new Dispatcher($this->app));
    FakeOrderPayment::setEventDispatcher(new Dispatcher($this->app));
    $this->app->instance('events', new Dispatcher($this->app));
    $this->app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    SCommerceBootstrap::register($this->app, FakeOrder::class, FakeOrderPayment::class);

    // As sCheckout: the event gets the rules by reference, then Laravel validates the data of the whole form.
    $this->rules = function (array $data, string $context = 'default', array $rules = AFINA_SHOP_RULES): array {
        $this->app['events']->dispatch('sCommerce.CheckoutValidationRules', [['data' => $data, 'rules' => &$rules, 'context' => $context]]);

        return $rules;
    };
    $this->errors = fn (array $data, string $context = 'default', array $rules = AFINA_SHOP_RULES): array
        => (new Factory($this->app['translator'], $this->app))->make($data, ($this->rules)($data, $context, $rules))->errors()->messages();
    $this->form = fn (array $address): array => ['user' => ['email' => 'ann@example.com', 'address' => $address]];
    // prepareNewOrder() of both checkouts: the event with the unsaved order, then the insert.
    $this->place = function (array $user, string $source = 'storefront', array $attributes = []): FakeOrder {
        $order = new FakeOrder($attributes + ['user_info' => $user, 'products' => [], 'cost' => 15, 'currency' => 'EUR']);
        $this->app['events']->dispatch('sCommerce.BeforeOrderCreate', [['order' => $order, 'data' => [], 'source' => $source]]);
        $order->save();

        return $order;
    };
    $this->off = fn () => DB::table('afina_order_address_rule')->update(['enforced_at' => null, 'enforced_by' => null]);
});

afterEach(function () {
    Artisan::forgetBootstrappers();
    Carbon::setTestNow();
});

it('asks every order for the address of the payer, with a message at each field', function (array $address, array $fields) {
    $errors = ($this->errors)(($this->form)($address));
    $expected = [];

    foreach ($fields as $key => $field) {
        $expected["user.address.{$key}"] = [$this->text['checkout_address_' . $field]];
    }

    expect($errors)->toEqual($expected);
})->with([
    'complete' => [AFINA_CHECKOUT_ADDRESS, []],
    'no fields sent' => [[], ['country' => 'country', 'street' => 'street', 'city' => 'city']],
    'empty fields' => [['country' => '', 'street' => ' ', 'city' => null, 'zip' => ''], ['country' => 'country', 'street' => 'street', 'city' => 'city']],
    'no postal code' => [['zip' => ''] + AFINA_CHECKOUT_ADDRESS, ['zip' => 'postcode']],
    'a country without postal codes' => [['country' => 'AE', 'zip' => ''] + AFINA_CHECKOUT_ADDRESS, []],
    'a country without postal codes, the field not sent' => [['country' => 'HK', 'street' => 'Main 1', 'city' => 'Hong Kong'], []],
    'the country number of the profile' => [['country' => '189'] + AFINA_CHECKOUT_ADDRESS, []],
    'the name of a country' => [['country' => 'Slovakia'] + AFINA_CHECKOUT_ADDRESS, []],
    'a name of two countries' => [['country' => 'Congo'] + AFINA_CHECKOUT_ADDRESS, ['country' => 'country']],
    'free text' => [['country' => 'abroad'] + AFINA_CHECKOUT_ADDRESS, ['country' => 'country']],
    'an array' => [['country' => ['SK']] + AFINA_CHECKOUT_ADDRESS, ['country' => 'country']],
]);

it('keeps the other rules of the fields', function () {
    $rules = ['user.address.city' => ['sometimes', 'nullable', 'in:Kosice'], 'user.address.zip' => 'nullable|digits:5'] + AFINA_SHOP_RULES;

    expect(($this->errors)(($this->form)(['city' => 'Praha', 'zip' => '04 01'] + AFINA_CHECKOUT_ADDRESS), rules: $rules))->toHaveKeys(['user.address.city', 'user.address.zip'])
        ->and(($this->errors)(($this->form)(['zip' => '12345678901'] + AFINA_CHECKOUT_ADDRESS)))->toHaveKey('user.address.zip')
        ->and(($this->rules)([])['user.email'])->toBe(AFINA_SHOP_RULES['user.email']);
});

it('checks a field that is sent alone against the country chosen before', function () {
    // setOrderData() validates only what was sent, by rules made for the whole form.
    $rule = ($this->rules)(($this->form)(['country' => 'SK', 'zip' => '']))['user.address.zip'];
    $errors = fn (array $data, mixed $rule) => (new Factory($this->app['translator'], $this->app))->make($data, ['user.address.zip' => $rule])->errors()->all();

    expect($errors(($this->form)(['zip' => '']), $rule))->toBe([$this->text['checkout_address_postcode']])
        ->and($errors(($this->form)(['zip' => '']), ($this->rules)(($this->form)(['country' => 'AE', 'zip' => '']))['user.address.zip']))->toBe([]);
});

it('sends a quick order without an address in the profile to the regular checkout', function () {
    // quickOrderOnce() has the profile under `user` and no address rules of its own; the buyer sees the first error.
    $quick = ['product' => 'nullable|integer', 'phone' => 'nullable|string|max:20'];
    $profile = fn (array $address) => ['productId' => 5, 'phone' => '+421900000000'] + ($this->form)($address);

    expect(array_merge(...array_values(($this->errors)($profile(['country' => '', 'state' => '', 'city' => '', 'street' => '', 'zip' => '']), 'quick', $quick)))[0])->toBe($this->text['checkout_address_quick'])
        ->and(($this->errors)($profile(['country' => '189', 'state' => ''] + AFINA_CHECKOUT_ADDRESS), 'quick', $quick))->toBe([]);
});

it('stores no order without an address that got past the rules', function (string $source, string $message) {
    expect(fn () => ($this->place)(['email' => 'ann@example.com', 'address' => ['zip' => ''] + AFINA_CHECKOUT_ADDRESS], $source))
        ->toThrow(CheckoutAddressException::class, $this->text[$message])
        // What sCommerce catches from this event.
        ->and(new CheckoutAddressException('x'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(FakeOrder::query()->count())->toBe(0)
        ->and(DB::table('afina_events')->count())->toBe(0);
})->with([['storefront', 'checkout_address_postcode'], ['storefront_quick', 'checkout_address_quick']]);

it('stores the country as its code', function (string $stored, string $code) {
    $order = ($this->place)(['email' => 'ann@example.com', 'address' => ['country' => $stored, 'state' => 'KE'] + AFINA_CHECKOUT_ADDRESS]);

    expect($order->user_info['address'])->toBe(['country' => $code, 'state' => 'KE'] + AFINA_CHECKOUT_ADDRESS)
        ->and($this->app->make(SCommerceAdapter::class)->get((string) $order->id)->billingAddress->country)->toBe($code);
})->with([['189', 'SK'], ['Slovakia', 'SK'], ['cz', 'CZ'], ['SK', 'SK']]);

it('changes nothing in the checkout while the rule is off', function () {
    ($this->off)();
    $order = ($this->place)(['email' => 'ann@example.com', 'address' => ['country' => 'Slovakia']]);

    expect(($this->rules)([]))->toBe(AFINA_SHOP_RULES)
        ->and($order->user_info['address'])->toBe(['country' => 'Slovakia'])
        ->and(DB::table('afina_order_addresses')->count())->toBe(0);
});

it('never refuses an order that another package places, and asks a person for its address', function () {
    // A subscription period, an import or the manager: paid or not, the order is there.
    $period = ($this->place)(['id' => 7], 'afina_subscriptions', ['payment_status' => 3]);
    $imported = FakeOrder::query()->create(['user_info' => ['email' => 'bob@example.com'], 'products' => [], 'cost' => 5, 'currency' => 'EUR']);

    expect(DB::table('afina_order_addresses')->where('state', 'open')->where('cause', 'order')->orderBy('local_id')->pluck('local_id')->all())
        ->toBe([(string) $period->id, (string) $imported->id]);

    $imported->delete();
    expect(DB::table('afina_order_addresses')->where('state', 'open')->pluck('local_id')->all())->toBe([(string) $period->id]);
});

it('writes the address an operator completes into the order', function () {
    Carbon::setTestNow('2027-01-20 10:00:00');
    DB::table('afina_order_address_rule')->update(['enforced_at' => Carbon::now()]);
    $order = FakeOrder::query()->create(['user_info' => ['email' => 'bob@example.com', 'address' => ['state' => 'KE', 'city' => 'Kosice']], 'products' => [], 'cost' => 5, 'currency' => 'EUR']);
    $writer = $this->app->make(OrderAddressWriter::class);
    $writer->write((string) $order->id, ['country' => 'SK', 'street' => 'Hlavna 1', 'postcode' => '04001'], 'manager:5');
    $order = FakeOrder::query()->find($order->id);

    expect($order->user_info)->toEqual(['email' => 'bob@example.com', 'address' => ['state' => 'KE', 'city' => 'Kosice', 'country' => 'SK', 'street' => 'Hlavna 1', 'zip' => '04001']])
        ->and($order->manager_notes)->toContain('completed by manager:5')->not->toContain('Hlavna')
        ->and(DB::table('afina_events')->orderBy('stream_seq')->pluck('event_type')->all())->toBe(['OrderCreated', 'OrderUpdated'])
        ->and(DB::table('afina_order_addresses')->value('state'))->toBe('done')
        ->and(fn () => $writer->write('999', ['city' => 'X'], 'manager:5'))->toThrow(NotFoundException::class);
});

it('records the operator who completed the address', function () {
    $order = FakeOrder::query()->create(['user_info' => ['email' => 'bob@example.com'], 'products' => [], 'cost' => 5, 'currency' => 'EUR']);
    $rule = new AddressRule();
    $adapter = $this->app->make(SCommerceAdapter::class);
    [$issuers] = afinaIssuers('fakturoid');
    $reviews = new AddressReviews($rule, new AddressRequests($rule), $issuers, static fn () => $adapter, fn () => $this->app->make(OrderAddressWriter::class), new OrderSources(), $this->app['translator']);
    $review = $reviews->open(1)[0];
    $reviews->resolveWithInputs($review->id, 'complete', 'manager:5', 'asked by phone', ['country' => 'Slovakia', 'street' => 'Hlavna 1', 'city' => 'Kosice', 'postcode' => '04001']);

    expect($review->title)->toBe("Order {$order->id} has no complete address of the buyer")
        ->and(DB::table('afina_order_addresses')->first())->toMatchObject(['state' => 'done', 'closed_by' => 'manager:5', 'reason' => 'asked by phone'])
        ->and($adapter->get((string) $order->id)->billingAddress->country)->toBe('SK');
});

it('reads the country of older orders without changing what consumers compare', function (?string $stored, ?string $country, ?string $before) {
    $row = ['id' => 7, 'currency' => 'EUR', 'cost' => '10', 'status' => 1, 'payment_status' => 0, 'created_at' => '2027-01-15 09:00:00',
        'user_info' => json_encode(['email' => 'a@example.com', 'address' => ['city' => 'Kosice', 'country' => $stored]])];
    $snapshot = (new OrderMapper())->snapshot($row);
    $old = $snapshot->toArray();
    $old['billing_address']['country'] = $before;
    unset($old['revision'], $old['updated_at']);

    expect($snapshot->billingAddress->country)->toBe($country)
        ->and($snapshot->toArray()['billing_address']['country_text'])->toBe($stored)
        ->and($snapshot->fingerprint())->toBe(Elcreator\aFina\Events\Jcs::hash($old));
})->with([['Slovakia', 'SK', null], ['189', 'SK', null], ['sk', 'SK', 'SK'], ['uk', 'GB', 'UK'], ['XX', 'XX', 'XX'], ['abroad', null, null], [null, null, null]]);
