<?php

require_once __DIR__ . '/../Support/FakeModels.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * K44: the buyer's company ids in the order snapshot (IČO, DIČ, IČ DPH and their kin), read from the
 * `user_info` keys a site configures, normalised, kept from narrow consumers, and taken over by stored
 * orders without an event.
 */

/** OrderSnapshot::fingerprint() of afinaK44CompanyRow() as main computed it before K44 (K40 to K42 code). */
const AFINA_PRE_K44_COMPANY_FINGERPRINT = 'sha256:29732d0d546e0464054f48e9996156137e5a2d89ef423eb254150bd8eaec4775';

function afinaK44CompanyRow(array $user = [], array $override = []): array
{
    return array_replace([
        'id' => 21,
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'user_id' => 7,
        'user_info' => json_encode(array_replace(['id' => 7, 'first_name' => 'Peter', 'last_name' => 'Horvath', 'email' => 'billing@acme.example',
            'phone' => '', 'company' => ' ACME s.r.o. ', 'vat' => 'SK2020123456', 'vat_validated' => true,
            'address' => ['country' => 'Slovensko', 'city' => 'Kosice', 'street' => 'Hlavna 5', 'zip' => '04001']], $user)),
        'delivery_info' => json_encode(['method' => 'courier', 'cost' => 3.9]),
        'products' => json_encode([
            ['line_key' => '7:0', 'product_id' => 7, 'option_id' => 0, 'sku' => 'A-1', 'product_sku' => 'A-1', 'title' => 'Chair',
                'quantity' => 2, 'priceAsFloat' => 10.5, 'sumAsFloat' => 21.0, 'requires_shipping' => true, 'tracks_inventory' => true],
        ]),
        // No method: an order with one has no prior fingerprint since K45, and the fingerprint tests need them.
        'payment_info' => json_encode([]),
        'meta' => json_encode(['integration' => ['environment' => 'live', 'source' => 'storefront']]),
        'cost' => '30.00000',
        'currency' => 'eur',
        'payment_status' => 0,
        'status' => 1,
        'lang' => 'sk',
        'domain' => 'shop-sk',
        'created_at' => '2026-10-19 10:00:00',
        'updated_at' => '2026-10-19 10:00:00',
        'deleted_at' => null,
    ], $override);
}

function afinaK44OrderTables(): void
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

function afinaK44Register(array $settings = []): SCommerceAdapter
{
    $app = afinaBoot();
    $app['config']->set('cms.settings.aFina', $settings);
    afinaK44OrderTables();
    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    FakeOrder::setEventDispatcher(new Dispatcher($app));
    FakeOrderPayment::setEventDispatcher(new Dispatcher($app));
    $app->instance('events', new Dispatcher($app));
    $app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);

    return $app->make(SCommerceAdapter::class);
}

it('reads IČO, DIČ and IČ DPH under their default names and normalises them', function () {
    $customer = (new OrderMapper())->snapshot(afinaK44CompanyRow(['vat' => '', 'ico' => ' 36 123 456 ', 'dic' => "2020\u{00A0}123 456", 'ic_dph' => 'sk 2020 123 456']))->customer;

    expect([$customer->companyId, $customer->taxId, $customer->vatId])->toBe(['36123456', '2020123456', 'SK2020123456'])
        ->and($customer->type)->toBe(OrderCustomer::COMPANY)
        ->and($customer->toArray())->toMatchArray(['company_id' => '36123456', 'tax_id' => '2020123456', 'vat_id' => 'SK2020123456']);
});

it('keeps the core vat field first and lets the first non-empty name win', function () {
    $customer = (new OrderMapper())->snapshot(afinaK44CompanyRow(['vat' => 'cz12345678', 'vat_id' => 'DE999', 'company_id' => '', 'ico' => '12345678']))->customer;

    expect($customer->vatId)->toBe('CZ12345678')
        ->and($customer->companyId)->toBe('12345678')
        ->and($customer->taxId)->toBeNull();
});

it('reads the names a site configures and keeps the defaults of ids it leaves out', function () {
    $mapper = new OrderMapper(['company_id' => ['reg_no'], 'tax_id' => 'dic_sk', 'vat_id' => []]);
    $customer = $mapper->snapshot(afinaK44CompanyRow(['ico' => '11111111', 'reg_no' => '22 222 222', 'dic_sk' => '2020123456']))->customer;

    expect($customer->companyId)->toBe('22222222')
        ->and($customer->taxId)->toBe('2020123456')
        ->and($customer->vatId)->toBe('SK2020123456');
});

it('takes the configured names from the aFina settings for ingest and reads alike', function () {
    $adapter = afinaK44Register(['commerce' => ['customer_fields' => ['company_id' => ['firma_ico']]]]);
    DB::table('s_orders')->insert(afinaK44CompanyRow(['firma_ico' => '36 123 456', 'ico' => '99999999']));

    $published = Container::getInstance()->make(OrderIngest::class)->ingest($adapter->row('21'))->record->event->payload;

    expect(Container::getInstance()->make(OrderMapper::class))->toBe(Container::getInstance()->make(OrderMapper::class))
        ->and($adapter->get('21')->customer->companyId)->toBe('36123456')
        ->and($published['customer']['company_id'])->toBe('36123456');
});

it('makes a company of a buyer with only a company id, never of one with only a tax id', function () {
    $mapper = new OrderMapper();
    $byId = $mapper->snapshot(afinaK44CompanyRow(['company' => '', 'vat' => '', 'ico' => '36123456']))->customer;
    $byTax = $mapper->snapshot(afinaK44CompanyRow(['company' => '', 'vat' => '', 'dic' => '1020304050']))->customer;

    expect($byId->type)->toBe(OrderCustomer::COMPANY)
        ->and($byTax->type)->toBe(OrderCustomer::PERSON)
        ->and($byTax->taxId)->toBe('1020304050');
});

it('keeps old constructor calls valid and adds the new keys to the array', function () {
    $old = new OrderCustomer(OrderCustomer::PERSON, 'Eva', null, null, null, 'eva@example.com', null);

    expect([$old->companyId, $old->taxId])->toBe([null, null])
        ->and(array_keys($old->toArray()))->toBe(['type', 'name', 'company', 'company_id', 'tax_id', 'vat_id', 'vat_validated', 'email', 'phone'])
        ->and(OrderCustomer::identifier(" \u{202F} "))->toBeNull()
        ->and(OrderCustomer::vatIdentifier('12 34'))->toBe('1234')
        ->and(OrderCustomer::vatIdentifier('el 123'))->toBe('EL123');
});

it('publishes no OrderUpdated for an unchanged order stored before K44, and still publishes a new company id', function () {
    $adapter = afinaK44Register();
    DB::table('s_orders')->insert(afinaK44CompanyRow());
    $ingest = Container::getInstance()->make(OrderIngest::class);
    $ingest->ingest($adapter->row('21'));
    DB::table('afina_source_state')->where('local_id', '21')->update(['last_fingerprint' => AFINA_PRE_K44_COMPANY_FINGERPRINT]);
    $before = DB::table('afina_events')->count();

    // The order carries a shipping method (K51): it is published once after the upgrade, then silent.
    expect($ingest->ingest($adapter->row('21'))?->record->event->event_type)->toBe('OrderUpdated')
        ->and(DB::table('afina_source_state')->where('local_id', '21')->value('last_fingerprint'))->toBe((new OrderMapper())->snapshot(afinaK44CompanyRow())->fingerprint())
        ->and(DB::table('afina_events')->count())->toBe($before + 1)
        ->and($ingest->ingest($adapter->row('21')))->toBeNull();

    DB::table('s_orders')->where('id', 21)->update(['user_info' => afinaK44CompanyRow(['ico' => '36123456'])['user_info']]);

    expect($ingest->ingest($adapter->row('21'))?->record->event->event_type)->toBe('OrderUpdated');
});

it('keeps the company ids away from observe, analytics and narrow allowlist consumers', function () {
    $adapter = afinaK44Register();
    DB::table('s_orders')->insert(afinaK44CompanyRow(['ico' => '36123456', 'dic' => '2020123456']));
    $record = Container::getInstance()->make(OrderIngest::class)->ingest($adapter->row('21'))->record;
    $minimiser = new Minimiser([
        'stats' => ['mode' => Minimiser::ANALYTICS],
        'tax' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/customer/vat_id']],
    ]);

    foreach (['anyone', 'stats', 'tax'] as $consumer) {
        $payload = json_encode($minimiser->project($record, $consumer)->event->payload);

        expect(array_filter(['36123456', '"2020123456"', 'company_id', 'tax_id'], static fn (string $leak) => str_contains($payload, $leak)))->toBe([], $consumer);
    }

    expect($record->event->payload['customer'])->toMatchArray(['company_id' => '36123456', 'tax_id' => '2020123456']);
});

it('publishes the company ids an order already held when K44 was deployed', function () {
    $adapter = afinaK44Register();
    DB::table('s_orders')->insert(afinaK44CompanyRow(['ico' => '36123456', 'dic' => '2020123456']));
    $ingest = Container::getInstance()->make(OrderIngest::class);
    $ingest->ingest($adapter->row('21'));
    // What the version before K44 stored: the same content without the customer's K44 keys.
    $before = (new OrderMapper())->snapshot(afinaK44CompanyRow(['ico' => '36123456', 'dic' => '2020123456']))->toArray();
    unset($before['revision'], $before['updated_at'], $before['customer']['company_id'], $before['customer']['tax_id']);
    DB::table('afina_source_state')->where('local_id', '21')->update(['last_fingerprint' => Elcreator\aFina\Events\Jcs::hash($before)]);

    expect($ingest->ingest($adapter->row('21'))?->record->event->payload['customer'])
        ->toMatchArray(['company_id' => '36123456', 'tax_id' => '2020123456']);
});

it('leaves the whole customer out of the fingerprints from before K40 and K22, company ids or not', function () {
    // The raw user_info is in `contact` and was fingerprinted before; only the mapped customer gains the ids.
    $row = afinaK44CompanyRow(['reg_no' => '36123456']);
    $plain = (new OrderMapper())->snapshot($row);
    $ids = (new OrderMapper(['company_id' => ['reg_no']]))->snapshot($row);

    expect($ids->customer->companyId)->toBe('36123456')
        ->and($ids->priorFingerprints()[0])->toBe($plain->priorFingerprints()[0])
        ->and($ids->legacyFingerprint())->toBe($plain->legacyFingerprint());
});

it('publishes the payment method of an order stored before K44 even when nothing else changed', function () {
    $adapter = afinaK44Register();
    $row = afinaK44CompanyRow([], ['payment_info' => json_encode(['method' => 'cash'])]);
    DB::table('s_orders')->insert($row);
    $ingest = Container::getInstance()->make(OrderIngest::class);
    $ingest->ingest($adapter->row('21'));
    // The payment_info of the row never reached a fingerprint before K45, so the pinned one still stands for it.
    DB::table('afina_source_state')->where('local_id', '21')->update(['last_fingerprint' => AFINA_PRE_K44_COMPANY_FINGERPRINT]);

    expect($ingest->ingest($adapter->row('21'))?->record->event->payload['payment_method'])->toMatchArray(['code' => 'cash', 'kind' => 'cash']);
});

it('reports the sCommerce order source to the registry on boot', function () {
    afinaK44Register();

    expect(Container::getInstance()->make(OrderSources::class)->names())->toBe(['scommerce']);
});
