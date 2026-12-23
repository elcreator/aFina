<?php

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefundExceedsCapture;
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

/** Money of the gift card capture of order 813 going back to the card. */
function afinaInternalRefund(array $overrides = []): Elcreator\aFina\Finance\Internal\InternalRefund
{
    return new Elcreator\aFina\Finance\Internal\InternalRefund(...array_replace([
        'source' => 'giftcard',
        'reference' => 'reload-1',
        'captureReference' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51',
        'money' => new Money(1000, 'EUR'),
    ], $overrides));
}

function afinaInternalReturn(array $overrides = []): Elcreator\aFina\Finance\Internal\InternalRefundResult
{
    return DB::transaction(static fn () => app(InternalPayments::class)->refund(afinaInternalRefund($overrides)));
}

it('records an internal refund as one PaymentRefunded with the gateway shape, naming the capture and no connection', function () {
    $this->app->make(SubscriptionRegistry::class)->subscribe('tests/refunds', ['PaymentRefunded'], '', SubscriptionRegistry::ALL);
    $capture = afinaInternalRecord();
    $result = afinaInternalReturn(['reason' => 'payment deleted in the accounting service', 'actorId' => 'manager:7', 'occurredAt' => '2026-12-06T09:59:40.000Z']);

    // A gateway refund, for the shape.
    $gateway = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $gateway));
    afinaFinanceDeliver(afinaFinanceBody('evt_2', 'refund.succeeded', $gateway, ['refund_id' => 're_1', 'amount_minor' => 1000]));

    [$internal, $provider] = DB::table('afina_events')->where('event_type', 'PaymentRefunded')->orderBy('stream_seq')->pluck('event_id')
        ->map(static fn (string $id) => (new EventStore())->find($id)->event)->all();
    $p = $internal->payload;
    $payment = afinaFinancePayment($capture->paymentId);
    $journal = DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', 'refund')->first();
    $row = DB::table('afina_refunds')->where('uuid', $result->refundId)->first();

    expect($result->status)->toBe(InternalPayments::APPLIED)
        ->and(array_keys($p))->toBe(array_keys($provider->payload))
        ->and($internal->event_id)->toBe($result->eventId)
        ->and($internal->connection_id)->toBeNull()
        ->and($internal->source_entity_id)->toBe($capture->paymentId)
        ->and($internal->occurred_at)->toBe('2026-12-06T09:59:40.000Z')
        ->and($p['provider'])->toBe('giftcard')
        ->and($p['provider_ref'])->toBe('reload-1')
        ->and($p['parent_fact_id'])->toBe($capture->factId)
        ->and($p['parent_provider_ref'])->toBe('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51')
        ->and($p['refund_id'])->toBe($result->refundId)
        ->and($p['amount_minor'])->toBe(1000)
        ->and($p['reason'])->toBe('payment deleted in the accounting service')
        ->and($p['context']['actorId'])->toBe('manager:7')
        ->and($p['context']['causationId'])->toBe('giftcard:reload-1')
        ->and($p['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => 1000])
        ->and($journal->parent_fact_id)->toBe($capture->factId)
        ->and($journal->fact_id)->toBe($result->factId)
        ->and($journal->connection_id)->toBe('')
        ->and([$row->status, $row->provider_refund_id, $row->fact_id, $row->actor, (int) $row->amount_minor])->toBe(['confirmed', 'reload-1', $result->factId, 'manager:7', 1000])
        ->and([(int) $payment->captured_minor, (int) $payment->refunded_minor, $payment->status])->toBe([2500, 1000, 'captured'])
        ->and(DB::table('afina_deliveries')->where('event_id', $result->eventId)->pluck('consumer_id')->all())->toBe(['tests/refunds']);
});

it('records a repeated internal refund of the same reference once, and refuses it with other arguments', function (array $overrides) {
    afinaInternalRecord();
    $first = afinaInternalReturn();
    $before = afinaInternalCounts();
    $second = afinaInternalReturn();

    expect($second->duplicate())->toBeTrue()
        ->and([$second->paymentId, $second->refundId, $second->transactionId, $second->factId, $second->eventId])
        ->toBe([$first->paymentId, $first->refundId, $first->transactionId, $first->factId, $first->eventId])
        ->and(fn () => afinaInternalReturn($overrides))->toThrow(FinanceException::class, 'different arguments')
        ->and(afinaInternalCounts())->toBe($before)
        ->and(DB::table('afina_refunds')->count())->toBe(1);
})->with([
    'amount' => [['money' => new Money(900, 'EUR')]],
    'currency' => [['money' => new Money(1000, 'USD')]],
    'capture' => [['captureReference' => 'gc-other']],
]);

it('refunds a capture in parts up to what it holds, and refuses more', function () {
    afinaInternalRecord();
    afinaInternalReturn(['money' => new Money(2000, 'EUR')]);

    // A subclass, so a caller tells the amount from the setup.
    expect(fn () => afinaInternalReturn(['reference' => 'reload-2', 'money' => new Money(501, 'EUR')]))->toThrow(InternalRefundExceedsCapture::class, 'still holds')
        ->and(afinaInternalReturn(['reference' => 'reload-2', 'money' => new Money(500, 'EUR')])->status)->toBe(InternalPayments::APPLIED)
        ->and(fn () => afinaInternalReturn(['reference' => 'reload-3', 'money' => new Money(1, 'EUR')]))->toThrow(InternalRefundExceedsCapture::class, 'still holds')
        ->and(fn () => afinaInternalReturn(['reference' => 'reload-4', 'captureReference' => 'gc-other']))->not->toThrow(InternalRefundExceedsCapture::class)
        ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(2500)
        ->and(DB::table('afina_transactions')->where('type', 'refund')->count())->toBe(2);
});

it('counts a reserved provider refund of the payment against what an internal refund may take', function () {
    $capture = afinaInternalRecord();
    $payment = afinaFinancePayment($capture->paymentId);
    DB::table('afina_refunds')->insert(['uuid' => (string) Illuminate\Support\Str::uuid(), 'payment_id' => $payment->id, 'parent_fact_id' => $capture->factId,
        'amount_minor' => 2000, 'currency' => 'EUR', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => afinaInternalReturn())->toThrow(FinanceException::class, 'still holds')
        ->and(afinaInternalReturn(['money' => new Money(500, 'EUR')])->status)->toBe(InternalPayments::APPLIED);
});

it('refuses an internal refund outside a transaction, of an unknown capture or source, or in another currency', function () {
    afinaInternalRecord();
    $this->app->make(ProviderRegistry::class)->registerInternalSource('storecredit');

    expect(fn () => app(InternalPayments::class)->refund(afinaInternalRefund()))->toThrow(FinanceException::class, 'inside the transaction')
        ->and(fn () => afinaInternalReturn(['source' => 'voucher']))->toThrow(FinanceException::class, 'not registered')
        ->and(fn () => afinaInternalReturn(['source' => 'storecredit']))->toThrow(FinanceException::class, 'No internal capture')
        ->and(fn () => afinaInternalReturn(['captureReference' => 'gc-unknown']))->toThrow(FinanceException::class, 'No internal capture')
        ->and(fn () => afinaInternalReturn(['money' => new Money(1000, 'USD')]))->toThrow(FinanceException::class, 'currency')
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and(afinaInternalCounts()['events'])->toBe(1);
});

it('leaves no internal refund when the caller rolls its transaction back', function () {
    afinaInternalRecord();

    try {
        DB::transaction(function () {
            app(InternalPayments::class)->refund(afinaInternalRefund());

            throw new RuntimeException('the card reload failed');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('afina_refunds')->count())->toBe(0)
        ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(0)
        ->and(afinaInternalReturn()->status)->toBe(InternalPayments::APPLIED);
});

it('refuses an internal refund when the outbox writes through another database connection', function () {
    afinaInternalRecord();
    DB::connectUsing('other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $payments = new InternalPayments($this->app->make(ProviderRegistry::class), new OutboxPublisher($this->app->make(SubscriptionRegistry::class), 'local', 'other'));

    expect(fn () => DB::transaction(fn () => $payments->refund(afinaInternalRefund())))->toThrow(FinanceException::class, 'another database connection')
        ->and(DB::table('afina_refunds')->count())->toBe(0);
});

it('validates the internal refund', function (array $overrides) {
    expect(fn () => afinaInternalRefund($overrides))->toThrow(FinanceException::class);
})->with([
    'empty reference' => [['reference' => '']],
    'long reference' => [['reference' => str_repeat('r', 192)]],
    'empty capture' => [['captureReference' => '']],
    'zero amount' => [['money' => new Money(0, 'EUR')]],
    'long reason' => [['reason' => str_repeat('r', 256)]],
    'time' => [['occurredAt' => '2026-12-07 08:00:00']],
]);

it('records a first internal refund without a locking read of the refunds it is about to insert', function () {
    afinaInternalRecord();
    $statements = afinaLockedStatements();

    expect(afinaInternalReturn()->status)->toBe(InternalPayments::APPLIED)
        ->and(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'afina_refunds') && str_contains($sql, 'for update')))->toBe([])
        ->and(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'afina_payments') && str_contains($sql, 'for update')))->not->toBe([]);
});

/** The payment row and journal values record() builds, with fixed ids, for a payload pinned before ACC-19a. */
function afinaInternalPinnedEvent(array $transaction = []): Elcreator\aFina\Events\IntegrationEvent
{
    $payment = (object) ['uuid' => '0192a4f0-0000-7000-8000-000000000001', 'connection_id' => '', 'provider' => 'giftcard', 'account_key' => '',
        'environment' => 'test', 'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '813', 'ledger_kind' => 'final'];
    $context = new Elcreator\aFina\Finance\Data\ExecutionContext('test', '', '', '0192a4f0-0000-7000-8000-000000000002', null,
        'giftcard:0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51');

    return Elcreator\aFina\Finance\Events\PaymentCaptured::event($payment, (object) ($transaction + ['uuid' => '0192a4f0-0000-7000-8000-000000000003',
        'fact_id' => '0192a4f0-0000-7000-8000-000000000004', 'provider_fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51', 'amount_minor' => 2500,
        'currency' => 'EUR', 'method_code' => 'giftcard']), $context, '0192a4f0-0000-7000-8000-000000000005', '2026-12-06T09:59:30.000Z', '2026-12-06T10:00:00.000Z');
}

it('builds the payload of a capture without treatment as before treatments existed', function () {
    $event = afinaInternalPinnedEvent();

    expect(Elcreator\aFina\Events\Jcs::hash($event->payload))->toBe('sha256:6ad18374d011059b84482dd8f14f32e3589d372428eafdb95ec00c17e4ab7ebc')
        ->and($event->payloadHash())->toBe('sha256:6ad18374d011059b84482dd8f14f32e3589d372428eafdb95ec00c17e4ab7ebc');
});

it('publishes the treatment a source gives, and keeps it with the capture', function () {
    $treatment = new CaptureTreatment('discount', 'promotional', 'redemption:0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e60');
    $result = afinaInternalRecord(['treatment' => $treatment]);
    $event = (new EventStore())->after(0)[0]->event;
    $metadata = json_decode((string) DB::table('afina_transactions')->where('uuid', $result->transactionId)->value('metadata'), true);

    expect($event->payload['treatment'])->toEqual(['role' => 'discount', 'voucher_treatment' => 'promotional', 'movement_ref' => 'redemption:0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e60'])
        ->and(PaymentContract::errors($event->event_type, $event->payload))->toBe([])
        ->and($metadata)->toEqualCanonicalizing(['method_code' => 'giftcard', 'treatment' => $treatment->toArray()])
        ->and(CaptureTreatment::fromArray($event->payload['treatment']))->toEqual($treatment)
        ->and(afinaInternalPinnedEvent(['treatment' => $treatment->toArray()])->payloadHash())
        ->not->toBe('sha256:6ad18374d011059b84482dd8f14f32e3589d372428eafdb95ec00c17e4ab7ebc');
});

it('records a capture without treatment as before: no treatment member, the method code alone in the metadata', function () {
    $result = afinaInternalRecord();
    $event = (new EventStore())->after(0)[0]->event;

    expect($event->payload)->not->toHaveKey('treatment')
        ->and(json_decode((string) DB::table('afina_transactions')->where('uuid', $result->transactionId)->value('metadata'), true))->toBe(['method_code' => 'giftcard'])
        ->and(CaptureTreatment::fromArray($event->payload['treatment'] ?? null))->toBeNull();
});

it('returns a repeated capture with the same treatment, and refuses another, a new or a dropped one', function (?array $first, ?array $second) {
    $make = static fn (?array $t) => $t === null ? null : new CaptureTreatment(...$t);
    $recorded = afinaInternalRecord(['treatment' => $make($first)]);

    expect(afinaInternalRecord(['treatment' => $make($first)])->paymentId)->toBe($recorded->paymentId)
        ->and(fn () => afinaInternalRecord(['treatment' => $make($second)]))->toThrow(FinanceException::class, 'another treatment')
        ->and(afinaInternalCounts())->toBe(['payments' => 1, 'transactions' => 1, 'events' => 1, 'deliveries' => 1]);
})->with([
    'role' => [['payment', 'multi_purpose', 'redemption:1'], ['discount', 'multi_purpose', 'redemption:1']],
    'voucher treatment' => [['payment', 'multi_purpose', 'redemption:1'], ['payment', 'single_purpose', 'redemption:1']],
    'movement' => [['payment', 'multi_purpose', 'redemption:1'], ['payment', 'multi_purpose', 'redemption:2']],
    'added' => [null, ['payment', 'multi_purpose', 'redemption:1']],
    'dropped' => [['review', 'unknown', 'redemption:1'], null],
]);

it('takes only the listed treatments, and review exactly for an unknown one', function (array $values) {
    expect(fn () => new CaptureTreatment(...$values))->toThrow(FinanceException::class)
        ->and(CaptureTreatment::fromArray(array_combine(['role', 'voucher_treatment', 'movement_ref'], $values)))->toBeNull();
})->with([
    'role' => [['refund', 'multi_purpose', 'm1']],
    'voucher treatment' => [['payment', 'gift', 'm1']],
    'unknown booked as a payment' => [['payment', 'unknown', 'm1']],
    'known sent to review' => [['review', 'promotional', 'm1']],
    'no movement' => [['payment', 'multi_purpose', '']],
    'long movement' => [['payment', 'multi_purpose', str_repeat('m', 192)]],
    'long multibyte movement' => [['payment', 'multi_purpose', str_repeat('ž', 192)]],
    'invalid UTF-8 movement' => [['payment', 'multi_purpose', "m\xC3"]],
]);

it('takes a multibyte movement of 191 characters, as the payment contract does', function () {
    $treatment = new CaptureTreatment('payment', 'multi_purpose', str_repeat('ž', 191));

    expect(CaptureTreatment::fromArray($treatment->toArray()))->toEqual($treatment);
});

it('takes every listed treatment with a movement of 191 characters', function (string $role, string $voucherTreatment) {
    $treatment = new CaptureTreatment($role, $voucherTreatment, str_repeat('m', 191));

    expect(CaptureTreatment::fromArray($treatment->toArray()))->toEqual($treatment);
})->with([
    ['payment', 'single_purpose'], ['payment', 'multi_purpose'], ['discount', 'promotional'], ['payment', 'customer_credit'], ['review', 'unknown'],
]);
