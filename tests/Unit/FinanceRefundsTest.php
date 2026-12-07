<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Console\RecoverCommand;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundOutcome;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A provider that refunds only whole captures: capability `refund` without the `partial_refund` limit. */
final class AfinaRefundsWholeProvider implements PaymentProviderInterface, Refundable
{
    /** @var list<array<string, mixed>> */
    public static array $refunds = [];

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'whole', name: 'Whole', sdkVersion: '1.0', package: 'tests', version: '0.0.0',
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
        return new PaymentResult(OutcomeStatus::PENDING, 'whole_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        self::$refunds[] = $request->toArray();

        return RefundResult::confirmed('re_whole_' . count(self::$refunds), '2026-12-06T10:00:00.000Z');
    }

    public function findRefund(RefundRequest $request): ?RefundResult
    {
        return null;
    }
}

/** A provider without refunds. */
final class AfinaRefundsNoneProvider implements PaymentProviderInterface
{
    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: 'norefund', name: 'No refunds', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'none_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }
}

/** A captured mock payment of order 813: opened through the initiator, captured by a verified webhook. */
function afinaRefundsCaptured(string $environment = 'test', int $amount = 12500): string
{
    $uuid = afinaFinancePay($environment, $amount);
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_' . $uuid, 'payment.captured', $uuid, livemode: $environment === 'live'), $environment);

    return $uuid;
}

function afinaRefund(string $payment, int $amount, string $key = 'refund/813/1/nonce-a', array $options = []): RefundOutcome
{
    return Container::getInstance()->make(PaymentRefunder::class)->refund(new RefundInstruction(
        $payment,
        new Money($amount, $options['currency'] ?? 'EUR'),
        $key,
        'manager:7',
        $options['reason'] ?? 'damaged in transit',
        $options['capture'] ?? null,
        $options['environment'] ?? null,
    ));
}

function afinaRefundRefusal(callable $call): ?string
{
    try {
        $call();
    } catch (RefundRefusedException $e) {
        return $e->reason;
    }

    return null;
}

/** A refund notification of the mock provider for the payment. */
function afinaRefundBody(string $eventId, string $type, string $payment, array $data): string
{
    return afinaFinanceBody($eventId, $type, $payment, $data);
}

function afinaRefundEvents(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentRefunded')->orderBy('stream_seq')->pluck('event_id')
        ->map(static fn ($id) => (new EventStore())->find($id)->event)->all();
}

function afinaRefundJournal(string $payment): array
{
    return DB::table('afina_transactions')->where('payment_id', afinaFinancePayment($payment)->id)->where('type', 'refund')->orderBy('id')->get()->all();
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->singleton(PaymentRefunder::class);
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = ['afina_refund'];
    $this->mock = afinaFinanceMock();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('refunds a whole capture once: one refund row in the journal, refunded_minor and one PaymentRefunded', function () {
    $payment = afinaRefundsCaptured();

    $outcome = afinaRefund($payment, 12500);
    $journal = afinaRefundJournal($payment);
    $capture = DB::table('afina_transactions')->where('type', 'capture')->first();
    $events = afinaRefundEvents();

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toStartWith('re_mock_')
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and($this->mock->refunds[0])->toMatchArray(['refund_id' => $outcome->refundId, 'payment_id' => $payment, 'capture_ref' => 'cap_1',
            'money' => ['amount_minor' => 12500, 'currency' => 'EUR'], 'reason' => 'damaged in transit'])
        ->and($journal)->toHaveCount(1)
        ->and([(int) $journal[0]->amount_minor, $journal[0]->parent_fact_id, $journal[0]->provider_fact_id, $journal[0]->effect_code])
        ->toBe([12500, $capture->fact_id, $outcome->providerRefundId, 'refunded'])
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(12500)
        ->and(afinaFinancePayment($payment)->status)->toBe('captured')
        ->and($events)->toHaveCount(1);

    $p = $events[0]->payload;

    expect($p)->toMatchArray([
        'fact_id' => $journal[0]->fact_id, 'parent_fact_id' => $capture->fact_id, 'payment_id' => $payment, 'refund_id' => $outcome->refundId,
        'provider' => 'mock', 'provider_ref' => $outcome->providerRefundId, 'parent_provider_ref' => 'cap_1', 'amount_minor' => 12500,
        'currency' => 'EUR', 'refunded_at' => '2026-12-06T10:00:00.000Z', 'reason' => 'damaged in transit', 'environment' => 'test', 'lines' => [],
    ])
        ->and($p['context'])->toMatchArray(['environment' => 'test', 'actorId' => 'manager:7', 'causationId' => 'refund:' . $outcome->refundId])
        ->and($p['allocations'])->toHaveCount(1)
        ->and($p['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => 12500])
        ->and($events[0]->source_entity_id)->toBe($payment)
        ->and($events[0]->occurred_at)->toBe('2026-12-06T10:00:00.000Z');
});

it('refunds part, then another part down to zero, and refuses anything beyond', function () {
    $payment = afinaRefundsCaptured();

    $first = afinaRefund($payment, 2500, 'k-1');
    $second = afinaRefund($payment, 10000, 'k-2');
    $third = afinaRefundRefusal(fn () => afinaRefund($payment, 1, 'k-3'));

    expect([$first->status, $second->status])->toBe([RefundStatus::CONFIRMED, RefundStatus::CONFIRMED])
        ->and($third)->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and(array_map(static fn ($t) => (int) $t->amount_minor, afinaRefundJournal($payment)))->toBe([2500, 10000])
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(12500)
        ->and(afinaRefundEvents())->toHaveCount(2)
        ->and($this->mock->refunds)->toHaveCount(2);
});

it('calls the provider once for a repeated request with the same key and returns its state', function () {
    $payment = afinaRefundsCaptured();

    $first = afinaRefund($payment, 5000, 'refund/813/1/nonce-a');
    $again = afinaRefund($payment, 5000, 'refund/813/1/nonce-a');

    expect($again)->toEqual($first)
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 4000, 'refund/813/1/nonce-a')))->toBe(RefundRefusedException::CONFLICT)
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('keeps an unknown refund reserved, so a request with another key cannot take the same money', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;

    $unknown = afinaRefund($payment, 10000, 'k-1');
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;

    expect($unknown->status)->toBe(RefundStatus::UNKNOWN)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 12500, 'k-2')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 2501, 'k-3')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and(afinaRefund($payment, 2500, 'k-4')->status)->toBe(RefundStatus::CONFIRMED)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and($this->mock->refunds)->toHaveCount(2);
});

it('resolves a refund that timed out after sending to confirmed by looking it up, never by refunding again', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;

    $unknown = afinaRefund($payment, 12500);
    $reserved = DB::table('afina_refunds')->value('status');
    $again = afinaRefund($payment, 12500);

    expect([$unknown->status, $reserved])->toBe([RefundStatus::UNKNOWN, RefundStatus::UNKNOWN])
        ->and(afinaRefundEvents())->toHaveCount(1)
        ->and($again->status)->toBe(RefundStatus::CONFIRMED)
        ->and($again->providerRefundId)->toStartWith('re_mock_')
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and($this->mock->refundLookups)->toBe(1)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(afinaRefundEvents())->toHaveCount(1);
});

it('resolves a refund that never reached the provider to failed and releases the money for a new request', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($payment, 12500, 'k-1');
    $this->mock->remoteRefunds = []; // the request was lost before the provider applied it
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;

    $failed = afinaRefund($payment, 12500, 'k-1');
    $again = afinaRefund($payment, 12500, 'k-1');
    $fresh = afinaRefund($payment, 12500, 'k-2');

    expect([$failed->status, $failed->errorCode])->toBe([RefundStatus::FAILED, PaymentRefunder::NOT_RECEIVED])
        ->and($again->status)->toBe(RefundStatus::FAILED)
        ->and($fresh->status)->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds)->toHaveCount(2)
        ->and($this->mock->refundLookups)->toBe(1)
        ->and(afinaRefundJournal($payment))->toHaveCount(1);
});

it('resolves unknown and pending refunds in the background without sending one', function () {
    $a = afinaRefundsCaptured('test', 12500);
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($a, 5000, 'k-unknown');
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $pending = afinaRefund($a, 3000, 'k-pending');

    expect($pending->status)->toBe(RefundStatus::PENDING)
        ->and($pending->providerRefundId)->toStartWith('re_mock_');

    // The provider finished the pending one meanwhile.
    $key = array_key_last($this->mock->remoteRefunds);
    $this->mock->remoteRefunds[$key] = RefundResult::confirmed($pending->providerRefundId, '2026-12-06T10:00:00.000Z')->toArray();
    afinaAdvance(60);

    $changed = $this->app->make(PaymentRefunder::class)->recover();

    expect($changed)->toBe(2)
        ->and(DB::table('afina_refunds')->orderBy('id')->pluck('status')->all())->toBe([RefundStatus::CONFIRMED, RefundStatus::CONFIRMED])
        ->and($this->mock->refunds)->toHaveCount(2)
        ->and(afinaRefundJournal($a))->toHaveCount(2)
        ->and((int) afinaFinancePayment($a)->refunded_minor)->toBe(8000)
        ->and($this->app->make(PaymentRefunder::class)->recover())->toBe(0);
});

it('fails a pending refund the provider reports failed and releases its amount', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $pending = afinaRefund($payment, 12500, 'k-1');

    afinaFinanceDeliver(afinaRefundBody('evt_rf_1', 'refund.failed', $payment, ['refund_id' => $pending->providerRefundId, 'failure_code' => 'expired_card']));
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;

    expect(DB::table('afina_refunds')->where('uuid', $pending->refundId)->first())->toMatchObject(['status' => 'failed', 'error_code' => 'expired_card'])
        ->and(afinaRefund($payment, 12500, 'k-2')->status)->toBe(RefundStatus::CONFIRMED)
        ->and(afinaRefundJournal($payment))->toHaveCount(1);
});

it('releases a reservation that was never dispatched once it is stale, and nobody can send that key afterwards', function () {
    $payment = afinaRefundsCaptured();
    // As if the process died after the reservation committed and before the provider call.
    $capture = DB::table('afina_transactions')->where('type', 'capture')->first();
    DB::table('afina_refunds')->insert(['uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e70', 'payment_id' => afinaFinancePayment($payment)->id,
        'parent_fact_id' => $capture->fact_id, 'amount_minor' => 12500, 'currency' => 'EUR', 'status' => 'requested', 'reason' => '',
        'actor' => 'manager:7', 'idempotency_key' => 'afina.payment.refund:test:lost', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $refunder = $this->app->make(PaymentRefunder::class);

    expect($refunder->recover())->toBe(0)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 100, 'k-1')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE);

    afinaAdvance(901);

    expect($refunder->recover())->toBe(1)
        ->and(DB::table('afina_refunds')->where('idempotency_key', 'afina.payment.refund:test:lost')->first())
        ->toMatchObject(['status' => 'failed', 'error_code' => PaymentRefunder::NOT_DISPATCHED])
        ->and(DB::table('afina_operations')->where('idempotency_key', 'afina.payment.refund:test:lost')->value('state'))->toBe('failed')
        ->and($this->mock->refunds)->toBe([])
        ->and(afinaRefund($payment, 12500, 'k-1')->status)->toBe(RefundStatus::CONFIRMED);
});

it('confirms the same refund row when the webhook arrives before the provider answer: one refund, one event', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->beforeRefundAnswer = function (RefundRequest $request, RefundResult $applied) use ($payment) {
        afinaFinanceDeliver(afinaRefundBody('evt_rs_1', 'refund.succeeded', $payment,
            ['refund_id' => $applied->providerRefundId, 'refund_ref' => $request->refundId, 'amount_minor' => 4000]));
    };

    $outcome = afinaRefund($payment, 4000);
    // The provider retries its notification later.
    afinaFinanceDeliver(afinaRefundBody('evt_rs_2', 'refund.succeeded', $payment,
        ['refund_id' => $outcome->providerRefundId, 'refund_ref' => $outcome->refundId, 'amount_minor' => 4000]));

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(afinaRefundEvents())->toHaveCount(1)
        ->and(afinaRefundEvents()[0]->payload['refund_id'])->toBe($outcome->refundId)
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(4000);
});

it('accepts a refund made in the provider dashboard as a fact without an operation', function () {
    $payment = afinaRefundsCaptured();

    afinaFinanceDeliver(afinaRefundBody('evt_dash_1', 'refund.succeeded', $payment, ['refund_id' => 're_dash_1', 'amount_minor' => 7000]));
    $row = DB::table('afina_refunds')->first();

    expect($row)->toMatchObject(['status' => 'confirmed', 'operation_id' => null, 'idempotency_key' => null, 'actor' => null,
        'provider_refund_id' => 're_dash_1', 'amount_minor' => 7000])
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(afinaRefundEvents())->toHaveCount(1)
        ->and(afinaRefundEvents()[0]->payload['refund_id'])->toBe($row->uuid)
        ->and(afinaRefundEvents()[0]->payload['context'])->not->toHaveKey('actorId')
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 5501, 'k-1')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and(afinaRefund($payment, 5500, 'k-2')->status)->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('quarantines a refund fact that would return more than was captured', function () {
    $payment = afinaRefundsCaptured();

    afinaFinanceDeliver(afinaRefundBody('evt_dash_2', 'refund.succeeded', $payment, ['refund_id' => 're_dash_2', 'amount_minor' => 12501]));
    $receipt = DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_dash_2')->first();

    expect([$receipt->status, $receipt->last_error_code])->toBe(['quarantined', 'over_refund'])
        ->and(afinaRefundJournal($payment))->toBe([])
        ->and(afinaRefundEvents())->toBe([]);
});

it('refuses before reserving or calling the provider', function (string $reason, Closure $call) {
    $payment = afinaRefundsCaptured();

    expect(afinaRefundRefusal(fn () => $call($payment)))->toBe($reason)
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and($this->mock->refunds)->toBe([]);
})->with([
    'no afina_refund permission' => [RefundRefusedException::PERMISSION_DENIED, function (string $payment) {
        AfinaTestCore::$permissions = ['afina_manage', 'afina_view'];

        return afinaRefund($payment, 100);
    }],
    'no signed-in manager' => [RefundRefusedException::PERMISSION_DENIED, function (string $payment) {
        AfinaTestCore::$loginUserId = 0;

        return afinaRefund($payment, 100);
    }],
    'test and live differ' => [RefundRefusedException::ENVIRONMENT_MISMATCH, fn (string $payment) => afinaRefund($payment, 100, options: ['environment' => 'live'])],
    'another currency' => [RefundRefusedException::CURRENCY_MISMATCH, fn (string $payment) => afinaRefund($payment, 100, options: ['currency' => 'USD'])],
    'more than captured' => [RefundRefusedException::EXCEEDS_REFUNDABLE, fn (string $payment) => afinaRefund($payment, 12501)],
    'another capture' => [RefundRefusedException::CAPTURE_REQUIRED, fn (string $payment) => afinaRefund($payment, 100, options: ['capture' => 'cap_other'])],
    'unknown payment' => [RefundRefusedException::PAYMENT_NOT_FOUND, fn () => afinaRefund('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e00', 100)],
    'disabled connection' => [RefundRefusedException::CONNECTION_UNAVAILABLE, function (string $payment) {
        $test = afinaFinanceConnectionFor('test');
        Container::getInstance()->make(ConnectionRepository::class)->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', 'test', 'acct_demo',
            'disabled', expectedRevision: $test->configRevision()));

        return afinaRefund($payment, 100);
    }],
]);

it('refuses a provider without refunds and a partial refund where the provider refunds only whole captures', function () {
    $registry = $this->app->make(ProviderRegistry::class);
    $repo = $this->app->make(ConnectionRepository::class);
    $journal = $this->app->make(PaymentJournal::class);

    foreach ([[AfinaRefundsWholeProvider::class, 'whole'], [AfinaRefundsNoneProvider::class, 'norefund']] as [$class, $id]) {
        $registry->registerProvider((new $class())->manifest(), $class);
        $connection = $repo->upsert(new ConnectionChange($id, 'payment', 'test', 'acct_' . $id, 'active'));
        $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'demo_fixture']);
        $context = new \Elcreator\aFina\Finance\Data\ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION);
        $uuid = $this->app->make(\Elcreator\aFina\Finance\Payments\PaymentInitiator::class)->initiate(new \Elcreator\aFina\Finance\Payments\PaymentInitiation(
            $context, new Money(6000, 'EUR'), 'scommerce', 'order', '900', 'checkout:' . $id, 'final', 'card'))->paymentId;
        DB::transaction(fn () => $journal->apply($connection, new ProviderFact(FactKind::CAPTURE, 'ch_' . $id, afinaFinancePayment($uuid)->remote_payment_id,
            $uuid, new Money(6000, 'EUR'), '2026-12-06T09:59:00.000Z'), 'test'));
        $payments[$id] = $uuid;
    }

    expect(afinaRefundRefusal(fn () => afinaRefund($payments['norefund'], 6000)))->toBe(RefundRefusedException::REFUND_UNSUPPORTED)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payments['whole'], 5999)))->toBe(RefundRefusedException::PARTIAL_UNSUPPORTED)
        ->and(AfinaRefundsWholeProvider::$refunds)->toBe([])
        ->and(afinaRefund($payments['whole'], 6000)->status)->toBe(RefundStatus::CONFIRMED)
        ->and(AfinaRefundsWholeProvider::$refunds)->toHaveCount(1);
});

it('shows observers of PaymentRefunded only id, status, amount, currency and time', function () {
    $payment = afinaRefundsCaptured();
    afinaRefund($payment, 12500);

    $view = (new Minimiser())->project(EventRecord::forEvent(afinaRefundEvents()[0], 1, 'eu', 1), 'observer');

    expect(array_keys($view->event->payload))->toBe(['id', 'status', 'amount_minor', 'currency', 'occurred_at', 'environment'])
        ->and($view->event->payload['status'])->toBe('PaymentRefunded')
        ->and($view->event->payload['amount_minor'])->toBe(12500);
});

it('wires the refunder through the Finance service provider with the manager grant, and resolves through the command', function () {
    (new FinanceServiceProvider($this->app))->register();
    $this->app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    $this->mock = afinaFinanceMock();
    $payment = afinaRefundsCaptured();
    AfinaTestCore::$permissions = ['afina_manage', 'afina_view'];

    expect(afinaRefundRefusal(fn () => afinaRefund($payment, 100, 'k-0')))->toBe(RefundRefusedException::PERMISSION_DENIED);

    AfinaTestCore::$permissions = ['afina_refund'];
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($payment, 12500, 'k-1');
    afinaAdvance(60);

    $command = new RecoverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput(['--limit' => '10'], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    expect($command->handle($this->app->make(PaymentRefunder::class)))->toBe(0)
        ->and(trim($output->fetch()))->toBe('[afina:finance:recover] resolved 1.')
        ->and(DB::table('afina_refunds')->value('status'))->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds)->toHaveCount(1);
});
