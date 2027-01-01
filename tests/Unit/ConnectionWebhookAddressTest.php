<?php

require_once __DIR__ . '/../connections.php';
require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest as PaymentWebhookRequest;
use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface;
use Elcreator\aFina\Webhooks\NamesWebhookEvents;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookEndpoint;
use Elcreator\aFina\Webhooks\WebhookEndpoints;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFina\Webhooks\WebhookUrls;

/** The connection page shows the webhook address to copy and the events to subscribe to, or the setting that is missing. */
final class AfinaNamingVerifier implements ConnectorWebhookVerifierInterface, NamesWebhookEvents
{
    /** @param list<mixed>|\Throwable $events */
    public function __construct(private array|\Throwable $events)
    {
    }

    public function webhookEvents(ConnectionInterface $connection): array
    {
        return $this->events instanceof \Throwable ? throw $this->events : $this->events;
    }

    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        throw new LogicException('Not called.');
    }
}

/** A payment provider that names its events; they follow the connection. */
final class AfinaNamingProvider implements PaymentProviderInterface, WebhookPaymentProvider, NamesWebhookEvents
{
    public static function definition(string $id, array $capabilities, string $auth): ProviderManifest
    {
        return new ProviderManifest($id, 'Naming Pay', '1.0', 'x/pay', '1', [], sandbox: true, capabilities: $capabilities, webhookAuth: $auth);
    }

    public function manifest(): ProviderManifest
    {
        return self::definition('namingpay', [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS], 'signature');
    }

    public function webhookEvents(ConnectionInterface $connection): array
    {
        return ['payment.paid', 'refund.' . $connection->environment()];
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        throw new LogicException('Not called.');
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        throw new LogicException('Not called.');
    }

    public function verify(PaymentWebhookRequest $request): VerifiedNotification
    {
        throw new LogicException('Not called.');
    }

    public function normalize(VerifiedNotification $notification): ProviderFacts
    {
        throw new LogicException('Not called.');
    }
}

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $this->site = 'https://shop.example/';
    $this->app->singleton(WebhookRegistry::class);
    $this->app->instance(WebhookUrls::class, new WebhookUrls(fn () => $this->site));
    $this->app->singleton(WebhookEndpoints::class);

    $providers = new ProviderRegistry();
    $providers->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    $providers->registerProvider((new AfinaNamingProvider())->manifest(), AfinaNamingProvider::class);
    $providers->registerProvider(AfinaNamingProvider::definition('silentpay', [ProviderManifest::CAPABILITY_CREATE], 'none'), AfinaNamingProvider::class);
    $this->app->instance(ProviderRegistry::class, $providers);
    $this->app->make(ConnectionSources::class)->add(new FinanceConnectionSource($providers, static fn () => throw new LogicException('Not called.')));

    $this->connect = fn (string $provider, string $status = 'active', string $type = 'payment') => $this->app->make(ConnectionRepository::class)
        ->upsert(new ConnectionChange($provider, $type, 'test', 'acct_' . $provider, $status));
    $this->page = fn (Connection $c) => html_entity_decode((string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent(), ENT_QUOTES);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('shows the address of a payment provider to copy, in any status, and no events where the provider names none', function (string $status) {
    $connection = ($this->connect)(MockPaymentProvider::ID, $status);

    expect(($this->page)($connection))->toContain('value="https://shop.example/afina/finance/webhooks/' . $connection->publicId() . '"')
        // Over plain HTTP browsers offer no navigator.clipboard.
        ->toContain("getElementById('af-webhook-address'); f.select(); navigator.clipboard ? navigator.clipboard.writeText(f.value) : document.execCommand('copy')\">Copy</button>")
        ->not->toContain('Subscribe the webhook to these events');
})->with(['active', 'pending_auth', 'disabled']);

it('lists the events a payment provider names for the connection', function () {
    expect(($this->page)(($this->connect)('namingpay')))->toContain('Subscribe the webhook to these events:')
        ->toContain('>payment.paid</code>')->toContain('>refund.test</code>');
});

it('shows the address and the events of a connector with a registered verifier', function () {
    $this->app->make(WebhookRegistry::class)->register('namederp', new AfinaNamingVerifier(['order.paid']));
    $connection = ($this->connect)('namederp', type: 'erp');

    expect(($this->page)($connection))->toContain('value="https://shop.example/afina/webhooks/' . $connection->publicId() . '"')
        ->toContain('>order.paid</code>');
});

it('shows nothing where no webhooks arrive', function (string $provider) {
    $page = ($this->page)(($this->connect)($provider));

    expect($page)->toContain('Connection: ')->not->toContain('af-webhook-address')->not->toContain('Webhook address');
})->with(['provider without webhooks' => 'silentpay', 'no handler' => 'plainerp']);

it('names the missing setting instead of an address while the site address is unknown', function (string $site) {
    $this->site = $site;
    $page = ($this->page)(($this->connect)('namingpay'));

    expect($page)->toContain('Set ' . WebhookEndpoints::SITE_URL_SETTING . ' to the full address')
        ->toContain('>payment.paid</code>')
        ->not->toContain('afina/finance/webhooks/')->not->toContain('af-webhook-address');
})->with(['unknown' => '', 'without a scheme' => 'shop.example']);

it('keeps the address when the events cannot be named and leaves unusable names out', function () {
    $connection = ($this->connect)('namederp', type: 'erp');
    $events = static fn (array|\Throwable $named) => WebhookEndpoint::of('x/{id}', new AfinaNamingVerifier($named), $connection)->events;

    expect($events(new RuntimeException('broken')))->toBe([])
        ->and($events(['a.b', 'a.b', '', ' a', "a\nb", 7, null, str_repeat('x', 201), str_repeat('x', 200), 'Order paid']))->toBe(['a.b', str_repeat('x', 200), 'Order paid'])
        ->and($events(array_map(static fn (int $i) => "e{$i}", range(1, 250))))->toHaveCount(WebhookEndpoint::MAX_EVENTS);
});

it('keeps the address of a payment provider that cannot be built', function () {
    $this->app->bind(AfinaNamingProvider::class, static fn () => throw new RuntimeException('no SDK'));
    $connection = ($this->connect)('namingpay');

    expect($this->app->make(WebhookEndpoints::class)->of($connection))
        ->toBe(['url' => 'https://shop.example/afina/finance/webhooks/' . $connection->publicId(), 'missing_setting' => null, 'events' => []]);
});

it('names the setting the service provider really reads', function () {
    $app = afinaBoot();
    (new aFinaServiceProvider($app))->register();
    $app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $app->make(WebhookRegistry::class)->register('namederp', new AfinaNamingVerifier([]));
    $connection = $app->make(ConnectionRepository::class)->upsert(new ConnectionChange('namederp', 'erp', 'test', 'a', 'active'));
    $app['config']->set(WebhookEndpoints::SITE_URL_SETTING, 'https://set.example');

    expect($app->make(WebhookEndpoints::class)->of($connection)['url'])->toBe('https://set.example/afina/webhooks/' . $connection->publicId());
});
