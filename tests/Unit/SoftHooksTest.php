<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Payments\TooManyAttemptsException;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Hooks\EdgeBypass;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookController;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

const AFINA_K30_HOOK_KEY = 'demo-k30-whsec-fixture';
const AFINA_K30_IP = '203.0.113.7';

/** HMAC over the raw body; a `ts` field is the signed time. */
final class AfinaK30Verifier implements ConnectorWebhookVerifierInterface
{
    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        if (!hash_equals(hash_hmac('sha256', $request->rawBody, AFINA_K30_HOOK_KEY), (string) $request->header('X-Signature'))) {
            throw new WebhookRejectedException('Bad signature.');
        }

        $data = json_decode($request->rawBody, true) ?: [];

        return new VerifiedWebhook('live', (string) ($data['type'] ?? ''), $data['id'] ?? null, isset($data['ts']) ? new DateTimeImmutable('@' . $data['ts']) : null);
    }
}

function afinaK30Signed(array $data, string $key = AFINA_K30_HOOK_KEY): WebhookRequest
{
    $body = json_encode($data);

    return new WebhookRequest($body, ['x-signature' => hash_hmac('sha256', $body, $key)]);
}

/** A dispatcher and a request from a known IP; returns the list the given event's payloads land in. */
function afinaK30Listen(string $event): ArrayObject
{
    $app = Illuminate\Container\Container::getInstance();
    $events = $app->bound('events') ? $app->make('events') : new Dispatcher($app);
    $app->instance('events', $events);
    $app->instance('request', Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => AFINA_K30_IP]));
    $seen = new ArrayObject();
    $events->listen($event, static function (array $payload) use ($seen): void {
        $seen[] = $payload;
    });

    return $seen;
}

function afinaK30Router(): Router
{
    $app = Illuminate\Container\Container::getInstance();
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);
    Facade::clearResolvedInstance('router');

    return $router;
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

// ---------------------------------------------------------------- aCloudflare.CollectBypass

it('answers aCloudflare.CollectBypass with the webhook and OAuth callback paths from the routes, under the base URL', function () {
    afinaK30Router();
    require afinaPath('routes/webhooks.php');
    require afinaPath('routes/public.php');
    require afinaPath('src/Finance/routes.php');
    $events = new Dispatcher($this->app);
    $events->listen(SoftEvents::COLLECT_BYPASS, new EdgeBypass('/shop/'));

    expect($events->dispatch('aCloudflare.CollectBypass', [[]]))->toBe([[
        'paths' => ['/shop/afina/finance/webhooks/*', '/shop/afina/webhooks/*', '/shop/afina/oauth/callback', '/shop/afina/oauth/callback/'],
        'cookies' => [],
        'query_params' => [],
        'waf_skip' => true,
    ]]);
});

it('builds each bypass path from the registered route, and from the known URI without one', function () {
    afinaK30Router()->post('hooks/connectors/{publicId}', static fn () => null)->name('afina.webhooks.receive');

    expect((new EdgeBypass('/'))()['paths'])->toBe(['/afina/finance/webhooks/*', '/hooks/connectors/*', '/afina/oauth/callback', '/afina/oauth/callback/'])
        ->and((new EdgeBypass('sub/dir'))()['paths'])->toBe(['/sub/dir/afina/finance/webhooks/*', '/sub/dir/hooks/connectors/*', '/sub/dir/afina/oauth/callback', '/sub/dir/afina/oauth/callback/']);

    $this->app->offsetUnset('router');

    expect((new EdgeBypass())()['paths'])->toBe(['/afina/finance/webhooks/*', '/afina/webhooks/*', '/afina/oauth/callback', '/afina/oauth/callback/']);
});

it('registers the bypass listener once with the service provider, and nothing without a dispatcher', function () {
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    // Stubs of optional packages loaded by other test files stay out of this boot.
    foreach (['scommerce', 'mcp', 'manager'] as $optional) {
        $this->app['config']->set("cms.settings.aFina.{$optional}.enabled", false);
    }
    $provider->boot();

    expect($this->app->bound(EdgeBypass::class))->toBeFalse();

    $this->app->instance('events', new Dispatcher($this->app));
    $provider->boot();
    $provider->boot();
    Illuminate\Console\Application::forgetBootstrappers();

    $answers = $this->app->make('events')->dispatch(SoftEvents::COLLECT_BYPASS, [[]]);

    expect($answers)->toHaveCount(1)
        ->and($answers[0]['paths'])->toBe(['/afina/finance/webhooks/*', '/afina/webhooks/*', '/afina/oauth/callback', '/afina/oauth/callback/'])
        ->and($answers[0]['waf_skip'])->toBeTrue();
});

// ---------------------------------------------------------------- afina.WebhookRejected

it('fires afina.WebhookRejected from the connector intake for each reason, without body, headers or secrets', function () {
    Carbon::setTestNow('2026-12-07 08:00:00');
    $seen = afinaK30Listen(SoftEvents::WEBHOOK_REJECTED);
    $repo = $this->app->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange('k30erp', 'erp', 'live', 'acme', 'active'));
    $registry = new WebhookRegistry();
    $registry->register('k30erp', new AfinaK30Verifier(), new class implements \Elcreator\aFina\Webhooks\ConnectorWebhookProcessorInterface {
        public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
        }
    });
    $receipts = new WebhookReceipts();
    $make = static fn (int $max = 262144) => new ConnectorWebhookIntake($repo, $registry, $receipts, new SynchronousWebhookHandoff($registry, $receipts), $max, 300);
    $id = $connection->publicId();
    $unknown = '00000000-0000-4000-8000-000000000000';

    $statuses = [
        $make(64)->handle($id, afinaK30Signed(['id' => 'e0', 'pad' => str_repeat('x', 100)]))->status,
        $make()->handle($unknown, afinaK30Signed(['id' => 'e1']))->status,
        $make()->handle($id, afinaK30Signed(['id' => 'e2', 'card' => '4242424242424242'], 'wrong-key'))->status,
        $make()->handle($id, afinaK30Signed(['id' => 'e3', 'ts' => Carbon::now()->getTimestamp() - 3600]))->status,
        (new WebhookController($make(64), 0))->receive(Request::create('/x', 'POST', [], [], [], ['CONTENT_LENGTH' => '500'], 'x'), $id)->getStatusCode(),
        $make()->handle($id, afinaK30Signed(['id' => 'e4', 'type' => 'ok']))->status,
    ];

    expect($statuses)->toBe([413, 404, 401, 400, 413, 200])
        ->and(array_column($seen->getArrayCopy(), 'reason'))->toBe(['too_large', 'unknown_connection', 'signature', 'replay', 'too_large'])
        ->and($seen[2])->toBe([
            'route' => 'afina/webhooks/{publicId}',
            'provider' => 'k30erp',
            'connection_public_id' => $id,
            'reason' => 'signature',
            'ip' => AFINA_K30_IP,
            'at' => '2026-12-07T08:00:00.000Z',
        ])
        ->and($seen[0]['provider'])->toBeNull()
        ->and($seen[1])->toMatchArray(['provider' => null, 'connection_public_id' => $unknown]);

    // The random id of the connection may contain 4242 by chance.
    $json = str_replace($id, '', json_encode($seen->getArrayCopy()));

    foreach (['4242', 'wrong-key', AFINA_K30_HOOK_KEY, 'xxxx', '"e2"', 'x-signature'] as $leak) {
        expect($json)->not->toContain($leak);
    }
});

it('fires afina.WebhookRejected from the Finance receiver, and nothing for an accepted notification', function () {
    Carbon::setTestNow('2026-12-06 10:00:00');
    $seen = afinaK30Listen(SoftEvents::WEBHOOK_REJECTED);
    $receiver = $this->app->make(WebhookReceiver::class);
    $connection = afinaFinanceConnectionFor('test');
    $payment = afinaFinancePay();
    $unknown = '00000000-0000-4000-8000-000000000000';

    $statuses = [
        $receiver->receive($unknown, '{}', [])->status,
        $receiver->receive($connection->publicId(), str_repeat(' ', WebhookReceiver::MAX_BODY_BYTES + 1), [])->status,
        afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $payment), 'test', ['X-Mock-Signature' => 'v1=abc'])->status,
        afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment))->status,
    ];

    DB::table('afina_connections')->where('id', afinaFinanceConnectionFor('live')->id())->update(['status' => 'disabled']);
    $statuses[] = $receiver->receive(afinaFinanceConnectionFor('live')->publicId(), '{}', [])->status;

    expect($statuses)->toBe([404, 413, 401, 200, 404])
        ->and(array_column($seen->getArrayCopy(), 'reason'))->toBe(['unknown_connection', 'too_large', 'signature', 'unknown_connection'])
        ->and($seen[2])->toBe([
            'route' => 'afina/finance/webhooks/{connection}',
            'provider' => MockPaymentProvider::ID,
            'connection_public_id' => $connection->publicId(),
            'reason' => 'signature',
            'ip' => AFINA_K30_IP,
            'at' => '2026-12-06T10:00:00.000Z',
        ])
        ->and($seen[3]['provider'])->toBe(MockPaymentProvider::ID)
        ->and(json_encode($seen->getArrayCopy()))->not->toContain(AFINA_FINANCE_SECRET)
        ->and(json_encode($seen->getArrayCopy()))->not->toContain('evt_1');
});

it('keeps answering the same when a rejection listener throws, and still calls the others', function () {
    $events = new Dispatcher($this->app);
    $this->app->instance('events', $events);
    $events->listen(SoftEvents::WEBHOOK_REJECTED, static fn () => throw new RuntimeException('listener down'));
    $seen = afinaK30Listen(SoftEvents::WEBHOOK_REJECTED);

    $response = $this->app->make(WebhookReceiver::class)->receive('00000000-0000-4000-8000-000000000000', '{}', []);

    expect($response->status)->toBe(404)->and($seen)->toHaveCount(1);
});

it('fires nothing and changes nothing without a dispatcher or a request', function () {
    expect($this->app->bound('events'))->toBeFalse()
        ->and($this->app->make(WebhookReceiver::class)->receive('00000000-0000-4000-8000-000000000000', '{}', [])->status)->toBe(404)
        ->and(SoftEvents::collect(SoftEvents::WEBHOOK_REJECTED, []))->toBe([])
        ->and(SoftEvents::ip())->toBeNull();
});

// ---------------------------------------------------------------- afina.PaymentAttemptRefused

it('fires afina.PaymentAttemptRefused once when an intent has failed too often', function () {
    $seen = afinaK30Listen(SoftEvents::PAYMENT_ATTEMPT_REFUSED);
    afinaFinanceMock()->nextOutcome = OutcomeStatus::REJECTED;

    foreach (range(1, 5) as $n) {
        afinaFinancePay();
    }

    expect($seen)->toHaveCount(0)
        ->and(fn () => afinaFinancePay())->toThrow(TooManyAttemptsException::class)
        ->and($seen->getArrayCopy())->toBe([[
            'reason' => 'too_many_attempts',
            'order_local_id' => '813',
            'method_code' => 'card',
            'ip' => AFINA_K30_IP,
            'at' => '2026-12-06T10:00:00.000Z',
        ]])
        ->and(DB::table('afina_payments')->count())->toBe(5);
});
