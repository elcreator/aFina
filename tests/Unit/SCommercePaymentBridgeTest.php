<?php

require_once __DIR__ . '/../Support/FakeModels.php';
// The real sCommerce (autoloaded from the core under test) wins; the stubs only stand in when it is absent.
// Checked here, not in the stub file: PHP declares its classes before any code in it runs.
if (!afinaRealSCommerce()) {
    require_once __DIR__ . '/../Support/SCommerceStubs.php';
}
require_once __DIR__ . '/../finance.php';
require_once __DIR__ . '/../manager.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressRequests;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\OrderAddressWriter;
use Elcreator\aFina\Addresses\PaymentAddresses;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Contracts\NeedsPayerContact;
use Elcreator\aFina\Finance\Data\PayerContact;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Manager\OrderReceiptForm;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\SCommerce\OrderScanner;
use Elcreator\aFina\SCommerce\Payments\AFinaPaymentMethod;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\SCommerce\Payments\LedgerSubscriber;
use Elcreator\aFina\SCommerce\Payments\PaymentMethodCatalog;
use Elcreator\aFina\SCommerce\Payments\PaymentOperations;
use Elcreator\aFina\SCommerce\Payments\SCommerceLedger;
use Elcreator\aFina\SCommerce\Payments\ManualReceiptException;
use Elcreator\aFina\SCommerce\Payments\LedgerMethods;
use Elcreator\aFina\SCommerce\Payments\ManualReceipts;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\SCommerce\Payments\ManualMoney;
use Elcreator\aFina\SCommerce\Payments\ManualMoneyReviews;
use Elcreator\aFina\SCommerce\Payments\ShopPayments;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Interfaces\DelegatedPaymentOperationsInterface;
use Seiger\sCommerce\Interfaces\PaymentMethodInterface;
use Seiger\sCommerce\Models\sOrderPayment;
use Seiger\sCommerce\Models\sPaymentMethod;
use Seiger\sCommerce\Payment\BasePaymentMethod;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentMethodResolver;
use Seiger\sCommerce\Payment\PaymentOperationRequest;
use Seiger\sCommerce\Payment\PaymentOperationResult;

/** A second provider: PayPal-like, answers with a redirect. */
final class AfinaBridgePalProvider implements PaymentProviderInterface
{
    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'mockpal', name: 'MockPal', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['paypal']);
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        $id = 'pal_' . substr(hash('sha256', $request->idempotencyKey), 0, 12);

        return new PaymentResult(OutcomeStatus::PENDING, $id, 'https://pay.example.test/checkout/' . $id);
    }
}

/** A hosted-page provider like Stripe Checkout: needs return URLs on the site, SEPA only in euro. */
final class AfinaBridgeHostedProvider implements PaymentProviderInterface
{
    /** @var list<array<string, mixed>> */
    public static array $created = [];

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'hosted', name: 'Hosted', sdkVersion: '1.0', package: 'tests', version: '0.0.0',
            paymentMethods: ['card', 'sepa_debit'], methodCurrencies: ['sepa_debit' => ['EUR']]);
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        self::$created[] = $request->toArray();

        foreach (['success_url', 'cancel_url'] as $key) {
            if (!preg_match('~^https://shop\.example\.test/\S+$~i', (string) ($request->metadata[$key] ?? ''))) {
                return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'invalid_return_url');
            }
        }

        $id = 'cs_' . substr(hash('sha256', $request->idempotencyKey), 0, 12);

        return new PaymentResult(OutcomeStatus::PENDING, $id, 'https://pay.example.test/' . $id);
    }
}

/** Like Comgate: needs the payer's name and email or phone. */
final class AfinaBridgeContactProvider implements PaymentProviderInterface, NeedsPayerContact
{
    /** @var list<?PayerContact> */
    public static array $payers = [];

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'contact', name: 'Contact', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['card']);
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function payerContactFields(string $methodCode): array
    {
        return [PayerContact::NAME, PayerContact::EMAIL, PayerContact::PHONE];
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        self::$payers[] = $request->payer;

        if ($request->payer?->name === null || ($request->payer->email === null && $request->payer->phone === null)) {
            return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'payer_contact_missing');
        }

        return new PaymentResult(OutcomeStatus::PENDING, 'ct_' . substr(hash('sha256', $request->idempotencyKey), 0, 12), 'https://pay.example.test/ct');
    }
}

/** A payment method of the shop itself. */
final class AfinaShopOwnMethod extends BasePaymentMethod
{
    public function getName(): string
    {
        return 'cash';
    }

    public function getType(): string
    {
        return 'cash';
    }

    public function payButton(int|string|array $data): string
    {
        return '';
    }

    public function validatePayment(array $data): bool
    {
        return true;
    }

    public function processPayment(array $data): array|bool
    {
        return true;
    }

    public function defineSettings(): array
    {
        return [];
    }

    public function defineCredentials(): array
    {
        return [];
    }
}

final class AfinaBridgeLog extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
}

const AFINA_BRIDGE_ADDRESS = ['country' => 'SK', 'street' => 'Hlavna 1', 'city' => 'Kosice', 'zip' => '04001'];

function afinaBridgeTables(): void
{
    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('uuid')->nullable();
        $t->string('identifier')->default('');
        $t->unsignedBigInteger('user_id')->default(0);
        $t->text('user_info')->nullable();
        $t->text('delivery_info')->nullable();
        $t->text('payment_info')->nullable();
        $t->text('products')->nullable();
        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->json('meta')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_order_payments', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->unsignedInteger('sequence');
        $t->string('kind');
        $t->string('status');
        $t->decimal('amount', 12, 2);
        $t->char('currency', 3);
        $t->string('provider', 32);
        $t->string('provider_ref')->nullable();
        $t->text('metadata')->nullable();
        $t->timestamp('captured_at')->nullable();
        $t->timestamps(); // as in sCommerce's migration; the real sOrderPayment writes them
        $t->unique(['provider', 'provider_ref']);
    });
    Schema::create('s_payment_methods', function (Blueprint $t) {
        $t->id();
        $t->uuid('uuid')->nullable();
        $t->string('name');
        $t->string('class');
        $t->string('identifier')->default('');
        $t->boolean('active')->default(false);
        $t->unsignedInteger('position')->default(0);
        // JSON columns default to an empty array, as in sCommerce.
        $t->text('title')->nullable();
        $t->text('description')->nullable();
        $t->text('settings')->nullable();
        $t->text('credentials')->nullable();
        $t->string('mode')->default('');
        $t->timestamps();
    });
}

/** A saved order; `environment` writes the checkout context sCommerce stores in meta.integration. */
function afinaBridgeOrder(string $environment = 'live', int $actorId = 42, string $cost = '49.90', array $extra = []): FakeOrder
{
    $meta = $environment === 'none' ? null : ['integration' => ['environment' => $environment, 'actorId' => $actorId, 'source' => 'storefront']];

    return FakeOrder::query()->create(array_replace([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'identifier' => 'id' . bin2hex(random_bytes(12)),
        'user_id' => $actorId,
        'user_info' => ['name' => 'Ann Buyer', 'email' => 'ann@example.com', 'address' => AFINA_BRIDGE_ADDRESS],
        'delivery_info' => [],
        'payment_info' => [],
        'products' => [],
        'cost' => $cost,
        'currency' => 'EUR',
        'status' => 1,
        'payment_status' => 0,
        'meta' => $meta,
    ], $extra));
}

/** sCheckout::loadPaymentMethods() as in sCommerce 1.4.2: active rows by position, isActive() is not consulted. */
function afinaCheckoutMethods(): array
{
    $methods = [];

    foreach (sPaymentMethod::active()->orderBy('position')->get() as $row) {
        if (!isset($methods[$row->name . $row->identifier]) && class_exists($row->class)) {
            $instance = new $row->class($row->identifier);

            if ($instance instanceof PaymentMethodInterface) {
                $methods[$instance->getIdentifier()] = $instance;
            }
        }
    }

    return $methods;
}

/** sCheckout::getPayments() as in sCommerce 1.4.2. */
function afinaCheckoutList(): array
{
    $list = [];

    foreach (afinaCheckoutMethods() as $method) {
        $list[] = array_merge(['id' => $method->getId(), 'key' => $method->getIdentifier(), 'name' => $method->getName(),
            'title' => $method->getTitle(), 'description' => $method->getDescription()],
            array_diff_key($method->getSettings(), array_flip(['id', 'name', 'title', 'description'])));
    }

    return $list;
}

/** The processOrder() payment step: validatePayment(), then processPayment() with the saved order. */
function afinaCheckoutPay(string $key, FakeOrder $order, array $extra = []): array
{
    $method = afinaCheckoutMethods()[$key] ?? null;

    if ($method === null || !$method->validatePayment([])) {
        return ['success' => false, 'message' => 'The selected payment method is currently unavailable. Please try again later.', 'error_code' => 0];
    }

    return $method->processPayment(array_replace($order->fresh()->toArray(), $extra));
}

function afinaBridgeAdd(string $environment, string $method, array $options = [], string $provider = MockPaymentProvider::ID): array
{
    $connection = array_values(array_filter(Container::getInstance()->make(ConnectionRepository::class)->list($provider),
        static fn ($c) => $c->environment() === $environment))[0];

    return Container::getInstance()->make(PaymentMethodCatalog::class)->add($connection->publicId(), $method, $options);
}

function afinaBridgeLedger(int $orderId): array
{
    return DB::table('s_order_payments')->where('order_id', $orderId)->orderBy('sequence')->get()
        ->map(static fn ($r) => [$r->kind, $r->status, sprintf('%.2F', $r->amount), $r->provider, $r->provider_ref])->all();
}

function afinaBridgeWorker(): DeliveryWorker
{
    $app = Container::getInstance();

    return new DeliveryWorker($app->make(SubscriptionRegistry::class), new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50,
        minimiser: Minimiser::fromConfig((array) $app['config']->get('cms.settings.aFina.minimisation', [])));
}

/** A PaymentCaptured view as the ledger consumer receives it; the allocation follows `amount_minor`. */
function afinaBridgeCaptured(FakeOrder $order, array $payload = []): IntegrationEvent
{
    $amount = $payload['amount_minor'] ?? 4990;

    return new IntegrationEvent(IntegrationEvent::newId(), 'PaymentCaptured', 1, 'afina', 'payment', (string) \Illuminate\Support\Str::uuid(), null,
        '2026-12-06T09:59:00.000Z', '2026-12-06T10:00:00.000Z', AFINA_FINANCE_CORRELATION, null, array_replace([
            'payment_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99', 'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e98',
            'provider' => 'mock', 'provider_ref' => 'cap_x', 'amount_minor' => $amount, 'currency' => 'EUR', 'captured_at' => '2026-12-06T09:59:00.000Z',
            'ledger_kind' => 'final', 'method_code' => 'card', 'environment' => 'live',
            'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => (string) $order->getKey(), 'amount_minor' => $amount]],
        ], $payload));
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    afinaBridgeTables();
    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    FakeOrder::setEventDispatcher(new Dispatcher($this->app));
    FakeOrderPayment::setEventDispatcher(new Dispatcher($this->app));

    $this->app->instance('events', new Dispatcher($this->app));
    // The real resolver keeps its methods for the process.
    is_callable([PaymentMethodResolver::class, 'flush']) && PaymentMethodResolver::flush();
    // Missing keys come back as the key, so assertions use lang keys.
    $this->app->instance('translator', new Translator(new ArrayLoader(), 'en'));
    $this->log = new AfinaBridgeLog();
    $this->app->instance(LoggerInterface::class, $this->log);
    $this->app->singleton(PaymentAddresses::class, static fn ($app) => new PaymentAddresses($app->make(AddressRule::class), $app->make(AddressRequests::class), static fn () => null));
    $this->app->singleton(PaymentInitiator::class);
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaBridgePalProvider::manifestDefinition(), AfinaBridgePalProvider::class);
    $pal = $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange('mockpal', 'payment', 'live', 'pal_demo', 'active'));
    $this->app->make(ConnectionRepository::class)->replaceCredentials($pal->id(), 0, ['client_secret' => 'demo_fixture']);
    $this->app['config']->set('cms.settings.aFina.scommerce.site_url', 'https://shop.example.test/');

    $this->app->singleton(PaymentRefunder::class);

    SCommerceBootstrap::register($this->app, FakeOrder::class, FakeOrderPayment::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lists the aFina methods by position with style keys for the theme', function () {
    $card = afinaBridgeAdd('live', 'card', ['position' => 2, 'icon' => 'cards', 'title' => ['en' => 'Card']]);
    $pal = afinaBridgeAdd('live', 'paypal', ['position' => 1], 'mockpal');

    $list = afinaCheckoutList();

    expect(array_column($list, 'key'))->toBe([$pal['key'], $card['key']])
        ->and($list[1])->toMatchArray(['name' => 'afina', 'title' => 'Card', 'provider' => 'mock', 'method_code' => 'card', 'icon' => 'cards',
            'css_class' => 'afina-payment afina-payment--card', 'brand' => 'Mock payments (simulation, not a PSP sandbox)', 'available' => true])
        ->and($list[0])->toMatchArray(['title' => 'Paypal', 'provider' => 'mockpal', 'method_code' => 'paypal', 'icon' => 'paypal', 'brand' => 'MockPal'])
        ->and($card['key'])->toBe('afina' . CheckoutPayments::identifier(afinaFinanceConnectionFor('live')->publicId(), 'card'));
});

it('adds a method idempotently and keeps what the admin changed', function () {
    $first = afinaBridgeAdd('live', 'card');
    sPaymentMethod::query()->whereKey($first['id'])->update(['active' => false, 'position' => 7, 'title' => '{"en":"Pay by card"}']);

    $again = afinaBridgeAdd('live', 'card', ['active' => true, 'position' => 1]);
    $row = sPaymentMethod::query()->find($first['id']);

    expect($first['created'])->toBeTrue()
        ->and($again)->toMatchArray(['created' => false, 'id' => $first['id'], 'active' => false])
        ->and(sPaymentMethod::query()->count())->toBe(1)
        ->and([(bool) $row->active, (int) $row->position, $row->title])->toBe([false, 7, '{"en":"Pay by card"}']);
});

it('refuses methods the connection cannot back', function (string $environment, string $method, string $provider) {
    expect(fn () => afinaBridgeAdd($environment, $method, [], $provider))->toThrow(InvalidArgumentException::class);
})->with([
    'not offered by the provider' => ['live', 'paypal', MockPaymentProvider::ID],
    'not a method code' => ['live', 'Card-1', MockPaymentProvider::ID],
    'a test connection' => ['test', 'card', MockPaymentProvider::ID],
]);

it('keeps a row bound to a test connection unavailable', function () {
    $row = new sPaymentMethod(['name' => 'afina', 'class' => AFinaPaymentMethod::class, 'active' => true,
        'identifier' => CheckoutPayments::identifier(afinaFinanceConnectionFor('test')->publicId(), 'card')]);
    $row->save();

    $method = afinaCheckoutMethods()['afina' . $row->identifier];

    expect($method->isActive())->toBeFalse()
        ->and(collect($this->log->records)->pluck('context.reason')->all())->toBe(['connection_not_live']);
});

it('refuses a provider whose ledger key would not fit', function () {
    expect(fn () => SCommerceLedger::provider(str_repeat('p', 28), 'live'))->toThrow(InvalidArgumentException::class)
        ->and(SCommerceLedger::provider(str_repeat('p', 27), 'live'))->toBe(str_repeat('p', 27) . '-live');
});

it('hides a method the admin switched off, refuses payment with it, and pays again once it is back on', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder();
    sPaymentMethod::query()->whereKey($card['id'])->update(['active' => false]);

    $direct = (new AFinaPaymentMethod(substr($card['key'], strlen('afina'))))->processPayment($order->toArray());

    expect(array_column(afinaCheckoutList(), 'key'))->toBe([])
        ->and(afinaCheckoutPay($card['key'], $order)['success'])->toBeFalse()
        ->and($direct)->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::UNAVAILABLE])
        ->and(DB::table('afina_payments')->count())->toBe(0);

    sPaymentMethod::query()->whereKey($card['id'])->update(['active' => true]);

    expect(array_column(afinaCheckoutList(), 'key'))->toBe([$card['key']])
        ->and(afinaCheckoutPay($card['key'], $order)['success'])->toBeTrue()
        ->and(DB::table('afina_payments')->count())->toBe(1);
});

it('hides a method whose aFina connection is off or has no credentials, keeping the row', function () {
    $card = afinaBridgeAdd('live', 'card');
    $pal = afinaBridgeAdd('live', 'paypal', [], 'mockpal');
    $repo = $this->app->make(ConnectionRepository::class);
    $live = afinaFinanceConnectionFor('live');
    $repo->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', 'live', 'acct_demo', 'disabled', expectedRevision: $live->configRevision()));
    DB::table('afina_connections')->where('provider', 'mockpal')->update(['credentials' => null]);

    $list = afinaCheckoutList();
    $method = afinaCheckoutMethods()[$card['key']];

    expect(array_column($list, 'available', 'key'))->toBe([$card['key'] => false, $pal['key'] => false])
        ->and($method->isActive())->toBeFalse()
        ->and($method->validatePayment([]))->toBeFalse()
        ->and($method->processPayment(afinaBridgeOrder()->toArray()))->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::UNAVAILABLE])
        ->and(sPaymentMethod::query()->count())->toBe(2)
        ->and(collect($this->log->records)->pluck('context.reason')->unique()->sort()->values()->all())->toBe(['connection_disabled', 'connection_without_credentials']);
});

it('charges the server-side amount, never client fields, and opens one payment for a repeated request', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder();

    $first = afinaCheckoutPay($card['key'], $order, ['cost' => '0.01', 'amount' => 1, 'sum' => 1]);
    $payment = DB::table('afina_payments')->first();

    expect($first)->toMatchArray(['success' => true, 'afina_payment_id' => $payment->uuid])
        ->and([(int) $payment->amount_minor, $payment->currency, $payment->ledger_kind, $payment->method_code, $payment->environment])
        ->toBe([4990, 'EUR', 'final', 'card', 'live'])
        ->and(afinaBridgeLedger($order->id))->toBe([]);

    // The same method and amount again, derived or as an explicit server-side request: the same payment.
    $request = ['kind' => 'final', 'amount' => 49.9, 'currency' => 'EUR', 'orderIdentifier' => $order->identifier, 'scheduleItem' => '1', 'key' => 'installment/x'];
    $derived = afinaCheckoutPay($card['key'], $order);
    $again = afinaCheckoutPay($card['key'], $order, ['payment_request' => $request]);

    expect([$derived['afina_payment_id'], $again['afina_payment_id']])->toBe([$payment->uuid, $payment->uuid])
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and(afinaFinanceMock()->created)->toHaveCount(1)
        ->and(afinaFinanceMock()->created[0]['metadata'])->toBe(['order_ref' => $order->uuid,
            'success_url' => 'https://shop.example.test/?order=' . $order->identifier . '&payment=success',
            'cancel_url' => 'https://shop.example.test/?order=' . $order->identifier . '&payment=cancel']);
});

it('opens a new payment when the order total changes', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder();

    $first = afinaCheckoutPay($card['key'], $order);
    DB::table('s_orders')->where('id', $order->id)->update(['cost' => '59.90']);
    $second = afinaCheckoutPay($card['key'], $order);

    expect($second['afina_payment_id'])->not->toBe($first['afina_payment_id'])
        ->and(DB::table('afina_payments')->orderBy('id')->pluck('amount_minor')->map(fn ($a) => (int) $a)->all())->toBe([4990, 5990]);
});

it('lets the customer abandon one method and pay with another, and records a late capture of the first as overpaid', function () {
    $card = afinaBridgeAdd('live', 'card');
    $pal = afinaBridgeAdd('live', 'paypal', [], 'mockpal');
    $order = afinaBridgeOrder();
    $subscriber = $this->app->make(LedgerSubscriber::class);

    $a = afinaCheckoutPay($card['key'], $order);   // abandoned at the provider
    $b = afinaCheckoutPay($pal['key'], $order);
    $subscriber->handle(afinaBridgeCaptured($order, ['payment_id' => $b['afina_payment_id'], 'provider' => 'mockpal', 'provider_ref' => 'pal_cap', 'method_code' => 'paypal']));

    expect($b['success'])->toBeTrue()
        ->and($b['afina_payment_id'])->not->toBe($a['afina_payment_id'])
        ->and(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'mockpal-live', 'pal_cap']])
        ->and((int) $order->fresh()->payment_status)->toBe(3)
        ->and(afinaCheckoutPay($card['key'], $order))->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::NOTHING_DUE])
        ->and(afinaCheckoutMethods()[$card['key']]->payButton($order->identifier))->toBe('');

    // The abandoned attempt is captured after all: recorded (the money arrived), flagged as overpayment.
    $late = $subscriber->handle(afinaBridgeCaptured($order, ['payment_id' => $a['afina_payment_id'], 'provider_ref' => 'cap_late']));

    expect($late->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($late->receipt['ledger'][0])->toBe(['order' => (string) $order->id, 'created' => true, 'overpaid_minor' => 4990])
        ->and(afinaBridgeLedger($order->id))->toHaveCount(2)
        ->and((int) $order->fresh()->payment_status)->toBe(3)
        ->and(collect($this->log->records)->where('level', 'warning')->pluck('context.code')->all())->toBe([LedgerSubscriber::OVERPAID]);
});

it('refuses an unknown create and recovers the payment on the next attempt', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder();
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::UNKNOWN;

    $first = afinaCheckoutPay($card['key'], $order);

    expect($first)->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::FAILED])
        ->and(afinaBridgeLedger($order->id))->toBe([]);

    $mock->nextOutcome = OutcomeStatus::PENDING;
    $retry = afinaCheckoutPay($card['key'], $order);

    expect($retry['success'])->toBeTrue()
        ->and($retry['afina_payment_id'])->toBe(DB::table('afina_payments')->value('uuid'))
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and($mock->created)->toHaveCount(1)
        ->and($mock->recoveries)->toBe(1);
});

it('passes the order\'s contact only to a provider that asks for it, without storing or logging it', function () {
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaBridgeContactProvider::manifestDefinition(), AfinaBridgeContactProvider::class);
    $repo = $this->app->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange('contact', 'payment', 'live', 'ct_demo', 'active'));
    $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'demo_fixture']);
    AfinaBridgeContactProvider::$payers = [];
    $contact = afinaBridgeAdd('live', 'card', [], 'contact');
    $card = afinaBridgeAdd('live', 'card');

    $paid = afinaCheckoutPay($contact['key'], afinaBridgeOrder());
    $refused = afinaCheckoutPay($contact['key'], afinaBridgeOrder(extra: ['user_info' => ['email' => 'bob@example.com', 'address' => AFINA_BRIDGE_ADDRESS]]));
    afinaCheckoutPay($card['key'], afinaBridgeOrder(extra: ['user_info' => ['name' => 'Cy', 'email' => 'cy@example.com', 'address' => AFINA_BRIDGE_ADDRESS]]));
    $anonymous = afinaCheckoutPay($contact['key'], afinaBridgeOrder(extra: ['user_info' => ['address' => AFINA_BRIDGE_ADDRESS]]));

    // Order ingest keeps the order snapshot by design (privacy.md); every other row and every payment event must not.
    $rows = json_encode(DB::table('afina_events')->where('source', '<>', 'scommerce')->get()->all());

    foreach (DB::connection()->getSchemaBuilder()->getTables() as $table) {
        if (str_starts_with($table['name'], 'afina_') && !in_array($table['name'], ['afina_events', 'afina_source_journal', 'afina_source_state'], true)) {
            $rows .= json_encode(DB::table($table['name'])->get()->all());
        }
    }

    expect($paid['success'])->toBeTrue()
        ->and(DB::table('afina_events')->where('source', '<>', 'scommerce')->where('event_type', 'PaymentFailed')->count())->toBe(2)
        ->and(AfinaBridgeContactProvider::$payers)->toEqual([new PayerContact('ann@example.com', 'Ann Buyer'), new PayerContact('bob@example.com'), new PayerContact()])
        ->and($refused)->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::DECLINED])
        ->and($anonymous)->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::DECLINED])
        ->and(json_encode(afinaFinanceMock()->created))->not->toContain('cy@example.com')->not->toContain('Cy')
        ->and($rows . json_encode($this->log->records))->not->toContain('ann@example.com')->not->toContain('Ann Buyer')->not->toContain('bob@example.com');
});

it('refuses a payment request that does not belong to the order', function (array $request) {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder();
    $request = array_replace(['kind' => 'final', 'amount' => 49.9, 'currency' => 'EUR', 'orderIdentifier' => $order->identifier, 'scheduleItem' => '1'], $request);

    expect(afinaCheckoutPay($card['key'], $order, ['payment_request' => $request]))->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::REQUEST_INVALID])
        ->and(DB::table('afina_payments')->count())->toBe(0);
})->with([
    'another currency' => [['currency' => 'USD']],
    'a refund kind' => [['kind' => 'refund']],
    'no amount' => [['amount' => 0]],
]);

it('charges a deposit installment with its own intent', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder('live', 42, '100.00', ['payment_info' => ['schedule' => [
        ['id' => '1', 'kind' => 'deposit', 'amount' => 30, 'due' => 'checkout'], ['id' => '2', 'kind' => 'final', 'amount' => 70, 'due' => 'manual']]]]);

    $deposit = afinaCheckoutPay($card['key'], $order);
    $this->app->make(LedgerSubscriber::class)->handle(afinaBridgeCaptured($order,
        ['payment_id' => $deposit['afina_payment_id'], 'ledger_kind' => 'deposit', 'amount_minor' => 3000]));
    $second = afinaCheckoutPay($card['key'], $order);

    expect(DB::table('afina_payments')->orderBy('id')->get(['ledger_kind', 'amount_minor'])->map(fn ($r) => [$r->ledger_kind, (int) $r->amount_minor])->all())
        ->toBe([['deposit', 3000], ['final', 7000]])
        ->and($second['success'])->toBeTrue();
});

it('pays a test order only through the test connection of the same provider', function () {
    $card = afinaBridgeAdd('live', 'card');
    $pal = afinaBridgeAdd('live', 'paypal', [], 'mockpal');

    $test = afinaCheckoutPay($card['key'], $order = afinaBridgeOrder('test', 42));
    $payment = DB::table('afina_payments')->first();

    expect($test['success'])->toBeTrue()
        ->and([$payment->environment, $payment->connection_id])->toBe(['test', afinaFinanceConnectionFor('test')->id()]);

    // A guest never gets a test payment; a provider without a test connection refuses, never live.
    expect(afinaCheckoutPay($card['key'], afinaBridgeOrder('test', 0)))->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::TEST_REFUSED])
        ->and(afinaCheckoutPay($pal['key'], afinaBridgeOrder('test', 42)))->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::TEST_REFUSED])
        ->and(DB::table('afina_payments')->count())->toBe(1);
});

it('returns the provider redirect in the sCommerce response shape', function () {
    $pal = afinaBridgeAdd('live', 'paypal', [], 'mockpal');

    $result = afinaCheckoutPay($pal['key'], afinaBridgeOrder());

    expect(array_keys($result))->toBe(['success', 'afina_payment_id', 'redirectTo'])
        ->and($result['redirectTo'])->toStartWith('https://pay.example.test/checkout/pal_');
});

it('records a capture as one captured ledger row and marks the order paid', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder('test', 42);
    $paymentId = afinaCheckoutPay($card['key'], $order)['afina_payment_id'];

    afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $paymentId));
    afinaBridgeWorker()->run(100);

    expect(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'mock-test', 'cap_1']])
        ->and((int) $order->fresh()->payment_status)->toBe(3)
        ->and(DB::table('afina_deliveries')->where('consumer_id', LedgerSubscriber::ID)->value('status'))->toBe('succeeded');

    $metadata = json_decode(DB::table('s_order_payments')->where('provider_ref', 'cap_1')->value('metadata'), true);
    // The real sCommerce adds its own `_ledger` context; the stub does not.
    expect(array_values(array_diff(array_keys($metadata), ['_ledger'])))->toBe(['environment', 'afina_payment_id', 'afina_fact_id', 'method_code']);

    // A replayed notification gives no new fact; a redelivered event no second row.
    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $paymentId));
    $event = (new EventStore())->find(DB::table('afina_events')->where('event_type', 'PaymentCaptured')->value('event_id'));
    $outcome = $this->app->make(LedgerSubscriber::class)->handle($event->event);

    expect(DB::table('afina_events')->where('event_type', 'PaymentCaptured')->count())->toBe(1)
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(afinaBridgeLedger($order->id))->toHaveCount(1);
});

it('opens no payment for an order without an address, however it was made, and opens it once the address is there', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder(extra: ['user_info' => ['email' => 'ann@example.com', 'address' => ['country' => 'SK']]]);
    $refused = afinaCheckoutPay($card['key'], $order);

    expect($refused)->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::ADDRESS_REQUIRED, 'message' => 'aFina::global.scommerce_address_required'])
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(afinaFinanceMock()->created)->toBe([])
        ->and(DB::table('afina_order_addresses')->first())->toMatchObject(['local_id' => (string) $order->id, 'state' => 'open', 'missing' => 'street,city,postcode']);

    $this->app->make(OrderAddressWriter::class)->write((string) $order->id, ['street' => 'Hlavna 1', 'city' => 'Kosice', 'postcode' => '04001'], 'manager:5');

    expect(afinaCheckoutPay($card['key'], $order)['success'])->toBeTrue()
        ->and(DB::table('afina_order_addresses')->value('state'))->toBe('done');
});

it('opens payments as before while the address rule is off', function () {
    DB::table('afina_order_address_rule')->update(['enforced_at' => null, 'enforced_by' => null]);
    $card = afinaBridgeAdd('live', 'card');

    expect(afinaCheckoutPay($card['key'], afinaBridgeOrder(extra: ['user_info' => ['email' => 'ann@example.com']]))['success'])->toBeTrue();
});

it('goes on with a payment opened before the rule, and records the money of an order without an address', function () {
    DB::table('afina_order_address_rule')->update(['enforced_at' => null, 'enforced_by' => null]);
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder('test', extra: ['user_info' => ['email' => 'ann@example.com']]);
    $first = afinaCheckoutPay($card['key'], $order);
    (new AddressRule())->switchOn('manager:5');
    $again = afinaCheckoutPay($card['key'], $order);

    expect($first['success'])->toBeTrue()->and($again)->toBe($first);

    afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $first['afina_payment_id']));
    afinaBridgeWorker()->run(100);

    expect(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'mock-test', 'cap_1']])
        ->and((int) $order->fresh()->payment_status)->toBe(3);
});

it('keeps one ledger row for a gift card capture whose source wrote the row itself', function () {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $order = afinaBridgeOrder('test', 42);
    $reference = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51';

    // As aVoucher does: the card debit, its own ledger row and the capture in one transaction.
    DB::transaction(function () use ($order, $reference) {
        (new PaymentFlow())->record($order, new LedgerEntry('final', 'captured', 49.90, 'EUR', SCommerceLedger::provider('giftcard', 'test'), $reference, null,
            ['environment' => 'test', 'card' => '****WXYZ', 'issuer' => 'shop', 'source' => 'avoucher']));
        $this->app->make(InternalPayments::class)->capture(new InternalCapture('giftcard', $reference, new Money(4990, 'EUR'), 'test', 'final', 'scommerce', (string) $order->getKey()));
    });
    afinaBridgeWorker()->run(100);

    $delivery = DB::table('afina_deliveries')->where('consumer_id', LedgerSubscriber::ID)->first();

    expect(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'giftcard-test', $reference]])
        ->and($delivery->status)->toBe('succeeded')
        ->and(json_decode($delivery->remote_receipt, true))->toBe(['ledger' => [['order' => (string) $order->id, 'created' => false]]])
        ->and((int) $order->fresh()->payment_status)->toBe(3)
        ->and($this->log->records)->toBe([]);
});

it('writes the refund of an internal capture against its capture row, as for a gateway refund', function () {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('zoho');
    $order = afinaBridgeOrder('test', 42);
    $reference = 'external:' . str_repeat('a', 64);
    DB::transaction(fn () => $this->app->make(InternalPayments::class)->capture(new InternalCapture('zoho', $reference, new Money(4990, 'EUR'), 'test', 'final', 'scommerce', (string) $order->getKey())));
    afinaBridgeWorker()->run(100);

    $refund = DB::transaction(fn () => $this->app->make(InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund('zoho', $reference . ':out', $reference,
        new Money(4990, 'EUR'), 'external_money_reversed')));
    afinaBridgeWorker()->run(100);
    $metadata = json_decode(DB::table('s_order_payments')->where('kind', 'refund')->value('metadata'), true);

    expect(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'zoho-test', $reference], ['refund', 'refunded', '49.90', 'zoho-test', $reference . ':out']])
        ->and($metadata['_ledger']['parent_provider_ref'])->toBe($reference)
        ->and($metadata['afina_refund_id'])->toBe($refund->refundId)
        ->and(DB::table('afina_deliveries')->where('consumer_id', LedgerSubscriber::ID)->pluck('status')->all())->toBe(['succeeded', 'succeeded'])
        ->and((int) $order->fresh()->payment_status)->toBe(6);
});

it('records a capture of a payment opened elsewhere', function () {
    $order = afinaBridgeOrder();

    $outcome = $this->app->make(LedgerSubscriber::class)->handle(afinaBridgeCaptured($order));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'mock-live', 'cap_x']])
        ->and((int) $order->fresh()->payment_status)->toBe(3);
});

it('fails a capture permanently on another currency, environment or a ledger conflict', function (array $payload, string $code) {
    $order = afinaBridgeOrder();
    $subscriber = $this->app->make(LedgerSubscriber::class);
    $subscriber->handle(afinaBridgeCaptured($order, ['provider_ref' => 'cap_conflict']));

    $outcome = $subscriber->handle(afinaBridgeCaptured($order, $payload));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PERMANENT, $code])
        ->and($outcome->remedy)->toStartWith('aFina::global.scommerce_');
})->with([
    'currency' => [['currency' => 'USD'], 'currency_mismatch'],
    'environment' => [['environment' => 'test'], 'environment_mismatch'],
    'conflict' => [['provider_ref' => 'cap_conflict', 'amount_minor' => 100], 'ledger_conflict'],
]);

it('retries a capture whose order is not there yet and skips other sources', function () {
    $order = afinaBridgeOrder();
    $subscriber = $this->app->make(LedgerSubscriber::class);

    expect(fn () => $subscriber->handle(afinaBridgeCaptured($order, ['allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '999', 'amount_minor' => 4990]]])))
        ->toThrow(RetryableIntegrationException::class)
        ->and($subscriber->handle(afinaBridgeCaptured($order, ['allocations' => [['commerce_source' => 'other', 'order_local_id' => '1', 'amount_minor' => 1]]]))->receipt)
        ->toBe(['skipped' => 'no_scommerce_allocation']);
});

it('subscribes for every environment with an allowlist view without the execution context', function () {
    $registry = $this->app->make(SubscriptionRegistry::class);
    $policy = $this->app['config']->get('cms.settings.aFina.minimisation.recipients')[LedgerSubscriber::ID];

    expect($registry->environment(LedgerSubscriber::ID))->toBe(SubscriptionRegistry::ALL)
        ->and($policy['mode'])->toBe('allowlist')
        ->and(array_filter($policy['allow'], static fn ($p) => str_contains($p, 'context') || str_contains($p, 'account')))->toBe([]);
});

it('renders a pay button with the server-side amount and nothing when nothing is due', function () {
    $card = afinaBridgeAdd('live', 'card', ['css_class' => 'btn pay']);
    $order = afinaBridgeOrder(extra: ['payment_info' => ['method' => $card['key']]]);
    $method = afinaCheckoutMethods()[$card['key']];

    $html = $method->payButton($order->toArray() + ['cost' => '1.00']);

    expect($html)->toContain('name="order" value="' . $order->identifier . '"')
        ->and($html)->toContain('aFina::global.scommerce_pay')
        ->and($html)->toContain('class="btn pay"')
        ->and($method->payButton($order->identifier))->toBe($html);

    $this->app->make(LedgerSubscriber::class)->handle(afinaBridgeCaptured($order));

    expect($method->payButton($order->identifier))->toBe('');
});

it('renders no pay button the pay link would refuse: after sCommerce 1.4.2 only the one of the order\'s own method', function () {
    $card = afinaBridgeAdd('live', 'card');
    $pal = afinaBridgeAdd('live', 'paypal', [], 'mockpal');
    $own = afinaBridgeOrder(extra: ['payment_info' => ['method' => $card['key']]]);
    $cash = afinaBridgeOrder(extra: ['payment_info' => ['method' => 'cash']]);
    $none = afinaBridgeOrder();
    $shown = static fn (FakeOrder $order) => array_map(static fn (array $row) => afinaCheckoutMethods()[$row['key']]->payButton($order->identifier) !== '', [$card, $pal]);
    $any = !method_exists(FakeOrder::class, 'allowsPaymentCollection');

    expect([$shown($own), $shown($cash), $shown($none)])->toBe([[true, $any], [$any, $any], [$any, $any]])
        // The caller's array cannot choose another method than the stored one.
        ->and(afinaCheckoutMethods()[$pal['key']]->payButton(['payment_info' => ['method' => $pal['key']]] + $own->toArray()) !== '')->toBe($any)
        ->and(afinaCheckoutMethods()[$card['key']]->payButton((int) $own->id))->not->toBe('');
});

it('publishes one aFina event when a domain event and the observer report the same change', function () {
    $events = $this->app->make('events');
    $order = afinaBridgeOrder();
    $events->dispatch('sCommerce.OrderCreated', [['orderId' => $order->id]]);

    // A query-builder write the observers cannot see, reported by the domain event, then the scan.
    DB::table('s_orders')->where('id', $order->id)->update(['status' => 2]);
    $events->dispatch('sCommerce.OrderUpdated', [['orderId' => $order->id]]);
    $events->dispatch('sCommerce.OrderStatusChanged', [['orderId' => $order->id]]);
    $this->app->make(OrderScanner::class)->scan();

    expect(DB::table('afina_events')->whereIn('event_type', ['OrderCreated', 'OrderUpdated'])->orderBy('stream_seq')->pluck('event_type')->all())
        ->toBe(['OrderCreated', 'OrderUpdated']);
});

it('converts between sCommerce decimals and minor units by the currency exponent', function () {
    expect(SCommerceLedger::money(49.9, 'EUR')->amount_minor)->toBe(4990)
        ->and(SCommerceLedger::money(1500.0, 'JPY')->amount_minor)->toBe(1500)
        ->and(SCommerceLedger::amount(new Money(1500, 'JPY')))->toBe(1500.0)
        ->and(SCommerceLedger::amount(new Money(4990, 'EUR')))->toBe(49.9)
        ->and(SCommerceLedger::amount(new Money(12340, 'KWD')))->toBe(12.34)
        ->and(fn () => SCommerceLedger::amount(new Money(12345, 'KWD')))->toThrow(MoneyException::class)
        ->and(fn () => SCommerceLedger::money(10.5, 'JPY'))->toThrow(MoneyException::class);
});

it('loads no bridge class on a site without sCommerce', function () {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(afinaPath('tests/Support/no-scommerce.php')) . ' 2>&1', $out, $code);

    expect($code)->toBe(0)
        ->and(implode("\n", $out))->toBe('[]');
})->skip(fn () => afinaRealSCommerce(), 'needs the sCommerce stubs: the real sCommerce is on the autoload path');

/** Registers the hosted provider with an active live connection and adds its method; returns the method key. */
function afinaBridgeHosted(string $method = 'card'): string
{
    $app = Container::getInstance();
    $registry = $app->make(ProviderRegistry::class);

    if (!$registry->has('hosted')) {
        AfinaBridgeHostedProvider::$created = [];
        $registry->registerProvider(AfinaBridgeHostedProvider::manifestDefinition(), AfinaBridgeHostedProvider::class);
        $repo = $app->make(ConnectionRepository::class);
        $connection = $repo->upsert(new ConnectionChange('hosted', 'payment', 'live', 'hosted_demo', 'active'));
        $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'demo_fixture']);
    }

    return afinaBridgeAdd('live', $method, [], 'hosted')['key'];
}

it('sends a provider that needs them absolute return URLs on the site, from the configured pages', function () {
    $card = afinaBridgeHosted();
    $order = afinaBridgeOrder();
    $this->app['config']->set('cms.settings.aFina.scommerce.return_urls', ['success' => '/checkout/thanks?order={identifier}', 'cancel' => 'https://SHOP.example.test/pay/{identifier}']);

    $paid = afinaCheckoutPay($card, $order);

    expect($paid)->toMatchArray(['success' => true])
        ->and($paid['redirectTo'])->toStartWith('https://pay.example.test/cs_')
        ->and(AfinaBridgeHostedProvider::$created[0]['metadata'])->toBe(['order_ref' => $order->uuid,
            'success_url' => 'https://shop.example.test/checkout/thanks?order=' . $order->identifier,
            'cancel_url' => 'https://SHOP.example.test/pay/' . $order->identifier]);
});

it('ignores a return URL on another host and uses the default page', function (string $foreign) {
    $card = afinaBridgeHosted();
    $order = afinaBridgeOrder();
    $this->app['config']->set('cms.settings.aFina.scommerce.return_urls', ['success' => $foreign]);

    expect(afinaCheckoutPay($card, $order)['success'])->toBeTrue()
        ->and(AfinaBridgeHostedProvider::$created[0]['metadata']['success_url'])->toBe('https://shop.example.test/?order=' . $order->identifier . '&payment=success')
        ->and(collect($this->log->records)->pluck('context.return_url')->filter()->values()->all())->toBe(['success']);
})->with([
    'another host' => ['https://evil.example.com/thanks/{identifier}'],
    'protocol relative' => ['//evil.example.com/thanks'],
    'another scheme' => ['javascript:alert(1)'],
    'another port' => ['https://shop.example.test:8443/thanks'],
]);

it('records the provider reason when no site URL is known, and opens a new attempt that pays once it is set', function () {
    $card = afinaBridgeHosted();
    $order = afinaBridgeOrder();
    $this->app['config']->set('cms.settings.aFina.scommerce.site_url', '');

    $refused = afinaCheckoutPay($card, $order);
    $failed = DB::table('afina_payments')->first();

    expect($refused)->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::DECLINED])
        ->and(AfinaBridgeHostedProvider::$created[0]['metadata'])->toBe(['order_ref' => $order->uuid])
        ->and([$failed->status, $failed->failure_code, $failed->failure_fact_id])->toBe(['failed', 'invalid_return_url', null]);

    $this->app['config']->set('cms.settings.aFina.scommerce.site_url', 'https://shop.example.test');
    $paid = afinaCheckoutPay($card, $order);
    $again = afinaCheckoutPay($card, $order);
    $payments = DB::table('afina_payments')->orderBy('id')->get();

    expect($paid['success'])->toBeTrue()
        ->and($paid['afina_payment_id'])->not->toBe($failed->uuid)
        ->and($again['afina_payment_id'])->toBe($paid['afina_payment_id'])
        ->and($payments->pluck('status')->all())->toBe(['failed', 'pending'])
        ->and($payments[1]->create_operation_key)->toBe($failed->create_operation_key . ':attempt-2')
        ->and(AfinaBridgeHostedProvider::$created)->toHaveCount(2);
});

it('offers SEPA only for euro orders and refuses it for a CZK order before any payment is opened', function () {
    $sepa = afinaBridgeHosted('sepa_debit');
    $card = afinaBridgeHosted('card');
    $czk = afinaBridgeOrder('live', 42, '1250.00', ['currency' => 'CZK']);
    $method = afinaCheckoutMethods()[$sepa];

    expect($method->processPayment($czk->fresh()->toArray()))->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::CURRENCY_UNSUPPORTED])
        ->and($method->validatePayment(['currency' => 'CZK']))->toBeFalse()
        ->and($method->validatePayment(['currency' => 'eur']))->toBeTrue()
        ->and($method->payButton($czk->identifier))->toBe('')
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(AfinaBridgeHostedProvider::$created)->toBe([])
        ->and(collect($this->log->records)->pluck('context.reason')->filter()->all())->toBe([]);

    // Card takes any currency; SEPA pays a euro order.
    expect(afinaCheckoutPay($card, $czk)['success'])->toBeTrue()
        ->and(afinaCheckoutPay($sepa, afinaBridgeOrder())['success'])->toBeTrue()
        ->and(DB::table('afina_payments')->orderBy('id')->pluck('method_code')->all())->toBe(['card', 'sepa_debit']);
});

it('lists SEPA as unavailable while the storefront shows another currency', function () {
    $sepa = afinaBridgeHosted('sepa_debit');
    $currency = 'CZK';
    $this->app->instance(CheckoutPayments::class, new CheckoutPayments($this->app->make(\Elcreator\aFina\SCommerce\SCommerceAdapter::class),
        $this->app->make(ConnectionRepository::class), $this->app->make(ProviderRegistry::class), $this->app->make(PaymentInitiator::class), $this->log,
        currentCurrency: function () use (&$currency) {
            return $currency;
        }));

    $czk = array_column(afinaCheckoutList(), 'available', 'key');
    $currency = 'EUR';
    $eur = array_column(afinaCheckoutList(), 'available', 'key');

    expect($czk[$sepa])->toBeFalse()->and($eur[$sepa])->toBeTrue();
});

it('refuses AFINA_TOO_MANY_ATTEMPTS after five declined attempts of one order payment, before any provider call', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder();
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::REJECTED;
    $declined = array_map(static fn () => afinaCheckoutPay($card['key'], $order)['error_code'], range(1, 5));
    $refused = afinaCheckoutPay($card['key'], $order);

    expect($declined)->toBe(array_fill(0, 5, CheckoutPayments::DECLINED))
        ->and($refused)->toMatchArray(['success' => false, 'error_code' => 'AFINA_TOO_MANY_ATTEMPTS'])
        ->and($refused['message'])->toBe(__('aFina::global.scommerce_too_many_attempts'))
        ->and(DB::table('afina_payments')->count())->toBe(5)
        ->and($mock->created)->toHaveCount(5);
});

it('fires afina.PaymentAttemptRefused when a checkout payment is refused, never while methods are listed or rendered', function () {
    $seen = new ArrayObject();
    $this->app->make('events')->listen('afina.PaymentAttemptRefused', static function (array $payload) use ($seen): void {
        $seen[] = $payload;
    });
    $this->app->instance('request', \Illuminate\Http\Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.4']));
    $card = afinaBridgeAdd('live', 'card');
    $sepa = afinaBridgeHosted('sepa_debit');
    $order = afinaBridgeOrder();
    $czk = afinaBridgeOrder('live', 42, '1250.00', ['currency' => 'CZK']);

    sPaymentMethod::query()->whereKey($card['id'])->update(['active' => false]);
    $off = (new AFinaPaymentMethod(substr($card['key'], strlen('afina'))))->processPayment($order->toArray());
    sPaymentMethod::query()->whereKey($card['id'])->update(['active' => true]);
    $currency = afinaCheckoutMethods()[$sepa]->processPayment($czk->fresh()->toArray());
    afinaCheckoutList();
    afinaCheckoutMethods()[$sepa]->payButton($czk->identifier);
    $paid = afinaCheckoutPay($card['key'], $order);
    $this->app->make(LedgerSubscriber::class)->handle(afinaBridgeCaptured($order, ['payment_id' => $paid['afina_payment_id']]));
    $due = afinaCheckoutPay($card['key'], $order);

    expect([$off['error_code'], $currency['error_code'], $paid['success'], $due['error_code']])
        ->toBe([CheckoutPayments::UNAVAILABLE, CheckoutPayments::CURRENCY_UNSUPPORTED, true, CheckoutPayments::NOTHING_DUE])
        ->and(array_map(static fn (array $p) => array_diff_key($p, ['at' => true]), $seen->getArrayCopy()))->toBe([
            ['reason' => 'method_unavailable', 'order_local_id' => null, 'method_code' => null, 'ip' => '198.51.100.4'],
            ['reason' => 'method_unavailable', 'order_local_id' => (string) $czk->id, 'method_code' => 'sepa_debit', 'ip' => '198.51.100.4'],
            ['reason' => 'nothing_due', 'order_local_id' => (string) $order->id, 'method_code' => 'card', 'ip' => '198.51.100.4'],
        ])
        ->and($seen[0]['at'])->toBe('2026-12-06T10:00:00.000Z')
        ->and(json_encode($seen->getArrayCopy()))->not->toContain($order->identifier)->not->toContain('ann@example.com');
});

it('pays as before when a refusal listener throws', function () {
    $this->app->make('events')->listen('afina.PaymentAttemptRefused', static fn () => throw new RuntimeException('listener down'));
    $card = afinaBridgeAdd('live', 'card');
    sPaymentMethod::query()->whereKey($card['id'])->update(['active' => false]);

    expect((new AFinaPaymentMethod(substr($card['key'], strlen('afina'))))->processPayment(afinaBridgeOrder()->toArray()))
        ->toMatchArray(['success' => false, 'error_code' => CheckoutPayments::UNAVAILABLE]);
});

it('tells the theme where the latest payment of an order stands, found by the order identifier only', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder();
    $payments = $this->app->make(CheckoutPayments::class);
    $none = [$payments->orderPayment($order->identifier), $payments->orderPayment(''), $payments->orderPayment('id-unknown')];

    $paid = afinaCheckoutPay($card['key'], $order);
    $opened = $payments->orderPayment($order->identifier);
    afinaFinanceDeliver(afinaFinanceBody('evt_theme_1', 'payment.pending', $paid['afina_payment_id'], livemode: true), 'live');

    expect($none)->toBe([null, null, null])
        ->and($opened)->toBe(['payment_id' => $paid['afina_payment_id'], 'method' => 'card', 'kind' => 'final', 'status' => 'pending',
            'pending_stage' => 'awaiting_customer'])
        ->and($payments->orderPayment(' ' . $order->identifier . ' ')['pending_stage'])->toBe('processing')
        ->and($payments->orderPayment((string) $order->id))->toBeNull();
});

it('opens a new payment after the provider reported the first one failed', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder();
    $first = afinaCheckoutPay($card['key'], $order);
    $payment = afinaFinancePayment($first['afina_payment_id']);
    $body = json_encode(['id' => 'evt_fail_1', 'type' => 'payment.failed', 'livemode' => true, 'account' => 'acct_demo', 'data' => [
        'payment_id' => $payment->remote_payment_id, 'payment_ref' => $payment->uuid, 'failure_code' => 'insufficient_funds', 'occurred_at' => '2026-12-06T09:59:00.000Z']]);

    expect(afinaFinanceDeliver($body, 'live')->status)->toBe(200);

    $retry = afinaCheckoutPay($card['key'], $order);

    expect(afinaFinancePayment($first['afina_payment_id'])->status)->toBe('failed')
        ->and($retry['success'])->toBeTrue()
        ->and($retry['afina_payment_id'])->not->toBe($first['afina_payment_id'])
        ->and(afinaFinanceMock()->created)->toHaveCount(2)
        ->and(afinaBridgeLedger($order->id))->toBe([]);
});

/** A live order paid by card through aFina: opened at checkout, captured by a verified webhook, projected into the ledger. */
function afinaBridgePaid(string $cost = '49.90'): array
{
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder('live', 42, $cost);
    $paymentId = afinaCheckoutPay($card['key'], $order)['afina_payment_id'];
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_' . $order->id, 'payment.captured', $paymentId, ['capture_id' => 'cap_' . $order->id], true), 'live');
    afinaBridgeWorker()->run(100);

    return [$card['key'], $order, $paymentId];
}

/** The "Refund" button of the sCommerce order screen: OrderPaymentAction::delegate() with a fresh form nonce. */
function afinaBridgeRefund(string $key, FakeOrder $order, float $amount, string $nonce = 'n1', array $options = []): PaymentOperationResult
{
    $row = $options['row'] ?? FakeOrderPayment::query()->where('order_id', $order->id)->where('kind', '!=', 'refund')->orderBy('sequence')->first();

    return (new AFinaPaymentMethod(substr($key, strlen('afina'))))->runPaymentOperation(new PaymentOperationRequest('refund', $order->fresh(), $row, $amount,
        $options['currency'] ?? 'EUR', $options['reason'] ?? 'returned goods', "refund/{$order->id}/{$row->id}/{$nonce}", 42));
}

it('offers refunds on the order screen for a provider that declares them, never capture or cancel', function () {
    $card = afinaBridgeAdd('live', 'card');
    $pal = afinaBridgeAdd('live', 'paypal', [], 'mockpal');
    $method = afinaCheckoutMethods()[$card['key']];

    expect($method)->toBeInstanceOf(DelegatedPaymentOperationsInterface::class)
        ->and([$method->supportsPaymentOperation('refund'), $method->supportsPaymentOperation('capture'), $method->supportsPaymentOperation('cancel')])
        ->toBe([true, false, false])
        ->and(afinaCheckoutMethods()[$pal['key']]->supportsPaymentOperation('refund'))->toBeFalse();
});

it('refunds a card payment from the order screen once and writes one refund row to the ledger before succeeding', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [$key, $order] = afinaBridgePaid();

    $result = afinaBridgeRefund($key, $order, 49.90);
    $ledger = afinaBridgeLedger($order->id);

    expect($result->outcome)->toBe(PaymentOperationResult::SUCCEEDED)
        ->and($result->providerRef)->toStartWith('re_mock_')
        ->and($ledger)->toBe([['final', 'captured', '49.90', 'mock-live', 'cap_' . $order->id], ['refund', 'refunded', '49.90', 'mock-live', $result->providerRef]])
        ->and(json_decode(DB::table('s_order_payments')->where('kind', 'refund')->value('metadata'), true))
        ->toMatchArray(['environment' => 'live'])
        ->and(json_decode(DB::table('s_order_payments')->where('kind', 'refund')->value('metadata'), true)['_ledger']['parent_provider_ref'])->toBe('cap_' . $order->id)
        ->and((int) $order->fresh()->payment_status)->toBe(6)
        ->and(afinaFinanceMock()->refunds)->toHaveCount(1);

    // The PaymentRefunded delivery finds the row the bridge wrote; a resubmitted form changes nothing.
    afinaBridgeWorker()->run(100);
    $delivery = DB::table('afina_deliveries as d')->join('afina_events as e', 'e.event_id', '=', 'd.event_id')
        ->where('d.consumer_id', LedgerSubscriber::ID)->where('e.event_type', 'PaymentRefunded')->first(['d.status', 'd.remote_receipt']);
    $again = afinaBridgeRefund($key, $order, 49.90);

    expect($delivery->status)->toBe('succeeded')
        ->and(json_decode($delivery->remote_receipt, true))->toBe(['ledger' => [['order' => (string) $order->id, 'created' => false]]])
        ->and($again->outcome)->toBe(PaymentOperationResult::SUCCEEDED)
        ->and(afinaBridgeLedger($order->id))->toHaveCount(2)
        ->and(afinaFinanceMock()->refunds)->toHaveCount(1);
});

it('refunds part, then the rest, moving the order to partially refunded and then refunded', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [$key, $order] = afinaBridgePaid();

    $first = afinaBridgeRefund($key, $order, 10.00, 'n1');
    $partly = (int) $order->fresh()->payment_status;
    $second = afinaBridgeRefund($key, $order, 39.90, 'n2');
    $beyond = afinaBridgeRefund($key, $order, 0.01, 'n3');

    expect([$first->outcome, $partly, $second->outcome, (int) $order->fresh()->payment_status])
        ->toBe([PaymentOperationResult::SUCCEEDED, 7, PaymentOperationResult::SUCCEEDED, 6])
        ->and([$beyond->outcome, $beyond->message])->toBe([PaymentOperationResult::FAILED, 'aFina::global.refund_refused_exceeds_refundable'])
        ->and(array_column(afinaBridgeLedger($order->id), 2))->toBe(['49.90', '10.00', '39.90']);

    afinaBridgeWorker()->run(100);

    expect(afinaBridgeLedger($order->id))->toHaveCount(3)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe(2);
});

it('records a subscription period paid only by notification on the order created after it, and refunds that period alone', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    $card = afinaBridgeAdd('live', 'card');
    $live = afinaFinanceConnectionFor('live');
    $invoice = static fn (string $id, string $charge) => afinaFinanceDeliver(json_encode(['id' => 'evt_' . $id, 'type' => 'invoice.paid', 'livemode' => true,
        'account' => 'acct_demo', 'data' => ['payment_id' => 'pi_' . $id, 'capture_id' => $charge, 'amount_minor' => 1490, 'currency' => 'EUR',
            'method' => 'card', 'occurred_at' => '2026-12-06T09:59:00.000Z', 'invoice_id' => $id, 'subscription_id' => 'sub_1']]), 'live');

    // Two renewals arrive by notification; the subscriptions package then creates one order per period.
    $invoice('in_1', 'ch_1');
    $invoice('in_2', 'ch_2');
    $first = afinaBridgeOrder('live', 42, '14.90');
    $second = afinaBridgeOrder('live', 42, '14.90');
    $this->app->make(SubscriptionInvoices::class)->allocate($live->id(), 'in_1', 'scommerce', 'order', (string) $first->id);
    $this->app->make(SubscriptionInvoices::class)->allocate($live->id(), 'in_2', 'scommerce', 'order', (string) $second->id);
    afinaBridgeWorker()->run(100);

    $refund = afinaBridgeRefund($card['key'], $second, 14.90);

    expect(afinaBridgeLedger($first->id))->toBe([['final', 'captured', '14.90', 'mock-live', 'ch_1']])
        ->and($refund->outcome)->toBe(PaymentOperationResult::SUCCEEDED)
        ->and(afinaBridgeLedger($second->id))->toBe([['final', 'captured', '14.90', 'mock-live', 'ch_2'], ['refund', 'refunded', '14.90', 'mock-live', $refund->providerRef]])
        ->and((int) $first->fresh()->payment_status)->not->toBe(6)
        ->and((int) $second->fresh()->payment_status)->toBe(6)
        ->and(afinaFinanceMock()->refunds)->toHaveCount(1)
        ->and(afinaFinanceMock()->refunds[0])->toMatchArray(['remote_payment_id' => 'pi_in_2', 'capture_ref' => 'ch_2']);
});

it('keeps one refund, one event and one ledger row when the webhook comes before the provider answer', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [$key, $order, $paymentId] = afinaBridgePaid();
    afinaFinanceMock()->beforeRefundAnswer = function ($request, $applied) use ($paymentId, $order) {
        afinaFinanceDeliver(afinaFinanceBody('evt_rs_' . $order->id, 'refund.succeeded', $paymentId,
            ['refund_id' => $applied->providerRefundId, 'refund_ref' => $request->refundId, 'capture_id' => 'cap_' . $order->id, 'amount_minor' => 4990], true), 'live');
        afinaBridgeWorker()->run(100); // the ledger consumer is faster than the answer
    };

    $result = afinaBridgeRefund($key, $order, 49.90);
    afinaBridgeWorker()->run(100);

    expect($result->outcome)->toBe(PaymentOperationResult::SUCCEEDED)
        ->and(DB::table('afina_transactions')->where('type', 'refund')->count())->toBe(1)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe(1)
        ->and(DB::table('s_order_payments')->where('kind', 'refund')->count())->toBe(1)
        ->and((int) $order->fresh()->payment_status)->toBe(6);
});

it('tells the order screen when the provider answered with a refund recorded as another refund, and writes one ledger row', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [$key, $order, $paymentId] = afinaBridgePaid();
    // The refund made in the provider's dashboard is recorded from its webhook while the site refund adopts it.
    afinaFinanceMock()->beforeRefundAnswer = function ($request, $applied) use ($paymentId, $order) {
        afinaFinanceDeliver(afinaFinanceBody('evt_dash_' . $order->id, 'refund.succeeded', $paymentId,
            ['refund_id' => $applied->providerRefundId, 'capture_id' => 'cap_' . $order->id, 'amount_minor' => 4990], true), 'live');
    };

    $result = afinaBridgeRefund($key, $order, 49.90);
    afinaBridgeWorker()->run(100);

    expect([$result->outcome, $result->message])->toBe([PaymentOperationResult::PENDING, 'aFina::global.refund_recorded_elsewhere'])
        ->and(DB::table('afina_transactions')->where('type', 'refund')->count())->toBe(1)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe(1)
        ->and(DB::table('s_order_payments')->where('kind', 'refund')->count())->toBe(1);
});

it('answers pending while the outcome is unknown and refuses a second refund of the reserved money', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [$key, $order] = afinaBridgePaid();
    afinaFinanceMock()->nextRefund = OutcomeStatus::UNKNOWN;

    $unknown = afinaBridgeRefund($key, $order, 49.90, 'n1');
    afinaFinanceMock()->nextRefund = OutcomeStatus::CONFIRMED;
    $second = afinaBridgeRefund($key, $order, 49.90, 'n2');

    expect([$unknown->outcome, $unknown->message])->toBe([PaymentOperationResult::PENDING, 'aFina::global.refund_unknown'])
        ->and([$second->outcome, $second->message])->toBe([PaymentOperationResult::FAILED, 'aFina::global.refund_refused_exceeds_refundable'])
        ->and(afinaBridgeLedger($order->id))->toHaveCount(1)
        ->and(afinaFinanceMock()->refunds)->toHaveCount(1);

    // The background lookup finds the refund applied; the ledger consumer records it.
    $this->app->make(PaymentRefunder::class)->recover();
    afinaBridgeWorker()->run(100);

    expect(afinaBridgeLedger($order->id)[1][0])->toBe('refund')
        ->and((int) $order->fresh()->payment_status)->toBe(6)
        ->and(afinaFinanceMock()->refunds)->toHaveCount(1);
});

it('refuses as failed before any provider call', function (Closure $arrange, string $message) {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [$key, $order] = afinaBridgePaid();

    [$amount, $options] = $arrange($order) + [1 => []];
    $result = afinaBridgeRefund($key, $order, $amount, 'n1', $options);

    expect([$result->outcome, $result->message])->toBe([PaymentOperationResult::FAILED, $message])
        ->and(afinaFinanceMock()->refunds)->toBe([])
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and(DB::table('s_order_payments')->where('kind', 'refund')->count())->toBe(0);
})->with([
    'a row aFina did not write' => [function (FakeOrder $order) {
        DB::table('s_order_payments')->insert(['order_id' => $order->id, 'sequence' => 2, 'kind' => 'manual', 'status' => 'captured', 'amount' => '5.00',
            'currency' => 'EUR', 'provider' => 'manual', 'provider_ref' => 'cap_' . $order->id]);

        return [5.0, ['row' => FakeOrderPayment::query()->where('provider', 'manual')->first()]];
    }, 'aFina::global.refund_refused_not_afina'],
    'test and live differ' => [function (FakeOrder $order) {
        DB::table('s_orders')->where('id', $order->id)->update(['meta' => json_encode(['integration' => ['environment' => 'test', 'actorId' => 42]])]);

        return [10.0];
    }, 'aFina::global.refund_refused_environment_mismatch'],
    'another currency' => [fn () => [10.0, ['currency' => 'USD']], 'aFina::global.refund_refused_currency_mismatch'],
    'more than is left' => [fn () => [49.91], 'aFina::global.refund_refused_exceeds_refundable'],
    'no afina_refund permission' => [function () {
        AfinaTestCore::$permissions = ['afina_manage'];

        return [10.0];
    }, 'aFina::global.refund_refused_permission_denied'],
]);

it('refuses a gift card row: an internal source refunds through its own package', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    $card = afinaBridgeAdd('live', 'card');
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $order = afinaBridgeOrder();
    $reference = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e52';
    DB::transaction(fn () => $this->app->make(InternalPayments::class)->capture(new InternalCapture('giftcard', $reference, new Money(4990, 'EUR'), 'live', 'final', 'scommerce', (string) $order->getKey())));
    afinaBridgeWorker()->run(100);

    $result = afinaBridgeRefund($card['key'], $order, 49.90);

    expect(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'giftcard-live', $reference]])
        ->and([$result->outcome, $result->message])->toBe([PaymentOperationResult::FAILED, 'aFina::global.refund_refused_not_afina'])
        ->and(DB::table('afina_refunds')->count())->toBe(0);
});

it('records a promotional card use given as a discount in the ledger, with its treatment in the row metadata', function () {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $order = afinaBridgeOrder();
    $reference = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e53';
    $treatment = new Elcreator\aFina\Finance\Internal\CaptureTreatment('discount', 'promotional', 'redemption:0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e54');
    DB::transaction(fn () => $this->app->make(InternalPayments::class)->capture(new InternalCapture('giftcard', $reference, new Money(4990, 'EUR'), 'live', 'final',
        'scommerce', (string) $order->getKey(), treatment: $treatment)));
    afinaBridgeWorker()->run(100);
    $metadata = json_decode((string) DB::table('s_order_payments')->where('order_id', $order->id)->value('metadata'), true);

    expect(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'giftcard-live', $reference]])
        ->and($metadata)->toMatchArray(['method_code' => 'giftcard', 'treatment_role' => 'discount', 'voucher_treatment' => 'promotional',
            'treatment_movement' => 'redemption:0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e54']);
});

/** A refund-capable provider that returns only whole captures (no `partial_refund`). */
final class AfinaBridgeWholeProvider implements PaymentProviderInterface, Refundable
{
    public static int $refunds = 0;

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'wholebridge', name: 'Whole', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['card'],
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_REFUND]);
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'wb_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        self::$refunds++;

        return RefundResult::confirmed('re_wb_' . self::$refunds, '2026-12-06T10:00:00.000Z');
    }

    public function findRefund(RefundRequest $request): ?RefundResult
    {
        return null;
    }
}

it('refuses a partial refund for a provider without partial_refund and one for a provider without refunds', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    $registry = $this->app->make(ProviderRegistry::class);
    $repo = $this->app->make(ConnectionRepository::class);
    $registry->registerProvider(AfinaBridgeWholeProvider::manifestDefinition(), AfinaBridgeWholeProvider::class);
    $connection = $repo->upsert(new ConnectionChange('wholebridge', 'payment', 'live', 'wb_demo', 'active'));
    $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'demo_fixture']);
    $results = [];

    foreach ([['wholebridge', 'card'], ['mockpal', 'paypal']] as [$provider, $method]) {
        $key = afinaBridgeAdd('live', $method, [], $provider)['key'];
        $order = afinaBridgeOrder();
        $payment = afinaFinancePayment(afinaCheckoutPay($key, $order)['afina_payment_id']);
        $paying = $repo->get($payment->connection_id);
        DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply($paying, new ProviderFact(FactKind::CAPTURE, 'ch_' . $provider,
            $payment->remote_payment_id, $payment->uuid, new Money(4990, 'EUR'), '2026-12-06T09:59:00.000Z'), 'test'));
        afinaBridgeWorker()->run(100);
        $results[$provider] = [$key, $order];
    }

    $partial = afinaBridgeRefund($results['wholebridge'][0], $results['wholebridge'][1], 10.00);
    $none = afinaBridgeRefund($results['mockpal'][0], $results['mockpal'][1], 49.90);
    $whole = afinaBridgeRefund($results['wholebridge'][0], $results['wholebridge'][1], 49.90, 'n2');

    expect([$partial->outcome, $partial->message])->toBe([PaymentOperationResult::FAILED, 'aFina::global.refund_refused_partial_refund_unsupported'])
        ->and([$none->outcome, $none->message])->toBe([PaymentOperationResult::FAILED, 'aFina::global.refund_refused_refund_unsupported'])
        ->and($whole->outcome)->toBe(PaymentOperationResult::SUCCEEDED)
        ->and(AfinaBridgeWholeProvider::$refunds)->toBe(1);
});

it('lists the refunds of a payment for the manager module and the MCP tool', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund', 'afina_view'];
    [$key, $order, $paymentId] = afinaBridgePaid();
    afinaBridgeRefund($key, $order, 10.00);

    $listed = (new Operations($this->app, new Access(42)))->payments(['order' => (string) $order->id]);
    $refunds = $listed['payments'][0]['refunds'];

    expect($refunds)->toHaveCount(1)
        ->and($refunds[0])->toMatchArray(['status' => 'confirmed', 'amount_minor' => 1000, 'currency' => 'EUR', 'source' => 'afina', 'error' => null])
        ->and($refunds[0]['provider_refund_id'])->toStartWith('re_mock_')
        ->and($listed['payments'][0]['refunded_minor'])->toBe(1000)
        ->and(array_column($listed['payments'][0]['facts'], 'type'))->toBe(['capture', 'refund']);
});

it('treats the sCommerce bridge as supported when the delegated payment operations exist', function () {
    expect(SCommerceBootstrap::supported())->toBeTrue()
        ->and((new ReflectionClass(AFinaPaymentMethod::class))->implementsInterface(DelegatedPaymentOperationsInterface::class))->toBeTrue();
})->skip(fn () => !interface_exists(DelegatedPaymentOperationsInterface::class), 'no delegated payment operations');

it('refuses a refund event split over several allocations instead of guessing ledger references', function () {
    $order = afinaBridgeOrder();
    $this->app->make(LedgerSubscriber::class)->handle(afinaBridgeCaptured($order));
    $event = afinaBridgeCaptured($order, ['provider_ref' => 're_split', 'parent_provider_ref' => 'cap_x', 'refund_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e97',
        'refunded_at' => '2026-12-06T10:00:00.000Z', 'allocations' => [
            ['commerce_source' => 'scommerce', 'order_local_id' => (string) $order->getKey(), 'amount_minor' => 1000],
            ['commerce_source' => 'scommerce', 'order_local_id' => (string) $order->getKey(), 'amount_minor' => 990],
        ]]);
    $refunded = new IntegrationEvent($event->event_id, 'PaymentRefunded', 1, $event->source, $event->source_entity_type, $event->source_entity_id, null,
        $event->occurred_at, $event->recorded_at, $event->correlation_id, null, $event->payload);

    $outcome = $this->app->make(LedgerSubscriber::class)->handle($refunded);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PERMANENT, 'ledger_rejected'])
        ->and(afinaBridgeLedger($order->id))->toHaveCount(1);
});

it('does not mistake the stubs for the real sCommerce once they are loaded', function () {
    $file = (new ReflectionClass('Seiger\\sCommerce\\Interfaces\\PaymentMethodInterface'))->getFileName();

    expect(afinaRealSCommerce())->toBe(!str_ends_with(str_replace('\\', '/', $file), 'tests/Support/SCommerceStubs.php'));
});

/** A ledger row sCommerce writes itself, reported by its event unless $report is off. */
function afinaShopRow(FakeOrder $order, array $row = [], bool $report = true): int
{
    $entry = array_replace(['kind' => 'manual', 'status' => 'captured', 'amount' => 49.90, 'provider' => 'manual', 'ref' => null, 'metadata' => []], $row);
    $id = (int) (new PaymentFlow())->record($order, new LedgerEntry($entry['kind'], $entry['status'], $entry['amount'], 'EUR', $entry['provider'], $entry['ref'],
        null, $entry['metadata']))->payment->id;
    // The stub ledger writes no timestamps and takes the real clock for captured_at.
    $now = Carbon::now()->format('Y-m-d H:i:s');
    DB::table('s_order_payments')->where('id', $id)->update(['created_at' => $now, 'updated_at' => $now] + ($entry['status'] === 'captured' ? ['captured_at' => $now] : []));

    if ($report) {
        Container::getInstance()->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $id, 'orderId' => $order->getKey()]]);
    }

    return $id;
}

function afinaShopMethod(string $name, string $identifier = ''): void
{
    DB::table('s_payment_methods')->insert(['name' => $name, 'identifier' => $identifier, 'class' => 'Shop\\' . ucfirst($name), 'active' => true]);
}

/** @return list<array<string, mixed>> */
function afinaShopCaptures(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentCaptured')->orderBy('stream_seq')->pluck('payload')
        ->map(static fn ($p) => json_decode($p, true))->filter(static fn ($p) => $p['provider'] === ShopPayments::SOURCE)->values()->all();
}

function afinaShopScan(): int
{
    return Container::getInstance()->make(ShopPayments::class)->scan();
}

function afinaShopImport(?InternalPayments $payments = null, bool $enabled = true): ShopPayments
{
    $app = Container::getInstance();

    return new ShopPayments(FakeOrderPayment::class, $app->make(\Elcreator\aFina\SCommerce\SCommerceAdapter::class), $payments ?? $app->make(InternalPayments::class),
        $app->make(\Elcreator\aFina\Checkpoints\CheckpointRepository::class), $app->make(LoggerInterface::class), $enabled);
}

it('turns an order marked paid in sCommerce into one capture with the method of the order, and pays it once', function () {
    foreach (['cash', 'bank_invoice'] as $name) {
        afinaShopMethod($name);
    }
    afinaShopScan();
    $order = afinaBridgeOrder(extra: ['payment_info' => ['method' => 'bank_invoice']]);
    $id = afinaShopRow($order);
    $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $id]]);
    afinaShopScan();
    afinaBridgeWorker()->run();

    $captures = afinaShopCaptures();

    expect($captures)->toHaveCount(1)
        ->and($captures[0])->toMatchArray(['provider_ref' => 'ledger:' . $id, 'method_code' => 'bank_invoice', 'amount_minor' => 4990, 'currency' => 'EUR',
            'ledger_kind' => 'manual', 'environment' => 'live'])
        ->and($captures[0]['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => (string) $order->id])
        // No second row: the one sCommerce wrote is the payment.
        ->and(afinaBridgeLedger($order->id))->toBe([['manual', 'captured', '49.90', 'manual', null]])
        ->and((int) $order->fresh()->payment_status)->toBe(3)
        ->and(DB::table('afina_deliveries')->where('consumer_id', LedgerSubscriber::ID)->pluck('status')->all())->toBe(['succeeded']);
});

it('tells what the ledger of an order does not show yet: not a capture once it has its row, nor the shop\'s own money', function () {
    $order = afinaBridgeOrder(cost: '100.00');
    $ask = static fn (FakeOrder $of) => DB::transaction(static fn () => (new PaymentQueries(sources: app(OrderSources::class)))
        ->onItsWay(new OrderIdentity('live', 'scommerce', (string) $of->id)));
    $payment = afinaCheckoutPay(afinaBridgeAdd('live', 'card')['key'], $order)['afina_payment_id'];
    $opened = $ask($order);
    afinaFinanceDeliver(afinaFinanceBody('evt_pend', 'payment.captured', $payment, ['capture_id' => 'cap_late', 'amount_minor' => 6000], true), 'live');
    $captured = $ask($order);
    afinaBridgeWorker()->run(100);
    $projected = $ask($order);

    expect($opened->none())->toBeTrue()
        ->and(array_map(static fn ($c) => [$c->providerRef, $c->amountMinor], $captured->unrecorded))->toBe([['cap_late', 6000]])
        ->and($projected->unrecorded)->toBe([]);

    // Marked paid by a manager: the shop knew it first.
    $marked = afinaBridgeOrder();
    afinaShopScan();
    afinaShopRow($marked);

    expect(afinaShopCaptures())->toHaveCount(1)
        ->and($ask($marked)->none())->toBeTrue();
});

it('knows a capture a package put into the ledger under a key of its own by its fact id', function () {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $order = afinaBridgeOrder(cost: '100.00');
    $money = DB::transaction(static function () use ($order) {
        $fact = app(InternalPayments::class)->capture(new InternalCapture('giftcard', 'gift-old', new Money(2500, 'EUR'), 'live', 'final', 'scommerce', (string) $order->id));
        $ask = static fn () => (new PaymentQueries(sources: app(OrderSources::class)))->onItsWay(new OrderIdentity('live', 'scommerce', (string) $order->id));
        $before = $ask()->minor('EUR');
        (new PaymentFlow())->record($order, new LedgerEntry('final', 'captured', 25.0, 'EUR', 'giftcard', 'gift-old', null, ['afina_fact_id' => $fact->factId]));

        return [$before, $ask()->minor('EUR')];
    });

    expect($money)->toBe([2500, 0]);
});

it('shows a gift card paid before to the next card only through the ledger', function () {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $order = afinaBridgeOrder(cost: '100.00');
    $queries = new PaymentQueries(sources: $this->app->make(OrderSources::class));
    $card = static fn (string $ref) => DB::transaction(static function () use ($order, $queries, $ref) {
        $money = $queries->onItsWay(new OrderIdentity('live', 'scommerce', (string) $order->id));
        app(InternalPayments::class)->capture(new InternalCapture('giftcard', $ref, new Money(2500, 'EUR'), 'live', 'final', 'scommerce', (string) $order->id));
        (new PaymentFlow())->record($order, new LedgerEntry('final', 'captured', 25.0, 'EUR', 'giftcard-live', $ref, null, ['environment' => 'live']));

        return [$money->none(), (new PaymentFlow())->summary($order)->capturedMinor];
    });

    expect($card('gift-1'))->toBe([true, 2500])
        ->and($card('gift-2'))->toBe([true, 5000]);
});

it('takes the method sCommerce names, and never an aFina one', function (?string $method, string $provider, string $expected) {
    afinaShopMethod('cash');
    afinaShopMethod('cash', '_cheque');
    afinaShopMethod('cash', '_voucher');
    afinaShopMethod('bank_invoice');
    afinaShopMethod('liqpay');
    afinaShopMethod('afina', '_0192a4f0_card');
    afinaShopScan();
    afinaShopRow(afinaBridgeOrder(extra: ['payment_info' => $method === null ? [] : ['method' => $method]]), ['provider' => $provider, 'ref' => $provider === 'manual' ? null : 'r1']);

    expect(array_column(afinaShopCaptures(), 'method_code'))->toBe([$expected]);
})->with([
    'marked paid' => ['cash', 'manual', 'cash'],
    'a second method of the same type' => ['cash_cheque', 'cash', 'cash_cheque'],
    'another method than the order has' => ['bank_invoice', 'liqpay', 'liqpay'],
    'another method of the same type' => ['cash_cheque', 'cash_voucher', 'cash_voucher'],
    'a name several methods share' => ['bank_invoice', 'cash', 'cash'],
    'a gateway of sCommerce' => ['liqpay', 'liqpay', 'liqpay'],
    'a gateway with its own ledger key' => ['liqpay', 'liqpay-live', 'liqpay'],
    'an aFina method, marked paid by hand' => ['afina_0192a4f0_card', 'manual', 'manual'],
    'no method' => [null, 'manual', 'manual'],
]);

it('leaves out rows aFina wrote, returned packaging, refunds, unpaid rows and other money it did not take', function () {
    afinaShopScan();
    $order = afinaBridgeOrder();
    DB::transaction(function () use ($order) {
        $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
        $this->app->make(InternalPayments::class)->capture(new InternalCapture('giftcard', 'redemption-1', new Money(1000, 'EUR'), 'live', 'final', 'scommerce', (string) $order->id));
    });
    // Without metadata, as a minimisation policy may leave it: found by the reference.
    afinaShopRow($order, ['amount' => 10.0, 'provider' => 'giftcard-live', 'ref' => 'redemption-1']);
    afinaShopRow($order, ['amount' => 5.0, 'provider' => 'stripe-live', 'ref' => 'pi_1', 'metadata' => ['afina_payment_id' => 'x']]);
    afinaShopRow($order, ['amount' => 5.0, 'provider' => 'container_deposit', 'ref' => 'container-credit/1']);
    afinaShopRow($order, ['amount' => 5.0, 'status' => 'pending']);
    afinaShopRow($order, ['amount' => 5.0, 'kind' => 'refund', 'status' => 'refunded', 'provider' => 'cash', 'ref' => 'ret-1']);
    afinaShopScan();

    expect(afinaShopCaptures())->toBe([]);
});

it('sends no payment from before the first scan, but one that arrives later on an old row', function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    $old = afinaBridgeOrder(extra: ['payment_info' => ['method' => 'cash']]);
    $waiting = afinaBridgeOrder(extra: ['payment_info' => ['method' => 'bank_invoice']]);
    afinaShopRow($old, report: false);
    $row = afinaShopRow($waiting, ['status' => 'pending'], report: false);
    afinaShopScan();
    Carbon::setTestNow('2026-12-15 10:10:00');
    DB::table('s_order_payments')->where('order_id', $old->id)->update(['updated_at' => '2026-12-15 10:10:00']);
    afinaShopScan();
    expect(afinaShopCaptures())->toBe([]);

    DB::table('s_order_payments')->where('id', $row)->update(['status' => 'captured', 'captured_at' => '2026-12-15 10:10:00', 'updated_at' => '2026-12-15 10:10:00']);
    $this->app->make('events')->dispatch('sCommerce.PaymentStatusChanged', [['paymentId' => $row]]);

    expect(array_column(afinaShopCaptures(), 'provider_ref'))->toBe(['ledger:' . $row]);
});

it('starts at the first new payment when that comes before the first scan', function () {
    afinaShopRow(afinaBridgeOrder(), report: false);
    $id = afinaShopRow(afinaBridgeOrder());
    afinaShopScan();

    expect(array_column(afinaShopCaptures(), 'provider_ref'))->toBe(['ledger:' . $id]);
});

it('counts an old row whose payment is the first thing reported, and nothing paid before it', function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    afinaShopRow(afinaBridgeOrder(), report: false);
    $row = afinaShopRow(afinaBridgeOrder(), ['status' => 'pending'], report: false);
    afinaShopRow(afinaBridgeOrder(), report: false);
    $events = $this->app->make('events');

    // A row of long ago whose status changes is no new payment.
    DB::table('s_order_payments')->insert(['order_id' => 1, 'sequence' => 9, 'kind' => 'manual', 'status' => 'captured', 'amount' => 5, 'currency' => 'EUR',
        'provider' => 'cash', 'provider_ref' => 'old', 'captured_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-12-15 10:00:00']);
    $events->dispatch('sCommerce.PaymentStatusChanged', [['paymentId' => (int) DB::table('s_order_payments')->max('id')]]);

    DB::table('s_order_payments')->where('id', $row)->update(['status' => 'captured', 'captured_at' => '2026-12-15 10:00:00', 'updated_at' => '2026-12-15 10:00:00']);
    $events->dispatch('sCommerce.PaymentStatusChanged', [['paymentId' => $row]]);
    afinaShopScan();

    expect(array_column(afinaShopCaptures(), 'provider_ref'))->toBe(['ledger:' . $row]);
});

it('scans orders through the console with and without the payment import', function (bool $bound) {
    if (!$bound) {
        unset($this->app[ShopPayments::class]);
    } else {
        afinaShopScan();
        afinaAdvance(60);
        afinaShopRow(afinaBridgeOrder(), report: false);
    }
    $command = $this->app->make(\Elcreator\aFina\SCommerce\Console\ScanCommand::class);
    $command->setLaravel($this->app);
    $input = new \Symfony\Component\Console\Input\ArrayInput([], $command->getDefinition());
    $out = new \Symfony\Component\Console\Output\BufferedOutput();
    $command->setInput($input);
    $command->setOutput(new \Illuminate\Console\OutputStyle($input, $out));

    // Through the container, as Laravel injects the arguments of a command.
    expect($this->app->call([$command, 'handle']))->toBe(0)
        ->and(str_contains($out->fetch(), 'payments 1'))->toBe($bound);
})->with(['bound' => true, 'without Finance' => false]);

it('finds by the scan a payment no event reported, in pages', function () {
    afinaShopScan();
    $ids = [];
    afinaAdvance(60);
    foreach (range(1, 3) as $i) {
        $ids[] = 'ledger:' . afinaShopRow(afinaBridgeOrder(), report: false);
    }
    $payments = $this->app->make(ShopPayments::class);

    expect([$payments->scan(2), $payments->scan(2), $payments->scan(2)])->toBe([2, 1, 0])
        ->and(array_column(afinaShopCaptures(), 'provider_ref'))->toBe($ids);
});

it('records a test order as a test payment, and goes on after a row it cannot record', function () {
    afinaShopScan();
    afinaAdvance(60);
    $broken = afinaShopRow(afinaBridgeOrder(), report: false);
    DB::table('s_order_payments')->where('id', $broken)->update(['currency' => '???']);
    afinaShopRow(afinaBridgeOrder('test'), report: false);

    expect(afinaShopScan())->toBe(1)
        ->and(array_column(afinaShopCaptures(), 'environment'))->toBe(['test'])
        ->and(array_column($this->log->records, 'message'))->toHaveCount(1);
});

it('counts an old row paid in the very second of the first scan', function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    afinaShopRow(afinaBridgeOrder(), report: false);
    $row = afinaShopRow(afinaBridgeOrder(), ['status' => 'pending'], report: false);
    afinaShopScan();
    DB::table('s_order_payments')->where('id', $row)->update(['status' => 'captured', 'captured_at' => '2026-12-15 10:00:00']);
    afinaShopScan();

    expect(array_column(afinaShopCaptures(), 'provider_ref'))->toBe(['ledger:' . $row]);
});

it('retries a payment the setup refused, without holding back the next one', function () {
    afinaShopScan();
    afinaAdvance(60);
    $first = afinaShopRow(afinaBridgeOrder(), report: false);
    $second = afinaShopRow(afinaBridgeOrder(), report: false);
    // The source not registered stands for any setup the owner can repair.
    $bare = new InternalPayments(new ProviderRegistry($this->app), $this->app->make(\Elcreator\aFina\Events\EventPublisher::class));
    $broken = afinaShopImport($bare);

    expect($broken->scan())->toBe(0);
    afinaAdvance(3600);

    expect(afinaShopScan())->toBe(2)
        ->and(array_column(afinaShopCaptures(), 'provider_ref'))->toBe(['ledger:' . $first, 'ledger:' . $second])
        ->and($this->log->records)->toHaveCount(1);
});

it('keeps what was paid while it was switched off out for good', function (bool $scanned) {
    afinaShopScan();
    afinaAdvance(60);
    $off = afinaShopImport(enabled: false);
    $row = afinaShopRow(afinaBridgeOrder(), report: false);
    $scanned ? $off->scan() : $off->reported($row, true);
    afinaAdvance(60);
    afinaShopScan();

    expect(afinaShopCaptures())->toBe([]);
})->with(['seen by the scan' => true, 'on again before a scan' => false]);

// ------------------------------------------------------------ how it was paid, chosen on the order page

const AFINA_RECEIPT_NONCE = '0123456789abcdef0123456789abcdef';

/** The sCommerce after 1.4.2, which refunds a ledger row by the method bound to it. */
function afinaShopBindsMethods(): bool
{
    return property_exists(LedgerEntry::class, 'methodKey');
}

function afinaLedgerRow(FakeOrder $order, string $kind = 'final'): sOrderPayment
{
    return sOrderPayment::query()->where('order_id', $order->id)->where('kind', $kind)->orderByDesc('id')->first();
}

/** The row as an aFina before this release, or an sCommerce 1.4.2, left it. */
function afinaUnbind(FakeOrder $order): void
{
    $row = DB::table('s_order_payments')->where('order_id', $order->id)->where('kind', 'final')->first();
    $metadata = json_decode($row->metadata, true);
    unset($metadata['_ledger']['method_key'], $metadata['_ledger']['method_id']);
    DB::table('s_order_payments')->where('id', $row->id)->update(['metadata' => json_encode($metadata)]);
}

it('binds a capture to the aFina method it was paid with, also after the order got another method', function () {
    afinaShopMethod('cash');
    [$key, $order, $paymentId] = afinaBridgePaid();
    $row = afinaLedgerRow($order);

    expect(PaymentMethodResolver::forPayment($row)?->getIdentifier())->toBe($key)
        ->and(PaymentMethodResolver::forPayment($row))->toBeInstanceOf(AFinaPaymentMethod::class);

    // A replay of the event keeps the binding, whatever the order says now.
    $order->update(['payment_info' => ['method' => 'cash']]);
    $event = afinaBridgeCaptured($order->fresh(), ['payment_id' => $paymentId, 'provider_ref' => 'cap_' . $order->id]);
    $again = $this->app->make(LedgerSubscriber::class)->handle($event);

    expect($again->receipt)->toBe(['ledger' => [['order' => (string) $order->id, 'created' => false]]])
        ->and(PaymentMethodResolver::forPayment(afinaLedgerRow($order))?->getIdentifier())->toBe($key);
})->skip(fn () => !afinaShopBindsMethods(), 'sCommerce 1.4.2 binds no methods');

it('binds a test order, whose payment has a test connection, to the live method it was placed with', function () {
    $card = afinaBridgeAdd('live', 'card');
    $order = afinaBridgeOrder('test', 42, extra: ['payment_info' => ['method' => $card['key']]]);
    $paymentId = afinaCheckoutPay($card['key'], $order)['afina_payment_id'];
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_t', 'payment.captured', $paymentId, ['capture_id' => 'cap_t'], false), 'test');
    afinaBridgeWorker()->run(100);

    expect(PaymentMethodResolver::forPayment(afinaLedgerRow($order))?->getIdentifier())->toBe($card['key']);
})->skip(fn () => !afinaShopBindsMethods(), 'sCommerce 1.4.2 binds no methods');

it('records a capture without a method when the shop has none for it', function () {
    $card = afinaBridgeAdd('live', 'card');
    afinaBridgeAdd('live', 'paypal', [], 'mockpal');
    $order = afinaBridgeOrder();
    $paymentId = afinaCheckoutPay($card['key'], $order)['afina_payment_id'];
    sPaymentMethod::query()->whereKey($card['id'])->delete();
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_n', 'payment.captured', $paymentId, ['capture_id' => 'cap_n'], true), 'live');
    afinaBridgeWorker()->run(100);

    expect(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '49.90', 'mock-live', 'cap_n']])
        ->and(json_decode(DB::table('s_order_payments')->value('metadata'), true)['_ledger']['method_key'] ?? null)->toBeNull()
        ->and((int) $order->fresh()->payment_status)->toBe(3);
});

it('gives payments recorded before the binding their method by the scan, once, and changes nothing else', function () {
    [$key, $order] = afinaBridgePaid();
    afinaUnbind($order);
    $gift = afinaBridgeOrder();
    afinaShopRow($gift, ['kind' => 'final', 'provider' => 'giftcard-live', 'ref' => 'gift_1', 'metadata' => ['afina_payment_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99']], report: false);
    $before = afinaBridgeLedger($order->id);
    $methods = $this->app->make(LedgerMethods::class);

    expect(PaymentMethodResolver::forPayment(afinaLedgerRow($order)))->toBeNull()
        ->and([$methods->bindRecorded(1), $methods->bindRecorded(1), $methods->bindRecorded()])->toBe([1, 0, 0])
        ->and(PaymentMethodResolver::forPayment(afinaLedgerRow($order))?->getIdentifier())->toBe($key)
        ->and(PaymentMethodResolver::forPayment(afinaLedgerRow($gift)))->toBeNull()
        ->and(afinaBridgeLedger($order->id))->toBe($before);
})->skip(fn () => !afinaShopBindsMethods(), 'sCommerce 1.4.2 binds no methods');

it('leaves older payments to the scan after an sCommerce 1.4.2 is updated', function () {
    [, $order] = afinaBridgePaid();
    $before = afinaLedgerRow($order)->getAttributes();

    expect($this->app->make(LedgerMethods::class)->bindRecorded())->toBe(0)
        ->and(DB::table('afina_checkpoints')->where('consumer_id', 'scommerce.ledger-methods')->count())->toBe(0)
        ->and(afinaLedgerRow($order)->getAttributes())->toBe($before);
})->skip(fn () => afinaShopBindsMethods(), 'for sCommerce 1.4.2');

it('does not tell sCommerce that nothing is held when Finance is not there to ask', function () {
    [$key, $order] = afinaBridgePaid();
    $method = afinaCheckoutMethods()[$key];
    $this->app->offsetUnset(PaymentOperations::class);

    // sCommerce catches it and lets nothing be refunded.
    expect(fn () => $method->reservedRefundMinor(afinaLedgerRow($order)))->toThrow(\RuntimeException::class);
});

it('tells sCommerce what refunds hold that its ledger does not show', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [$key, $order] = afinaBridgePaid();
    $method = afinaCheckoutMethods()[$key];
    $row = afinaLedgerRow($order);
    $held = static fn (?string $except = null): int => $method->reservedRefundMinor($row, $except);

    expect($held())->toBe(0);

    // Confirmed and in the ledger: sCommerce counts it itself.
    afinaBridgeRefund($key, $order, 10.00, 'n1');
    expect($held())->toBe(0);

    afinaFinanceMock()->nextRefund = OutcomeStatus::UNKNOWN;
    afinaBridgeRefund($key, $order, 5.50, 'n2');
    expect($held())->toBe(550)
        ->and($held("refund/{$order->id}/{$row->id}/n2"))->toBe(0)
        ->and($held("refund/{$order->id}/{$row->id}/n1"))->toBe(550);

    // Found applied, but the ledger consumer has not written it yet.
    $this->app->make(PaymentRefunder::class)->recover();
    expect($held())->toBe(550);
    afinaBridgeWorker()->run(100);
    expect($held())->toBe(0);

    if (afinaShopBindsMethods()) {
        expect($method)->toBeInstanceOf(\Seiger\sCommerce\Interfaces\PaymentRefundReservationInterface::class);
    }
});

it('counts minor units in the hundredths of the ledger', function (int $minor, string $currency, int $expected) {
    expect(SCommerceLedger::hundredths($minor, $currency))->toBe($expected);
})->with([[4990, 'EUR', 4990], [500, 'JPY', 50000], [1230, 'KWD', 123], [1231, 'KWD', 124]]);

it('leaves the request of the order screen in the refund row, whoever writes it first', function (bool $webhookFirst) {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [$key, $order, $paymentId] = afinaBridgePaid();

    if ($webhookFirst) {
        afinaFinanceMock()->beforeRefundAnswer = function ($request, $applied) use ($paymentId, $order) {
            afinaFinanceDeliver(afinaFinanceBody('evt_rq_' . $order->id, 'refund.succeeded', $paymentId,
                ['refund_id' => $applied->providerRefundId, 'refund_ref' => $request->refundId, 'capture_id' => 'cap_' . $order->id, 'amount_minor' => 1000], true), 'live');
            afinaBridgeWorker()->run(100);
        };
    }

    afinaBridgeRefund($key, $order, 10.00, 'n1');
    $row = afinaLedgerRow($order);

    expect(json_decode(DB::table('s_order_payments')->where('kind', 'refund')->value('metadata'), true))
        ->toMatchArray(['operation_key' => "refund/{$order->id}/{$row->id}/n1", 'reason' => 'returned goods']);
})->with([false, true]);

it('keeps the reason of a refund made elsewhere in aFina out of the shop', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [, $order, $paymentId] = afinaBridgePaid();
    $this->app->make(PaymentRefunder::class)->refund(new RefundInstruction($paymentId, Money::fromDecimalString('10.00', 'EUR'), 'mcp:1', 'manager:42', 'a private remark'));
    afinaBridgeWorker()->run(100);

    expect(afinaLedgerRow($order, 'refund')->getAttributes()['metadata'])->not->toContain('private')->not->toContain('operation_key');
});

it('refunds from the order screen of the real sCommerce, and answers a form sent again', function (bool $recordedBefore) {
    $_SESSION = ['mgrValidated' => true];
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund', 'exec_module', 'scommerce_payment_refund'];
    (require dirname((new ReflectionClass(PaymentFlow::class))->getFileName(), 3) . '/database/migrations/2026_10_20_000002_create_payment_operations_table.php')->up();
    [$key, $order] = afinaBridgePaid();
    $order->update(['payment_info' => ['method' => $key]]);

    if ($recordedBefore) {
        afinaUnbind($order);
        $this->app->make(LedgerMethods::class)->bindRecorded();
    }

    $screen = new \Seiger\sCommerce\Services\OrderPaymentAction();
    $actions = $screen->panel($order->fresh())['rows'][0]['actions'];

    expect(array_keys($actions))->toBe(['refund']);

    $send = static fn () => $screen->run('refund', $order->fresh(), afinaLedgerRow($order), $actions['refund'], 49.90, 'returned goods', 42)['state'];

    expect([$send(), $send()])->toBe(['succeeded', 'succeeded'])
        ->and(afinaFinanceMock()->refunds)->toHaveCount(1)
        ->and(array_column(afinaBridgeLedger($order->id), 0))->toBe(['final', 'refund'])
        ->and((int) $order->fresh()->payment_status)->toBe(6);
})->with([false, true])->skip(fn () => !afinaRealSCommerce(), 'needs the real sCommerce');

function afinaManualReceipt(FakeOrder $order, string $amount, string $method, string $nonce = AFINA_RECEIPT_NONCE, string $note = ''): array
{
    return Container::getInstance()->make(ManualReceipts::class)->record((int) $order->id, $amount, $method, $note, $nonce, 7);
}

function afinaReceiptRefusal(callable $call): ?string
{
    try {
        $call();
    } catch (ManualReceiptException $e) {
        return $e->reason;
    }

    return null;
}

/** @return array{view: string}|null */
function afinaReceiptForm(FakeOrder $order, string $tab = 'order'): ?array
{
    return (new OrderReceiptForm(Container::getInstance(), 'https://shop.example.test/manager/'))->render(['currentTab' => $tab, 'dataInput' => ['item' => $order]]);
}

it('offers the methods of the shop, the own one of the order first, then the extra ones', function () {
    afinaShopMethod('liqpay');
    afinaShopMethod('cash');
    afinaShopMethod('bank_invoice');
    afinaShopMethod('cash', '_courier');
    afinaShopMethod('afina', '_0192a4f0_card');
    afinaShopMethod('giftcard');
    DB::table('s_payment_methods')->where('name', 'bank_invoice')->update(['active' => false, 'title' => json_encode(['sk' => 'Prevod', 'en' => 'Bank transfer'])]);
    DB::table('s_payment_methods')->where('name', 'cash')->update(['title' => json_encode(['en' => 'Cash'])]);
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash', 'cheque', 'terminal' => 'Card terminal', 'giftcard', 'Not a code!']);
    $receipts = $this->app->make(ManualReceipts::class);

    expect(array_map(fn ($m) => $m['label'], $receipts->methods(afinaBridgeOrder(extra: ['payment_info' => ['method' => 'bank_invoice']]), 'sk')))->toBe([
        'bank_invoice' => 'Prevod', 'liqpay' => 'liqpay', 'cash' => 'Cash (cash)', 'cash_courier' => 'Cash (cash_courier)', 'cheque' => 'Cheque', 'terminal' => 'Card terminal',
    ])->and($receipts->methods(afinaBridgeOrder()))->not->toHaveKey('bank_invoice');
});

it('offers cash, card and cheque when the own settings of the site name no methods', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce', ['enabled' => true]);

    expect(array_keys($this->app->make(ManualReceipts::class)->methods(afinaBridgeOrder())))->toBe(['cash', 'card', 'cheque']);
});

it('records money by the chosen method and reports that one to the connectors', function (string $method, string $provider) {
    afinaShopMethod('bank_invoice');
    afinaShopMethod('cash', '_courier');
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cheque']);
    afinaShopScan();
    $order = afinaBridgeOrder(extra: ['payment_info' => ['method' => 'bank_invoice']]);
    $recorded = afinaManualReceipt($order, '49,90', $method, note: ' receipt 12 ');
    $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $recorded['payment'], 'orderId' => $order->id]]);
    afinaShopScan();
    $row = DB::table('s_order_payments')->where('id', $recorded['payment'])->first();

    expect($recorded['created'])->toBeTrue()
        ->and([$row->provider, $row->kind, $row->status])->toBe([$provider, 'final', 'captured'])
        ->and(json_decode($row->metadata, true))->toMatchArray(['method_code' => $method, 'note' => 'receipt 12'])
        ->and(array_column(afinaShopCaptures(), 'method_code'))->toBe([$method])
        ->and((int) $order->fresh()->payment_status)->toBe(3);
})->with([['cheque', 'cheque'], ['cash_courier', 'cash'], ['bank_invoice', 'bank_invoice']]);

it('records a form once, and never more than is left to pay', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    $order = afinaBridgeOrder();
    $first = afinaManualReceipt($order, '20.00', 'cash');
    $again = afinaManualReceipt($order, '20.00', 'cash');
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash', 'cheque']);
    $this->app->forgetInstance(ManualReceipts::class);
    $other = str_repeat('a', 32);

    expect([$again['payment'], $again['created']])->toBe([$first['payment'], false])
        // The same form with other details: the first answer was lost, so the manager must look at the order.
        ->and(afinaReceiptRefusal(fn () => afinaManualReceipt($order, '20.00', 'cheque')))->toBe('repeated')
        ->and(afinaReceiptRefusal(fn () => afinaManualReceipt($order, '5.00', 'cash')))->toBe('repeated')
        ->and(afinaReceiptRefusal(fn () => afinaManualReceipt($order, '29.91', 'cash', $other)))->toBe('too_much')
        ->and(afinaManualReceipt($order, '29.90', 'cash', $other)['created'])->toBeTrue()
        ->and(afinaReceiptRefusal(fn () => afinaManualReceipt($order, '0.01', 'cash', str_repeat('b', 32))))->toBe('too_much')
        ->and(DB::table('s_order_payments')->count())->toBe(2);
});

it('takes no money for a closed order where sCommerce would not', function (int $status) {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    $receipts = $this->app->make(ManualReceipts::class);
    $order = afinaBridgeOrder(extra: ['status' => $status]);

    // sCommerce 1.4.2 has no such rule and records the balance due of any order.
    expect($receipts->outstanding($order))->toBe(afinaShopBindsMethods() ? 0 : 4990)
        ->and($receipts->form($order, 'en') === null)->toBe(afinaShopBindsMethods())
        ->and(afinaReceiptRefusal(fn () => afinaManualReceipt($order, '10.00', 'cash')))->toBe(afinaShopBindsMethods() ? 'too_much' : null);
})->with(['cancelled' => 9, 'returned' => 12]);

it('binds a receipt to the chosen one of several methods with the same name', function () {
    afinaShopMethod('cash');
    afinaShopMethod('cash', '_courier');
    DB::table('s_payment_methods')->update(['class' => AfinaShopOwnMethod::class]);
    $order = afinaBridgeOrder();
    afinaManualReceipt($order, '49.90', 'cash_courier');

    expect(PaymentMethodResolver::forPayment(afinaLedgerRow($order))?->getIdentifier())->toBe('cash_courier');
})->skip(fn () => !afinaShopBindsMethods(), 'sCommerce 1.4.2 binds no methods');

it('counts money on its way as received', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    $order = afinaBridgeOrder();
    afinaShopRow($order, ['amount' => 40.0, 'status' => 'pending'], report: false);

    expect(afinaReceiptRefusal(fn () => afinaManualReceipt($order, '10.00', 'cash')))->toBe('too_much')
        ->and(afinaManualReceipt($order, '9.90', 'cash')['created'])->toBeTrue();
});

it('refuses a receipt it cannot record', function (string $amount, string $method, string $nonce, string $reason) {
    expect(afinaReceiptRefusal(fn () => afinaManualReceipt(afinaBridgeOrder(), $amount, $method, $nonce)))->toBe($reason)
        ->and(DB::table('s_order_payments')->count())->toBe(0);
})->with([
    ['0', 'cash', AFINA_RECEIPT_NONCE, 'amount'],
    ['-5', 'cash', AFINA_RECEIPT_NONCE, 'amount'],
    ['1.234', 'cash', AFINA_RECEIPT_NONCE, 'amount'],
    ['5', 'barter', AFINA_RECEIPT_NONCE, 'method'],
    ['5', 'afina_0192a4f0_card', AFINA_RECEIPT_NONCE, 'method'],
    ['5', 'cash', 'x', 'form'],
]);

it('shows the form on the order page to a manager who may record payments', function () {
    afinaManagerViews($this->app);
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash', 'cheque']);
    $order = afinaBridgeOrder();
    afinaMcpAs(7, ['exec_module']);
    expect(afinaReceiptForm($order))->toBeNull();

    afinaMcpAs(7, ['exec_module', 'scommerce_payment_record']);
    $html = afinaReceiptForm($order)['view'];
    expect($html)->toContain('data-url="/manager/modules/' . md5('aFina') . '/scommerce/receipts"')
        ->toContain('value="49.90"')->toContain('<option value="cheque">Cheque</option>')->toContain(AFINA_MANAGER_TOKEN)
        ->not->toContain('<form')->not->toContain(' name=')
        ->and(afinaReceiptForm($order, 'orders'))->toBeNull()
        ->and(afinaReceiptForm(new FakeOrder()))->toBeNull();

    afinaManualReceipt($order, '49.90', 'cash');
    expect(afinaReceiptForm($order->fresh()))->toBeNull();
});

it('takes the form from the page in JSON, with sCommerce\'s permission and the CSRF token only', function () {
    afinaManagerViews($this->app);
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cheque']);
    $order = afinaBridgeOrder();
    $fields = ['order' => $order->id, 'amount' => '49.90', 'method' => 'cheque', 'nonce' => AFINA_RECEIPT_NONCE];
    $post = fn (array $f) => afinaManagerRoute('POST', '/scommerce/receipts', $f);

    afinaMcpAs(7, ['exec_module', 'afina_view', 'afina_manage']);
    expect($post($fields + ['_token' => AFINA_MANAGER_TOKEN])->getStatusCode())->toBe(403);

    afinaMcpAs(7, ['exec_module', 'scommerce_payment_record']);
    try {
        $refused = $post($fields)->getStatusCode() >= 400;
    } catch (\Throwable) {
        $refused = true;
    }
    expect($refused)->toBeTrue()->and(DB::table('s_order_payments')->count())->toBe(0);

    $bad = $post(['amount' => '99'] + $fields + ['_token' => AFINA_MANAGER_TOKEN]);
    expect([$bad->getStatusCode(), json_decode($bad->getContent(), true)])->toBe([422, ['success' => false, 'message' => 'The amount is more than what is left to pay on this order.']]);

    $ok = $post($fields + ['_token' => AFINA_MANAGER_TOKEN]);
    expect($ok->getStatusCode())->toBe(200)
        ->and(json_decode($ok->getContent(), true))->toMatchArray(['success' => true, 'created' => true])
        ->and(DB::table('s_order_payments')->value('provider'))->toBe('cheque');
});

it('shows no form while shop payments are off', function () {
    afinaManagerViews($this->app);
    afinaMcpAs(7, ['exec_module', 'scommerce_payment_record']);
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    $order = afinaBridgeOrder();

    expect(afinaReceiptForm($order))->not->toBeNull();

    $this->app['config']->set('cms.settings.aFina.scommerce.shop_payments', false);
    expect(afinaReceiptForm($order))->toBeNull();

    // A page opened before that still has the form.
    $late = afinaManagerRoute('POST', '/scommerce/receipts', ['order' => $order->id, 'amount' => '49.90', 'method' => 'cash', 'nonce' => AFINA_RECEIPT_NONCE, '_token' => AFINA_MANAGER_TOKEN]);
    expect($late->getStatusCode())->toBeGreaterThanOrEqual(400)
        ->and($late->getContent())->toContain('switched off in aFina')
        ->and(DB::table('s_order_payments')->count())->toBe(0);
});

function afinaDaysAgo(int $days): string
{
    return Carbon::now()->utc()->subDays($days)->format('Y-m-d');
}

function afinaPaidFlags(): ManualMoneyReviews
{
    return Container::getInstance()->make(ReviewSources::class)->get(ManualMoneyReviews::KEY);
}

/** A row sCommerce writes when a manager sets the payment status: a new one, an existing one turned captured, or "Paid" for several. */
function afinaPaidFlagRow(FakeOrder $order, string $how = 'status'): int
{
    return afinaShopRow($order, match ($how) {
        'status' => ['metadata' => ['admin_override' => ['manager_user_id' => 5, 'changed_at' => '2026-12-20 10:00:00', 'note' => 'Created by manager via orderSave payment_status change']]],
        'turned' => ['provider' => 'bank_invoice', 'kind' => 'final', 'metadata' => ['admin_override' => ['manager_user_id' => 5, 'from' => 'pending', 'to' => 'captured']]],
        'bulk' => ['metadata' => ['source' => 'manager_bulk_paid', 'manager_user_id' => 5]],
    });
}

it('holds an order marked paid until a person says how and when the money came', function (string $how) {
    afinaShopMethod('bank_invoice');
    afinaShopMethod('cash');
    afinaShopScan();
    $order = afinaBridgeOrder(extra: ['payment_info' => ['method' => 'bank_invoice']]);
    $row = afinaPaidFlagRow($order, $how);
    afinaShopScan();
    $reviews = afinaPaidFlags();
    $open = $reviews->open(1);

    expect(afinaShopCaptures())->toBe([])
        ->and($reviews->openCount())->toBe(1)
        ->and($open[0]->code)->toBe(ManualMoney::CODE_PAID_FLAG)
        ->and($open[0]->details)->toMatchArray(['amount' => '49.90 EUR', 'ledger_row' => (string) $row, 'marked_by' => 'manager:5'])
        ->and(array_map(static fn ($a) => [$a->key, $a->permission], $open[0]->actions))->toBe([['received', 'afina_capture'], ['no_money', null]])
        ->and($open[0]->actions[0]->inputs[0]->options)->toContain('cash', 'bank_invoice')
        ->and(fn () => $reviews->resolve($open[0]->id, 'manager:1', ''))->toThrow(ReviewException::class);

    $reviews->resolveWithInputs($open[0]->id, 'received', 'manager:1', 'cash in the till', ['method' => 'cash', 'paid_on' => afinaDaysAgo(3), 'transaction_ref' => 'Z-0042']);
    afinaShopScan();
    $this->app->make('events')->dispatch('sCommerce.PaymentStatusChanged', [['paymentId' => $row]]);
    $captures = afinaShopCaptures();
    $payment = DB::table('afina_payments')->where('provider', ShopPayments::SOURCE)->first();

    expect($captures)->toHaveCount(1)
        ->and($captures[0])->toMatchArray(['provider_ref' => 'ledger:' . $row, 'method_code' => 'cash', 'amount_minor' => 4990])
        ->and(DB::table('afina_events')->where('event_type', 'PaymentCaptured')->value('occurred_at'))->toStartWith(afinaDaysAgo(3) . ' 12:00:00')
        ->and(json_decode($payment->context, true)['actorId'])->toBe('manager:1')
        ->and($reviews->openCount())->toBe(0)
        ->and((array) DB::table(ManualMoney::TABLE)->first(['state', 'basis', 'transaction_ref', 'paid_on', 'decision', 'reason', 'payment_uuid']))
        ->toBe(['state' => 'captured', 'basis' => 'paid_flag', 'transaction_ref' => 'Z-0042', 'paid_on' => afinaDaysAgo(3), 'decision' => 'received',
            'reason' => 'cash in the till', 'payment_uuid' => $payment->uuid]);
})->with(['status', 'turned', 'bulk']);

it('takes the day of a receipt in the time zone of the business, else at the website', function (?string $business, string $day, string $zone) {
    afinaShopMethod('cash');
    afinaShopScan();
    afinaBusinessZone($business);
    // 1 January 00:30 in Bratislava, 31 December 15:30 in Los Angeles.
    Carbon::setTestNow('2026-12-31 23:30:00');

    try {
        AfinaTestCore::$config['site_timezone'] = 'Europe/Bratislava';
        $order = afinaBridgeOrder();
        $form = $this->app->make(ManualReceipts::class)->form($order, 'en');
        $recorded = afinaManualReceipt($order, '10.00', 'cash');
        $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $recorded['payment'], 'orderId' => $order->id]]);

        $counted = new DateTimeImmutable((string) DB::table('afina_transactions')->value('occurred_at'), new DateTimeZone('UTC'));

        expect($form['today'])->toBe($day)
            ->and((array) DB::table(ManualMoney::TABLE)->first(['paid_on', 'day_zone']))->toBe(['paid_on' => $day, 'day_zone' => $zone])
            ->and((array) DB::table('afina_transactions')->first(['day_zone', 'day_zone_from']))->toBe(['day_zone' => $zone, 'day_zone_from' => 'recorded'])
            ->and(\Elcreator\aFina\Support\SiteDay::of($counted, $zone))->toBe($day)
            ->and($counted <= Carbon::now())->toBeTrue();

        // The day after the one in that zone has not begun.
        $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        expect(afinaReceiptRefusal(fn () => $this->app->make(ManualReceipts::class)->record((int) $order->id, '1.00', 'cash', '', str_repeat('c', 32), 7, $next)))->toBe('date');
    } finally {
        unset(AfinaTestCore::$config['site_timezone']);
    }
})->with([[null, '2027-01-01', 'Europe/Bratislava'], ['America/Los_Angeles', '2026-12-31', 'America/Los_Angeles'], ['Pacific/Auckland', '2027-01-01', 'Pacific/Auckland']]);

it('keeps the time zone in which a person told the day of the money', function (?string $business) {
    afinaShopMethod('cash');
    afinaShopScan();

    try {
        AfinaTestCore::$config['site_timezone'] = 'America/New_York';
        afinaPaidFlagRow(afinaBridgeOrder());
        afinaShopScan();
        $zones = static fn (string $table): array => (array) DB::table($table)->first(['day_zone', 'day_zone_from']);
        $held = $zones(ManualMoney::TABLE);
        // The day is told after the website moved, so in the new zone, or in that of the business.
        AfinaTestCore::$config['site_timezone'] = 'Europe/Bratislava';
        afinaBusinessZone($business);
        $reviews = afinaPaidFlags();
        $reviews->resolveWithInputs($reviews->open(1)[0]->id, 'received', 'manager:1', '', ['method' => 'cash', 'paid_on' => afinaDaysAgo(3), 'transaction_ref' => '']);

        expect($held)->toBe(['day_zone' => 'America/New_York', 'day_zone_from' => 'recorded'])
            ->and($zones(ManualMoney::TABLE))->toBe(['day_zone' => $business ?? 'Europe/Bratislava', 'day_zone_from' => 'recorded'])
            ->and($zones('afina_transactions'))->toBe($zones(ManualMoney::TABLE));
    } finally {
        unset(AfinaTestCore::$config['site_timezone']);
    }
})->with([null, 'America/Los_Angeles']);

it('keeps a paid status declined as no money out for good', function () {
    afinaShopScan();
    $order = afinaBridgeOrder();
    afinaPaidFlagRow($order);
    $reviews = afinaPaidFlags();
    $id = $reviews->open(1)[0]->id;
    $reviews->resolveWith($id, 'no_money', 'manager:1', '');
    afinaShopScan();

    expect(afinaShopCaptures())->toBe([])
        ->and($reviews->openCount())->toBe(0)
        ->and(DB::table(ManualMoney::TABLE)->value('state'))->toBe('declined')
        ->and(DB::table(ManualMoney::TABLE)->value('reason'))->toBeNull()
        // The page shown before the decision.
        ->and(fn () => $reviews->resolveWith($id, 'no_money', 'manager:1', ''))->toThrow(ReviewException::class);
});

it('refuses money received without a method or a day, and closes the review when the shop takes the status back', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    afinaShopScan();
    $order = afinaBridgeOrder();
    $row = afinaPaidFlagRow($order);
    $reviews = afinaPaidFlags();
    $id = $reviews->open(1)[0]->id;
    $refused = static function (array $inputs) use ($reviews, $id): ?string {
        try {
            $reviews->resolveWithInputs($id, 'received', 'manager:1', '', $inputs);
        } catch (ReviewException $e) {
            return $e->getMessage();
        }

        return null;
    };

    expect($refused(['method' => 'wire', 'paid_on' => afinaDaysAgo(3)]))->toBe('Choose how it was paid.')
        ->and($refused(['method' => 'cash', 'paid_on' => Carbon::now()->addDays(3)->format('Y-m-d')]))->toContain('the day the money was received')
        ->and($refused(['method' => 'cash', 'paid_on' => Carbon::now()->addDay()->format('Y-m-d')]))->toContain('the day the money was received')
        ->and(ManualMoney::validDate(Carbon::now()->format('Y-m-d')))->toBeTrue()
        ->and($refused(['method' => 'cash', 'paid_on' => afinaDaysAgo(3), 'transaction_ref' => "a\nb"]))->toContain('one line')
        ->and($reviews->openCount())->toBe(1);

    // Marked unpaid again in the shop.
    DB::table('s_order_payments')->where('id', $row)->update(['status' => 'pending']);
    $this->app->make('events')->dispatch('sCommerce.PaymentStatusChanged', [['paymentId' => $row]]);

    expect($reviews->openCount())->toBe(0)
        ->and(DB::table(ManualMoney::TABLE)->value('state'))->toBe('withdrawn')
        ->and(afinaShopCaptures())->toBe([]);

    // Marked paid again: the question is asked again, under a new revision.
    DB::table('s_order_payments')->where('id', $row)->update(['status' => 'captured']);
    $this->app->make('events')->dispatch('sCommerce.PaymentStatusChanged', [['paymentId' => $row]]);

    expect($reviews->openCount())->toBe(1)
        ->and($reviews->open(1)[0]->id)->not->toBe($id)
        ->and(afinaShopCaptures())->toBe([]);
});

it('counts a paid status at once when the shop is set to', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.paid_status', 'capture');
    afinaShopScan();
    $order = afinaBridgeOrder();
    afinaPaidFlagRow($order);

    expect(afinaShopCaptures())->toHaveCount(1)
        ->and(afinaPaidFlags()->openCount())->toBe(0);
});

it('records the day, the reference and who recorded a receipt, and refuses a wrong day or reference', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash', 'transfer']);
    afinaShopScan();
    $order = afinaBridgeOrder(cost: '100.00');
    $receipts = $this->app->make(ManualReceipts::class);
    $cash = $receipts->record((int) $order->id, '40.00', 'cash', '', AFINA_RECEIPT_NONCE, 7);
    $wire = $receipts->record((int) $order->id, '60.00', 'transfer', '', str_repeat('b', 32), 7, afinaDaysAgo(4), 'SK31 1200 0000 ref 77');

    foreach ([$cash, $wire] as $recorded) {
        $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $recorded['payment'], 'orderId' => $order->id]]);
    }

    $events = DB::table('afina_events')->where('event_type', 'PaymentCaptured')->orderBy('stream_seq')->pluck('occurred_at')->all();
    $manual = DB::table(ManualMoney::TABLE)->orderBy('id')->get(['ledger_row_id', 'basis', 'method_code', 'transaction_ref', 'paid_on', 'actor', 'state'])
        ->map(static fn ($r) => (array) $r)->all();

    expect(json_decode(DB::table('s_order_payments')->where('id', $wire['payment'])->value('metadata'), true))
        ->toMatchArray(['method_code' => 'transfer', 'paid_on' => afinaDaysAgo(4), 'transaction_ref' => 'SK31 1200 0000 ref 77', 'recorded_by' => 7])
        ->and($events[1])->toStartWith(afinaDaysAgo(4) . ' 12:00:00')
        ->and(substr($events[0], 0, 10))->toBe(Carbon::now()->utc()->format('Y-m-d'))
        ->and($manual)->toBe([
            ['ledger_row_id' => $cash['payment'], 'basis' => 'recorded', 'method_code' => 'cash', 'transaction_ref' => null, 'paid_on' => Carbon::now()->format('Y-m-d'), 'actor' => 'manager:7', 'state' => 'captured'],
            ['ledger_row_id' => $wire['payment'], 'basis' => 'recorded', 'method_code' => 'transfer', 'transaction_ref' => 'SK31 1200 0000 ref 77', 'paid_on' => afinaDaysAgo(4), 'actor' => 'manager:7', 'state' => 'captured'],
        ])
        // The same form again with another day or reference: the first answer may have been lost.
        ->and(afinaReceiptRefusal(fn () => $receipts->record((int) $order->id, '60.00', 'transfer', '', str_repeat('b', 32), 7, afinaDaysAgo(5), 'SK31 1200 0000 ref 77')))->toBe('repeated')
        ->and(afinaReceiptRefusal(fn () => $receipts->record((int) $order->id, '1.00', 'cash', '', str_repeat('c', 32), 7, Carbon::now()->addDays(3)->format('Y-m-d'))))->toBe('date')
        ->and(afinaReceiptRefusal(fn () => $receipts->record((int) $order->id, '1.00', 'cash', '', str_repeat('c', 32), 7, '2026-02-30')))->toBe('date')
        ->and(afinaReceiptRefusal(fn () => $receipts->record((int) $order->id, '1.00', 'cash', '', str_repeat('c', 32), 7, '', str_repeat('x', 192))))->toBe('reference');
});

/** The same money as the accountant records it in an accounting service, applied to the invoice of the order. */
function afinaZohoCopy(FakeOrder $order, string $remoteId, int $minor, ?string $reference): Elcreator\aFina\Finance\External\AdoptionResult
{
    $app = Container::getInstance();
    $app->make(ProviderRegistry::class)->registerInternalSource('zoho');
    $app->make(Elcreator\aFina\References\ExternalReferenceRepository::class)->attach(new Elcreator\aFina\References\ReferenceBinding(
        new Elcreator\aFina\References\ReferenceQuery('zoho', 'invoice', 'order', (string) $order->id, 'zoho-1', 'live', 'scommerce'), 'inv-' . $order->id));
    $target = new Elcreator\aFina\Finance\External\AdoptionTarget(new OrderIdentity('live', 'scommerce', (string) $order->id), 'org-1', 'EUR', 10000,
        new Elcreator\aFina\References\ExternalIdentity('zoho', 'invoice', 'inv-' . $order->id, 'zoho-1', 'live'));

    return $app->make(Elcreator\aFina\Finance\External\ExternalMoneyLedger::class)->observe(new Elcreator\aFina\Finance\External\ExternalMovement(
        'zoho', 'zoho-1', 'live', 'org-1', 'payment', $remoteId, new Money($minor, 'EUR'), [$target], reference: $reference));
}

it('counts a transfer recorded in the shop once when the accountant books it in the accounting service later', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash', 'transfer']);
    afinaShopScan();
    $order = afinaBridgeOrder(cost: '100.00');
    $receipts = $this->app->make(ManualReceipts::class);
    $cash = $receipts->record((int) $order->id, '30.00', 'cash', '', AFINA_RECEIPT_NONCE, 7);
    $wire = $receipts->record((int) $order->id, '70.00', 'transfer', '', str_repeat('b', 32), 7, afinaDaysAgo(1), 'SK-VS 4711');

    foreach ([$cash, $wire] as $recorded) {
        $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $recorded['payment'], 'orderId' => $order->id]]);
    }

    $transfer = afinaZohoCopy($order, 'zp-1', 7000, 'sk-vs4711');
    // The cash, booked by the accountant without the slip number: only the amount fits.
    $till = afinaZohoCopy($order, 'zp-2', 3000, null);
    $payments = DB::table('afina_payments')->orderBy('id')->get(['uuid', 'provider']);

    expect($transfer->status)->toBe('matched')
        ->and($transfer->paymentId)->toBe($payments[1]->uuid)
        ->and($till->code)->toBe('EXTERNAL_MONEY_RECORDED')
        ->and($payments->pluck('provider')->all())->toBe(['scommerce', 'scommerce'])
        ->and(afinaShopCaptures())->toHaveCount(2)
        ->and($this->app->make(Elcreator\aFina\Finance\External\ExternalOrigins::class)->mayExport('zoho-1', $payments[1]->uuid))->toBeFalse()
        ->and($this->app->make(Elcreator\aFina\Finance\External\ExternalOrigins::class)->mayExport('zoho-1', $payments[0]->uuid))->toBeTrue();
});

it('takes no second receipt or paid status for money adopted from the accounting service first', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['transfer']);
    afinaShopScan();
    $order = afinaBridgeOrder(cost: '100.00');
    $adopted = afinaZohoCopy($order, 'zp-1', 10000, 'VS 1');
    afinaBridgeWorker()->run(100);

    expect($adopted->status)->toBe('adopted')
        ->and($this->app->make(ManualReceipts::class)->outstanding($order->fresh()))->toBe(0)
        ->and(afinaReceiptRefusal(fn () => afinaManualReceipt($order, '100.00', 'transfer')))->toBe('too_much')
        ->and(DB::table('afina_payments')->count())->toBe(1);
});

it('never refunds again what a person recorded in the shop as refunded outside aFina, and counts it once the provider reports it', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [, $order, $paymentId] = afinaBridgePaid();
    // sCommerce's "record external refund": money returned in the provider's dashboard, recorded on the capture's row.
    (new PaymentFlow())->record($order, new LedgerEntry('refund', 'refunded', 20.00, 'EUR', 'mock-live', 're_dash_1', 'cap_' . $order->id,
        ['reason' => 'returned in the dashboard', 'external_refund' => true]));
    $refund = fn (string $amount, string $key) => $this->app->make(PaymentRefunder::class)->refund(new RefundInstruction($paymentId, Money::fromDecimalString($amount, 'EUR'), $key, 'manager:42'));
    $refused = static function (callable $call): ?string {
        try {
            $call();
        } catch (Elcreator\aFina\Finance\Refunds\RefundRefusedException $e) {
            return $e->reason;
        }

        return null;
    };

    expect($refused(fn () => $refund('49.90', 'k1')))->toBe('exceeds_refundable')
        ->and(afinaFinanceMock()->refunds)->toBe([]);

    $refund('29.90', 'k2');
    // The provider reports the dashboard refund later: Finance has it now, and it is not taken off twice.
    afinaFinanceDeliver(afinaFinanceBody('evt_dash_ext', 'refund.succeeded', $paymentId, ['refund_id' => 're_dash_1', 'capture_id' => 'cap_' . $order->id, 'amount_minor' => 2000], true), 'live');
    afinaBridgeWorker()->run(100);

    expect(afinaFinanceMock()->refunds)->toHaveCount(1)
        ->and((int) DB::table('afina_payments')->where('uuid', $paymentId)->value('refunded_minor'))->toBe(4990)
        ->and($this->app->make(ManualMoney::class)->refundedOutside(DB::table('afina_payments')->where('uuid', $paymentId)->first()))->toBe([])
        ->and(DB::table('s_order_payments')->where('order_id', $order->id)->where('kind', 'refund')->count())->toBe(2)
        ->and($refused(fn () => $refund('0.01', 'k3')))->toBe('exceeds_refundable');
});

it('counts an outside refund only against the payment whose capture it returns, not another payment of the order through the same provider', function () {
    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_refund'];
    [, $order, $paymentId] = afinaBridgePaid();
    (new PaymentFlow())->record($order, new LedgerEntry('refund', 'refunded', 20.00, 'EUR', 'mock-live', 're_dash_2', 'cap_' . $order->id,
        ['reason' => 'returned in the dashboard', 'external_refund' => true]));
    // A second aFina payment of the same order through the same provider, with a capture of its own.
    $first = (array) DB::table('afina_payments')->where('uuid', $paymentId)->first();
    unset($first['id']);
    $other = DB::table('afina_payments')->insertGetId(array_merge($first, ['uuid' => (string) \Illuminate\Support\Str::uuid(), 'create_operation_key' => 'other-op']));
    $capture = (array) DB::table('afina_transactions')->where('payment_id', DB::table('afina_payments')->where('uuid', $paymentId)->value('id'))
        ->where('type', 'capture')->first();
    unset($capture['id']);
    DB::table('afina_transactions')->insert(array_merge($capture, ['payment_id' => $other, 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'fact_id' => (string) \Illuminate\Support\Str::uuid(), 'event_id' => (string) \Illuminate\Support\Str::uuid(), 'provider_fact_id' => 'cap_other']));
    $money = $this->app->make(ManualMoney::class);

    expect($money->refundedOutside(DB::table('afina_payments')->where('uuid', $paymentId)->first()))->toBe(['cap_' . $order->id => 2000])
        ->and($money->refundedOutside(DB::table('afina_payments')->where('id', $other)->first()))->toBe([]);
});

it('lists captures counted from a paid status earlier, a bounded page at a time and without changing them', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.paid_status', 'capture');
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    afinaShopScan();
    $first = afinaPaidFlagRow(afinaBridgeOrder());
    $receipt = afinaManualReceipt(afinaBridgeOrder(), '49.90', 'cash');
    $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $receipt['payment']]]);
    $second = afinaPaidFlagRow(afinaBridgeOrder(), 'bulk');
    $money = $this->app->make(ManualMoney::class);
    DB::table('afina_payments')->update(['created_ts' => 1798759800, 'day_zone' => 'Europe/Bratislava', 'day_zone_from' => 'recorded']);
    DB::table('afina_transactions')->where('type', 'capture')->update(['occurred_at' => '2026-12-31 23:30:00.000']);
    $page = $money->earlier(1);
    $rest = $money->earlier(50, (int) $page['next']);

    expect(array_column($page['rows'], 'ledger_row'))->toBe([$first])
        ->and($page['rows'][0])->toMatchArray(['amount' => '49.90 EUR', 'method' => 'manual',
            'captured_at' => '2027-01-01 00:30:00', 'zone' => 'Europe/Bratislava', 'zone_from' => 'recorded'])
        ->and($page['next'])->not->toBeNull()
        ->and(array_column($rest['rows'], 'ledger_row'))->toBe([$second])
        ->and($rest['next'])->toBeNull()
        ->and(DB::table('afina_payments')->count())->toBe(3);
});

it('matches a part of an order recorded in the shop with the accounting service by reference, and asks on an equal amount only', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash', 'transfer']);
    afinaShopScan();
    $order = afinaBridgeOrder(cost: '100.00');
    $receipts = $this->app->make(ManualReceipts::class);
    $wire = $receipts->record((int) $order->id, '50.00', 'transfer', '', str_repeat('b', 32), 7, afinaDaysAgo(1), 'VS 815');
    $cash = $receipts->record((int) $order->id, '20.00', 'cash', '', AFINA_RECEIPT_NONCE, 7);

    foreach ([$wire, $cash] as $recorded) {
        $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $recorded['payment'], 'orderId' => $order->id]]);
    }

    // Both would fit what the order still owes, and would be adopted as new money without the match.
    $transfer = afinaZohoCopy($order, 'zp-1', 5000, 'vs815');
    $till = afinaZohoCopy($order, 'zp-2', 2000, null);

    expect($transfer->status)->toBe('matched')
        ->and($till->code)->toBe('EXTERNAL_MONEY_RECORDED')
        ->and(DB::table('afina_payments')->count())->toBe(2);
});

it('refuses money received for an order marked paid once the accounting service paid it in aFina meanwhile', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['transfer']);
    afinaShopScan();
    $order = afinaBridgeOrder(cost: '100.00');
    afinaShopRow($order, ['amount' => 100.00, 'metadata' => ['admin_override' => ['manager_user_id' => 5]]]);
    $reviews = afinaPaidFlags();
    $id = $reviews->open(1)[0]->id;
    // The accountant booked the transfer; the order is not paid in aFina yet, so it is adopted.
    $adopted = afinaZohoCopy($order, 'zp-1', 10000, null);

    expect($adopted->status)->toBe('adopted')
        ->and(fn () => $reviews->resolveWithInputs($id, 'received', 'manager:1', '', ['method' => 'transfer', 'paid_on' => afinaDaysAgo(1)]))
        ->toThrow(ReviewException::class, 'more than it costs');

    $reviews->resolveWith($id, 'no_money', 'manager:1', 'booked by the accountant');

    expect(DB::table('afina_payments')->count())->toBe(1)
        ->and($reviews->openCount())->toBe(0);
});

it('refuses money received when the shop changed the payment\'s amount since the review was shown, and asks on the new one', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['transfer']);
    afinaShopScan();
    $order = afinaBridgeOrder(cost: '100.00');
    afinaShopRow($order, ['amount' => 60.00, 'metadata' => ['admin_override' => ['manager_user_id' => 5]]]);
    $reviews = afinaPaidFlags();
    $shown = $reviews->open(1)[0]->id;
    DB::table('s_order_payments')->update(['amount' => 150.00]);
    // Each attempt reads the review again, as the manager does after a refusal.
    $received = static fn () => $reviews->resolveWithInputs($reviews->open(1)[0]->id, 'received', 'manager:1', '', ['method' => 'transfer', 'paid_on' => afinaDaysAgo(1)]);

    expect($received)->toThrow(ReviewException::class, 'changed the amount')
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(DB::table(ManualMoney::TABLE)->value('amount_minor'))->toBe(15000)
        ->and($reviews->open(1)[0]->id)->not->toBe($shown)
        // The new amount is more than the order costs: the balance check sees it now.
        ->and($received)->toThrow(ReviewException::class, 'more than it costs');

    DB::table('s_order_payments')->update(['amount' => 100.00]);

    expect($received)->toThrow(ReviewException::class, 'changed the amount');

    $received();

    expect(DB::table('afina_payments')->value('captured_minor'))->toBe(10000);
});

it('never dates a payment ahead of now', function () {
    $now = Carbon::now();

    expect(ManualMoney::occurredAt($now->copy()->addDay()->format('Y-m-d'), $now))->toBe(Elcreator\aFina\Events\Timestamp::format($now))
        ->and(ManualMoney::occurredAt(afinaDaysAgo(2), $now))->toBe(afinaDaysAgo(2) . 'T12:00:00.000Z');
});

it('lets only a manager with the capture permission say a paid status was received through the review tool', function () {
    require_once __DIR__ . '/../mcp.php';
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    afinaShopScan();
    afinaPaidFlagRow(afinaBridgeOrder());
    $args = ['source' => ManualMoneyReviews::KEY, 'id' => afinaPaidFlags()->open(1)[0]->id, 'action' => 'received',
        'inputs' => ['method' => 'cash', 'paid_on' => afinaDaysAgo(1)], 'reason' => 'till count', 'confirm' => true];

    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE]);
    $refused = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewActTool::class, $args);

    expect($refused['ok'])->toBeFalse()->and(json_encode($refused))->toContain('afina_capture')->and(afinaShopCaptures())->toBe([]);

    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE, Elcreator\aFina\Security\Permissions::CAPTURE]);
    $done = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewActTool::class, $args);

    expect($done['ok'])->toBeTrue()
        ->and(afinaShopCaptures())->toHaveCount(1)
        ->and(DB::table(ManualMoney::TABLE)->value('decided_by'))->toContain((string) AFINA_MCP_MANAGER)
        ->and(DB::table(ManualMoney::TABLE)->value('reason'))->toBe('till count');
});

/**
 * Money a manager gave back and recorded in the shop for the method of ledger row $paidRow: sCommerce's "Record return"
 * (a refund row naming no payment), or with $parented its "record external refund" against that very row.
 */
function afinaShopRefund(FakeOrder $order, int $paidRow, float $amount, string $ref, bool $report = true, bool $parented = false): int
{
    $paid = DB::table('s_order_payments')->where('id', $paidRow)->first();
    $id = (int) (new PaymentFlow())->record($order, new LedgerEntry('refund', 'refunded', $amount, 'EUR', (string) $paid->provider, $ref,
        $parented ? (string) $paid->provider_ref : null, $parented ? ['reason' => 'returned goods', 'external_refund' => true] : ['note' => 'returned goods']))->payment->id;
    $now = Carbon::now()->format('Y-m-d H:i:s');
    DB::table('s_order_payments')->where('id', $id)->update(['created_at' => $now, 'updated_at' => $now]);

    if ($report) {
        Container::getInstance()->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $id, 'orderId' => $order->getKey()]]);
    }

    return $id;
}

/** @return list<array<string, mixed>> */
function afinaShopRefunds(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentRefunded')->orderBy('stream_seq')->pluck('payload')
        ->map(static fn ($p) => json_decode($p, true))->filter(static fn ($p) => $p['provider'] === ShopPayments::SOURCE)->values()->all();
}

function afinaShopCash(FakeOrder $order): int
{
    return Container::getInstance()->make(Elcreator\aFina\Finance\External\ExternalMoneyLedger::class)
        ->position(new OrderIdentity('live', 'scommerce', (string) $order->id), 'EUR', 10000)->cashMinor;
}

/** A cash receipt of 100.00 recorded in the shop and counted in Finance: [order, ledger row]. */
function afinaShopCashReceipt(bool $report = true): array
{
    afinaShopScan();
    afinaAdvance(60);
    $order = afinaBridgeOrder(cost: '100.00', extra: ['payment_info' => ['method' => 'cash']]);
    $row = afinaShopRow($order, ['kind' => 'final', 'amount' => 100.00, 'provider' => 'cash', 'ref' => "receive/{$order->id}/abc"], $report);

    return [$order, $row];
}

it('counts a partial and then the full refund of a cash receipt recorded in the shop, once, with no second ledger row', function () {
    [$order, $row] = afinaShopCashReceipt();
    $partial = afinaShopRefund($order, $row, 30.00, "return/{$order->id}/a", report: false);

    expect(afinaShopScan())->toBe(1);
    $refunds = afinaShopRefunds();
    expect($refunds)->toHaveCount(1)
        ->and($refunds[0])->toMatchArray(['provider_ref' => 'ledger:' . $partial, 'parent_provider_ref' => 'ledger:' . $row, 'amount_minor' => 3000,
            'currency' => 'EUR', 'method_code' => 'cash', 'reason' => '', 'environment' => 'live'])
        ->and((int) DB::table('afina_payments')->where('provider', ShopPayments::SOURCE)->value('refunded_minor'))->toBe(3000)
        ->and(afinaShopCash($order))->toBe(7000);

    // The ledger consumer takes it, and writes nothing: the shop's row is the refund.
    afinaBridgeWorker()->run(100);
    expect(afinaBridgeLedger($order->id))->toBe([['final', 'captured', '100.00', 'cash', "receive/{$order->id}/abc"], ['refund', 'refunded', '30.00', 'cash', "return/{$order->id}/a"]])
        ->and(DB::table('afina_deliveries')->where('consumer_id', LedgerSubscriber::ID)->pluck('status')->unique()->all())->toBe(['succeeded']);

    // The rest, against the row through the API, reported by sCommerce's event; scans and events again change nothing.
    afinaShopRefund($order, $row, 70.00, 'ret-2', parented: true);
    $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $partial]]);
    afinaShopScan();
    afinaAdvance(400);
    afinaShopScan();

    expect(array_column(afinaShopRefunds(), 'amount_minor'))->toBe([3000, 7000])
        ->and(array_column(afinaShopRefunds(), 'reason'))->toBe(['', 'returned goods'])
        ->and(DB::table('afina_refunds')->count())->toBe(2)
        ->and(afinaShopCash($order))->toBe(0)
        ->and($this->log->records)->toBe([]);
});

it('skips a PaymentRefunded of the shop in the ledger consumer, which would refund the order twice', function () {
    $order = afinaBridgeOrder();
    $event = new IntegrationEvent(IntegrationEvent::newId(), 'PaymentRefunded', 1, 'afina', 'payment', (string) \Illuminate\Support\Str::uuid(), null,
        '2026-12-06T09:59:00.000Z', '2026-12-06T10:00:00.000Z', AFINA_FINANCE_CORRELATION, null, [
            'provider' => ShopPayments::SOURCE, 'provider_ref' => 'ledger:9', 'parent_provider_ref' => 'ledger:8', 'amount_minor' => 1000, 'currency' => 'EUR',
            'environment' => 'live', 'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => (string) $order->getKey(), 'amount_minor' => 1000]],
        ]);
    $outcome = $this->app->make(LedgerSubscriber::class)->handle($event);

    expect($outcome->kind)->toBe('succeeded')
        ->and($outcome->receipt)->toBe(['skipped' => 'shop_refund'])
        ->and(afinaBridgeLedger($order->id))->toBe([]);
});

it('records a refund the scan meets before its capture after the capture', function (bool $parented) {
    [$order, $row] = afinaShopCashReceipt(report: false);
    $refund = afinaShopRefund($order, $row, 30.00, 'ret-1', report: false, parented: $parented);
    // The capture row was touched after its refund, so the scan reads the refund first.
    afinaAdvance(5);
    DB::table('s_order_payments')->where('id', $row)->update(['updated_at' => Carbon::now()->format('Y-m-d H:i:s')]);

    afinaShopScan();

    expect(array_column(afinaShopCaptures(), 'provider_ref'))->toBe(['ledger:' . $row])
        ->and(array_column(afinaShopRefunds(), 'provider_ref'))->toBe(['ledger:' . $refund]);
})->with(['a return' => false, 'a refund of the row' => true]);

it('leaves alone a refund recorded before the baseline, also of a capture it counted', function () {
    [$order, $row] = afinaShopCashReceipt();
    $off = afinaShopImport(enabled: false);
    $refund = afinaShopRefund($order, $row, 30.00, 'ret-1', report: false);
    // Switched off meanwhile: what the shop has now stays out.
    $off->scan();
    afinaAdvance(60);
    $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $refund]]);
    afinaShopScan();

    expect(afinaShopCaptures())->toHaveCount(1)
        ->and(afinaShopRefunds())->toBe([])
        ->and(afinaShopCash($order))->toBe(10000);
});

it('leaves a refund of a payment aFina did not count to the shop', function () {
    afinaShopScan();
    afinaAdvance(60);
    $order = afinaBridgeOrder(cost: '100.00');
    $row = afinaShopRow($order, ['kind' => 'final', 'amount' => 100.00, 'provider' => 'stripe-live', 'ref' => 'pi_1', 'metadata' => ['afina_payment_id' => 'x']]);
    afinaShopRefund($order, $row, 30.00, 're_1', parented: true);
    afinaShopScan();

    expect(afinaShopRefunds())->toBe([]);
});

it('opens a review for a refund above what the capture still holds, changes nothing in Finance and goes on', function (bool $parented) {
    [$order, $row] = afinaShopCashReceipt();
    afinaShopRefund($order, $row, 30.00, 'ret-1');
    $above = afinaShopRefund($order, $row, 90.00, 'ret-2', report: false, parented: $parented);
    $next = afinaShopRow(afinaBridgeOrder(), report: false);

    afinaShopScan();
    afinaShopScan();
    $open = afinaPaidFlags()->open(1);

    expect(array_column(afinaShopRefunds(), 'amount_minor'))->toBe([3000])
        ->and(array_column(afinaShopCaptures(), 'provider_ref'))->toBe(['ledger:' . $row, 'ledger:' . $next])
        ->and(afinaShopCash($order))->toBe(7000)
        ->and($open)->toHaveCount(1)
        ->and($open[0]->code)->toBe(ManualMoney::CODE_REFUND_ABOVE)
        ->and($open[0]->details)->toMatchArray(['ledger_row' => (string) $above, 'amount' => '90.00 EUR', 'captured' => '100.00 EUR', 'refunded' => '30.00 EUR', 'still_holds' => '70.00 EUR'])
        ->and(array_column($open[0]->actions, 'key'))->toBe([ManualMoney::HANDLED])
        ->and(array_column($this->log->records, 'message'))->toBe(['aFina did not record a sCommerce refund above what its payment still holds.']);

    // A person deals with it outside Finance: nothing is recorded, now or by a later scan.
    afinaPaidFlags()->resolveWith($open[0]->id, ManualMoney::HANDLED, 'manager:5', 'booked by the accountant');
    afinaAdvance(400);
    $this->app->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $above]]);
    afinaShopScan();

    expect(afinaPaidFlags()->open(1))->toBe([])
        ->and(DB::table(ManualMoney::TABLE)->where('ledger_row_id', $above)->value('state'))->toBe(ManualMoney::DECLINED)
        ->and(afinaShopRefunds())->toHaveCount(1)
        ->and(afinaShopCash($order))->toBe(7000)
        ->and(fn () => afinaPaidFlags()->resolveWith($open[0]->id, ManualMoney::NO_MONEY, 'manager:5', ''))->toThrow(Elcreator\aFina\Review\ReviewException::class);
})->with(['a return' => false, 'a refund of the row' => true]);

it('takes a return of the method from the oldest of its payments that holds all of it, and asks for one spread over two', function () {
    [$order, $first] = afinaShopCashReceipt();
    DB::table('s_orders')->where('id', $order->id)->update(['cost' => '150.00']);
    $second = afinaShopRow($order, ['kind' => 'final', 'amount' => 50.00, 'provider' => 'cash', 'ref' => "receive/{$order->id}/def"]);
    afinaShopRefund($order, $first, 80.00, "return/{$order->id}/a");
    afinaShopRefund($order, $first, 40.00, "return/{$order->id}/b");
    $spread = afinaShopRefund($order, $first, 25.00, "return/{$order->id}/c");

    expect(array_map(static fn ($r) => [$r['parent_provider_ref'], $r['amount_minor']], afinaShopRefunds()))->toBe([['ledger:' . $first, 8000], ['ledger:' . $second, 4000]])
        ->and(afinaPaidFlags()->open(1)[0]->details)->toMatchArray(['ledger_row' => (string) $spread, 'amount' => '25.00 EUR', 'still_holds' => '20.00 EUR']);
});

it('takes a return from the oldest payment in the shop, also when Finance counted a later one first', function () {
    [$order, $first] = afinaShopCashReceipt(report: false);
    DB::table('s_orders')->where('id', $order->id)->update(['cost' => '150.00']);
    // Reported at once, while the scan meets the first one only later.
    $second = afinaShopRow($order, ['kind' => 'final', 'amount' => 50.00, 'provider' => 'cash', 'ref' => "receive/{$order->id}/def"]);
    afinaShopScan();
    expect(array_column(afinaShopCaptures(), 'provider_ref'))->toBe(['ledger:' . $second, 'ledger:' . $first]);

    afinaShopRefund($order, $first, 40.00, "return/{$order->id}/a");

    expect(array_column(afinaShopRefunds(), 'parent_provider_ref'))->toBe(['ledger:' . $first]);
});

it('opens a review for a return the counted payment cannot hold when the other payment of the method will never be counted for it', function (string $other) {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    [$order, $first] = afinaShopCashReceipt();
    DB::table('s_orders')->where('id', $order->id)->update(['cost' => '150.00']);
    $flag = ['kind' => 'final', 'amount' => 50.00, 'provider' => 'cash', 'metadata' => ['admin_override' => ['manager_user_id' => 5, 'from' => 'pending', 'to' => 'captured']]];
    $second = afinaShopRow($order, $other === 'other currency' ? ['kind' => 'final', 'amount' => 50.00, 'provider' => 'cash', 'ref' => 'usd'] : $flag,
        report: !in_array($other, ['paid status the scan has not met', 'other currency'], true));

    if ($other === 'declined paid status') {
        afinaPaidFlags()->resolveWith(afinaPaidFlags()->open(1)[0]->id, ManualMoney::NO_MONEY, 'manager:5', '');
    }

    if ($other === 'other currency') {
        DB::table('s_order_payments')->where('id', $second)->update(['currency' => 'USD']);
        afinaShopScan();
        expect(afinaShopCaptures())->toHaveCount(2);
    }

    $return = afinaShopRefund($order, $first, 120.00, "return/{$order->id}/a");
    $open = collect(afinaPaidFlags()->open(1))->firstWhere('code', ManualMoney::CODE_REFUND_ABOVE);

    expect(afinaShopRefunds())->toBe([])
        ->and($open?->details)->toMatchArray(['ledger_row' => (string) $return, 'amount' => '120.00 EUR', 'still_holds' => '100.00 EUR'])
        ->and(afinaShopCash($order))->toBe(10000);

    // Received later: the return stays with the person who opened its review, never recorded besides.
    if ($other === 'held paid status') {
        $flag = collect(afinaPaidFlags()->open(1))->firstWhere('code', '!==', ManualMoney::CODE_REFUND_ABOVE);
        afinaPaidFlags()->resolveWithInputs($flag->id, ManualMoney::RECEIVED, 'manager:5', '', ['method' => 'cash', 'paid_on' => afinaDaysAgo(1)]);
        afinaShopScan();

        expect(afinaShopCaptures())->toHaveCount(2)
            ->and(afinaShopRefunds())->toBe([])
            ->and(array_column(afinaPaidFlags()->open(1), 'code'))->toBe([ManualMoney::CODE_REFUND_ABOVE]);
    }
})->with(['held paid status', 'paid status the scan has not met', 'declined paid status', 'other currency']);

it('chooses the payment of a return against what its payments hold once a concurrent refund is recorded', function () {
    [$order, $first] = afinaShopCashReceipt();
    DB::table('s_orders')->where('id', $order->id)->update(['cost' => '150.00']);
    $second = afinaShopRow($order, ['kind' => 'final', 'amount' => 50.00, 'provider' => 'cash', 'ref' => "receive/{$order->id}/def"]);
    $armed = true;
    // Another process returns 80.00 of the first payment right when this one reaches the order's lock.
    DB::listen(function ($query) use (&$armed, $first) {
        if ($armed && preg_match('/afina_order_money/', $query->sql)) {
            $armed = false;
            DB::transaction(fn () => $this->app->make(InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund(
                ShopPayments::SOURCE, 'other-process', 'ledger:' . $first, new Money(8000, 'EUR'))));
        }
    });
    $return = afinaShopRefund($order, $first, 40.00, "return/{$order->id}/a");

    expect(array_map(static fn ($r) => [$r['provider_ref'], $r['parent_provider_ref'], $r['amount_minor']], afinaShopRefunds()))
        ->toBe([['other-process', 'ledger:' . $first, 8000], ['ledger:' . $return, 'ledger:' . $second, 4000]])
        ->and(afinaPaidFlags()->open(1))->toBe([]);
});

it('records a return once when another process records it before this one holds the order lock', function (string $when, float $second, float $amount) {
    [$order, $first] = afinaShopCashReceipt();
    DB::table('s_orders')->where('id', $order->id)->update(['cost' => (string) (100 + $second)]);
    afinaShopRow($order, ['kind' => 'final', 'amount' => $second, 'provider' => 'cash', 'ref' => "receive/{$order->id}/def"]);
    $armed = true;
    $sql = [];
    // A scan records this very return from the first payment after the event checked it was not recorded yet.
    DB::listen(function ($query) use (&$armed, &$sql, $first, $when, $amount) {
        $sql[] = $query->sql;
        $hit = $when === 'lock' ? preg_match('/afina_order_money/', $query->sql)
            : preg_match('/^select exists.*afina_refunds.*idempotency_key/', $query->sql) && DB::transactionLevel() === 0;

        if ($armed && $hit) {
            $armed = false;
            $sql = [];
            $id = DB::table('s_order_payments')->where('kind', 'refund')->max('id');
            DB::transaction(fn () => $this->app->make(InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund(
                ShopPayments::SOURCE, 'ledger:' . $id, 'ledger:' . $first, new Money((int) round($amount * 100), 'EUR'))));
        }
    });
    $return = afinaShopRefund($order, $first, $amount, "return/{$order->id}/a");

    expect($armed)->toBeFalse()
        ->and(array_map(static fn ($r) => [$r['provider_ref'], $r['parent_provider_ref'], $r['amount_minor']], afinaShopRefunds()))
        ->toBe([['ledger:' . $return, 'ledger:' . $first, (int) round($amount * 100)]])
        ->and(afinaPaidFlags()->open(1))->toBe([])
        ->and(array_column($this->log->records, 'message'))->toBe([])
        // A balance moved under the lock: read by key with a lock, past a snapshot of MySQL (SQLite drops the "for update").
        ->and(count(preg_grep('/^select \* from [`"]?afina_refunds[`"]? where [`"]?idempotency_key[`"]? = \? limit 1( for update)?$/', $sql)) > 0)->toBe($when === 'lock');
})->with([
    'before it reads the payments' => 'read',
    'while it waits for the lock' => 'lock',
])->with([
    'no other payment holds it' => [50.00, 100.00],
    'another payment holds it' => [100.00, 60.00],
]);

it('records a return of a paid status once a person says the money was received', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    afinaShopScan();
    afinaAdvance(60);
    $order = afinaBridgeOrder();
    $row = afinaPaidFlagRow($order, 'turned');
    $return = afinaShopRefund($order, $row, 10.00, "return/{$order->id}/a");
    afinaShopScan();
    expect(afinaShopRefunds())->toBe([]);

    afinaPaidFlags()->resolveWithInputs(afinaPaidFlags()->open(1)[0]->id, ManualMoney::RECEIVED, 'manager:5', '', ['method' => 'cash', 'paid_on' => afinaDaysAgo(1)]);

    expect(array_column(afinaShopRefunds(), 'provider_ref'))->toBe(['ledger:' . $return])
        ->and(afinaShopCaptures())->toHaveCount(1);
});

it('closes reviews of rows the shop took back in the scan when their event was missed', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    [$order, $row] = afinaShopCashReceipt();
    $above = afinaShopRefund($order, $row, 120.00, 'ret-1');
    $flag = afinaPaidFlagRow(afinaBridgeOrder());
    expect(afinaPaidFlags()->open(1))->toHaveCount(2);

    afinaAdvance(5);
    $now = Carbon::now()->format('Y-m-d H:i:s');
    DB::table('s_order_payments')->where('id', $above)->update(['status' => 'canceled', 'updated_at' => $now]);
    DB::table('s_order_payments')->where('id', $flag)->update(['status' => 'pending', 'updated_at' => $now]);
    afinaShopScan();

    expect(afinaPaidFlags()->open(1))->toBe([])
        ->and(DB::table(ManualMoney::TABLE)->whereIn('ledger_row_id', [$above, $flag])->pluck('state')->unique()->all())->toBe([ManualMoney::WITHDRAWN])
        ->and(afinaShopRefunds())->toBe([])
        ->and(afinaShopCaptures())->toHaveCount(1);
});

it('counts a paid status only with the refunds the shop recorded of it, so a failure leaves the review open', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    afinaShopScan();
    afinaAdvance(60);
    $order = afinaBridgeOrder();
    $row = afinaPaidFlagRow($order, 'turned');
    $return = afinaShopRefund($order, $row, 10.00, "return/{$order->id}/a", report: false);
    // The scan goes past both rows long before anyone decides.
    afinaShopScan();
    afinaAdvance(400);
    afinaShopScan();
    $armed = true;
    DB::listen(static function ($query) use (&$armed) {
        if ($armed && preg_match('/^insert into [`"]?afina_refunds/i', $query->sql)) {
            $armed = false;

            throw new RuntimeException('connection lost');
        }
    });
    $decide = fn () => afinaPaidFlags()->resolveWithInputs(afinaPaidFlags()->open(1)[0]->id, ManualMoney::RECEIVED, 'manager:5', '', ['method' => 'cash', 'paid_on' => afinaDaysAgo(1)]);

    expect($decide)->toThrow(Elcreator\aFina\Review\ReviewException::class, 'nothing was recorded')
        ->and(afinaShopCaptures())->toBe([])
        ->and(afinaPaidFlags()->open(1))->toHaveCount(1);

    $decide();
    afinaShopScan();

    expect(array_column(afinaShopRefunds(), 'provider_ref'))->toBe(['ledger:' . $return])
        ->and(afinaShopCaptures())->toHaveCount(1)
        ->and(afinaShopCash($order))->toBe(3990);
});

it('closes the review of a refund above the capture by itself when the shop takes the refund back', function () {
    [$order, $row] = afinaShopCashReceipt();
    $above = afinaShopRefund($order, $row, 120.00, 'ret-1');
    expect(afinaPaidFlags()->open(1))->toHaveCount(1);

    DB::table('s_order_payments')->where('id', $above)->update(['status' => 'canceled']);
    $this->app->make('events')->dispatch('sCommerce.PaymentStatusChanged', [['paymentId' => $above]]);

    expect(afinaPaidFlags()->open(1))->toBe([])
        ->and(DB::table(ManualMoney::TABLE)->where('ledger_row_id', $above)->value('state'))->toBe(ManualMoney::WITHDRAWN)
        ->and(afinaShopRefunds())->toBe([]);
});

/** Runs $test with the website moved as EVO does it: the setting and the time zone of PHP. Give a callable to move it again. */
function afinaInSiteZone(string $zone, callable $test): mixed
{
    $before = [date_default_timezone_get(), AfinaTestCore::$config['site_timezone'] ?? null];
    $move = static function (string $zone): void {
        date_default_timezone_set($zone);
        AfinaTestCore::$config['site_timezone'] = $zone;
    };

    try {
        $move($zone);

        return $test($move);
    } finally {
        date_default_timezone_set($before[0]);
        AfinaTestCore::$config['site_timezone'] = $before[1];

        if ($before[1] === null) {
            unset(AfinaTestCore::$config['site_timezone']);
        }
    }
}

/** A receipt of the form; its ledger row has the site's clock time of now, which the stub ledger takes from the real clock. */
function afinaReceiptOn(string $paidOn, string $nonce = AFINA_RECEIPT_NONCE): int
{
    $id = Container::getInstance()->make(ManualReceipts::class)->record((int) afinaBridgeOrder()->id, '49.90', 'cash', '', $nonce, 7, $paidOn)['payment'];
    $now = Carbon::now()->format('Y-m-d H:i:s');
    DB::table('s_order_payments')->where('id', $id)->update(['captured_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

    return $id;
}

function afinaReportRow(int $id): void
{
    Container::getInstance()->make('events')->dispatch('sCommerce.PaymentRecorded', [['paymentId' => $id]]);
}

/** @return array<string, mixed> */
function afinaMisdatedCommand(array $input = []): array
{
    $app = Container::getInstance();
    $command = $app->make(\Elcreator\aFina\SCommerce\Console\ManualDaysCommand::class);
    $command->setLaravel($app);
    $in = new \Symfony\Component\Console\Input\ArrayInput($input + ['--json' => true], $command->getDefinition());
    $out = new \Symfony\Component\Console\Output\BufferedOutput();
    $command->setInput($in);
    $command->setOutput(new \Illuminate\Console\OutputStyle($in, $out));

    expect($app->call([$command, 'handle']))->toBe(0);
    $text = $out->fetch();

    return ($input['--json'] ?? true) ? json_decode($text, true, flags: JSON_THROW_ON_ERROR) : ['text' => $text];
}

it('counts money recorded by hand on the day the person told, in the zone of the website', function (string $zone, string $now, string $paidOn, string $expected) {
    afinaInSiteZone($zone, function () use ($zone, $now, $paidOn, $expected) {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        afinaShopMethod('cash');
        afinaShopScan();
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
        afinaReportRow(afinaReceiptOn($paidOn));
        $at = new DateTimeImmutable(afinaShopCaptures()[0]['captured_at']);

        expect($at->format('Y-m-d\TH:i:s\Z'))->toBe($expected)
            ->and(\Elcreator\aFina\Support\SiteDay::of($at, $zone))->toBe($paidOn)
            ->and($at <= Carbon::now())->toBeTrue()
            ->and((array) DB::table(ManualMoney::TABLE)->first(['paid_on', 'day_zone', 'day_zone_from']))->toBe(['paid_on' => $paidOn, 'day_zone' => $zone, 'day_zone_from' => 'recorded'])
            ->and(DB::table('afina_transactions')->value('day_zone'))->toBe($zone)
            ->and(afinaMisdatedCommand()['rows'])->toBe([]);
    });
})->with([
    'Bratislava, paid the day before, entered at 00:30 on 1 January' => ['Europe/Bratislava', '2026-12-31 23:30:00', '2026-12-31', '2026-12-31T12:00:00Z'],
    'Bratislava, paid and entered at 00:30 on 1 January' => ['Europe/Bratislava', '2026-12-31 23:30:00', '2027-01-01', '2026-12-31T23:30:00Z'],
    'New York, paid and entered on the evening of 31 December' => ['America/New_York', '2027-01-01 01:30:00', '2026-12-31', '2027-01-01T01:30:00Z'],
    'New York, paid the day before, entered at 00:30 on 1 January' => ['America/New_York', '2027-01-01 05:30:00', '2026-12-31', '2026-12-31T12:00:00Z'],
    // Noon UTC is 01:00 of the next day there.
    'Auckland, paid the day before, entered at 00:30 on 1 January' => ['Pacific/Auckland', '2026-12-31 11:30:00', '2026-12-31', '2026-12-31T00:00:00Z'],
    'Auckland, paid and entered at 00:30 on 1 January' => ['Pacific/Auckland', '2026-12-31 11:30:00', '2027-01-01', '2026-12-31T11:30:00Z'],
    'Bratislava, in the hour repeated in autumn' => ['Europe/Bratislava', '2027-10-31 01:30:00', '2027-10-31', '2027-10-31T01:30:00Z'],
]);

it('keeps the day of a receipt in the zone it was told in when the website moves before the scan', function () {
    afinaInSiteZone('Pacific/Auckland', function (callable $move) {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        afinaShopMethod('cash');
        afinaShopScan();
        // 00:30 on 1 January in Auckland, 31 December in New York.
        Carbon::setTestNow(Carbon::parse('2026-12-31 11:30:00', 'UTC'));
        $row = afinaReceiptOn('2027-01-01');
        $move('America/New_York');
        afinaReportRow($row);

        expect(json_decode((string) DB::table('s_order_payments')->where('id', $row)->value('metadata'), true)['paid_on_zone'])->toBe('Pacific/Auckland')
            ->and(afinaShopCaptures()[0]['captured_at'])->toBe('2026-12-31T11:30:00.000Z')
            ->and((array) DB::table(ManualMoney::TABLE)->first(['paid_on', 'day_zone', 'day_zone_from']))
            ->toBe(['paid_on' => '2027-01-01', 'day_zone' => 'Pacific/Auckland', 'day_zone_from' => 'recorded'])
            ->and(DB::table('afina_transactions')->value('day_zone'))->toBe('Pacific/Auckland')
            ->and(afinaMisdatedCommand()['rows'])->toBe([]);

        // An earlier day: its made-up time is on that day in Auckland, where noon UTC would be the next one.
        $move('Pacific/Auckland');
        $row = afinaReceiptOn('2026-12-30', str_repeat('b', 32));
        $move('America/New_York');
        afinaReportRow($row);

        expect(afinaShopCaptures()[1]['captured_at'])->toBe('2026-12-30T00:00:00.000Z');
    });
});

it('keeps both passes of the hour repeated in autumn on the day told', function (string $at) {
    Carbon::setTestNow(Carbon::parse('2027-11-02 09:00:00', 'UTC'));

    expect(ManualMoney::occurredAt('2027-10-31', Carbon::parse($at), 'Europe/Bratislava'))->toBe($at);
})->with(['2027-10-31T00:30:00.000Z', '2027-10-31T01:30:00.000Z']);

it('takes the day of a confirmed paid status in the zone of the person who confirms it', function () {
    afinaInSiteZone('America/New_York', function (callable $move) {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        afinaShopMethod('cash');
        afinaShopScan();
        // 20:30 on 31 December in New York, 02:30 on 1 January in Bratislava.
        Carbon::setTestNow(Carbon::parse('2027-01-01 01:30:00', 'UTC'));
        afinaPaidFlagRow(afinaBridgeOrder());
        $move('Europe/Bratislava');
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
        $reviews = afinaPaidFlags();
        $reviews->resolveWithInputs($reviews->open(1)[0]->id, 'received', 'manager:1', '', ['method' => 'cash', 'paid_on' => '2027-01-01', 'transaction_ref' => '']);

        expect(afinaShopCaptures()[0]['captured_at'])->toBe('2027-01-01T01:30:00.000Z')
            ->and(DB::table('afina_transactions')->value('day_zone'))->toBe('Europe/Bratislava')
            ->and(DB::table(ManualMoney::TABLE)->value('day_zone'))->toBe('Europe/Bratislava');
    });
});

it('marks the zone of a receipt that keeps none as a guess', function (?string $kept) {
    afinaInSiteZone('Europe/Bratislava', function () use ($kept) {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        afinaShopMethod('cash');
        afinaShopScan();
        Carbon::setTestNow(Carbon::parse('2026-12-31 09:00:00', 'UTC'));
        $row = afinaReceiptOn('2026-12-30');
        $metadata = json_decode((string) DB::table('s_order_payments')->where('id', $row)->value('metadata'), true);
        unset($metadata['paid_on_zone']);
        DB::table('s_order_payments')->where('id', $row)->update(['metadata' => json_encode($metadata + ($kept === null ? [] : ['paid_on_zone' => $kept]))]);
        afinaReportRow($row);
        $guess = ['day_zone' => 'Europe/Bratislava', 'day_zone_from' => 'assumed'];

        expect((array) DB::table(ManualMoney::TABLE)->first(['day_zone', 'day_zone_from']))->toBe($guess)
            ->and((array) DB::table('afina_transactions')->first(['day_zone', 'day_zone_from']))->toBe($guess);
    });
})->with(['an older form' => [null], 'no zone name' => ['+02:00']]);

it('reads the time of an order marked paid again in the zone the shop wrote it in', function () {
    afinaInSiteZone('America/New_York', function (callable $move) {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        afinaShopMethod('cash');
        afinaShopScan();
        // 20:30 on 31 December in New York.
        Carbon::setTestNow(Carbon::parse('2027-01-01 01:30:00', 'UTC'));
        $row = afinaPaidFlagRow(afinaBridgeOrder());
        $mark = function (string $status) use ($row): void {
            // As sCommerce does it: `captured_at` is set once and stays when the status changes.
            DB::table('s_order_payments')->where('id', $row)->update(['status' => $status]);
            $this->app->make('events')->dispatch('sCommerce.PaymentStatusChanged', [['paymentId' => $row]]);
        };
        $mark('pending');
        $move('Europe/Bratislava');
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
        $mark('captured');
        $reviews = afinaPaidFlags();
        $reviews->resolveWithInputs($reviews->open(1)[0]->id, 'received', 'manager:1', '', ['method' => 'cash', 'paid_on' => '2027-01-01', 'transaction_ref' => '']);

        expect(afinaShopCaptures()[0]['captured_at'])->toBe('2027-01-01T01:30:00.000Z');
    });
});

it('keeps the day told for books in another time zone than the website', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-31 09:00:00', 'UTC'));
    $at = new DateTimeImmutable(ManualMoney::occurredAt('2026-12-30', Carbon::parse('2026-12-31 09:00:00', 'UTC'), 'Europe/Bratislava'));

    foreach (['Europe/Bratislava', 'America/Los_Angeles', 'America/Chicago'] as $zone) {
        expect(\Elcreator\aFina\Support\SiteDay::of($at, $zone))->toBe('2026-12-30');
    }
});

it('writes the time of a capture to the shop as the clock of the website shows it', function (string $zone, string $capturedAt, string $expected) {
    afinaInSiteZone($zone, function () use ($capturedAt, $expected) {
        $order = afinaBridgeOrder();
        $this->app->make(LedgerSubscriber::class)->handle(afinaBridgeCaptured($order, ['captured_at' => $capturedAt]));

        expect(substr((string) DB::table('s_order_payments')->where('order_id', $order->id)->value('captured_at'), 0, 19))->toBe($expected);
    });
})->with([
    ['Europe/Bratislava', '2026-12-31T23:30:00.000Z', '2027-01-01 00:30:00'],
    ['America/New_York', '2027-01-01T05:30:00.000Z', '2027-01-01 00:30:00'],
    ['Pacific/Auckland', '2026-12-31T11:30:00.000Z', '2027-01-01 00:30:00'],
    ['Europe/Bratislava', '2026-10-25T01:30:00.000Z', '2026-10-25 02:30:00'],
]);

it('lists money recorded by hand that is counted on another day than the one told, a page at a time, and changes nothing', function () {
    afinaInSiteZone('Europe/Bratislava', function () {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        afinaShopMethod('cash');
        afinaShopScan();
        Carbon::setTestNow(Carbon::parse('2026-12-31 23:30:00', 'UTC'));
        $rows = [];

        foreach (['a', 'b', 'c'] as $nonce) {
            $rows[] = $id = afinaReceiptOn('2026-12-31', str_repeat($nonce, 32));
            afinaReportRow($id);
        }

        // As earlier versions counted the first and the last: the time of recording, already 1 January in Bratislava.
        $wrong = DB::table(ManualMoney::TABLE)->whereIn('ledger_row_id', [$rows[0], $rows[2]])->pluck('payment_uuid')->all();
        DB::table('afina_transactions')->whereIn('payment_id', DB::table('afina_payments')->whereIn('uuid', $wrong)->pluck('id')->all())
            ->update(['occurred_at' => '2026-12-31 23:30:00.000']);
        $before = [DB::table('afina_transactions')->orderBy('id')->get()->all(), DB::table(ManualMoney::TABLE)->orderBy('id')->get()->all()];
        $first = afinaMisdatedCommand(['--limit' => 1]);
        $rest = afinaMisdatedCommand(['--after' => $first['next']]);

        expect(array_column($first['rows'], 'ledger_row'))->toBe([$rows[0]])
            ->and($first['rows'][0])->toMatchArray(['amount' => '49.90 EUR', 'method' => 'cash', 'paid_on' => '2026-12-31', 'counted_on' => '2027-01-01',
                'occurred_at' => '2026-12-31T23:30:00.000Z', 'zone' => 'Europe/Bratislava', 'zone_from' => 'recorded'])
            ->and($first['rows'][0]['event'])->toBeString()
            ->and(array_column($rest['rows'], 'ledger_row'))->toBe([$rows[2]])
            ->and($rest['next'])->toBeNull()
            ->and(afinaMisdatedCommand(['--json' => false])['text'])->toContain('2 listed.')
            ->and([DB::table('afina_transactions')->orderBy('id')->get()->all(), DB::table(ManualMoney::TABLE)->orderBy('id')->get()->all()])->toEqual($before);
    });
});

it('shows the time of a payment fact and of a delivered event as the UTC it is stored in', function () {
    afinaInSiteZone('Europe/Bratislava', function () {
        AfinaTestCore::$loginUserId = 42;
        AfinaTestCore::$permissions = ['afina_view'];
        [, $order] = afinaBridgePaid();
        $operations = new Operations($this->app, new Access(42));
        DB::table('afina_transactions')->update(['occurred_at' => '2026-12-31 23:30:00.000']);
        DB::table('afina_events')->update(['occurred_at' => '2026-12-31 23:30:00.000']);
        $fact = $operations->payments(['order' => (string) $order->id])['payments'][0]['facts'][0];
        $delivery = $operations->deliveryShow(['delivery' => (string) DB::table('afina_deliveries')->value('id')])['delivery'];

        expect($fact['occurred_at'])->toBe('2026-12-31T23:30:00.000Z')
            ->and($delivery['event']['occurred_at'])->toBe('2026-12-31T23:30:00.000Z');
    });
});
