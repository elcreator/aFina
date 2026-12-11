<?php

require_once __DIR__ . '/../Support/FakeModels.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Elcreator\aFina\Commerce\ChangePage;
use Elcreator\aFina\Commerce\ChangeQuery;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderPage;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderQuery;
use Elcreator\aFina\Commerce\OrderQueryProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\OrderScanner;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Illuminate\Console\Application as Artisan;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The row OrderAdapterTest pins its fingerprints on (afinaOrderRow), unchanged. */
function afinaK40BaseRow(array $override = []): array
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

/** OrderAdapterTest's afinaTaxedOrderRow, unchanged. */
function afinaK40TaxedRow(): array
{
    $products = json_decode(afinaK40BaseRow()['products'], true);
    $products[0] += ['tax_rate' => 23.0, 'tax_code' => 'VAT23', 'tax_amount' => 3.9268, 'prices_include_tax' => true, 'unit_price_net' => 8.54];
    $products[1] += ['tax_rate' => 8.5, 'tax_code' => str_repeat('X', 33), 'tax_amount' => 'n/a', 'prices_include_tax' => 1];
    $products[2] += ['tax_rate' => 0, 'prices_include_tax' => 'yes'];

    return afinaK40BaseRow(['reference' => ' DEMO-1001 ', 'products' => json_encode($products), 'totals' => json_encode([
        'subtotal_net' => 24.39, 'subtotal_gross' => 30.999, 'shipping_net' => 4.07, 'shipping_gross' => 5.0, 'shipping_tax_rate' => 23,
        'discount_gross' => 1.0, 'tax_total' => 5.6, 'grand_total' => 30.0, 'retail_excise_total' => 0.5, 'prices_include_tax' => true,
    ])]);
}

/**
 * OrderSnapshot::fingerprint() of the base, taxed, person and company rows as main computed it before K40
 * (K22 to K37 code): what stores hold now.
 */
const AFINA_PRE_K40_FINGERPRINT = 'sha256:45b35cf7492fb700f72c3a3270f06e81685396f4f3218ef42971a3fbea0d2139';
const AFINA_PRE_K40_TAXED_FINGERPRINT = 'sha256:a1cb2352bcfe598361e029e1b5fe05326367d8e04fb880a5c0e949093f620d65';
const AFINA_PRE_K40_PERSON_FINGERPRINT = 'sha256:71666867138d408fb4a69c520e66de31e6d8636b908b89328a49f208f6051aa4';
const AFINA_PRE_K40_COMPANY_FINGERPRINT = 'sha256:95c5df7850248a349d4d8199e0b64c38840b6b089812d136e8e60bb92f75ae8c';

/** A sCommerce 1.4.2 checkout as `saveOrder()` stores it: registered person, Slovak storefront. */
function afinaK40PersonRow(array $override = []): array
{
    return afinaK40BaseRow(array_replace([
        'id' => 20,
        'user_id' => 7,
        'user_info' => json_encode(['id' => 7, 'first_name' => ' Jana ', 'middle_name' => '', 'last_name' => 'Novakova',
            'email' => 'Jana@Example.com', 'phone' => '+421900111222',
            'address' => ['country' => 'sk', 'state' => 'Bratislavsky kraj', 'city' => 'Bratislava', 'street' => 'Obchodna 12', 'zip' => '81106']]),
        'delivery_info' => json_encode(['method' => 'courier', 'cost' => 3.9]),
        // No method: an order with one has no prior fingerprint since K45, and the fingerprint tests need them.
        'payment_info' => json_encode(['token' => 'private-token']),
        'meta' => json_encode(['integration' => ['environment' => 'live', 'actorId' => 7, 'source' => 'storefront',
            'reference' => 'resolver-ref', 'testRecipients' => ['qa@example.com']], 'inventory' => ['due' => '2026-10-19 10:00:00']]),
        'lang' => 'sk',
        'domain' => 'shop-sk',
        'identifier' => 'pay-link-secret-0123456789',
    ], $override));
}

/** A company buyer whose checkout added `user.company` and `user.vat_validated` next to the core `user.vat`. */
function afinaK40CompanyRow(array $override = []): array
{
    return afinaK40PersonRow(array_replace([
        'id' => 21,
        'user_info' => json_encode(['id' => 7, 'first_name' => 'Peter', 'last_name' => 'Horvath', 'email' => 'billing@acme.example',
            'phone' => '', 'company' => ' ACME s.r.o. ', 'vat' => 'SK2020123456', 'vat_validated' => true,
            'address' => ['country' => 'Slovensko', 'city' => 'Kosice', 'street' => 'Hlavna 5', 'zip' => '04001']]),
    ], $override));
}

function afinaK40Tables(): void
{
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
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->string('lang', 10)->default('base');
        $t->string('domain', 50)->default('default');
        $t->string('identifier')->nullable();
        $t->string('reference')->nullable();
        $t->text('totals')->nullable();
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
}

function afinaK40Insert(array $row): void
{
    DB::table('s_orders')->insert($row);
}

/** @return list<string> */
function afinaK40Ids(OrderPage|ChangePage $page): array
{
    return array_map(static fn (OrderSnapshot $s) => $s->localId, $page->items);
}

beforeEach(function () {
    $this->app = afinaBoot();
    afinaK40Tables();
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
    Artisan::forgetBootstrappers();
});

it('maps a registered person with a billing address, language, domain and allowlisted meta', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaK40PersonRow());

    expect($snapshot->customer)->toEqual(new OrderCustomer(OrderCustomer::PERSON, 'Jana Novakova', null, null, null, 'jana@example.com', '+421900111222'))
        ->and($snapshot->billingAddress)->toEqual(new PostalAddress('Jana Novakova', null, 'Obchodna 12', null, 'Bratislava', '81106', 'Bratislavsky kraj', 'SK', 'sk'))
        ->and($snapshot->deliveryRequired)->toBeTrue()
        ->and($snapshot->paymentSchedule)->toBeNull()
        ->and($snapshot->meta)->toBe(['integration' => ['source' => 'storefront']])
        ->and($snapshot->lang)->toBe('sk')
        ->and($snapshot->domain)->toBe('shop-sk');

    $json = json_encode($snapshot->toArray());
    expect($json)->not->toContain('pay-link-secret')
        ->not->toContain('qa@example.com')
        ->not->toContain('resolver-ref')
        ->not->toContain('private-token')
        ->not->toContain('actorId')
        ->not->toContain('"due"')
        ->and($snapshot->toArray())->toMatchArray([
            'customer' => ['type' => 'person', 'name' => 'Jana Novakova', 'company' => null, 'company_id' => null, 'tax_id' => null, 'vat_id' => null,
                'vat_validated' => null, 'email' => 'jana@example.com', 'phone' => '+421900111222'],
            'billing_address' => ['name' => 'Jana Novakova', 'company' => null, 'line1' => 'Obchodna 12', 'line2' => null, 'city' => 'Bratislava',
                'postcode' => '81106', 'region' => 'Bratislavsky kraj', 'country' => 'SK', 'country_text' => 'sk'],
            'delivery_required' => true,
            'payment_schedule' => null,
            'meta' => ['integration' => ['source' => 'storefront']],
            'lang' => 'sk',
            'domain' => 'shop-sk',
        ]);
});

it('maps a company with a VAT id and keeps a free-text country only as text', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaK40CompanyRow());

    expect($snapshot->customer)->toEqual(new OrderCustomer(OrderCustomer::COMPANY, 'Peter Horvath', 'ACME s.r.o.', 'SK2020123456', true, 'billing@acme.example', null))
        ->and($snapshot->billingAddress)->toEqual(new PostalAddress('Peter Horvath', 'ACME s.r.o.', 'Hlavna 5', null, 'Kosice', '04001', null, null, 'Slovensko'));

    // The core `user.vat` alone makes a business buyer; a non-boolean flag is no evidence.
    $vatOnly = (new OrderMapper())->snapshot(afinaK40PersonRow(['user_info' => json_encode(['first_name' => 'Eva', 'vat' => 'CZ12345678', 'vat_validated' => 'yes'])]));

    expect($vatOnly->customer->type)->toBe(OrderCustomer::COMPANY)
        ->and($vatOnly->customer->company)->toBeNull()
        ->and($vatOnly->customer->vatValidated)->toBeNull()
        ->and($vatOnly->billingAddress)->toBeNull();
});

it('maps a guest with an email only and a services-only cart', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaK40BaseRow([
        'user_info' => json_encode(['email' => ' Guest@Example.com ']),
        'delivery_info' => json_encode(['method' => '', 'required' => false, 'cost' => 0]),
    ]));

    expect($snapshot->customerId)->toBeNull()
        ->and($snapshot->customer)->toEqual(new OrderCustomer(OrderCustomer::PERSON, null, null, null, null, 'guest@example.com', null))
        ->and($snapshot->billingAddress)->toBeNull()
        ->and($snapshot->deliveryRequired)->toBeFalse();
});

it('keeps the language of each order of a multilingual shop', function () {
    $mapper = new OrderMapper();
    $uk = $mapper->snapshot(afinaK40PersonRow(['lang' => 'uk', 'domain' => 'shop-ua']));
    $en = $mapper->snapshot(afinaK40PersonRow(['lang' => 'en', 'domain' => 'shop-ua']));

    expect([$uk->lang, $en->lang, $uk->domain])->toBe(['uk', 'en', 'shop-ua'])
        ->and($uk->fingerprint())->not->toBe($en->fingerprint())
        ->and($uk->priorFingerprints()[0])->toBe($en->priorFingerprints()[0]);
});

it('leaves every new field null when the order does not store it', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaK40BaseRow([
        'user_info' => json_encode([]),
        'delivery_info' => json_encode([]),
        'products' => json_encode([]),
        'meta' => json_encode(['integration' => ['environment' => 'live'], 'inventory' => ['due' => 'x']]),
    ]));

    expect([$snapshot->customer, $snapshot->billingAddress, $snapshot->deliveryRequired, $snapshot->paymentSchedule,
        $snapshot->meta, $snapshot->lang, $snapshot->domain])->toBe([null, null, null, null, null, null, null])
        ->and($snapshot->toArray())->toHaveKeys(OrderSnapshot::K40_KEYS);
});

it('derives delivery from the method or the lines when sCommerce stored no flag', function () {
    $required = static fn (array $delivery, array $products) => (new OrderMapper())->snapshot(afinaK40BaseRow([
        'delivery_info' => json_encode($delivery), 'products' => json_encode($products),
    ]))->deliveryRequired;
    $service = ['product_id' => 1, 'sku' => 'S', 'quantity' => 1, 'requires_shipping' => false];

    expect($required(['method' => 'pickup'], [$service]))->toBeTrue()
        ->and($required([], [$service]))->toBeFalse()
        ->and($required([], [$service, ['product_id' => 2, 'sku' => 'P', 'quantity' => 1]]))->toBeTrue()
        ->and($required(['required' => 0], []))->toBeFalse()
        ->and($required([], []))->toBeNull();
});

it('maps the stored payment schedule and method and nothing else of payment_info', function () {
    $snapshot = (new OrderMapper())->snapshot(afinaK40PersonRow(['payment_info' => json_encode([
        'method' => 'card', 'token' => 'private-token',
        'schedule' => [
            ['id' => '1', 'kind' => 'deposit', 'amount' => 9.0, 'due' => 'checkout', 'label' => 'Deposit'],
            ['kind' => 'broken'],
            ['id' => '2', 'kind' => 'final', 'amount' => 21.004, 'due' => 'on_status:6'],
        ],
    ])]));

    expect($snapshot->toArray()['payment_schedule'])->toBe([
        ['id' => '1', 'kind' => 'deposit', 'amount' => ['amount_minor' => 900, 'currency' => 'EUR'], 'due' => 'checkout', 'label' => 'Deposit'],
        ['id' => '2', 'kind' => 'final', 'amount' => ['amount_minor' => 2100, 'currency' => 'EUR'], 'due' => 'on_status:6', 'label' => null],
    ])->and($snapshot->toArray()['payment_method'])->toBe(['code' => 'card', 'kind' => 'card', 'provider' => null, 'label' => null])
        ->and(json_encode($snapshot->toArray()))->not->toContain('private-token');
});

it('maps the variant SKU and the stored unit prices net and gross of each line', function () {
    $products = json_decode(afinaK40BaseRow()['products'], true);
    $products[1] += ['unit_price_net' => 4.065, 'unit_price_gross' => 4.999, 'tax_amount' => 0.93];
    [$a, $b] = (new OrderMapper())->snapshot(afinaK40BaseRow(['products' => json_encode($products)]))->lines;

    expect($a->variantSku)->toBeNull()
        ->and($b->variantSku)->toBe('B-1-RED')
        ->and($b->unitPriceNet)->toEqual(new Money(407, 'EUR'))
        ->and($b->unitPriceGross)->toEqual(new Money(500, 'EUR'))
        ->and([$a->unitPriceNet, $a->unitPriceGross, $b->taxNet, $b->taxGross])->toBe([null, null, null, null])
        ->and($b->toArray())->toMatchArray(['variant_sku' => 'B-1-RED', 'unit_price_net' => ['amount_minor' => 407, 'currency' => 'EUR'],
            'tax_net' => null, 'tax_gross' => null]);
});

it('carries the new fields through get() and the published event', function () {
    afinaK40Insert(afinaK40CompanyRow(['payment_info' => json_encode(['schedule' => [['id' => '1', 'kind' => 'final', 'amount' => 30, 'due' => 'manual']]])]));
    $result = $this->app->make(OrderIngest::class)->ingest($this->adapter->row('21'));
    $snapshot = $this->adapter->get('21');
    $payload = $result->record->event->payload;

    expect($snapshot->revision)->toBe(1)
        ->and($snapshot->customer->vatId)->toBe('SK2020123456')
        ->and($snapshot->billingAddress->countryText)->toBe('Slovensko')
        ->and($snapshot->paymentSchedule[0]->amount)->toEqual(new Money(3000, 'EUR'))
        ->and([$snapshot->lang, $snapshot->domain, $snapshot->deliveryRequired])->toBe(['sk', 'shop-sk', true])
        ->and($payload['customer']['company'])->toBe('ACME s.r.o.')
        ->and($payload['billing_address']['city'])->toBe('Kosice')
        ->and($payload['meta'])->toBe(['integration' => ['source' => 'storefront']])
        ->and(json_encode($payload))->not->toContain('pay-link-secret');
});

it('keeps the pre-K40 fingerprint as the first prior fingerprint', function () {
    $mapper = new OrderMapper();

    expect($mapper->snapshot(afinaK40BaseRow())->olderFingerprints()[0])->toBe(AFINA_PRE_K40_FINGERPRINT)
        ->and($mapper->snapshot(afinaK40TaxedRow())->olderFingerprints()[0])->toBe(AFINA_PRE_K40_TAXED_FINGERPRINT)
        ->and($mapper->snapshot(afinaK40PersonRow())->olderFingerprints()[0])->toBe(AFINA_PRE_K40_PERSON_FINGERPRINT)
        ->and($mapper->snapshot(afinaK40CompanyRow())->olderFingerprints()[0])->toBe(AFINA_PRE_K40_COMPANY_FINGERPRINT)
        ->and($mapper->snapshot(afinaK40BaseRow())->fingerprint())->not->toBe(AFINA_PRE_K40_FINGERPRINT);
});

it('publishes no OrderUpdated for unchanged orders stored before K40, and still publishes real changes', function () {
    $ingest = $this->app->make(OrderIngest::class);
    $ingest->ingest(afinaK40BaseRow());
    $ingest->ingest(array_replace(afinaK40TaxedRow(), ['id' => 16]));
    $ingest->ingest(afinaK40TaxedRow());
    $ingest->ingest(afinaK40CompanyRow());
    // As a K22..K39 store left them.
    DB::table('afina_source_state')->where('local_id', '15')->update(['last_fingerprint' => AFINA_PRE_K40_TAXED_FINGERPRINT]);
    DB::table('afina_source_state')->where('local_id', '16')->update(['last_fingerprint' => AFINA_PRE_K40_TAXED_FINGERPRINT]);
    DB::table('afina_source_state')->where('local_id', '21')->update(['last_fingerprint' => AFINA_PRE_K40_COMPANY_FINGERPRINT]);
    $before = DB::table('afina_events')->count();
    $state = static fn (string $id) => DB::table('afina_source_state')->where('local_id', $id)->first();

    // These orders carry a shipping method (K51): the first ingest after the upgrade publishes once.
    expect($ingest->ingest(afinaK40CompanyRow())?->record->event->event_type)->toBe('OrderUpdated')
        ->and($state('21')->last_fingerprint)->toBe((new OrderMapper())->snapshot(afinaK40CompanyRow())->fingerprint())
        ->and($ingest->ingest(afinaK40TaxedRow())?->record->event->event_type)->toBe('OrderUpdated')
        ->and($state('15')->last_fingerprint)->toBe((new OrderMapper())->snapshot(afinaK40TaxedRow())->fingerprint())
        ->and((int) $state('15')->revision)->toBe(3)
        ->and(json_decode($state('15')->last_snapshot, true)['customer']['email'])->toBe('ann@example.com')
        ->and($ingest->ingest(afinaK40TaxedRow()))->toBeNull()
        ->and(DB::table('afina_events')->count())->toBe($before + 2);

    // A billing address the old fingerprint never saw is a change once the order has the new fingerprint.
    $moved = array_replace(afinaK40TaxedRow(), ['user_info' => json_encode(['name' => 'Ann Guest', 'email' => 'ann@example.com', 'phone' => '+421900',
        'address' => ['city' => 'Kosice', 'country' => 'SK']])]);

    expect($ingest->ingest($moved)?->record->event->event_type)->toBe('OrderUpdated')
        ->and($ingest->ingest(array_replace(afinaK40TaxedRow(), ['id' => 16, 'status' => 5]))?->record->event->payload['revision'])->toBe(2);
});

it('publishes nothing when the scan and a no-op save meet orders stored before K40', function () {
    $order = FakeOrder::query()->create(array_diff_key(array_replace(afinaK40PersonRow(), [
        'user_info' => json_decode(afinaK40PersonRow()['user_info'], true), 'delivery_info' => ['cost' => 3.9],
        'products' => json_decode(afinaK40PersonRow()['products'], true), 'payment_info' => [], 'meta' => json_decode(afinaK40PersonRow()['meta'], true),
    ]), ['id' => 1, 'created_at' => 1, 'updated_at' => 1, 'deleted_at' => 1]));
    $draft = (new OrderMapper())->snapshot($this->adapter->row((string) $order->id));
    $scanner = new OrderScanner($this->adapter, $this->app->make(OrderIngest::class));
    // The first scan only records its baseline.
    $scanner->scan();
    $events = DB::table('afina_events')->count();
    $stored = static fn () => DB::table('afina_source_state')->value('last_fingerprint');

    DB::table('afina_source_state')->update(['last_fingerprint' => $draft->olderFingerprints()[0]]);
    $order->touch();

    expect(DB::table('afina_events')->count())->toBe($events)
        ->and($stored())->toBe($draft->fingerprint());

    // A query-builder write: only the scan sees it.
    DB::table('afina_source_state')->update(['last_fingerprint' => $draft->olderFingerprints()[0]]);
    FakeOrder::query()->whereKey($order->id)->toBase()->update(['updated_at' => date('Y-m-d H:i:s', time() + 5)]);

    expect($scanner->scan())->toBe(0)
        ->and(DB::table('afina_events')->count())->toBe($events)
        ->and($stored())->toBe($draft->fingerprint());
});

it('lists orders by filters with a cursor and a limit, deleted and cancelled ones included', function () {
    afinaK40Insert(afinaK40BaseRow(['id' => 1, 'created_at' => '2026-10-01 08:00:00', 'status' => 1]));
    afinaK40Insert(afinaK40BaseRow(['id' => 2, 'created_at' => '2026-10-02 08:00:00', 'status' => 9, 'payment_status' => 9]));
    afinaK40Insert(afinaK40BaseRow(['id' => 3, 'created_at' => '2026-10-03 08:00:00', 'status' => 8, 'payment_status' => 3, 'deleted_at' => '2026-10-04 08:00:00']));
    afinaK40Insert(afinaK40BaseRow(['id' => 4, 'created_at' => '2026-10-04 08:00:00', 'meta' => json_encode(['integration' => ['environment' => 'test']])]));
    afinaK40Insert(afinaK40BaseRow(['id' => 5, 'created_at' => '2026-10-05 08:00:00', 'meta' => json_encode(['integration' => ['environment' => 'live']])]));
    afinaK40Insert(afinaK40BaseRow(['id' => 6, 'created_at' => '2026-10-06 08:00:00', 'meta' => json_encode(['integration' => ['environment' => 'sandbox']])]));
    $this->app->make(OrderIngest::class)->ingest($this->adapter->row('5'));

    $first = $this->adapter->list(new OrderQuery(limit: 4));
    $second = $this->adapter->list(new OrderQuery(cursor: $first->nextCursor, limit: 4));

    expect(afinaK40Ids($first))->toBe(['1', '2', '3', '4'])
        ->and($first->items[2]->deleted)->toBeTrue()
        ->and(afinaK40Ids($second))->toBe(['5', '6'])
        ->and($second->nextCursor)->toBeNull()
        ->and($second->items[0]->revision)->toBe(1)
        ->and($second->items[1]->revision)->toBe(0)
        ->and(afinaK40Ids($this->adapter->list(new OrderQuery(environment: 'test'))))->toBe(['4', '6'])
        ->and(afinaK40Ids($this->adapter->list(new OrderQuery(environment: 'live'))))->toBe(['1', '2', '3', '5'])
        ->and(afinaK40Ids($this->adapter->list(new OrderQuery(createdFrom: new DateTimeImmutable('2026-10-02 08:00:00'),
            createdBefore: new DateTimeImmutable('2026-10-04 08:00:00')))))->toBe(['2', '3'])
        ->and(afinaK40Ids($this->adapter->list(new OrderQuery(statuses: [8, 9]))))->toBe(['2', '3'])
        ->and(afinaK40Ids($this->adapter->list(new OrderQuery(paymentStatuses: [3]))))->toBe(['3'])
        ->and(afinaK40Ids($this->adapter->list(new OrderQuery(ids: ['6', '2', 'x']))))->toBe(['2', '6'])
        ->and(afinaK40Ids($this->adapter->list(new OrderQuery(ids: ['x']))))->toBe([]);
});

it('lists open orders: not paid in full, neither cancelled nor deleted', function () {
    afinaK40Insert(afinaK40BaseRow(['id' => 1, 'payment_status' => 0]));
    afinaK40Insert(afinaK40BaseRow(['id' => 2, 'payment_status' => 2]));
    afinaK40Insert(afinaK40BaseRow(['id' => 3, 'payment_status' => 3]));
    afinaK40Insert(afinaK40BaseRow(['id' => 4, 'payment_status' => 0, 'status' => 9]));
    afinaK40Insert(afinaK40BaseRow(['id' => 5, 'payment_status' => 0, 'deleted_at' => '2026-10-20 10:00:00']));
    afinaK40Insert(afinaK40BaseRow(['id' => 6, 'payment_status' => 6]));
    afinaK40Insert(afinaK40BaseRow(['id' => 7, 'payment_status' => 11, 'status' => 6]));

    $first = $this->adapter->openOrders(new OrderQuery(limit: 2));

    expect(afinaK40Ids($first))->toBe(['1', '2'])
        ->and(afinaK40Ids($this->adapter->openOrders(new OrderQuery(cursor: $first->nextCursor, limit: 2))))->toBe(['7'])
        ->and(afinaK40Ids($this->adapter->openOrders(new OrderQuery(paymentStatuses: [2, 3]))))->toBe(['2'])
        ->and(afinaK40Ids($this->adapter->list(new OrderQuery())))->toBe(['1', '2', '3', '4', '5', '6', '7']);
});

it('pages changes by (updated_at, id) without skips or repeats among equal times', function () {
    foreach ([1 => '10:00:00', 2 => '10:00:00', 3 => '10:00:00', 4 => '10:00:01', 5 => '09:00:00'] as $id => $time) {
        afinaK40Insert(afinaK40BaseRow(['id' => $id, 'updated_at' => '2026-10-19 ' . $time]));
    }

    $seen = [];
    $cursor = null;

    do {
        $page = $this->adapter->changes(new ChangeQuery($cursor, 2));
        $seen[] = afinaK40Ids($page);
        $cursor = $page->nextCursor;
    } while ($page->hasMore);

    $idle = $this->adapter->changes(new ChangeQuery($cursor, 2));
    DB::table('s_orders')->where('id', 2)->update(['status' => 6, 'updated_at' => '2026-10-19 11:00:00']);
    $after = $this->adapter->changes(new ChangeQuery($cursor, 2));

    expect($seen)->toBe([['5', '1'], ['2', '3'], ['4']])
        ->and($idle->items)->toBe([])
        ->and($idle->hasMore)->toBeFalse()
        ->and($idle->nextCursor)->toBe($cursor)
        ->and(afinaK40Ids($after))->toBe(['2'])
        ->and($after->items[0]->status)->toBe(6)
        ->and(afinaK40Ids($this->adapter->changes(new ChangeQuery($after->nextCursor))))->toBe([]);
});

it('filters changes by environment and treats every order as live without a meta column', function () {
    afinaK40Insert(afinaK40BaseRow(['id' => 1]));
    afinaK40Insert(afinaK40BaseRow(['id' => 2, 'meta' => json_encode(['integration' => ['environment' => 'test']])]));

    expect(afinaK40Ids($this->adapter->changes(new ChangeQuery(environment: 'test'))))->toBe(['2'])
        ->and(afinaK40Ids($this->adapter->changes(new ChangeQuery(environment: 'live'))))->toBe(['1']);

    Schema::table('s_orders', fn (Blueprint $t) => $t->dropColumn('meta'));
    $old = new SCommerceAdapter(FakeOrder::class, new OrderMapper(), $this->app->make(OrderIngest::class));

    expect(afinaK40Ids($old->list(new OrderQuery(environment: 'live'))))->toBe(['1', '2'])
        ->and(afinaK40Ids($old->list(new OrderQuery(environment: 'test'))))->toBe([]);
});

it('refuses invalid queries, pages and cursors', function () {
    $invalid = [
        fn () => new OrderQuery(limit: 0),
        fn () => new OrderQuery(limit: OrderQuery::MAX_LIMIT + 1),
        fn () => new OrderQuery(environment: 'sandbox'),
        fn () => new OrderQuery(createdFrom: new DateTimeImmutable('2026-10-02'), createdBefore: new DateTimeImmutable('2026-10-01')),
        fn () => new OrderQuery(statuses: ['1']),
        fn () => new OrderQuery(ids: [15]),
        fn () => new OrderQuery(ids: array_map('strval', range(1, OrderQuery::MAX_IDS + 1))),
        fn () => new OrderQuery(cursor: ''),
        fn () => new ChangeQuery(limit: 201),
        fn () => new ChangeQuery(cursor: str_repeat('a', 513)),
        fn () => new OrderPage([new stdClass()]),
        fn () => new OrderCustomer('robot'),
        fn () => new PostalAddress(country: 'Slovakia'),
        fn () => $this->adapter->list(new OrderQuery(cursor: 'not-a-cursor')),
        fn () => $this->adapter->changes(new ChangeQuery($this->adapter->list(new OrderQuery(limit: 1))->nextCursor ?? 'eyJrIjoibGlzdCIsImkiOjF9')),
    ];

    $accepted = [];

    foreach ($invalid as $i => $make) {
        try {
            $make();
            $accepted[] = $i;
        } catch (InvalidArgumentException) {
        }
    }

    expect($accepted)->toBe([]);

    expect(new OrderQuery(limit: OrderQuery::MAX_LIMIT))->toBeInstanceOf(OrderQuery::class)
        ->and(new ChangeQuery(limit: 1))->toBeInstanceOf(ChangeQuery::class);
});

it('keeps the new personal fields away from observe-only and narrow allowlist consumers', function () {
    afinaK40Insert(afinaK40CompanyRow());
    $record = $this->app->make(OrderIngest::class)->ingest($this->adapter->row('21'))->record;
    $minimiser = new Minimiser([
        'contact-only' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/contact/email', '/status']],
        'tax' => ['mode' => Minimiser::ALLOWLIST, 'allow' => ['/customer/vat_id', '/customer/vat_validated', '/billing_address/country_text'],
            'mask' => ['/customer/vat_id']],
    ]);

    $observe = $minimiser->project($record, 'anyone')->event->payload;
    $contact = $minimiser->project($record, 'contact-only');
    $tax = $minimiser->project($record, 'tax')->event->payload;
    $leaks = static fn (array $payload, array $values) => array_values(array_filter($values, static fn ($v) => str_contains(json_encode($payload), $v)));
    $personal = ['ACME', 'SK2020123456', 'Peter', 'Horvath', 'Kosice', 'Hlavna', '04001', 'Slovensko'];

    expect(array_keys($observe))->toBe(['id', 'status', 'occurred_at', 'environment'])
        ->and($leaks($observe, [...$personal, 'billing@acme.example']))->toBe([])
        ->and($contact->event->payload['contact'])->toBe(['email' => 'billing@acme.example'])
        ->and($leaks($contact->event->payload, $personal))->toBe([])
        ->and(array_column($contact->redactions, 'path'))->toContain('/customer/name', '/customer/vat_id', '/billing_address/line1')
        ->and($tax['customer'])->toBe(['vat_id' => '********3456', 'vat_validated' => true])
        ->and($tax['billing_address'])->toBe(['country_text' => 'Slovensko'])
        ->and($leaks($tax, ['ACME', 'billing@acme.example', 'Hlavna', 'Peter']))->toBe([]);
});

it('keeps third-party order providers that implement only get() working', function () {
    $legacy = new class implements OrderProviderInterface {
        public function get(string $localId): OrderSnapshot
        {
            // The constructor as it was before K40: the new arguments default to null.
            return new OrderSnapshot('erp', $localId, null, 3, 'live', null, null, [], [], 1, 0, '2026-10-19T10:00:00.000Z',
                '2026-10-19T10:00:00.000Z', 'EUR', new Money(100, 'EUR'),
                [new OrderLine('1:0', 1, 0, 'A', 'A', 'Chair', '1', new Money(100, 'EUR'), new Money(100, 'EUR'), true, true)], false);
        }
    };
    $this->app->instance(OrderProviderInterface::class, $legacy);
    $snapshot = $this->app->make(OrderProviderInterface::class)->get('9');

    expect($legacy)->not->toBeInstanceOf(OrderQueryProviderInterface::class)
        ->and($this->adapter)->toBeInstanceOf(OrderQueryProviderInterface::class)
        ->and($snapshot->withRevision(4)->revision)->toBe(4)
        ->and([$snapshot->customer, $snapshot->billingAddress, $snapshot->lang, $snapshot->lines[0]->variantSku])->toBe([null, null, null, null])
        ->and($snapshot->toArray())->toHaveKeys(OrderSnapshot::K40_KEYS)
        ->and($snapshot->toArray()['lines'][0])->toHaveKeys(OrderLine::K40_KEYS)
        ->and(fn () => $this->adapter->get('404'))->toThrow(NotFoundException::class);
});

it('binds OrderQueryProviderInterface to the adapter', function () {
    expect($this->app->bound(OrderQueryProviderInterface::class))->toBeTrue()
        ->and($this->app->make(OrderQueryProviderInterface::class))->toBe($this->adapter)
        ->and($this->app->make(OrderProviderInterface::class))->toBe($this->adapter);
});

it('keeps an order query source bound before the adapter registers', function () {
    Artisan::forgetBootstrappers();
    $app = afinaBoot();
    $app->instance('events', new Dispatcher($app));
    $app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    $other = new class implements OrderQueryProviderInterface {
        public function get(string $localId): OrderSnapshot
        {
            throw new NotFoundException($localId);
        }

        public function list(OrderQuery $query): OrderPage
        {
            return new OrderPage([], null);
        }

        public function changes(ChangeQuery $query): ChangePage
        {
            return new ChangePage([], 'erp', false);
        }

        public function openOrders(OrderQuery $query): OrderPage
        {
            return new OrderPage([], null);
        }
    };
    $app->instance(OrderQueryProviderInterface::class, $other);

    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);

    expect($app->make(OrderQueryProviderInterface::class))->toBe($other)
        ->and($app->make(OrderProviderInterface::class))->toBeInstanceOf(SCommerceAdapter::class);
});

it('publishes the payment method of an order stored before K40 even when nothing else changed', function () {
    $ingest = $this->app->make(OrderIngest::class);
    $row = afinaK40CompanyRow(['payment_info' => json_encode(['method' => 'bank_invoice', 'token' => 'private-token'])]);
    $ingest->ingest($row);
    DB::table('afina_source_state')->where('local_id', '21')->update(['last_fingerprint' => AFINA_PRE_K40_COMPANY_FINGERPRINT]);

    $event = $ingest->ingest($row)?->record->event;

    expect($event?->event_type)->toBe('OrderUpdated')
        ->and($event->payload['payment_method'])->toBe(['code' => 'bank_invoice', 'kind' => 'bank_transfer', 'provider' => null, 'label' => null])
        ->and(json_encode($event->payload))->not->toContain('private-token');
});
