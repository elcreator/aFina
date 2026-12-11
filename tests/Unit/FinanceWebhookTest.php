<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Console\ProcessReceiptsCommand;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Container\Container;
use Illuminate\Console\Application as Artisan;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\CallableDispatcher;
use Illuminate\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../finance.php';

final class AfinaFinanceRecordingSubscriber implements EventSubscriberInterface
{
    /** @var list<string> */
    public array $seen = [];

    public function __construct(private string $id)
    {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function eventTypes(): array
    {
        return ['PaymentCaptured'];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $this->seen[] = $event->payload['environment'];

        return DeliveryOutcome::succeeded();
    }
}

function afinaFinanceCaptures(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentCaptured')->orderBy('stream_seq')->get()->all();
}

/** Registers and boots the Finance service provider, so requests go through its real route. */
function afinaFinanceRouter(Container $app): Router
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

beforeEach(function () {
    $this->app = afinaFinanceBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('records one capture and one PaymentCaptured for repeated and out-of-order notifications', function () {
    $payment = afinaFinancePay();

    // The capture arrives before the older "pending" notification, then the provider retries it,
    // then a second event type reports the same capture.
    $responses = [
        afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment)),
        afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.pending', $payment, ['occurred_at' => '2026-12-06T09:58:00.000Z'])),
        afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment)),
        afinaFinanceDeliver(afinaFinanceBody('evt_3', 'charge.succeeded', $payment)),
    ];

    $row = afinaFinancePayment($payment);

    expect(array_map(static fn ($r) => [$r->status, $r->outcome], $responses))
        ->toBe([[200, 'accepted'], [200, 'accepted'], [200, 'duplicate'], [200, 'accepted']])
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(3)
        ->and(DB::table('afina_finance_webhook_receipts')->pluck('status')->unique()->values()->all())->toBe(['done'])
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(afinaFinanceCaptures())->toHaveCount(1)
        ->and($row->status)->toBe('captured')
        ->and((int) $row->captured_minor)->toBe(12500);
});

it('deduplicates facts independently of receipts when a receipt is replayed', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment));
    $receipt = DB::table('afina_finance_webhook_receipts')->first();
    $processor = $this->app->make(ReceiptProcessor::class);

    expect($processor->process($receipt->id))->toBeNull(); // settled receipts are not claimable

    DB::table('afina_finance_webhook_receipts')->where('id', $receipt->id)->update(['status' => 'retry', 'next_at' => Carbon::now()]);

    expect($processor->processDue())->toBe(1)
        ->and(DB::table('afina_finance_webhook_receipts')->value('status'))->toBe('done')
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(afinaFinanceCaptures())->toHaveCount(1);
});

it('schedules the receipt and refund recovery commands every minute, once', function () {
    afinaSchedule($this->app);
    afinaFinanceRouter($this->app);
    (new FinanceServiceProvider($this->app))->boot();
    Artisan::forgetBootstrappers();

    foreach (['afina:finance-receipts', 'afina:finance:recover'] as $command) {
        $events = afinaScheduled($this->app, $command);

        expect($events)->toHaveCount(1)
            ->and($events[0]->expression)->toBe('* * * * *')
            ->and($events[0]->withoutOverlapping)->toBeTrue();
    }
});

it('settles a receipt due for retry through afina:finance-receipts', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment));
    DB::table('afina_finance_webhook_receipts')->update(['status' => 'retry', 'next_at' => Carbon::now()->subMinute()]);

    [$code, $output] = afinaRunCommand(new ProcessReceiptsCommand(), [], $this->app->make(ReceiptProcessor::class));

    expect($code)->toBe(0)
        ->and($output)->toBe('[afina:finance-receipts] processed 1.')
        ->and(DB::table('afina_finance_webhook_receipts')->value('status'))->toBe('done')
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(afinaFinanceCaptures())->toHaveCount(1);
});

it('publishes the canonical PaymentCaptured payload through the outbox', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment));

    $event = (new EventStore())->after(0)[0]->event;
    $transaction = DB::table('afina_transactions')->first();
    $payload = $event->payload;

    expect($event->event_type)->toBe('PaymentCaptured')
        ->and($event->source)->toBe('afina')
        ->and($event->source_entity_type)->toBe('payment')
        ->and($event->source_entity_id)->toBe($payment)
        ->and($event->connection_id)->toBe(afinaFinanceConnectionFor('test')->id())
        ->and($event->occurred_at)->toBe('2026-12-06T09:59:00.000Z')
        ->and($event->event_id)->toBe($transaction->event_id)
        ->and($payload['fact_id'])->toBe($transaction->fact_id)
        ->and($payload['transaction_id'])->toBe($transaction->uuid)
        ->and($payload['payment_id'])->toBe($payment)
        ->and($payload['provider'])->toBe('mock')
        ->and($payload['provider_ref'])->toBe('cap_1')
        ->and($payload['provider_account'])->toBe('acct_demo')
        ->and($payload['amount_minor'])->toBe(12500)
        ->and($payload['currency'])->toBe('EUR')
        ->and($payload['captured_at'])->toBe('2026-12-06T09:59:00.000Z')
        ->and($payload['ledger_kind'])->toBe('final')
        ->and($payload['method_code'])->toBe('card')
        ->and($payload['environment'])->toBe('test')
        ->and($payload['context']['environment'])->toBe('test')
        ->and($payload['context']['collectionOwner'])->toBe('afina')
        ->and($payload['context']['correlationId'])->toBe($event->correlation_id)
        ->and($payload['context']['causationId'])->toBe($event->causation_id)
        ->and($payload['context']['actorId'])->toBe('evo-web-user:42')
        ->and($payload['allocations'])->toHaveCount(1)
        ->and($payload['allocations'][0]['commerce_source'])->toBe('scommerce')
        ->and($payload['allocations'][0]['order_local_id'])->toBe('813')
        ->and($payload['allocations'][0]['amount_minor'])->toBe(12500)
        ->and($payload['fees'])->toBe([]);
});

it('journals the capture of a stored payment whose order has no commerce source instead of quarantining it', function () {
    $payment = afinaFinancePay();
    // As initiation stored it before the commerce source was required.
    DB::table('afina_payments')->where('uuid', $payment)->update(['commerce_source' => '']);

    afinaFinanceDeliver(afinaFinanceBody('evt_nosource', 'payment.captured', $payment));
    $event = (new EventStore())->after(0)[0]->event;

    expect(DB::table('afina_finance_webhook_receipts')->value('status'))->toBe('done')
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(afinaFinancePayment($payment)->status)->toBe('captured')
        ->and($event->payload['allocations'])->toBe([])
        ->and($event->payload['extras'])->toBe(['unallocated_order' => ['order_local_id' => '813', 'reason' => 'no_commerce_source']]);
});

it('fills fees from the provider fact into the PaymentCaptured and the journal metadata', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_fee', 'payment.captured', $payment, ['fees' => [
        ['amount_minor' => 390, 'currency' => 'EUR', 'kind' => 'processing'],
        ['amount_minor' => 50, 'currency' => 'USD', 'kind' => 'platform'],
    ]]));

    $event = (new EventStore())->after(0)[0]->event;
    $fact = \Elcreator\aFina\Events\Payments\PaymentFact::fromEvent($event);

    expect($event->payload['fees'])->toBe([
        ['amount_minor' => 390, 'currency' => 'EUR', 'kind' => 'processing'],
        ['amount_minor' => 50, 'currency' => 'USD', 'kind' => 'platform'],
    ])
        ->and($fact->feesIn('EUR'))->toBe(390)
        ->and($fact->fees[1]->kind)->toBe('platform')
        ->and(afinaCanon(json_decode(DB::table('afina_transactions')->value('metadata'), true)['fees'][0]))
        ->toBe(afinaCanon(['amount_minor' => 390, 'currency' => 'EUR', 'kind' => 'processing']));
});

it('keeps a test-mode payment away from live consumers', function () {
    $registry = $this->app->make(SubscriptionRegistry::class);
    $live = new AfinaFinanceRecordingSubscriber('azoho.live.payments.v1');
    $test = new AfinaFinanceRecordingSubscriber('azoho.test.payments.v1');
    $registry->register($live);
    $registry->register($test, '', 'test');

    $testPayment = afinaFinancePay('test');
    afinaFinanceDeliver(afinaFinanceBody('evt_t', 'payment.captured', $testPayment));

    expect(DB::table('afina_deliveries')->pluck('consumer_id')->all())->toBe(['azoho.test.payments.v1']);

    $livePayment = afinaFinancePay('live', 9900, '814');
    afinaFinanceDeliver(afinaFinanceBody('evt_l', 'payment.captured', $livePayment, ['capture_id' => 'cap_live'], true), 'live');

    // Full views so the subscribers can report the environment; the default observe view drops it.
    $full = new Minimiser(['azoho.live.payments.v1' => ['mode' => Minimiser::FULL], 'azoho.test.payments.v1' => ['mode' => Minimiser::FULL]]);
    $worker = new DeliveryWorker($registry, new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $full);
    $worker->run(100);

    expect($test->seen)->toBe(['test'])
        ->and($live->seen)->toBe(['live'])
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'azoho.live.payments.v1')->count())->toBe(1);
});

it('rejects a notification without valid verification and keeps nothing', function (?array $headers, string $body) {
    $payment = afinaFinancePay();
    $body = str_replace('{payment}', $payment, $body);
    $signed = afinaFinanceBody('evt_2', 'payment.captured', $payment);
    $now = Carbon::now()->getTimestamp();
    $headers = array_map(static fn ($v) => strtr($v, [
        '{sig}' => MockPaymentProvider::sign($signed, AFINA_FINANCE_SECRET . '_test', $now),
        '{wrong}' => MockPaymentProvider::sign($signed, 'not-the-secret', $now),
        '{stale}' => MockPaymentProvider::sign($signed, AFINA_FINANCE_SECRET . '_test', $now - 301),
        '{live}' => MockPaymentProvider::sign($signed, AFINA_FINANCE_SECRET . '_live', $now),
    ]), $headers ?? []);

    $response = afinaFinanceDeliver($body === '' ? $signed : $body, 'test', $headers);

    expect($response->status)->toBe(401)
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(0)
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(afinaFinanceCaptures())->toBe([]);
})->with([
    'no signature' => [[], ''],
    'malformed signature' => [['X-Mock-Signature' => 'v1=abc'], ''],
    'wrong secret' => [['X-Mock-Signature' => '{wrong}'], ''],
    'secret of another connection' => [['X-Mock-Signature' => '{live}'], ''],
    'signature of another body' => [['X-Mock-Signature' => '{sig}'], '{"id":"evt_2","type":"payment.captured","livemode":false,"data":{"payment_ref":"{payment}","amount_minor":1}}'],
    'stale timestamp' => [['X-Mock-Signature' => '{stale}'], ''],
]);

it('answers unknown connections and oversized bodies without a receipt', function () {
    $receiver = $this->app->make(\Elcreator\aFina\Finance\Webhooks\WebhookReceiver::class);

    expect($receiver->receive('00000000-0000-4000-8000-000000000000', '{}', [])->status)->toBe(404)
        ->and($receiver->receive(afinaFinanceConnectionFor('test')->publicId(), str_repeat(' ', 262145), [])->status)->toBe(413)
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(0);
});

it('answers with a retryable status when the receipt cannot be stored', function () {
    $payment = afinaFinancePay();
    Schema::drop('afina_finance_webhook_receipts');

    expect(afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment))->status)->toBe(503)
        ->and(afinaFinanceCaptures())->toBe([]);
});

it('quarantines the same event id with a different body', function () {
    $payment = afinaFinancePay(amount: 20000);
    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.pending', $payment));
    $response = afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.pending', $payment, ['occurred_at' => '2026-12-06T09:59:30.000Z']));

    expect($response->outcome)->toBe('quarantined')
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(1)
        ->and(DB::table('afina_finance_webhook_receipts')->value('last_error_code'))->toBe('body_hash_mismatch');
});

it('quarantines verified notifications it cannot bind or link', function (string $case) {
    $payment = afinaFinancePay();
    $body = match ($case) {
        'live notification on the test connection' => afinaFinanceBody('evt_x', 'payment.captured', $payment, livemode: true),
        'unknown payment' => afinaFinanceBody('evt_x', 'payment.captured', $payment, ['payment_ref' => '00000000-0000-4000-8000-000000000001']),
        'currency mismatch' => afinaFinanceBody('evt_x', 'payment.captured', $payment, ['currency' => 'CZK']),
        'over capture' => afinaFinanceBody('evt_x', 'payment.captured', $payment, ['amount_minor' => 12501]),
    };

    $response = afinaFinanceDeliver($body);

    expect($response->status)->toBe(200)
        ->and(DB::table('afina_finance_webhook_receipts')->value('status'))->toBe('quarantined')
        ->and(DB::table('afina_finance_webhook_receipts')->value('last_error_code'))->toBe([
            'live notification on the test connection' => 'binding_mismatch',
            'unknown payment' => 'unknown_payment',
            'currency mismatch' => 'currency_mismatch',
            'over capture' => 'over_capture',
        ][$case])
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(afinaFinanceCaptures())->toBe([])
        ->and(afinaFinancePayment($payment)->status)->toBe('pending');
})->with(['live notification on the test connection', 'unknown payment', 'currency mismatch', 'over capture']);

it('quarantines a capture whose id is journaled for another payment instead of reading it as a duplicate', function () {
    $first = afinaFinancePay();
    $second = afinaFinancePay(order: '814');
    afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $first));

    $response = afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $second));

    expect($response->outcome)->not->toBe('duplicate')
        ->and(DB::table('afina_finance_webhook_receipts')->where('status', 'quarantined')->value('last_error_code'))->toBe('capture_fact_conflict')
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(afinaFinancePayment($second)->status)->toBe('pending');
});

it('quarantines a replayed capture id whose amount differs from the journaled capture', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $payment, ['amount_minor' => 5000]));

    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment, ['amount_minor' => 6000]));

    expect(DB::table('afina_finance_webhook_receipts')->where('status', 'quarantined')->value('last_error_code'))->toBe('capture_mismatch')
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and((int) afinaFinancePayment($payment)->captured_minor)->toBe(5000);
});

it('keeps every notification waiting while the connection\'s account key is provisional', function () {
    $payment = afinaFinancePay();
    DB::table('afina_connections')->where('id', afinaFinanceConnectionFor('test')->id())->update(['account_key_bound_at' => null]);
    $body = json_decode(afinaFinanceBody('evt_x', 'payment.captured', $payment), true);
    $body['account'] = '';

    $response = afinaFinanceDeliver(json_encode($body));

    expect($response->status)->toBe(200)
        ->and(DB::table('afina_finance_webhook_receipts')->value('last_error_code'))->toBe('awaiting_binding')
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(afinaFinancePayment($payment)->status)->toBe('pending');
});

it('stores a receipt under the real key when the account is bound while the notification is verified', function () {
    $payment = afinaFinancePay();
    $repo = $this->app->make(ConnectionRepository::class);
    $id = afinaFinanceConnectionFor('test')->id();
    DB::table('afina_connections')->where('id', $id)->update(['account_key' => \Elcreator\aFina\Connections\Connection::provisionalAccountKey($id), 'account_key_bound_at' => null]);
    $stale = $repo->get($id);
    $body = afinaFinanceBody('evt_2', 'payment.captured', $payment);
    $notification = afinaFinanceMock()->verify(new \Elcreator\aFina\Finance\Data\WebhookRequest($stale, $body,
        ['x-mock-signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp())],
        Carbon::now()->toDateTimeImmutable(), new \Elcreator\aFina\Finance\Data\ScopedCredentials(fn () => $repo->credentials($id))));
    // The binding commits between loading the connection and storing the receipt.
    $repo->bindAccountKey($stale, 'acct_demo');

    $store = new ReflectionMethod(WebhookReceiver::class, 'store');
    [, $outcome] = $store->invoke($this->app->make(WebhookReceiver::class), $stale, $notification);

    expect($outcome)->toBe(ReceiptProcessor::RECEIVED)
        ->and(DB::table('afina_finance_webhook_receipts')->pluck('account_key')->all())->toBe(['acct_demo'])
        ->and(afinaFinanceDeliver($body)->outcome)->toBe('duplicate')
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(1);
});

it('acknowledges verified event types Finance does not handle without facts', function () {
    $payment = afinaFinancePay();

    expect(afinaFinanceDeliver(afinaFinanceBody('evt_9', 'customer.updated', $payment))->status)->toBe(200)
        ->and(DB::table('afina_finance_webhook_receipts')->value('status'))->toBe('done')
        ->and(DB::table('afina_transactions')->count())->toBe(0);
});

it('stores the verified notification encrypted, never the raw body in clear', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment));
    $receipt = DB::table('afina_finance_webhook_receipts')->first();

    expect($receipt->payload)->toStartWith('afn1:')->not->toContain('cap_1')
        ->and($receipt->body_hash)->toMatch('/^sha256:[0-9a-f]{64}$/')
        ->and($receipt->environment)->toBe('test');
});

it('retries a receipt whose provider is gone and keeps its row', function () {
    $payment = afinaFinancePay();
    $receiver = new \Elcreator\aFina\Finance\Webhooks\WebhookReceiver(
        $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class),
        $this->app->make(\Elcreator\aFina\Finance\ProviderRegistry::class),
        $this->app->make(\Elcreator\aFina\Security\Crypt::class),
        $this->app->make(ReceiptProcessor::class),
        false,
    );
    $body = afinaFinanceBody('evt_2', 'payment.captured', $payment);
    $receiver->receive(afinaFinanceConnectionFor('test')->publicId(), $body, ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp())]);

    $processor = new ReceiptProcessor(
        $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class),
        new \Elcreator\aFina\Finance\ProviderRegistry(),
        $this->app->make(\Elcreator\aFina\Finance\Payments\PaymentJournal::class),
        $this->app->make(\Elcreator\aFina\Security\Crypt::class),
    );

    expect($processor->processDue())->toBe(1)
        ->and(DB::table('afina_finance_webhook_receipts')->value('status'))->toBe('retry')
        ->and(DB::table('afina_finance_webhook_receipts')->value('last_error_code'))->toBe('provider_unavailable');

    afinaAdvance(31);

    expect($this->app->make(ReceiptProcessor::class)->processDue())->toBe(1)
        ->and(DB::table('afina_finance_webhook_receipts')->value('status'))->toBe('done')
        ->and(afinaFinanceCaptures())->toHaveCount(1);
});

it('answers with a retryable status when verification itself cannot run', function () {
    $payment = afinaFinancePay();
    $body = afinaFinanceBody('evt_2', 'payment.captured', $payment);
    DB::table('afina_connections')->where('id', afinaFinanceConnectionFor('test')->id())->update(['credentials' => 'afn1:broken']);

    expect(afinaFinanceDeliver($body)->status)->toBe(503)
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(0);
});

it('serves the webhook route registered by the Finance service provider', function () {
    $router = afinaFinanceRouter($this->app);

    $payment = afinaFinancePay();
    $body = afinaFinanceBody('evt_2', 'payment.captured', $payment);
    $url = '/afina/finance/webhooks/' . afinaFinanceConnectionFor('test')->publicId();
    $post = function (string $signature) use ($router, $url, $body) {
        $request = Request::create($url, 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MOCK_SIGNATURE' => $signature,
        ], content: $body);
        // As the CMS does before dispatching (Core::processRoutes).
        $this->app->instance(Request::class, $request);

        return $router->dispatch($request);
    };

    $forged = $post(MockPaymentProvider::sign($body, 'not-the-secret', Carbon::now()->getTimestamp()));

    expect($forged->getStatusCode())->toBe(401)
        ->and(DB::table('afina_finance_webhook_receipts')->count())->toBe(0);

    $accepted = $post(MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp()));
    $router->getRoutes()->refreshNameLookups();

    expect($accepted->getStatusCode())->toBe(200)
        ->and(json_decode($accepted->getContent(), true))->toBe(['status' => 'accepted'])
        ->and($router->getRoutes()->getByName('aFina.finance.webhook')->gatherMiddleware())->toBe([])
        ->and(afinaFinanceCaptures())->toHaveCount(1);
});

it('links a capture by its payment reference when its remote id is another object of the payment', function () {
    $payment = afinaFinancePay();
    $remote = afinaFinancePayment($payment)->remote_payment_id;

    // The provider reports the capture on a sub-object first, then on the payment itself.
    $other = afinaFinanceDeliver(afinaFinanceBody('evt_2', 'payment.captured', $payment, ['payment_id' => 'mock_intent_1']));
    $same = afinaFinanceDeliver(afinaFinanceBody('evt_3', 'payment.captured', $payment, ['payment_ref' => null]));
    $row = afinaFinancePayment($payment);

    expect([$other->outcome, $same->outcome])->toBe(['accepted', 'accepted'])
        ->and(DB::table('afina_finance_webhook_receipts')->pluck('status')->unique()->values()->all())->toBe(['done'])
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(afinaFinanceCaptures())->toHaveCount(1)
        ->and($row->status)->toBe('captured')
        ->and($row->remote_payment_id)->toBe($remote);
});

it('never links by reference across connections or against a matching remote id', function (string $case) {
    $payment = afinaFinancePay();
    $other = afinaFinancePay(order: '814');
    $live = afinaFinancePay('live');
    $body = match ($case) {
        'remote id of one payment, reference of another' => afinaFinanceBody('evt_x', 'payment.captured', $payment, ['payment_ref' => $other]),
        'reference of a live payment on the test connection' => afinaFinanceBody('evt_x', 'payment.captured', $payment, ['payment_id' => 'mock_intent_1', 'payment_ref' => $live]),
        'unknown remote id without a reference' => afinaFinanceBody('evt_x', 'payment.captured', $payment, ['payment_id' => 'mock_intent_1', 'payment_ref' => null]),
    };

    afinaFinanceDeliver($body);

    expect(DB::table('afina_finance_webhook_receipts')->value('status'))->toBe('quarantined')
        ->and(DB::table('afina_finance_webhook_receipts')->value('last_error_code'))->toBe([
            'remote id of one payment, reference of another' => 'remote_payment_mismatch',
            'reference of a live payment on the test connection' => 'unknown_payment',
            'unknown remote id without a reference' => 'unknown_payment',
        ][$case])
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(DB::table('afina_payments')->pluck('status')->unique()->values()->all())->toBe(['pending']);
})->with(['remote id of one payment, reference of another', 'reference of a live payment on the test connection', 'unknown remote id without a reference']);

it('answers 503 through the route while the credentials cannot be read, and reads them afresh on every request', function () {
    $router = afinaFinanceRouter($this->app);
    $payment = afinaFinancePay();
    $connection = afinaFinanceConnectionFor('test');
    $url = '/afina/finance/webhooks/' . $connection->publicId();
    $post = function (string $eventId, string $secret) use ($router, $url, $payment) {
        $body = afinaFinanceBody($eventId, 'payment.pending', $payment);
        $request = Request::create($url, 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MOCK_SIGNATURE' => MockPaymentProvider::sign($body, $secret, Carbon::now()->getTimestamp()),
        ], content: $body);
        $this->app->instance(Request::class, $request);

        return $router->dispatch($request)->getStatusCode();
    };
    $secret = AFINA_FINANCE_SECRET . '_test';
    $stored = DB::table('afina_connections')->where('id', $connection->id())->value('credentials');

    $ok = $post('evt_1', $secret);
    DB::table('afina_connections')->where('id', $connection->id())->update(['credentials' => 'afn1:broken']);
    $broken = $post('evt_2', $secret);
    DB::table('afina_connections')->where('id', $connection->id())->update(['credentials' => $stored]);
    $restored = $post('evt_3', $secret);

    $repo = $this->app->make(ConnectionRepository::class);
    $repo->replaceCredentials($connection->id(), $connection->credentialsRevision(), ['webhook_secret' => 'whsec_demo_rotated']);
    $old = $post('evt_4', $secret);
    $new = $post('evt_5', 'whsec_demo_rotated');

    expect([$ok, $broken, $restored, $old, $new])->toBe([200, 503, 200, 401, 200])
        ->and(DB::table('afina_finance_webhook_receipts')->pluck('provider_event_id')->all())->toBe(['evt_1', 'evt_3', 'evt_5']);

    // The repository keeps the Crypt it was built with: only a repository built with another key fails to read.
    $this->app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $stale = $post('evt_6', 'whsec_demo_rotated');
    $this->app->forgetInstance(ConnectionRepository::class);
    $this->app->forgetInstance(WebhookReceiver::class);

    expect([$stale, $post('evt_7', 'whsec_demo_rotated')])->toBe([200, 503]);
});

function afinaFinanceFailures(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentFailed')->orderBy('stream_seq')->get()->all();
}

it('fails a pending payment once with one minimised PaymentFailed, whatever repeats it', function () {
    $payment = afinaFinancePay();

    $responses = [
        afinaFinanceDeliver(afinaFinanceBody('evt_f1', 'payment.failed', $payment, ['failure_code' => 'insufficient_funds'])),
        afinaFinanceDeliver(afinaFinanceBody('evt_f1', 'payment.failed', $payment, ['failure_code' => 'insufficient_funds'])),
        afinaFinanceDeliver(afinaFinanceBody('evt_f2', 'payment.failed', $payment, ['failure_code' => 'insufficient_funds'])),
        afinaFinanceDeliver(afinaFinanceBody('evt_f3', 'payment.expired', $payment)),
    ];
    $row = afinaFinancePayment($payment);
    $event = (new EventStore())->after(0)[0]->event;

    expect(array_column($responses, 'outcome'))->toBe(['accepted', 'duplicate', 'accepted', 'accepted'])
        ->and(DB::table('afina_finance_webhook_receipts')->pluck('status')->unique()->values()->all())->toBe(['done'])
        ->and([$row->status, $row->failure_code, $row->failure_fact_id, Carbon::parse($row->failed_at)->format('Y-m-d H:i:s.v')])
        ->toBe(['failed', 'insufficient_funds', 'failure:' . $row->remote_payment_id, '2026-12-06 09:59:00.000'])
        ->and(afinaFinanceFailures())->toHaveCount(1)
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and($event->event_type)->toBe('PaymentFailed')
        ->and($event->source_entity_id)->toBe($payment)
        ->and($event->occurred_at)->toBe('2026-12-06T09:59:00.000Z')
        ->and($event->correlation_id)->toBe(AFINA_FINANCE_CORRELATION)
        ->and($event->causation_id)->toStartWith('finance-receipt:')
        // Stored canonical (JCS), so the keys come back sorted.
        ->and(afinaCanon($event->payload))->toBe(afinaCanon([
            'payment_id' => $payment, 'status' => 'failed', 'outcome' => 'failure', 'reason' => 'insufficient_funds', 'provider' => 'mock',
            'provider_ref' => 'failure:' . $row->remote_payment_id, 'amount_minor' => 12500, 'currency' => 'EUR', 'failed_at' => '2026-12-06T09:59:00.000Z',
            'ledger_kind' => 'final', 'method_code' => 'card', 'environment' => 'test',
            'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813']], 'fees' => [],
        ]));
});

it('fails with the kind as reason when the provider names none', function (string $type, string $reason) {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_k1', $type, $payment));

    expect(afinaFinancePayment($payment)->failure_code)->toBe($reason)
        ->and(json_decode(afinaFinanceFailures()[0]->payload, true)['outcome'])->toBe(explode('.', $type)[1] === 'failed' ? 'failure' : explode('.', $type)[1]);
})->with([
    'failed' => ['payment.failed', 'payment_failed'],
    'expired' => ['payment.expired', 'expired'],
    'canceled' => ['payment.canceled', 'canceled'],
]);

it('keeps a failure that arrives while the create call is in flight', function () {
    afinaFinanceMock()->beforeCreateAnswer = static function ($request): void {
        afinaFinanceDeliver(afinaFinanceBody('evt_inflight', 'payment.canceled', $request->paymentId, [
            'payment_id' => 'mock_pay_' . substr(hash('sha256', $request->idempotencyKey), 0, 16),
        ]));
    };

    $payment = afinaFinancePay(order: '817');
    $row = afinaFinancePayment($payment);

    expect($row->status)->toBe('failed')
        ->and($row->failure_fact_id)->not->toBeNull()
        ->and($row->remote_payment_id)->not->toBeNull()
        ->and(afinaFinanceFailures())->toHaveCount(1);
});

it('never fails a captured payment, or an unknown create the fact does not name by reference or a recovery settles', function () {
    $captured = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_c1', 'payment.captured', $captured));
    afinaFinanceDeliver(afinaFinanceBody('evt_c2', 'payment.failed', $captured));

    $unknown = afinaFinancePay(order: '814');
    DB::table('afina_payments')->where('uuid', $unknown)->update(['status' => 'unknown']);
    afinaFinanceDeliver(afinaFinanceBody('evt_u1', 'payment.failed', $unknown, ['payment_ref' => null]));

    // The mock has RecoversCreate: its next attempt looks the create up, so a failure naming it changes nothing.
    $recovered = afinaFinancePay(order: '816');
    DB::table('afina_payments')->where('uuid', $recovered)->update(['status' => 'unknown']);
    afinaFinanceDeliver(afinaFinanceBody('evt_u3', 'payment.failed', $recovered));

    expect(afinaFinancePayment($captured)->status)->toBe('captured')
        ->and(afinaFinancePayment($captured)->failure_code)->toBeNull()
        ->and(afinaFinancePayment($unknown)->status)->toBe('unknown')
        ->and(afinaFinancePayment($recovered)->status)->toBe('unknown')
        ->and(afinaFinanceFailures())->toBe([])
        ->and(afinaFinanceCaptures())->toHaveCount(1);
});

it('keeps a failed payment failed on a late pending notice, but records money that arrives after all', function () {
    $payment = afinaFinancePay();
    $responses = [
        afinaFinanceDeliver(afinaFinanceBody('evt_l1', 'payment.failed', $payment)),
        afinaFinanceDeliver(afinaFinanceBody('evt_l0', 'payment.pending', $payment, ['occurred_at' => '2026-12-06T09:58:00.000Z'])),
    ];
    // Receipts swallow processing errors, so their state says which layer failed.
    $receipts = static fn () => DB::table('afina_finance_webhook_receipts')->orderBy('id')->get(['status', 'last_error_code'])->map(fn ($r) => [$r->status, $r->last_error_code])->all();

    expect(array_map(static fn ($r) => [$r->status, $r->outcome], $responses))->toBe([[200, 'accepted'], [200, 'accepted']])
        ->and($receipts())->toBe([['done', null], ['done', null]])
        ->and(afinaFinancePayment($payment)->status)->toBe('failed');

    afinaFinanceDeliver(afinaFinanceBody('evt_l2', 'payment.captured', $payment));

    expect($receipts()[2])->toBe(['done', null])
        ->and(afinaFinancePayment($payment)->status)->toBe('captured')
        ->and(afinaFinanceCaptures())->toHaveCount(1)
        ->and(afinaFinanceFailures())->toHaveCount(1);
});

it('refuses a failure reason that is not a short lowercase code', function (string $reason) {
    expect(fn () => new ProviderFact(FactKind::FAILURE, 'f1', 'p1', null, null, '2026-12-06T09:59:00.000Z', reason: $reason))
        ->toThrow(FinanceException::class);
})->with(['message text' => ['Your card was declined.'], 'too long' => [str_repeat('a', 65)], 'upper case' => ['Declined']]);

it('opens a new payment for the same intent once the provider failed the first', function () {
    $first = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_r1', 'payment.failed', $first));

    $second = afinaFinancePay();
    $again = afinaFinancePay();

    expect($second)->not->toBe($first)
        ->and($again)->toBe($second)
        ->and(afinaFinancePayment($second)->status)->toBe('pending')
        ->and(afinaFinancePayment($second)->create_operation_key)->toBe(afinaFinancePayment($first)->create_operation_key . ':attempt-2')
        ->and(afinaFinanceMock()->created)->toHaveCount(2)
        ->and(DB::table('afina_operations')->count())->toBe(2);
});

/** A stored receipt whose payload cannot be decrypted, so processing it fails. */
function afinaFinanceBrokenReceipt(): int
{
    return (int) DB::table('afina_finance_webhook_receipts')->insertGetId(['connection_id' => afinaFinanceConnectionFor('test')->id(),
        'provider' => MockPaymentProvider::ID, 'account_key' => 'acct_demo', 'environment' => 'test', 'provider_event_id' => 'evt_broken',
        'event_type' => 'payment.captured', 'body_hash' => 'sha256:' . str_repeat('0', 64), 'payload' => 'not-encrypted', 'status' => 'received',
        'attempts' => 0, 'next_at' => Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
}

it('logs the exception class of a receipt that failed to process, never its payload', function () {
    $log = new AfinaFinanceLog();
    $processor = new ReceiptProcessor(
        $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class),
        $this->app->make(\Elcreator\aFina\Finance\ProviderRegistry::class),
        $this->app->make(\Elcreator\aFina\Finance\Payments\PaymentJournal::class),
        $this->app->make(\Elcreator\aFina\Security\Crypt::class),
        logger: $log,
    );
    $id = afinaFinanceBrokenReceipt();

    $processor->process($id);

    expect(DB::table('afina_finance_webhook_receipts')->value('last_error_code'))->toBe('processing_failed')
        ->and($log->records)->toHaveCount(1)
        ->and($log->records[0][0])->toBe('warning')
        ->and(array_keys($log->records[0][2]))->toBe(['receipt_id', 'exception'])
        ->and($log->records[0][2]['receipt_id'])->toBe($id)
        ->and(is_a($log->records[0][2]['exception'], Throwable::class, true))->toBeTrue()
        ->and(json_encode($log->records))->not->toContain('not-encrypted');
});

it('logs the exception class when a verified notification cannot be stored and answers 503', function () {
    $log = new AfinaFinanceLog();
    $receiver = new \Elcreator\aFina\Finance\Webhooks\WebhookReceiver(
        $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class),
        $this->app->make(\Elcreator\aFina\Finance\ProviderRegistry::class),
        $this->app->make(\Elcreator\aFina\Security\Crypt::class),
        $this->app->make(ReceiptProcessor::class),
        logger: $log,
    );
    DB::listen(function ($query) {
        if (str_starts_with(strtolower($query->sql), 'insert') && str_contains(afinaPlainSql($query->sql), 'afina_finance_webhook_receipts ')) {
            throw new Illuminate\Database\QueryException('sqlite', $query->sql, [], new PDOException('SQLSTATE[HY000]: General error: disk I/O error'));
        }
    });
    $body = afinaFinanceBody('evt_2', 'payment.captured', afinaFinancePay());
    $connection = afinaFinanceConnectionFor('test');

    $response = $receiver->receive($connection->publicId(), $body, ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp())]);

    expect($response->status)->toBe(503)
        ->and($log->records)->toBe([['warning', 'aFina could not store a verified finance webhook; the provider is asked to retry.',
            ['connection_id' => $connection->id(), 'exception' => Illuminate\Database\QueryException::class]]]);
});

it('hands the Finance webhook services the site logger', function () {
    $log = new AfinaFinanceLog();
    $this->app->instance(Psr\Log\LoggerInterface::class, $log);
    (new \Elcreator\aFina\Finance\FinanceServiceProvider($this->app))->register();
    $this->app->make(\Elcreator\aFina\Finance\ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);

    $this->app->make(ReceiptProcessor::class)->process(afinaFinanceBrokenReceipt());

    expect(array_column($log->records, 1))->toBe(['aFina could not process a finance webhook receipt; it is retried.']);
});

it('keeps retrying a receipt and answering 503 when the logger itself throws', function () {
    $log = new AfinaFinanceThrowingLog();
    $processor = new ReceiptProcessor(
        $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class),
        $this->app->make(\Elcreator\aFina\Finance\ProviderRegistry::class),
        $this->app->make(\Elcreator\aFina\Finance\Payments\PaymentJournal::class),
        $this->app->make(\Elcreator\aFina\Security\Crypt::class),
        logger: $log,
    );
    $processor->process(afinaFinanceBrokenReceipt());

    expect(DB::table('afina_finance_webhook_receipts')->value('last_error_code'))->toBe('processing_failed');

    $receiver = new \Elcreator\aFina\Finance\Webhooks\WebhookReceiver(
        $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class),
        $this->app->make(\Elcreator\aFina\Finance\ProviderRegistry::class),
        $this->app->make(\Elcreator\aFina\Security\Crypt::class),
        $processor,
        logger: $log,
    );
    DB::listen(function ($query) {
        if (str_starts_with(strtolower($query->sql), 'insert') && str_contains(afinaPlainSql($query->sql), 'afina_finance_webhook_receipts ')) {
            throw new Illuminate\Database\QueryException('sqlite', $query->sql, [], new PDOException('disk I/O error'));
        }
    });
    $body = afinaFinanceBody('evt_3', 'payment.captured', afinaFinancePay());
    $connection = afinaFinanceConnectionFor('test');

    expect($receiver->receive($connection->publicId(), $body, ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp())])->status)->toBe(503);
});

it('logs and answers 503 when verification itself throws', function () {
    $log = new AfinaFinanceLog();
    $connection = afinaFinanceConnectionFor('test');
    DB::table('afina_connections')->where('id', $connection->id())->update(['credentials' => 'corrupt']);
    $receiver = new \Elcreator\aFina\Finance\Webhooks\WebhookReceiver(
        $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class),
        $this->app->make(\Elcreator\aFina\Finance\ProviderRegistry::class),
        $this->app->make(\Elcreator\aFina\Security\Crypt::class),
        $this->app->make(ReceiptProcessor::class),
        logger: $log,
    );

    expect($receiver->receive($connection->publicId(), '{}', ['X-Mock-Signature' => 't=1,v1=' . str_repeat('0', 64)])->status)->toBe(503)
        ->and($log->records)->toHaveCount(1)
        ->and($log->records[0][2])->toBe(['connection_id' => $connection->id(), 'exception' => \Elcreator\aFina\Security\CryptException::class]);
});
