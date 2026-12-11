<?php

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Data\WebhookRequest as PaymentWebhookRequest;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\PaymentWebhookUrls;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\ConnectorWebhookProcessorInterface;
use Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookController;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFina\Webhooks\WebhookUrls;
use Elcreator\aFina\Finance\ProviderRegistry;
use Illuminate\Console\Application as Artisan;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\CallableDispatcher;
use Illuminate\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

/** A connector that only remembers the client IP each request carried. */
final class AfinaIpRecordingConnector implements ConnectorWebhookVerifierInterface, ConnectorWebhookProcessorInterface
{
    /** @var list<?string> */
    public array $ips = [];

    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        $this->ips[] = $request->clientIp;

        return new VerifiedWebhook($connection->environment(), 'ping', 'e-' . count($this->ips), null, false);
    }

    public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
    }
}

/** The Finance provider booted on `$app`, so requests go through its real route. */
function afinaHelpersRouter(Container $app): Router
{
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);
    $app->singleton(CallableDispatcherContract::class, static fn ($app) => new CallableDispatcher($app));
    $provider = new FinanceServiceProvider($app);
    $provider->register();
    $app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    Artisan::forgetBootstrappers();
    $provider->boot();

    return $router;
}

function afinaBareConnection(): ConnectionInterface
{
    return new class () implements ConnectionInterface {
        public function id(): string { return 'c-1'; }
        public function provider(): string { return 'mock'; }
        public function type(): string { return 'payment'; }
        public function environment(): string { return 'test'; }
        public function accountKey(): string { return 'acct'; }
        public function status(): string { return 'active'; }
        public function capabilities(): array { return []; }
    };
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('builds absolute webhook URLs that the registered routes serve', function () {
    $router = afinaHelpersRouter($this->app);
    require afinaPath('routes/webhooks.php');
    $router->getRoutes()->refreshNameLookups();
    $connection = afinaFinanceConnectionFor('test');
    $urls = new WebhookUrls(static fn () => 'https://shop.example/');
    $payment = (new PaymentWebhookUrls($urls))->for($connection);
    $connector = $urls->connector($connection);

    expect($payment)->toBe('https://shop.example/afina/finance/webhooks/' . $connection->publicId())
        ->and($connector)->toBe('https://shop.example/afina/webhooks/' . $connection->publicId())
        ->and($router->getRoutes()->match(Request::create($payment, 'POST'))->getName())->toBe('aFina.finance.webhook')
        ->and($router->getRoutes()->match(Request::create($connector, 'POST'))->getName())->toBe('afina.webhooks.receive');
});

it('keeps a site installed under a path', function () {
    $connection = afinaFinanceConnectionFor('test');

    expect((new WebhookUrls(static fn () => 'http://example.test/shop'))->connector($connection))
        ->toBe('http://example.test/shop/afina/webhooks/' . $connection->publicId());
});

it('gives no URL without an absolute http(s) site URL or a public id', function (string $site) {
    $urls = new WebhookUrls(static fn () => $site);

    expect($urls->connector(afinaFinanceConnectionFor('test')))->toBeNull()
        ->and((new WebhookUrls(static fn () => 'https://shop.example'))->connector(afinaBareConnection()))->toBeNull();
})->with(['empty' => [''], 'relative' => ['/shop'], 'ftp' => ['ftp://shop.example'], 'credentials' => ['https://u:p@shop.example'],
    'query' => ['https://shop.example/?a=1']]);

it('gives no URL when the site URL cannot be read', function () {
    $urls = new WebhookUrls(static fn () => throw new RuntimeException('no config'));

    expect($urls->connector(afinaFinanceConnectionFor('test')))->toBeNull();
});

it('resolves the helpers from the service providers with the configured site URL, read on each call', function () {
    $app = afinaBoot();
    (new aFinaServiceProvider($app))->register();
    (new FinanceServiceProvider($app))->register();
    $app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $connection = (new ConnectionRepository($app->make(Crypt::class)))->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', 'test', 'acct_x', 'active'));
    $app['config']->set('cms.settings.aFina.scommerce.site_url', 'https://pay.example');
    $urls = $app->make(PaymentWebhookUrls::class);

    expect($urls->for($connection))->toBe('https://pay.example/afina/finance/webhooks/' . $connection->publicId());

    $app['config']->set('cms.settings.aFina.scommerce.site_url', 'https://other.example');

    expect($urls->for($connection))->toBe('https://other.example/afina/finance/webhooks/' . $connection->publicId());
});

it('lets a payment provider send its notification URL with each create', function () {
    afinaFinanceMock()->notificationUrls = new PaymentWebhookUrls(new WebhookUrls(static fn () => 'https://shop.example'));
    afinaFinancePay();

    expect(afinaFinanceMock()->notificationUrlsSent)->toBe(['https://shop.example/afina/finance/webhooks/' . afinaFinanceConnectionFor('test')->publicId()]);
});

it('hands the client IP to a whitelisting payment provider, which refuses an unknown or foreign one', function () {
    $payment = afinaFinancePay();
    $connection = afinaFinanceConnectionFor('test');
    afinaFinanceMock()->allowedSourceIps = ['203.0.113.7'];
    $send = static function (string $eventId, ?string $ip) use ($payment, $connection) {
        $body = afinaFinanceBody($eventId, 'payment.captured', $payment);
        $headers = ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp())];
        $receiver = app(WebhookReceiver::class);

        // Without an IP: the three-argument call that existing callers make.
        return $ip === null ? $receiver->receive($connection->publicId(), $body, $headers) : $receiver->receive($connection->publicId(), $body, $headers, $ip);
    };

    expect($send('evt_1', null)->status)->toBe(401)
        ->and($send('evt_2', '198.51.100.1')->status)->toBe(401)
        ->and($send('evt_3', '')->status)->toBe(401)
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(0)
        ->and($send('evt_4', '203.0.113.7')->status)->toBe(200)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentCaptured')->get())->toHaveCount(1);
});

it('passes the request IP through the payment webhook route, ignoring forwarded headers from an untrusted peer', function () {
    $router = afinaHelpersRouter($this->app);
    $payment = afinaFinancePay();
    $body = afinaFinanceBody('evt_1', 'payment.captured', $payment);
    afinaFinanceMock()->allowedSourceIps = ['203.0.113.7'];
    $post = function (string $peer) use ($router, $body) {
        $request = Request::create('/afina/finance/webhooks/' . afinaFinanceConnectionFor('test')->publicId(), 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $peer,
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            'HTTP_X_MOCK_SIGNATURE' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp()),
        ], content: $body);
        $this->app->instance(Request::class, $request);

        return $router->dispatch($request)->getStatusCode();
    };

    expect($post('198.51.100.1'))->toBe(401)
        ->and($post('203.0.113.7'))->toBe(200);
});

it('keeps the client IP out of the stored notification', function () {
    $request = new PaymentWebhookRequest(afinaFinanceConnectionFor('test'), '{}', [], new DateTimeImmutable(), new ScopedCredentials(static fn () => []));

    expect($request->clientIp)->toBeNull();

    $payment = afinaFinancePay();
    $connection = afinaFinanceConnectionFor('test');
    $body = afinaFinanceBody('evt_1', 'payment.captured', $payment);
    app(WebhookReceiver::class)->receive($connection->publicId(), $body,
        ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp())], '203.0.113.7');
    $receipt = DB::table('afina_finance_webhook_receipts')->first();
    $plain = app(Crypt::class)->decrypt($receipt->payload, WebhookReceiver::context($receipt->connection_id, $receipt->provider_event_id));

    expect($plain)->not->toContain('203.0.113.7');
});

it('passes the request IP to connector verifiers through the connector route', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $connection = $repo->upsert(new ConnectionChange('ipcheck', 'erp', 'live', 'acme', 'active'));
    $registry = new WebhookRegistry();
    $connector = new AfinaIpRecordingConnector();
    $registry->register('ipcheck', $connector, $connector);
    $receipts = new WebhookReceipts();
    $controller = new WebhookController(new ConnectorWebhookIntake($repo, $registry, $receipts, new SynchronousWebhookHandoff($registry, $receipts), 262144, 300, false), 0);
    $controller->receive(Request::create('/afina/webhooks/x', 'POST', [], [], [], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'], '{}'), $connection->publicId());

    expect($connector->ips)->toBe(['192.0.2.10'])
        ->and((new WebhookRequest('{}', []))->clientIp)->toBeNull();
});

it('reads the remote payment id once the kernel knows it', function () {
    $uuid = afinaFinancePay();
    $remote = afinaFinancePayment($uuid)->remote_payment_id;
    DB::table('afina_payments')->insert([
        'uuid' => 'p-unsent', 'connection_id' => 'c-1', 'provider' => 'mock', 'environment' => 'test', 'commerce_source' => 'scommerce', 'order_local_type' => 'order',
        'order_local_id' => '900', 'context' => '{}', 'amount_minor' => 100, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'pending',
        'captured_minor' => 0, 'refunded_minor' => 0, 'create_operation_key' => 'k-unsent', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $queries = new PaymentQueries();

    expect($remote)->toStartWith('mock_pay_')
        ->and($queries->forOrder('813', 'test')[0]->remotePaymentId)->toBe($remote)
        ->and($queries->forOrder('900', 'test')[0]->remotePaymentId)->toBeNull();
});
