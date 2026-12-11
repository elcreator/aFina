<?php

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

/** A gift card capture of order 813, as aVoucher records a redemption. */
function afinaInternalCapture(array $overrides = []): InternalCapture
{
    return new InternalCapture(...array_replace([
        'source' => 'giftcard',
        'reference' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51',
        'money' => new Money(2500, 'EUR'),
        'environment' => 'test',
        'ledgerKind' => 'final',
        'commerceSource' => 'scommerce',
        'orderLocalId' => '813',
    ], $overrides));
}

function afinaInternalRecord(array $overrides = []): Elcreator\aFina\Finance\Internal\InternalCaptureResult
{
    return DB::transaction(static fn () => app(InternalPayments::class)->capture(afinaInternalCapture($overrides)));
}

function afinaInternalCounts(): array
{
    return array_map(static fn (string $table) => DB::table($table)->count(), [
        'payments' => 'afina_payments', 'transactions' => 'afina_transactions', 'events' => 'afina_events', 'deliveries' => 'afina_deliveries']);
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->instance('app', $this->app);
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $this->app->make(SubscriptionRegistry::class)->subscribe('tests/payments', ['PaymentCaptured'], '', SubscriptionRegistry::ALL);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('records an internal capture as one PaymentCaptured with the gateway shape', function () {
    $result = afinaInternalRecord(['actorId' => 'evo-web-user:42', 'occurredAt' => '2026-12-06T09:59:30.000Z']);

    // A gateway capture of the same order, for the shape.
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $payment));

    [$internal, $gateway] = array_map(static fn ($r) => $r->event, (new EventStore())->after(0));
    $p = $internal->payload;
    $transaction = DB::table('afina_transactions')->where('provider', 'giftcard')->first();
    $row = afinaFinancePayment($result->paymentId);

    expect($result->status)->toBe(InternalPayments::APPLIED)
        ->and(array_keys($p))->toBe(array_keys($gateway->payload))
        ->and(array_keys($p['context']))->toBe(array_keys($gateway->payload['context']))
        ->and(array_keys($p['allocations'][0]))->toBe(array_keys($gateway->payload['allocations'][0]))
        ->and($internal->event_id)->toBe($result->eventId)
        ->and($internal->source)->toBe('afina')
        ->and($internal->source_entity_id)->toBe($result->paymentId)
        ->and($internal->connection_id)->toBeNull()
        ->and($internal->occurred_at)->toBe('2026-12-06T09:59:30.000Z')
        ->and($p['provider'])->toBe('giftcard')
        ->and($p['provider_ref'])->toBe('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51')
        ->and($p['provider_account'])->toBe('')
        ->and($p['method_code'])->toBe('giftcard')
        ->and($p['amount_minor'])->toBe(2500)
        ->and($p['currency'])->toBe('EUR')
        ->and($p['ledger_kind'])->toBe('final')
        ->and($p['environment'])->toBe('test')
        ->and($p['context']['environment'])->toBe('test')
        ->and($p['context']['actorId'])->toBe('evo-web-user:42')
        ->and($p['context']['correlationId'])->toBe($internal->correlation_id)
        ->and($p['context']['causationId'])->toBe('giftcard:0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51')
        ->and($internal->causation_id)->toBe('giftcard:0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51')
        ->and($p['fact_id'])->toBe($result->factId)
        ->and($p['transaction_id'])->toBe($result->transactionId)
        ->and($p['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => 2500])
        ->and($transaction->provider_fact_id)->toBe('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51')
        ->and($transaction->event_id)->toBe($result->eventId)
        ->and($row->status)->toBe('captured')
        ->and((int) $row->captured_minor)->toBe(2500)
        ->and($row->connection_id)->toBe('')
        ->and(DB::table('afina_deliveries')->where('event_id', $result->eventId)->pluck('consumer_id')->all())->toBe(['tests/payments']);
});

it('records a repeated capture of the same reference once', function () {
    $first = afinaInternalRecord();
    $before = afinaInternalCounts();
    $second = afinaInternalRecord();

    expect($second->status)->toBe(InternalPayments::DUPLICATE)
        ->and($second->duplicate())->toBeTrue()
        ->and([$second->paymentId, $second->factId, $second->eventId])->toBe([$first->paymentId, $first->factId, $first->eventId])
        ->and(afinaInternalCounts())->toBe($before)
        ->and($before)->toBe(['payments' => 1, 'transactions' => 1, 'events' => 1, 'deliveries' => 1]);
});

it('refuses the same reference with other arguments, also in the other environment', function (array $overrides) {
    afinaInternalRecord();

    expect(fn () => afinaInternalRecord($overrides))->toThrow(FinanceException::class)
        ->and(afinaInternalCounts())->toBe(['payments' => 1, 'transactions' => 1, 'events' => 1, 'deliveries' => 1]);
})->with([
    'amount' => [['money' => new Money(2400, 'EUR')]],
    'currency' => [['money' => new Money(2500, 'USD')]],
    'environment' => [['environment' => 'live']],
    'kind' => [['ledgerKind' => 'deposit']],
    'order' => [['orderLocalId' => '814']],
    'method' => [['methodCode' => 'storecredit']],
]);

it('keeps references of different sources apart', function () {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('storecredit');

    afinaInternalRecord();
    $other = afinaInternalRecord(['source' => 'storecredit']);

    expect($other->status)->toBe(InternalPayments::APPLIED)
        ->and(afinaInternalCounts()['events'])->toBe(2);
});

it('leaves nothing when the caller rolls its transaction back', function () {
    try {
        DB::transaction(function () {
            app(InternalPayments::class)->capture(afinaInternalCapture());

            throw new RuntimeException('the gift card debit failed');
        });
    } catch (RuntimeException) {
    }

    expect(afinaInternalCounts())->toBe(['payments' => 0, 'transactions' => 0, 'events' => 0, 'deliveries' => 0])
        ->and(afinaInternalRecord()->status)->toBe(InternalPayments::APPLIED);
});

it('refuses to record outside a transaction, for an unregistered source or a gateway provider', function () {
    expect(fn () => app(InternalPayments::class)->capture(afinaInternalCapture()))->toThrow(FinanceException::class, 'inside the transaction')
        ->and(fn () => afinaInternalRecord(['source' => 'storecredit']))->toThrow(FinanceException::class, 'not registered')
        ->and(fn () => afinaInternalRecord(['source' => MockPaymentProvider::ID]))->toThrow(FinanceException::class, 'not registered')
        ->and(afinaInternalCounts()['events'])->toBe(0);
});

it('refuses to record when the outbox writes through another database connection', function () {
    DB::connectUsing('other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $payments = new InternalPayments($this->app->make(ProviderRegistry::class), new OutboxPublisher($this->app->make(SubscriptionRegistry::class), 'local', 'other'));

    expect(fn () => DB::transaction(fn () => $payments->capture(afinaInternalCapture())))->toThrow(FinanceException::class, 'another database connection')
        ->and(afinaInternalCounts()['payments'])->toBe(0);
});

it('validates the capture', function (array $overrides) {
    expect(fn () => afinaInternalCapture($overrides))->toThrow(FinanceException::class);
})->with([
    'empty reference' => [['reference' => '']],
    'long reference' => [['reference' => str_repeat('r', 192)]],
    'zero amount' => [['money' => new Money(0, 'EUR')]],
    'environment' => [['environment' => 'sandbox']],
    'kind' => [['ledgerKind' => 'refund']],
    'no order' => [['orderLocalId' => '']],
    'time' => [['occurredAt' => '2026-12-06 10:00:00']],
]);

it('keeps internal sources apart from payment providers', function () {
    $registry = new ProviderRegistry();
    $registry->registerInternalSource('giftcard');
    $registry->registerInternalSource('giftcard');
    $registry->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);

    expect($registry->internalSources())->toBe(['giftcard'])
        ->and($registry->hasInternalSource('giftcard'))->toBeTrue()
        ->and($registry->has('giftcard'))->toBeFalse()
        ->and(array_map(static fn ($m) => $m->id, $registry->all()))->toBe([MockPaymentProvider::ID])
        ->and($registry->webhookProvider('giftcard'))->toBeNull()
        ->and(fn () => $registry->registerInternalSource(MockPaymentProvider::ID))->toThrow(ProviderException::class, 'clashes')
        ->and(fn () => $registry->registerInternalSource('gift-card'))->toThrow(ProviderException::class)
        ->and(fn () => $registry->registerInternalSource(str_repeat('g', 28)))->toThrow(ProviderException::class);

    $clash = new ProviderRegistry();
    $clash->registerInternalSource(MockPaymentProvider::ID);

    expect(fn () => $clash->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class))->toThrow(ProviderException::class, 'clashes');
});

it('records a new internal capture without a locking read of the payment it is about to insert', function () {
    $statements = afinaLockedStatements();

    expect(afinaInternalRecord()->status)->toBe(InternalPayments::APPLIED);

    $payments = array_values(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'afina_payments')));

    expect(array_filter($payments, static fn (string $sql) => str_starts_with($sql, 'insert')))->toHaveCount(1)
        ->and(array_filter($payments, static fn (string $sql) => str_contains($sql, 'for update')))->toBe([]);
});

it('locks the recorded payment of a repeated internal capture', function () {
    afinaInternalRecord();
    $statements = afinaLockedStatements();

    expect(afinaInternalRecord()->status)->toBe(InternalPayments::DUPLICATE)
        ->and(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'afina_payments') && str_contains($sql, 'for update')))->not->toBe([])
        // A current read: a duplicate after a lost race must see the winner's journal row, not the older snapshot.
        ->and(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'afina_transactions') && str_contains($sql, 'for update')))->not->toBe([])
        ->and(afinaInternalCounts())->toMatchArray(['payments' => 1, 'transactions' => 1]);
});
