<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\ConnectionTester;
use Elcreator\aFina\Finance\Payments\InitiatedPayment;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\ProviderRegistry;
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
        ->and(DB::table('afina_operations')->value('state'))->toBe('failed');
});

it('keeps an ambiguous provider outcome unknown', function () {
    afinaFinanceMock()->nextOutcome = OutcomeStatus::UNKNOWN;

    expect(afinaFinancePayment(afinaFinancePay())->status)->toBe('unknown')
        ->and(DB::table('afina_operations')->value('state'))->toBe('unknown');
});

it('refuses a context that does not match the connection', function () {
    $live = afinaFinanceConnectionFor('live');
    $context = new ExecutionContext('test', $live->id(), $live->accountKey(), AFINA_FINANCE_CORRELATION);
    $initiation = new PaymentInitiation($context, new Money(100, 'EUR'), 'scommerce', 'order', '1', 'i');

    expect(fn () => $this->app->make(PaymentInitiator::class)->initiate($initiation))->toThrow(FinanceException::class)
        ->and(DB::table('afina_payments')->count())->toBe(0);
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
        ->and($mock->created)->toHaveCount(1);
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
