<?php

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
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
    $router = new Router(new Dispatcher($this->app), $this->app);
    $this->app->instance('router', $router);
    $this->app->singleton(CallableDispatcherContract::class, static fn ($app) => new CallableDispatcher($app));
    $provider = new FinanceServiceProvider($this->app);
    $provider->register();
    $this->app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    Artisan::forgetBootstrappers();
    $provider->boot();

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
