<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Payments\ConnectionTester;
use Elcreator\aFina\Finance\Payments\InitiatedPayment;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Payments\TooManyAttemptsException;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\EventStore;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

/** A provider without the optional RecoversCreate contract; every create() times out. */
final class AfinaPlainPaymentProvider implements PaymentProviderInterface
{
    public static int $creates = 0;

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'plain', name: 'Plain', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['card']);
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
        self::$creates++;

        return new PaymentResult(OutcomeStatus::UNKNOWN);
    }
}

/** Card in any currency, SEPA in euro only; opens every payment. */
final class AfinaSepaPaymentProvider implements PaymentProviderInterface
{
    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'sepa', name: 'Sepa', sdkVersion: '1.0', package: 'tests', version: '0.0.0',
            paymentMethods: ['card', 'sepa_debit'], methodCurrencies: ['card' => [], 'sepa_debit' => ['EUR']]);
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
        return new PaymentResult(OutcomeStatus::PENDING, 'sepa_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }
}

/** Rejects with message text instead of a code. */
final class AfinaChattyPaymentProvider implements PaymentProviderInterface
{
    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'chatty', name: 'Chatty', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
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
        return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'card declined for ann.buyer');
    }
}

/** Reports one real account whatever key the connection holds, like a provider whose account id comes with the grant. */
final class AfinaDeferredPaymentProvider implements PaymentProviderInterface
{
    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'deferredpay', name: 'Deferred', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), 'acct_real');
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'unused');
    }
}

/** The same intent as afinaFinancePay() again, as a checkout retry would send it. */
function afinaFinanceRetry(): InitiatedPayment
{
    $connection = afinaFinanceConnectionFor('test');
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION, 'evo-web-user:42');

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context, new Money(12500, 'EUR'), 'scommerce', 'order', '813', 'checkout:813:1', 'final', 'card',
    ));
}

function afinaFinanceSnapshot(): array
{
    return [
        'connections' => DB::table('afina_connections')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'payments' => DB::table('afina_payments')->count(),
        'events' => DB::table('afina_events')->count(),
        'deliveries' => DB::table('afina_deliveries')->count(),
    ];
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('opens a payment through the operation runner with its context frozen', function () {
    $uuid = afinaFinancePay();
    $payment = afinaFinancePayment($uuid);
    $operation = DB::table('afina_operations')->where('id', $payment->create_operation_id)->first();
    $created = afinaFinanceMock()->created;

    expect($payment->status)->toBe('pending')
        ->and($payment->remote_payment_id)->toStartWith('mock_pay_')
        ->and($payment->environment)->toBe('test')
        ->and((int) $payment->amount_minor)->toBe(12500)
        ->and(json_decode($payment->context, true)['environment'])->toBe('test')
        ->and($operation->class)->toBe('financial_write')
        ->and($operation->scope)->toBe('finance.payment.create')
        ->and($operation->state)->toBe('succeeded')
        ->and($operation->idempotency_key)->toBe($payment->create_operation_key)
        ->and($created)->toHaveCount(1)
        ->and($created[0]['payment_id'])->toBe($uuid)
        ->and($created[0]['idempotency_key'])->toBe($payment->create_operation_key)
        ->and(json_encode($created[0]))->not->toContain(AFINA_FINANCE_SECRET);
});

it('opens one payment per intent and never calls the provider twice for it', function () {
    $first = afinaFinancePay();
    $second = afinaFinancePay();

    expect($second)->toBe($first)
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and(afinaFinanceMock()->created)->toHaveCount(1);
});

it('refuses to reuse an intent with a different amount', function () {
    afinaFinancePay();

    expect(fn () => afinaFinancePay(amount: 100))->toThrow(FinanceException::class)
        ->and(afinaFinanceMock()->created)->toHaveCount(1);
});

it('records a provider rejection as a failed payment, not an unknown one', function () {
    afinaFinanceMock()->nextOutcome = OutcomeStatus::REJECTED;
    $payment = afinaFinancePayment(afinaFinancePay());

    expect($payment->status)->toBe('failed')
        ->and([$payment->failure_code, $payment->failure_fact_id, Carbon::parse($payment->failed_at)->format('Y-m-d H:i:s.v')])->toBe(['declined', null, '2026-12-06 10:00:00.000'])
        ->and(DB::table('afina_operations')->value('state'))->toBe('failed');
});

it('opens the next attempt of an intent once its create was refused, and keeps using it', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::REJECTED;
    $first = afinaFinancePay();

    $mock->nextOutcome = OutcomeStatus::PENDING;
    $second = afinaFinanceRetry();
    $third = afinaFinanceRetry();
    $key = afinaFinancePayment($first)->create_operation_key;

    expect($second->paymentId)->not->toBe($first)
        ->and($third->paymentId)->toBe($second->paymentId)
        ->and($second->status)->toBe('pending')
        ->and(afinaFinancePayment($second->paymentId)->create_operation_key)->toBe($key . ':attempt-2')
        ->and(afinaFinancePayment($second->paymentId)->failure_code)->toBeNull()
        ->and(array_column($mock->created, 'idempotency_key'))->toBe([$key, $key . ':attempt-2'])
        ->and(DB::table('afina_operations')->pluck('state', 'idempotency_key')->all())->toEqual([$key => 'failed', $key . ':attempt-2' => 'succeeded']);

    // A failed second attempt gives way to a third.
    DB::table('afina_payments')->where('uuid', $second->paymentId)->update(['status' => 'failed']);

    expect(afinaFinancePayment(afinaFinanceRetry()->paymentId)->create_operation_key)->toBe($key . ':attempt-3');
});

it('publishes one minimised PaymentFailed with outcome rejected for a refused create', function () {
    afinaFinanceMock()->nextOutcome = OutcomeStatus::REJECTED;
    $uuid = afinaFinancePay();
    $payment = afinaFinancePayment($uuid);
    $events = (new EventStore())->after(0);
    $event = $events[0]->event;

    expect($events)->toHaveCount(1)
        ->and($event->event_type)->toBe('PaymentFailed')
        ->and($event->source_entity_id)->toBe($uuid)
        ->and($event->occurred_at)->toBe('2026-12-06T10:00:00.000Z')
        ->and($event->correlation_id)->toBe(AFINA_FINANCE_CORRELATION)
        ->and($event->causation_id)->toBe($payment->create_operation_id)
        ->and($event->payload)->toEqual([
            'payment_id' => $uuid, 'status' => 'failed', 'outcome' => 'rejected', 'reason' => 'declined', 'provider' => 'mock',
            'provider_ref' => null, 'amount_minor' => 12500, 'currency' => 'EUR', 'failed_at' => '2026-12-06T10:00:00.000Z',
            'ledger_kind' => 'final', 'method_code' => 'card', 'environment' => 'test',
            'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813']], 'fees' => [],
        ])
        ->and(json_encode($event->payload))->not->toContain('acct_demo')
        ->and(json_encode($event->payload))->not->toContain('evo-web-user');
});

it('refuses the attempt after five failed ones without a payment row or a provider call', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::REJECTED;
    afinaFinancePay();

    for ($i = 2; $i <= 5; $i++) {
        afinaFinanceRetry();
    }

    expect(fn () => afinaFinanceRetry())->toThrow(TooManyAttemptsException::class, 'failed 5 times')
        ->and(TooManyAttemptsException::CODE)->toBe('AFINA_TOO_MANY_ATTEMPTS')
        ->and(DB::table('afina_payments')->count())->toBe(5)
        ->and($mock->created)->toHaveCount(5)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentFailed')->count())->toBe(5);

    // Another intent is not affected.
    $mock->nextOutcome = OutcomeStatus::PENDING;

    expect(afinaFinancePayment(afinaFinancePay(order: '814'))->status)->toBe('pending');
});

/** Opens the next attempt of order 813 and lets the provider report it failed with the given notification type. */
function afinaFinanceFailedAttempt(int $n, string $type): string
{
    $uuid = $n === 1 ? afinaFinancePay() : afinaFinanceRetry()->paymentId;
    afinaFinanceDeliver(afinaFinanceBody('evt_attempt_' . $n, $type, $uuid));

    return $uuid;
}

it('never locks an order for expired or canceled checkouts', function () {
    $types = ['payment.expired', 'payment.canceled'];
    $failed = array_map(static fn (int $n) => afinaFinanceFailedAttempt($n, $types[$n % 2]), range(1, 6));
    $next = afinaFinanceRetry();

    expect(DB::table('afina_payments')->whereIn('uuid', $failed)->pluck('failure_outcome')->unique()->sort()->values()->all())->toBe(['canceled', 'expired'])
        ->and(DB::table('afina_payments')->whereIn('uuid', $failed)->pluck('status')->unique()->all())->toBe(['failed'])
        ->and($next->status)->toBe('pending')
        ->and(DB::table('afina_payments')->count())->toBe(7);
});

it('locks after five provider failures within the window', function () {
    foreach (range(1, 5) as $n) {
        afinaFinanceFailedAttempt($n, 'payment.failed');
    }

    expect(fn () => afinaFinanceRetry())->toThrow(TooManyAttemptsException::class, 'failed 5 times in 1440 minutes')
        ->and(DB::table('afina_payments')->pluck('failure_outcome')->unique()->all())->toBe(['failure'])
        ->and(afinaFinanceMock()->created)->toHaveCount(5);
});

it('counts only failures within the window', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::REJECTED;
    afinaFinancePay();

    foreach (range(2, 4) as $n) {
        afinaFinanceRetry();
    }

    // Four failures a day and a minute ago no longer count; the fifth and sixth do not reach the limit.
    Carbon::setTestNow(Carbon::now()->addMinutes(1441));
    afinaFinanceRetry();
    $mock->nextOutcome = OutcomeStatus::PENDING;

    expect(afinaFinanceRetry()->status)->toBe('pending')
        ->and(DB::table('afina_payments')->where('failure_outcome', 'rejected')->count())->toBe(5);
});

it('takes the failed attempts limit and window from config, where 0 means no limit', function (int $limit, int $window, int $opened) {
    (new FinanceServiceProvider($this->app))->register();
    $this->app['config']->set('cms.settings.aFina.finance.max_failed_attempts', $limit);
    $this->app['config']->set('cms.settings.aFina.finance.failed_attempts_window_minutes', $window);
    $this->app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    afinaFinanceMock()->nextOutcome = OutcomeStatus::REJECTED;
    afinaFinancePay();

    for ($i = 1; $i < 7; $i++) {
        // Each attempt fails ten minutes after the one before.
        Carbon::setTestNow(Carbon::now()->addMinutes(10));

        try {
            afinaFinanceRetry();
        } catch (TooManyAttemptsException) {
        }
    }

    $initiator = fn (int $max, int $minutes) => new PaymentInitiator($this->app->make(ConnectionRepository::class), $this->app->make(ProviderRegistry::class),
        $this->app->make(OperationRunner::class), $this->app->make(EventPublisher::class), $max, $minutes);

    expect(DB::table('afina_payments')->count())->toBe($opened)
        ->and(fn () => $initiator(-1, 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $initiator(5, 0))->toThrow(InvalidArgumentException::class);
})->with([
    'two' => [2, 1440, 2],
    'no limit' => [0, 1440, 7],
    // Only the failures of the last 15 minutes count, so two never pile up.
    'two in 15 minutes' => [2, 15, 7],
]);

it('keeps only a bare provider code as the failure reason, never message text', function () {
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaChattyPaymentProvider::manifestDefinition(), AfinaChattyPaymentProvider::class);
    $connection = $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange('chatty', 'payment', 'test', 'acct_chatty', 'active'));
    $context = new ExecutionContext('test', $connection->id(), 'acct_chatty', AFINA_FINANCE_CORRELATION);
    $initiated = $this->app->make(PaymentInitiator::class)->initiate(new PaymentInitiation($context, new Money(500, 'EUR'), 'scommerce', 'order', '9', 'checkout:9:1'));

    expect($initiated->status)->toBe('failed')
        ->and(afinaFinancePayment($initiated->paymentId)->failure_code)->toBe('rejected');
});

it('never opens a second attempt while the first is unknown', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::UNKNOWN;
    $first = afinaFinancePay();
    $mock->remote = [];

    expect(afinaFinanceRetry()->paymentId)->toBe($first)
        ->and(DB::table('afina_payments')->count())->toBe(1);
});

it('keeps an ambiguous provider outcome unknown', function () {
    afinaFinanceMock()->nextOutcome = OutcomeStatus::UNKNOWN;

    expect(afinaFinancePayment(afinaFinancePay())->status)->toBe('unknown')
        ->and(DB::table('afina_operations')->value('state'))->toBe('unknown');
});

it('opens no payment on a connection whose account key is still provisional, and checks it without comparing the key', function () {
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaDeferredPaymentProvider::manifestDefinition(), AfinaDeferredPaymentProvider::class);
    $repo = $this->app->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange('deferredpay', 'payment', 'test', '', 'active', provisionalAccount: true));
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION);
    $initiation = new PaymentInitiation($context, new Money(100, 'EUR'), 'scommerce', 'order', '1', 'i');
    $tester = $this->app->make(ConnectionTester::class);

    expect(fn () => $this->app->make(PaymentInitiator::class)->initiate($initiation))->toThrow(FinanceException::class, 'no bound account')
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and($tester->test($connection->id(), 'manager:1')->ok)->toBeTrue();

    $repo->bindAccountKey($connection, 'acct_other');

    expect($tester->test($connection->id(), 'manager:1')->ok)->toBeFalse();
});

it('refuses a context that does not match the connection', function () {
    $live = afinaFinanceConnectionFor('live');
    $context = new ExecutionContext('test', $live->id(), $live->accountKey(), AFINA_FINANCE_CORRELATION);
    $initiation = new PaymentInitiation($context, new Money(100, 'EUR'), 'scommerce', 'order', '1', 'i');

    expect(fn () => $this->app->make(PaymentInitiator::class)->initiate($initiation))->toThrow(FinanceException::class)
        ->and(DB::table('afina_payments')->count())->toBe(0);
});

it('refuses a payment for an order without its commerce source, and a provider method code over 64 bytes', function () {
    $test = afinaFinanceConnectionFor('test');
    $context = new ExecutionContext('test', $test->id(), $test->accountKey(), AFINA_FINANCE_CORRELATION);
    $initiation = new PaymentInitiation($context, new Money(100, 'EUR'), '', 'order', '1', 'i');

    expect(fn () => $this->app->make(PaymentInitiator::class)->initiate($initiation))->toThrow(FinanceException::class, 'names its commerce source')
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(fn () => new ProviderFact(FactKind::CAPTURE, 'cap_1', 'pi_1', null, new Money(100, 'EUR'), '2026-12-06T10:00:00.000Z', str_repeat('m', 65)))
        ->toThrow(FinanceException::class, 'method code');
});

it('rejects an unknown environment in the execution context', function () {
    expect(fn () => new ExecutionContext('staging', 'c', 'a', AFINA_FINANCE_CORRELATION))->toThrow(FinanceException::class);
});

it('tests a connection read-only without switching the site to it', function () {
    $test = afinaFinanceConnectionFor('test');
    $before = afinaFinanceSnapshot();
    $tester = $this->app->make(ConnectionTester::class);

    $first = $tester->test($test->id(), 'manager:1');
    $second = $tester->test($test->id(), 'manager:1');

    expect($first->ok)->toBeTrue()
        ->and($first->environment)->toBe('test')
        ->and($second->ok)->toBeTrue()
        ->and(afinaFinanceMock()->healthChecks)->toBe(2) // a fresh observation each time, not a replay
        ->and(afinaFinanceMock()->created)->toBe([])
        ->and(afinaFinanceSnapshot())->toBe($before)
        ->and(DB::table('afina_operations')->pluck('class')->unique()->values()->all())->toBe(['read']);

    // Live checkout still routes to the live connection after the sandbox check.
    $livePayment = afinaFinancePayment(afinaFinancePay('live'));

    expect($livePayment->connection_id)->toBe(afinaFinanceConnectionFor('live')->id())
        ->and($livePayment->environment)->toBe('live');
});

it('recovers a create that timed out on the next attempt, without a second create', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::UNKNOWN;
    $uuid = afinaFinancePay();
    $lost = afinaFinancePayment($uuid);

    $mock->nextOutcome = OutcomeStatus::PENDING;
    $retry = afinaFinanceRetry();
    $again = afinaFinanceRetry();
    $payment = afinaFinancePayment($uuid);

    expect($lost->status)->toBe('unknown')
        ->and($lost->remote_payment_id)->toBeNull()
        ->and($retry->paymentId)->toBe($uuid)
        ->and($retry->operation->recovered)->toBeTrue()
        ->and($retry->result?->remotePaymentId)->toStartWith('mock_pay_')
        ->and($again->operation->recovered)->toBeFalse()
        ->and($payment->status)->toBe('pending')
        ->and($payment->remote_payment_id)->toBe($retry->result->remotePaymentId)
        ->and($mock->created)->toHaveCount(1)
        ->and($mock->recoveries)->toBe(1)
        ->and(DB::table('afina_operations')->count())->toBe(1)
        ->and(DB::table('afina_operations')->value('state'))->toBe('succeeded')
        ->and(DB::table('afina_operations')->value('recovery_strategy'))->toBe('query');

    // The recovered remote id is what the provider's capture notification links by.
    expect(afinaFinanceDeliver(afinaFinanceBody('evt_r1', 'payment.captured', $uuid, ['payment_ref' => null]))->status)->toBe(200)
        ->and(afinaFinancePayment($uuid)->status)->toBe('captured');
});

it('tells a payment page merely opened from one the customer finished, and records that once', function () {
    $uuid = afinaFinancePay();
    $opened = afinaFinancePayment($uuid);

    afinaFinanceDeliver(afinaFinanceBody('evt_s1', 'payment.pending', $uuid));
    $processing = afinaFinancePayment($uuid);
    afinaFinanceDeliver(afinaFinanceBody('evt_s2', 'payment.pending', $uuid));
    afinaFinanceRetry();
    $repeated = afinaFinancePayment($uuid);
    afinaFinanceDeliver(afinaFinanceBody('evt_s3', 'payment.captured', $uuid));
    $captured = afinaFinancePayment($uuid);
    afinaFinanceDeliver(afinaFinanceBody('evt_s4', 'payment.pending', $uuid));

    expect([$opened->status, $opened->pending_stage])->toBe(['pending', PaymentStatus::AWAITING_CUSTOMER])
        ->and([$processing->status, $processing->pending_stage])->toBe(['pending', PaymentStatus::PROCESSING])
        ->and((int) $processing->version)->toBe((int) $opened->version + 1)
        ->and([$repeated->pending_stage, (int) $repeated->version])->toBe([PaymentStatus::PROCESSING, (int) $processing->version])
        ->and($captured->status)->toBe('captured')
        ->and((int) afinaFinancePayment($uuid)->version)->toBe((int) $captured->version)
        ->and(PaymentStatus::stage('captured', PaymentStatus::PROCESSING))->toBeNull()
        ->and(PaymentStatus::stage('pending', PaymentStatus::PROCESSING))->toBe(PaymentStatus::PROCESSING)
        ->and(PaymentStatus::stage('pending', null))->toBeNull()
        ->and(PaymentStatus::stage('pending', 'other'))->toBeNull();
});

it('leaves the stage of a payment pending before stages existed unknown when the checkout repeats', function () {
    $uuid = afinaFinancePay();
    DB::table('afina_payments')->where('uuid', $uuid)->update(['pending_stage' => null]);

    afinaFinanceRetry();

    expect([afinaFinancePayment($uuid)->status, afinaFinancePayment($uuid)->pending_stage])->toBe(['pending', null]);
});

it('adds the pending stage column once, whatever the number of runs', function () {
    $migration = require afinaPath('database/migrations/2026_12_11_000001_add_afina_finance_pending_stage.php');
    $migration->up();
    $migration->up();

    expect(\Illuminate\Support\Facades\Schema::hasColumn('afina_payments', 'pending_stage'))->toBeTrue();
});

it('keeps processing when the pending fact lands before a recovered create is recorded', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::UNKNOWN;
    $uuid = afinaFinancePay();
    $remote = array_values($mock->remote)[0]['remote_payment_id'];

    afinaFinanceDeliver(afinaFinanceBody('evt_e1', 'payment.pending', $uuid, ['payment_id' => $remote]));
    $early = afinaFinancePayment($uuid);
    $mock->nextOutcome = OutcomeStatus::PENDING;
    afinaFinanceRetry();

    expect([$early->status, $early->pending_stage])->toBe(['pending', PaymentStatus::PROCESSING])
        ->and([afinaFinancePayment($uuid)->status, afinaFinancePayment($uuid)->pending_stage])->toBe(['pending', PaymentStatus::PROCESSING]);
});

it('sends create again under the same key when recovery proves the first never arrived', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::UNKNOWN;
    $uuid = afinaFinancePay();
    $mock->remote = []; // the timeout happened before the provider got the request

    $mock->nextOutcome = OutcomeStatus::PENDING;
    afinaFinanceRetry();

    expect(afinaFinancePayment($uuid)->status)->toBe('pending')
        ->and($mock->recoveries)->toBe(1)
        ->and($mock->created)->toHaveCount(2)
        ->and($mock->created[1]['idempotency_key'])->toBe($mock->created[0]['idempotency_key'])
        ->and(DB::table('afina_operations')->value('attempts'))->toBe(2);
});

it('gives the provider recovery the time the create was first recorded', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::UNKNOWN;
    $recorded = Carbon::now()->getTimestamp();
    afinaFinancePay();
    $mock->remote = [];
    afinaAdvance(2 * 86400);
    $mock->nextOutcome = OutcomeStatus::PENDING;
    afinaFinanceRetry();

    expect($mock->recoveries)->toBe(1)
        ->and($mock->recoveryCreatedAt[0])->toBeInstanceOf(DateTimeImmutable::class)
        ->and($mock->recoveryCreatedAt[0]->getTimestamp())->toBe($recorded);
});

it('fails the payment when recovery finds the remote payment rejected', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::UNKNOWN;
    $uuid = afinaFinancePay();
    $key = array_key_first($mock->remote);
    $mock->remote[$key] = (new PaymentResult(OutcomeStatus::REJECTED, 'mock_pay_x', errorCode: 'expired'))->toArray();

    $retry = afinaFinanceRetry();

    expect(afinaFinancePayment($uuid)->status)->toBe('failed')
        ->and($retry->result)->toBeNull()
        ->and(DB::table('afina_operations')->value('state'))->toBe('failed')
        ->and(DB::table('afina_operations')->value('last_error'))->toBe('expired')
        ->and($mock->created)->toHaveCount(1)
        ->and(array_map(static fn ($r) => [$r->event->payload['outcome'], $r->event->payload['reason']], (new EventStore())->after(0)))->toBe([['rejected', 'expired']]);
});

it('stays unknown when recovery finds a remote payment whose outcome is itself unknown', function () {
    $mock = afinaFinanceMock();
    $mock->nextOutcome = OutcomeStatus::UNKNOWN;
    $uuid = afinaFinancePay();
    $mock->remote[array_key_first($mock->remote)] = (new PaymentResult(OutcomeStatus::UNKNOWN))->toArray();

    afinaFinanceRetry();

    expect(afinaFinancePayment($uuid)->status)->toBe('unknown')
        ->and(DB::table('afina_operations')->value('state'))->toBe('unknown')
        ->and($mock->recoveries)->toBe(1)
        ->and($mock->created)->toHaveCount(1);
});

it('keeps an unknown create unknown when the provider has no recovery contract', function () {
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaPlainPaymentProvider::manifestDefinition(), AfinaPlainPaymentProvider::class);
    $repo = $this->app->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange('plain', 'payment', 'test', 'acct_plain', 'active'));
    $context = new ExecutionContext('test', $connection->id(), 'acct_plain', AFINA_FINANCE_CORRELATION);
    $initiation = new PaymentInitiation($context, new Money(500, 'EUR'), 'scommerce', 'order', '9', 'checkout:9:1');
    AfinaPlainPaymentProvider::$creates = 0;

    $first = $this->app->make(PaymentInitiator::class)->initiate($initiation);
    $second = $this->app->make(PaymentInitiator::class)->initiate($initiation);

    expect([$first->status, $second->status])->toBe(['unknown', 'unknown'])
        ->and($second->operation->recovered)->toBeFalse()
        ->and(AfinaPlainPaymentProvider::$creates)->toBe(1)
        ->and(DB::table('afina_operations')->value('recovery_strategy'))->toBe('none')
        ->and(DB::table('afina_operations')->value('state'))->toBe('unknown');
});

it('moves an unknown payment to failed but never a pending one back', function () {
    expect(PaymentStatus::advance('unknown', 'failed'))->toBe('failed')
        ->and(PaymentStatus::advance('failed', 'unknown'))->toBe('failed')
        ->and(PaymentStatus::advance('pending', 'failed'))->toBe('pending')
        ->and(PaymentStatus::advance('failed', 'pending'))->toBe('pending');
});

it('fails only a pending payment on a provider failure, and a created or unknown one named by reference', function () {
    expect(array_map(PaymentStatus::fail(...), ['pending', 'created', 'unknown', 'failed', 'partially_captured', 'captured']))
        ->toBe(['failed', 'created', 'unknown', 'failed', 'partially_captured', 'captured'])
        ->and(array_map(static fn ($s) => PaymentStatus::fail($s, true), ['created', 'unknown', 'captured']))->toBe(['failed', 'failed', 'captured']);
});

it('refuses a currency the method does not take before opening a payment', function () {
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaSepaPaymentProvider::manifestDefinition(), AfinaSepaPaymentProvider::class);
    $connection = $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange('sepa', 'payment', 'test', 'acct_sepa', 'active'));
    $context = new ExecutionContext('test', $connection->id(), 'acct_sepa', AFINA_FINANCE_CORRELATION);
    $open = fn (string $currency, string $method) => $this->app->make(PaymentInitiator::class)->initiate(
        new PaymentInitiation($context, new Money(500, $currency), 'scommerce', 'order', '9', "checkout:9:{$method}:{$currency}", 'final', $method));

    expect(fn () => $open('CZK', 'sepa_debit'))->toThrow(FinanceException::class, 'does not support CZK with sepa_debit')
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and($open('CZK', 'card')->status)->toBe('pending')
        ->and($open('EUR', 'sepa_debit')->status)->toBe('pending');
});

it('describes per-method currencies in the manifest and validates them', function () {
    $manifest = AfinaSepaPaymentProvider::manifestDefinition();
    $make = static fn (array $currencies, array $methods) => new ProviderManifest(id: 'x_pay', name: 'X', sdkVersion: '1.0', package: 'tests', version: '0.0.0',
        currencies: $currencies, paymentMethods: ['card', 'sepa_debit'], methodCurrencies: $methods);

    expect($manifest->currenciesFor('sepa_debit'))->toBe(['EUR'])
        ->and($manifest->currenciesFor('card'))->toBe([])
        ->and($manifest->supportsCurrency('card', 'CZK'))->toBeTrue()
        ->and($manifest->supportsCurrency('sepa_debit', 'CZK'))->toBeFalse()
        ->and($make(['EUR', 'CZK'], ['card' => []])->currenciesFor('card'))->toBe(['EUR', 'CZK'])
        ->and(fn () => $make([], ['ideal' => ['EUR']]))->toThrow(ProviderException::class)
        ->and(fn () => $make([], ['sepa_debit' => ['XXY']]))->toThrow(ProviderException::class)
        ->and(fn () => $make(['CZK'], ['sepa_debit' => ['EUR']]))->toThrow(ProviderException::class)
        ->and(fn () => $make([], ['sepa_debit' => 'EUR']))->toThrow(ProviderException::class);
});
