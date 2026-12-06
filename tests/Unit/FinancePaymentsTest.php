<?php

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\ConnectionTester;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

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
