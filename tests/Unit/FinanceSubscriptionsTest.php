<?php

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Events\Subscriptions\SubscriptionEvents;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\PendingChange;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\SubscriptionInvoice;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Payments\AddressRequiredException;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Subscriptions\AllocationConflictException;
use Elcreator\aFina\Finance\Subscriptions\InvoiceAllocation;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionStates;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\ServicePeriods\Proration;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** A provider that takes payments but bills no subscriptions. */
final class AfinaSubsPlainProvider implements PaymentProviderInterface
{
    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: 'plain', name: 'Plain', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'plain_1');
    }
}

/** Declares recurring and webhooks but implements no RecurringProvider. */
final class AfinaSubsFakeRecurringProvider implements PaymentProviderInterface, WebhookPaymentProvider
{
    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: 'fakerec', name: 'Fake', sdkVersion: '1.0', package: 'tests', version: '0.0.0', webhookAuth: 'signature',
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS, ProviderManifest::CAPABILITY_RECURRING]);
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true);
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'fake_1');
    }

    public function verify(WebhookRequest $request): VerifiedNotification
    {
        throw new RuntimeException('not used');
    }

    public function normalize(VerifiedNotification $notification): ProviderFacts
    {
        return ProviderFacts::none();
    }
}

/** Posts a mock notification of the given type and data to the test (or live) connection. */
function afinaSubsDeliver(string $eventId, string $type, array $data, string $environment = 'test'): void
{
    $body = json_encode(['id' => $eventId, 'type' => $type, 'livemode' => $environment === 'live', 'account' => 'acct_demo', 'data' => $data],
        JSON_UNESCAPED_SLASHES);
    afinaFinanceDeliver($body, $environment);
}

/** Data of a paid renewal invoice of the gold plan. */
function afinaSubsInvoice(string $invoice = 'in_1', string $charge = 'ch_1', int $amount = 1490, array $extra = []): array
{
    return $extra + [
        'payment_id' => 'pi_' . $invoice,
        'capture_id' => $charge,
        'amount_minor' => $amount,
        'currency' => 'EUR',
        'method' => 'card',
        'occurred_at' => '2026-12-06T09:59:00.000Z',
        'invoice_id' => $invoice,
        'subscription_id' => 'sub_1',
        'billing_reason' => 'cycle',
        'period_start' => '2026-12-06T00:00:00.000Z',
        'period_end' => '2027-01-06T00:00:00.000Z',
        'plan' => 'prod_gold',
        'price' => 'price_gold_m',
        'local_ref' => 'member-42',
    ];
}

/** Data of a subscription state notification. */
function afinaSubsState(array $extra = []): array
{
    return $extra + [
        'subscription_id' => 'sub_1',
        'status' => 'active',
        'plan' => 'prod_gold',
        'price' => 'price_gold_m',
        'period_start' => '2026-12-06T00:00:00.000Z',
        'period_end' => '2027-01-06T00:00:00.000Z',
        'customer' => 'cus_1',
        'local_ref' => 'member-42',
        'occurred_at' => '2026-12-06T09:59:00.000Z',
    ];
}

/** @return list<IntegrationEvent> events of the type (all when null), in stream order */
function afinaSubsEvents(?string $type = null): array
{
    return DB::table('afina_events')->when($type !== null, static fn ($q) => $q->where('event_type', $type))->orderBy('stream_seq')
        ->pluck('event_id')->map(static fn ($id) => (new EventStore())->find($id)->event)->all();
}

function afinaSubsTypes(): array
{
    return array_map(static fn (IntegrationEvent $e) => $e->event_type, afinaSubsEvents());
}

function afinaSubsPayment(string $invoice = 'in_1'): ?object
{
    return DB::table('afina_payments')->where('create_operation_key', SubscriptionInvoices::key(afinaFinanceConnectionFor('test')->id(), $invoice))->first();
}

function afinaSubsInvoices(): SubscriptionInvoices
{
    return Container::getInstance()->make(SubscriptionInvoices::class);
}

function afinaSubsContext(string $environment = 'test'): ExecutionContext
{
    $connection = afinaFinanceConnectionFor($environment);

    return new ExecutionContext($environment, $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION, 'evo-web-user:42');
}

function afinaSubsStates(): SubscriptionStates
{
    return Container::getInstance()->make(SubscriptionStates::class);
}

function afinaSubsRecurring(): RecurringPayments
{
    return Container::getInstance()->make(RecurringPayments::class);
}

function afinaSubsRefund(string $payment, int $amount, string $key = 'refund/period/1'): \Elcreator\aFina\Finance\Refunds\RefundOutcome
{
    return Container::getInstance()->make(PaymentRefunder::class)->refund(new RefundInstruction($payment, new Money($amount, 'EUR'), $key, 'manager:7', 'withdrawal'));
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->singleton(PaymentRefunder::class);
    $this->app->singleton(SubscriptionInvoices::class);
    $this->app->singleton(SubscriptionStates::class);
    $this->app->singleton(RecurringPayments::class);
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = ['afina_refund'];
    $this->mock = afinaFinanceMock();
    $this->connection = afinaFinanceConnectionFor('test');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('declares recurring only with webhooks and the RecurringProvider contract', function () {
    $registry = $this->app->make(ProviderRegistry::class);

    expect(fn () => new ProviderManifest(id: 'norec', name: 'N', sdkVersion: '1.0', package: 't', version: '0',
        capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_RECURRING]))->toThrow(ProviderException::class, 'recurring needs the webhooks')
        ->and(fn () => $registry->registerProvider((new AfinaSubsFakeRecurringProvider())->manifest(), AfinaSubsFakeRecurringProvider::class))
        ->toThrow(ProviderException::class, 'RecurringProvider')
        ->and($registry->recurringProvider(MockPaymentProvider::ID))->toBe($this->mock)
        ->and($registry->manifest(MockPaymentProvider::ID)->supportsRecurring())->toBeTrue();

    $registry->registerProvider((new AfinaSubsPlainProvider())->manifest(), AfinaSubsPlainProvider::class);

    expect($registry->recurringProvider('plain'))->toBeNull();
});

it('keeps ProviderFacts compatible and binds an invoice to captures and failures only', function () {
    $fact = new ProviderFact(FactKind::CAPTURE, 'ch_1', 'pi_1', null, new Money(100, 'EUR'), '2026-12-06T09:59:00.000Z');
    $state = new SubscriptionState('sub_1', 'active', '2026-12-06T09:59:00.000Z');
    $facts = new ProviderFacts($fact, $state);

    expect((new ProviderFacts($fact))->subscriptions)->toBe([])
        ->and($facts->facts)->toBe([$fact])
        ->and($facts->subscriptions)->toBe([$state])
        ->and((new ProviderFacts($state))->isEmpty())->toBeFalse()
        ->and(fn () => new ProviderFact(FactKind::REFUND, 're_1', 'pi_1', null, new Money(100, 'EUR'), '2026-12-06T09:59:00.000Z',
            invoice: new SubscriptionInvoice('in_1', 'sub_1')))->toThrow(FinanceException::class, 'Only a capture or a failure')
        ->and(fn () => new SubscriptionState('sub_1', 'paused', '2026-12-06T09:59:00.000Z'))->toThrow(FinanceException::class);
});

it('opens one payment per paid invoice, publishes SubscriptionInvoicePaid and holds PaymentCaptured until allocated', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    afinaSubsDeliver('evt_inv_1_again', 'invoice.paid', afinaSubsInvoice());

    $payment = afinaSubsPayment();
    $capture = DB::table('afina_transactions')->where('payment_id', $payment->id)->get();
    $paid = afinaSubsEvents(SubscriptionContract::INVOICE_PAID);

    expect(DB::table('afina_payments')->count())->toBe(1)
        ->and($payment->status)->toBe(PaymentStatus::CAPTURED)
        ->and((int) $payment->captured_minor)->toBe(1490)
        ->and($payment->commerce_source)->toBe('')
        ->and($payment->collection_owner)->toBe('afina')
        ->and($payment->remote_payment_id)->toBe('pi_in_1')
        ->and($capture)->toHaveCount(1)
        ->and($capture[0]->event_id)->not->toBeNull()
        ->and(afinaSubsEvents('PaymentCaptured'))->toBe([])
        ->and($paid)->toHaveCount(1)
        ->and($paid[0]->source_entity_type)->toBe('subscription')
        ->and($paid[0]->source_entity_id)->toBe($this->connection->id() . ':sub_1')
        ->and($paid[0]->payload)->toMatchArray([
            'invoice_id' => 'in_1', 'subscription_id' => 'sub_1', 'provider' => 'mock', 'provider_account' => 'acct_demo', 'environment' => 'test',
            'payment_id' => $payment->uuid, 'fact_id' => $capture[0]->fact_id, 'amount_minor' => 1490, 'currency' => 'EUR',
            'paid_at' => '2026-12-06T09:59:00.000Z', 'billing_reason' => 'cycle', 'period_end' => '2027-01-06T00:00:00.000Z',
            'plan_ref' => 'prod_gold', 'price_ref' => 'price_gold_m', 'local_ref' => 'member-42'])
        ->and(afinaSubsInvoices()->held())->toHaveCount(1)
        ->and(afinaSubsInvoices()->held()[0])->toMatchArray(['invoice_ref' => 'in_1', 'payment_id' => $payment->uuid, 'amount_minor' => 1490]);
});

it('allocates a paid invoice to an order created after the charge, idempotent by the invoice id', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    $id = $this->connection->id();

    $first = afinaSubsInvoices()->allocate($id, 'in_1', 'scommerce', 'order', '501');
    $again = afinaSubsInvoices()->allocate($id, 'in_1', 'scommerce', 'order', '501');
    $captured = afinaSubsEvents('PaymentCaptured');
    $payment = afinaSubsPayment();
    $capture = DB::table('afina_transactions')->where('payment_id', $payment->id)->first();

    expect($first->status)->toBe(InvoiceAllocation::APPLIED)
        ->and($first->paymentId)->toBe($payment->uuid)
        ->and($first->eventIds)->toBe([$capture->event_id])
        ->and($again->status)->toBe(InvoiceAllocation::DUPLICATE)
        ->and($again->eventIds)->toBe([])
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]->event_id)->toBe($capture->event_id)
        ->and($captured[0]->payload['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => '501', 'amount_minor' => 1490])
        ->and($captured[0]->payload)->toMatchArray(['payment_id' => $payment->uuid, 'provider_ref' => 'ch_1', 'captured_at' => '2026-12-06T09:59:00.000Z',
            'ledger_kind' => 'final', 'method_code' => 'card', 'fact_id' => $capture->fact_id])
        ->and([$payment->commerce_source, $payment->order_local_type, $payment->order_local_id])->toBe(['scommerce', 'order', '501'])
        ->and(afinaSubsInvoices()->held())->toBe([])
        ->and(fn () => afinaSubsInvoices()->allocate($id, 'in_1', 'scommerce', 'order', '502'))->toThrow(AllocationConflictException::class)
        ->and(fn () => afinaSubsInvoices()->allocate($id, 'in_1', 'Bad Source', 'order', '502'))->toThrow(FinanceException::class);
});

it('reserves an allocation made before the charge and publishes PaymentCaptured with the capture', function () {
    $reserved = afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501');

    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());

    $captured = afinaSubsEvents('PaymentCaptured');

    expect($reserved->status)->toBe(InvoiceAllocation::RESERVED)
        ->and($reserved->paymentId)->toBeNull()
        ->and(afinaSubsTypes())->toBe([SubscriptionContract::INVOICE_PAID, 'PaymentCaptured'])
        ->and($captured[0]->payload['allocations'][0]['order_local_id'])->toBe('501')
        ->and(afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501')->status)->toBe(InvoiceAllocation::DUPLICATE);
});

it('refunds one period paid only by notification through PaymentRefunder, the other period untouched', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    afinaSubsDeliver('evt_inv_2', 'invoice.paid', afinaSubsInvoice('in_2', 'ch_2', extra: ['occurred_at' => '2026-12-06T09:59:30.000Z']));
    afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501');
    afinaSubsInvoices()->allocate($this->connection->id(), 'in_2', 'scommerce', 'order', '502');

    $outcome = afinaSubsRefund(afinaSubsPayment('in_2')->uuid, 1490);
    $refunded = afinaSubsEvents('PaymentRefunded');

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and($this->mock->refunds[0])->toMatchArray(['remote_payment_id' => 'pi_in_2', 'capture_ref' => 'ch_2'])
        ->and($refunded)->toHaveCount(1)
        ->and($refunded[0]->payload['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => '502', 'amount_minor' => 1490])
        ->and((int) afinaSubsPayment('in_2')->refunded_minor)->toBe(1490)
        ->and((int) afinaSubsPayment('in_1')->refunded_minor)->toBe(0);
});

it('refuses to refund a subscription payment before it is allocated', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());

    try {
        afinaSubsRefund(afinaSubsPayment()->uuid, 1490);
        $reason = null;
    } catch (RefundRefusedException $e) {
        $reason = $e->reason;
    }

    expect($reason)->toBe(RefundRefusedException::ALLOCATION_PENDING)
        ->and($this->mock->refunds)->toBe([])
        ->and((require afinaPath('lang/en/global.php'))['refund_refused_allocation_pending'])->toBeString();
});

it('announces a held capture under subscriptions before a refund made in the provider dashboard', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());

    afinaSubsDeliver('evt_re_1', 'refund.succeeded', ['payment_id' => 'pi_in_1', 'refund_id' => 're_dash_1', 'capture_id' => 'ch_1',
        'amount_minor' => 1490, 'currency' => 'EUR', 'occurred_at' => '2026-12-06T09:59:40.000Z']);

    $captured = afinaSubsEvents('PaymentCaptured');

    expect(afinaSubsTypes())->toBe([SubscriptionContract::INVOICE_PAID, 'PaymentCaptured', 'PaymentRefunded'])
        ->and($captured[0]->payload['allocations'][0])->toMatchArray(['commerce_source' => 'subscriptions', 'order_local_id' => 'in_1'])
        ->and(afinaSubsEvents('PaymentRefunded')[0]->payload['allocations'][0]['commerce_source'])->toBe('subscriptions')
        ->and(afinaSubsPayment()->order_local_type)->toBe(SubscriptionInvoices::INVOICE_TYPE)
        ->and(fn () => afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501'))->toThrow(AllocationConflictException::class);
});

it('allocates to subscriptions on a site without a shop', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());

    $allocation = afinaSubsInvoices()->allocateToSubscriptions($this->connection->id(), 'in_1', 'period-7');
    $payment = afinaSubsPayment();

    expect($allocation->status)->toBe(InvoiceAllocation::APPLIED)
        ->and([$payment->commerce_source, $payment->order_local_type, $payment->order_local_id])->toBe(['subscriptions', 'subscription_period', 'period-7'])
        ->and(afinaSubsEvents('PaymentCaptured')[0]->payload['allocations'][0])->toMatchArray(['commerce_source' => 'subscriptions', 'order_local_id' => 'period-7']);
});

it('serializes an allocation with a paid notification that lands before its lock', function () {
    $fired = false;
    // The notification commits after allocate() starts but before it locks the invoice row.
    DB::listen(function ($query) use (&$fired) {
        if (!$fired && str_contains($query->sql, 'afina_subscription_invoices') && str_starts_with(strtolower(ltrim($query->sql)), 'insert')) {
            $fired = true;
            afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
        }
    });

    $allocation = afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501');
    $payment = afinaSubsPayment();
    $captured = afinaSubsEvents('PaymentCaptured');

    expect($fired)->toBeTrue()
        ->and($allocation->status)->toBe(InvoiceAllocation::APPLIED)
        ->and($allocation->paymentId)->toBe($payment->uuid)
        ->and([$payment->commerce_source, $payment->order_local_type, $payment->order_local_id])->toBe(['scommerce', 'order', '501'])
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]->payload['allocations'][0]['order_local_id'])->toBe('501')
        ->and(afinaSubsInvoices()->held())->toBe([]);
});

it('repairs a reservation whose payment never got the order on the next allocate()', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    // What the race left before: the invoice reserved for the order, its payment without it and PaymentCaptured unpublished.
    DB::table('afina_subscription_invoices')->where('invoice_ref', 'in_1')->update(['commerce_source' => 'scommerce', 'order_local_type' => 'order',
        'order_local_id' => '501', 'allocated_at' => Carbon::now()]);

    try {
        afinaSubsRefund(afinaSubsPayment()->uuid, 1490);
        $reason = null;
    } catch (RefundRefusedException $e) {
        $reason = $e->reason;
    }

    $held = afinaSubsInvoices()->held();
    $repaired = afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501');
    $again = afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501');
    $payment = afinaSubsPayment();
    $captured = afinaSubsEvents('PaymentCaptured');

    expect($reason)->toBe(RefundRefusedException::ALLOCATION_PENDING)
        ->and($held)->toHaveCount(1)
        ->and($repaired->status)->toBe(InvoiceAllocation::APPLIED)
        ->and($repaired->eventIds)->toHaveCount(1)
        ->and($again->status)->toBe(InvoiceAllocation::DUPLICATE)
        ->and([$payment->commerce_source, $payment->order_local_type, $payment->order_local_id])->toBe(['scommerce', 'order', '501'])
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]->payload['allocations'][0]['order_local_id'])->toBe('501')
        ->and(fn () => afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '502'))->toThrow(AllocationConflictException::class);
});

it('announces a reserved order of a stuck payment before a refund made in the provider dashboard', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    DB::table('afina_subscription_invoices')->where('invoice_ref', 'in_1')->update(['commerce_source' => 'scommerce', 'order_local_type' => 'order',
        'order_local_id' => '501', 'allocated_at' => Carbon::now()]);

    afinaSubsDeliver('evt_re_1', 'refund.succeeded', ['payment_id' => 'pi_in_1', 'refund_id' => 're_dash_1', 'capture_id' => 'ch_1',
        'amount_minor' => 1490, 'currency' => 'EUR', 'occurred_at' => '2026-12-06T09:59:40.000Z']);

    expect(afinaSubsTypes())->toBe([SubscriptionContract::INVOICE_PAID, 'PaymentCaptured', 'PaymentRefunded'])
        ->and(afinaSubsEvents('PaymentCaptured')[0]->payload['allocations'][0]['order_local_id'])->toBe('501')
        ->and(afinaSubsEvents('PaymentRefunded')[0]->payload['allocations'][0]['order_local_id'])->toBe('501');
});

it('publishes each failed attempt once, in any order', function () {
    $failed = static fn (int $attempt, string $id) => afinaSubsDeliver($id, 'invoice.payment_failed', ['payment_id' => 'pi_in_1', 'invoice_id' => 'in_1',
        'subscription_id' => 'sub_1', 'attempt' => $attempt, 'failure_code' => 'card_declined', 'amount_minor' => 1490, 'currency' => 'EUR',
        'occurred_at' => '2026-12-06T09:5' . $attempt . ':00.000Z']);

    $failed(2, 'evt_f_2');
    $failed(1, 'evt_f_1');
    $failed(2, 'evt_f_2_again');
    $failed(1, 'evt_f_1_again');

    expect(array_map(static fn ($e) => $e->payload['attempt'], afinaSubsEvents(SubscriptionContract::INVOICE_FAILED)))->toBe([2, 1]);
});

it('publishes one SubscriptionInvoiceFailed per attempt and none once the invoice is paid', function () {
    $failed = static fn (int $attempt, string $id) => afinaSubsDeliver($id, 'invoice.payment_failed', ['payment_id' => 'pi_in_1', 'invoice_id' => 'in_1',
        'subscription_id' => 'sub_1', 'attempt' => $attempt, 'failure_code' => 'card_declined', 'next_attempt_at' => '2026-12-09T10:00:00.000Z',
        'amount_minor' => 1490, 'currency' => 'EUR', 'occurred_at' => '2026-12-06T09:5' . $attempt . ':00.000Z']);

    $failed(1, 'evt_f_1');
    $failed(1, 'evt_f_1_again');
    $failed(2, 'evt_f_2');
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    $failed(3, 'evt_f_3');

    $events = afinaSubsEvents(SubscriptionContract::INVOICE_FAILED);

    expect($events)->toHaveCount(2)
        ->and(array_map(static fn ($e) => $e->payload['attempt'], $events))->toBe([1, 2])
        ->and($events[0]->payload)->toMatchArray(['invoice_id' => 'in_1', 'subscription_id' => 'sub_1', 'reason' => 'card_declined',
            'next_attempt_at' => '2026-12-09T10:00:00.000Z', 'amount_minor' => 1490, 'currency' => 'EUR', 'billing_reason' => 'cycle'])
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and(afinaSubsEvents('PaymentFailed'))->toBe([]);
});

it('rejects a state observed far ahead, unchanged or not, so it never blocks a later change', function () {
    Carbon::setTestNow('2026-12-06T10:00:00.000Z');
    $receipt = static fn (string $id) => DB::table('afina_finance_webhook_receipts')->where('provider_event_id', $id)->value('last_error_code');

    afinaSubsDeliver('evt_s_1', 'subscription.updated', afinaSubsState());
    afinaSubsDeliver('evt_s_same_ahead', 'subscription.updated', afinaSubsState(['occurred_at' => '2027-12-06T10:00:00.000Z']));
    afinaSubsDeliver('evt_s_past_due_ahead', 'subscription.updated', afinaSubsState(['status' => 'past_due', 'occurred_at' => '2027-12-06T10:00:00.000Z']));
    afinaSubsDeliver('evt_s_cancel', 'subscription.updated', afinaSubsState(['status' => 'canceled', 'occurred_at' => '2026-12-06T10:00:00.000Z']));

    $changed = afinaSubsEvents(SubscriptionContract::CHANGED);

    expect($receipt('evt_s_same_ahead'))->toBe('invalid_event')
        ->and($receipt('evt_s_past_due_ahead'))->toBe('invalid_event')
        ->and(array_map(static fn ($e) => $e->payload['status'], $changed))->toBe(['active', 'canceled'])
        ->and($changed[1]->payload['revision'])->toBe(2)
        ->and(afinaSubsStates()->find($this->connection->id(), 'sub_1')->observedAt)->toBe('2026-12-06T10:00:00.000Z');
});

it('opens an invoice capture under its invoice whatever payment reference it echoes, and refuses one of another payment', function () {
    $unknown = '00000000-0000-4000-8000-000000000001';
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice(extra: ['payment_ref' => $unknown]));

    $allocation = afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501');
    $shop = afinaFinancePay();
    afinaSubsDeliver('evt_inv_2', 'invoice.paid', afinaSubsInvoice('in_2', 'ch_2', extra: ['payment_ref' => $shop]));
    afinaSubsDeliver('evt_inv_3', 'invoice.paid', afinaSubsInvoice('in_3', 'ch_3', extra: ['payment_ref' => afinaSubsPayment()->uuid]));

    $receipt = static fn (string $id) => DB::table('afina_finance_webhook_receipts')->where('provider_event_id', $id)->first(['status', 'last_error_code']);

    expect($allocation->status)->toBe(InvoiceAllocation::APPLIED)
        ->and(afinaSubsEvents('PaymentCaptured'))->toHaveCount(1)
        ->and(afinaSubsEvents('PaymentCaptured')[0]->payload['allocations'][0]['order_local_id'])->toBe('501')
        ->and((array) $receipt('evt_inv_2'))->toBe(['status' => 'quarantined', 'last_error_code' => 'invoice_payment_mismatch'])
        ->and((array) $receipt('evt_inv_3'))->toBe(['status' => 'quarantined', 'last_error_code' => 'invoice_payment_mismatch'])
        ->and(afinaSubsPayment('in_2'))->toBeNull()
        ->and(afinaSubsPayment('in_3'))->toBeNull()
        ->and(afinaFinancePayment($shop)->captured_minor)->toBe(0);
});

it('links a capture journaled without the invoice to it when it comes again with it, announcing the invoice once', function () {
    $plain = afinaFinancePay(order: '');
    $remote = afinaFinancePayment($plain)->remote_payment_id;
    afinaFinanceDeliver(afinaFinanceBody('evt_c_9', 'payment.captured', $plain, ['capture_id' => 'ch_9', 'payment_ref' => null]));
    $invoice = afinaSubsInvoice('in_9', 'ch_9', 12500, ['payment_id' => $remote]);

    afinaSubsDeliver('evt_inv_9', 'invoice.paid', $invoice);
    afinaSubsDeliver('evt_inv_9_again', 'invoice.paid', $invoice);

    $paid = afinaSubsEvents(SubscriptionContract::INVOICE_PAID);
    $payment = afinaFinancePayment($plain);

    expect(DB::table('afina_payments')->count())->toBe(1)
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and($paid)->toHaveCount(1)
        ->and($paid[0]->payload)->toMatchArray(['invoice_id' => 'in_9', 'payment_id' => $plain, 'amount_minor' => 12500,
            'fact_id' => DB::table('afina_transactions')->value('fact_id')])
        ->and(afinaSubsEvents('PaymentCaptured'))->toHaveCount(1)
        ->and(DB::table('afina_subscription_invoices')->where('invoice_ref', 'in_9')->value('payment_id'))->toBe($payment->id)
        ->and(SubscriptionInvoices::isHeld((int) $payment->id))->toBeFalse()
        ->and(afinaSubsInvoices()->held())->toBe([])
        ->and(fn () => afinaSubsInvoices()->allocate($this->connection->id(), 'in_9', 'scommerce', 'order', '900'))->toThrow(AllocationConflictException::class);
});

it('quarantines an invoice capture journaled already against an order or another invoice, opening no payment', function () {
    $shop = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_c_shop', 'payment.captured', $shop, ['capture_id' => 'ch_shop', 'payment_ref' => null]));
    afinaSubsDeliver('evt_inv_2', 'invoice.paid', afinaSubsInvoice('in_2', 'ch_2'));

    afinaSubsDeliver('evt_inv_shop', 'invoice.paid', afinaSubsInvoice('in_1', 'ch_shop', 12500, ['payment_id' => afinaFinancePayment($shop)->remote_payment_id]));
    afinaSubsDeliver('evt_inv_other', 'invoice.paid', afinaSubsInvoice('in_3', 'ch_2', extra: ['payment_id' => 'pi_in_2']));

    $receipt = static fn (string $id) => (array) DB::table('afina_finance_webhook_receipts')->where('provider_event_id', $id)->first(['status', 'last_error_code']);

    expect($receipt('evt_inv_shop'))->toBe(['status' => 'quarantined', 'last_error_code' => 'invoice_payment_mismatch'])
        ->and($receipt('evt_inv_other'))->toBe(['status' => 'quarantined', 'last_error_code' => 'invoice_payment_mismatch'])
        ->and(DB::table('afina_payments')->count())->toBe(2)
        ->and(DB::table('afina_subscription_invoices')->whereIn('invoice_ref', ['in_1', 'in_3'])->count())->toBe(0)
        ->and(afinaSubsEvents(SubscriptionContract::INVOICE_PAID))->toHaveCount(1);
});

it('pays an invoice on the order-less payment its remote id names, holds it until allocated and refunds it by that id', function () {
    $plain = afinaFinancePay(amount: 1490, order: '');
    $remote = afinaFinancePayment($plain)->remote_payment_id;

    afinaSubsDeliver('evt_inv_9', 'invoice.paid', afinaSubsInvoice('in_9', 'ch_9', extra: ['payment_id' => $remote]));
    $held = afinaSubsEvents('PaymentCaptured');
    $allocation = afinaSubsInvoices()->allocate($this->connection->id(), 'in_9', 'scommerce', 'order', '900');
    afinaSubsDeliver('evt_re_9', 'refund.succeeded', ['payment_id' => $remote, 'refund_id' => 're_9', 'capture_id' => 'ch_9',
        'amount_minor' => 1490, 'currency' => 'EUR', 'occurred_at' => '2026-12-06T10:05:00.000Z']);

    $payment = afinaFinancePayment($plain);
    $refunded = afinaSubsEvents('PaymentRefunded');

    expect(DB::table('afina_payments')->count())->toBe(1)
        ->and($held)->toBe([])
        ->and(afinaSubsEvents(SubscriptionContract::INVOICE_PAID))->toHaveCount(1)
        ->and(afinaSubsEvents(SubscriptionContract::INVOICE_PAID)[0]->payload['payment_id'])->toBe($plain)
        ->and($allocation->status)->toBe(InvoiceAllocation::APPLIED)
        ->and(afinaSubsEvents('PaymentCaptured')[0]->payload['allocations'][0]['order_local_id'])->toBe('900')
        ->and($refunded)->toHaveCount(1)
        ->and($refunded[0]->payload['payment_id'])->toBe($plain)
        ->and($refunded[0]->payload['allocations'][0]['order_local_id'])->toBe('900')
        ->and((int) $payment->refunded_minor)->toBe(1490);
});

it('pays an invoice on an order-less payment with captures announced already, announcing the invoice without an order', function () {
    $plain = afinaFinancePay(amount: 3000, order: '');
    $remote = afinaFinancePayment($plain)->remote_payment_id;
    afinaFinanceDeliver(afinaFinanceBody('evt_c_8', 'payment.captured', $plain, ['capture_id' => 'ch_8', 'amount_minor' => 1510, 'payment_ref' => null]));

    afinaSubsDeliver('evt_inv_9', 'invoice.paid', afinaSubsInvoice('in_9', 'ch_9', extra: ['payment_id' => $remote]));
    afinaSubsDeliver('evt_inv_9_again', 'invoice.paid', afinaSubsInvoice('in_9', 'ch_9', extra: ['payment_id' => $remote]));

    expect(DB::table('afina_payments')->count())->toBe(1)
        ->and((int) afinaFinancePayment($plain)->captured_minor)->toBe(3000)
        ->and(afinaSubsEvents('PaymentCaptured'))->toHaveCount(2)
        ->and(afinaSubsEvents(SubscriptionContract::INVOICE_PAID))->toHaveCount(1)
        ->and(afinaSubsInvoices()->held())->toBe([])
        ->and(fn () => afinaSubsInvoices()->allocate($this->connection->id(), 'in_9', 'scommerce', 'order', '900'))->toThrow(AllocationConflictException::class);
});

it('never opens a second payment for a remote id an order, another invoice or the invoice itself already names otherwise', function () {
    $shop = afinaFinancePay();
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());

    afinaSubsDeliver('evt_inv_shop', 'invoice.paid', afinaSubsInvoice('in_5', 'ch_5', extra: ['payment_id' => afinaFinancePayment($shop)->remote_payment_id]));
    afinaSubsDeliver('evt_inv_other', 'invoice.paid', afinaSubsInvoice('in_6', 'ch_6', extra: ['payment_id' => 'pi_in_1']));
    afinaSubsDeliver('evt_inv_moved', 'invoice.paid', afinaSubsInvoice('in_1', 'ch_1b', extra: ['payment_id' => 'pi_elsewhere']));

    $receipt = static fn (string $id) => (array) DB::table('afina_finance_webhook_receipts')->where('provider_event_id', $id)->first(['status', 'last_error_code']);

    expect($receipt('evt_inv_shop'))->toBe(['status' => 'quarantined', 'last_error_code' => 'invoice_payment_mismatch'])
        ->and($receipt('evt_inv_other'))->toBe(['status' => 'quarantined', 'last_error_code' => 'invoice_payment_mismatch'])
        ->and($receipt('evt_inv_moved'))->toBe(['status' => 'quarantined', 'last_error_code' => 'remote_payment_mismatch'])
        ->and(DB::table('afina_payments')->count())->toBe(2)
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(afinaFinancePayment($shop)->captured_minor)->toBe(0);
});

it('locks the invoice, the money of its order and then its payment, and shows the allocated money on its way', function () {
    $id = $this->connection->id();
    $order = static fn (string $id) => DB::transaction(static fn () => (new PaymentQueries())->onItsWay(new OrderIdentity('test', 'scommerce', $id)));
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    $seen = afinaLockedStatements();
    afinaSubsInvoices()->allocate($id, 'in_1', 'scommerce', 'order', '501');
    $locks = array_values(array_filter($seen->getArrayCopy(), static fn (string $q) => str_contains($q, 'for update')
        && preg_match('/from afina_(subscription_invoices|order_money|payments) /', $q) === 1));
    $tables = array_map(static fn (string $q) => preg_replace('/^.* from afina_(\\w+) .*$/s', '$1', $q), $locks);

    expect(array_slice($tables, 0, 3))->toBe(['subscription_invoices', 'order_money', 'payments'])
        ->and(json_decode((string) DB::table('afina_order_money')->where('order_key', OrderMoneyLock::key('test', 'scommerce', 'order', '501'))->value('capture_ids'), true))
            ->toBe([DB::table('afina_transactions')->value('fact_id')])
        // No order source tells what it recorded in this test.
        ->and($order('501')->unrecorded)->toBeNull();

    // An invoice allocated before it is paid.
    afinaSubsInvoices()->allocate($id, 'in_2', 'scommerce', 'order', '502');
    $seen->exchangeArray([]);
    afinaSubsDeliver('evt_inv_2', 'invoice.paid', afinaSubsInvoice('in_2', 'ch_2'));
    $locks = array_values(array_filter($seen->getArrayCopy(), static fn (string $q) => str_contains($q, 'for update')
        && preg_match('/from afina_(subscription_invoices|order_money|payments) /', $q) === 1));
    $tables = array_map(static fn (string $q) => preg_replace('/^.* from afina_(\\w+) .*$/s', '$1', $q), $locks);

    expect(array_slice($tables, 0, 3))->toBe(['subscription_invoices', 'order_money', 'payments'])
        ->and($order('502')->known())->toBeFalse();
});

it('locks the money of the order before a payment a stale snapshot of the caller does not show', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    $seen = afinaLockedStatements();
    $db = DB::connection();
    $stale = (object) ['on' => true];
    // As on MySQL (REPEATABLE READ) in a transaction that read before the payment existed: a plain read misses it
    // until the transaction locks the money of the order or writes the payment itself.
    $db->setQueryGrammar(new class($db, $stale) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
        public function __construct($connection, private object $stale)
        {
            parent::__construct($connection);
        }

        public function compileSelect(Illuminate\Database\Query\Builder $query)
        {
            $sql = parent::compileSelect($query);

            if ($query->from === 'afina_order_money' && $query->lock === true) {
                $this->stale->on = false;
            }

            return $this->stale->on && $query->from === 'afina_payments' && $query->lock === null ? 'select * from (' . $sql . ') where 0' : $sql;
        }

        public function compileUpdate(Illuminate\Database\Query\Builder $query, array $values)
        {
            $this->stale->on = $this->stale->on && $query->from !== 'afina_payments';

            return parent::compileUpdate($query, $values);
        }

        protected function compileLock(Illuminate\Database\Query\Builder $query, $value)
        {
            return $value === true ? '/* for update */' : '';
        }
    });

    $allocation = afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501');
    $locks = array_values(array_filter($seen->getArrayCopy(), static fn (string $q) => str_contains($q, 'for update')
        && preg_match('/from afina_(subscription_invoices|order_money|payments) /', $q) === 1));
    $tables = array_map(static fn (string $q) => preg_replace('/^.* from afina_(\\w+) .*$/s', '$1', $q), $locks);

    expect($allocation->status)->toBe(InvoiceAllocation::APPLIED)
        ->and(array_slice($tables, 0, 3))->toBe(['subscription_invoices', 'order_money', 'payments']);
})->skip(afinaOnServer(), 'needs SQLite: the stale snapshot of REPEATABLE READ is simulated in the SQLite grammar');

it('serializes captures of two new invoices with one remote id on a lock row, opening one payment', function () {
    $sql = [];
    $seen = null;
    // SQLite cannot block a second session on a row, so the hook checks what the second capture would wait on:
    // at the first capture's lock, the lock row exists and no payment of the remote id does yet.
    DB::listen(function ($query) use (&$sql, &$seen) {
        $sql[] = strtolower(afinaPlainSql($query->sql));

        if ($seen === null && str_contains($query->sql, 'afina_payment_remote_locks') && str_starts_with(strtolower(ltrim($query->sql)), 'insert')) {
            $seen = [DB::table('afina_payment_remote_locks')->where('remote_payment_id', 'pi_shared')->count(),
                DB::table('afina_payments')->where('remote_payment_id', 'pi_shared')->count()];
        }
    });

    afinaSubsDeliver('evt_inv_a', 'invoice.paid', afinaSubsInvoice('in_a', 'ch_a', extra: ['payment_id' => 'pi_shared']));
    $order = static function (string $needle) use ($sql): int {
        foreach ($sql as $i => $q) {
            if (str_contains($q, $needle)) {
                return $i;
            }
        }

        return -1;
    };
    afinaSubsDeliver('evt_inv_b', 'invoice.paid', afinaSubsInvoice('in_b', 'ch_b', extra: ['payment_id' => 'pi_shared']));

    expect($seen)->toBe([1, 0])
        ->and($order('from afina_subscription_invoices'))->toBeLessThan($order('afina_payment_remote_locks'))
        ->and($order('afina_payment_remote_locks'))->toBeLessThan($order('insert into afina_payments'))
        ->and(DB::table('afina_payments')->where('remote_payment_id', 'pi_shared')->count())->toBe(1)
        ->and(DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_inv_b')->value('last_error_code'))->toBe('invoice_payment_mismatch')
        ->and(DB::table('afina_payment_remote_locks')->count())->toBe(1);
});

it('fills the references an older state brings without touching the newer lifecycle, publishing local_ref once', function () {
    afinaSubsDeliver('evt_s_new', 'subscription.updated', afinaSubsState(['status' => 'past_due', 'occurred_at' => '2026-12-06T10:00:00.000Z',
        'local_ref' => null, 'customer' => null]));
    afinaSubsDeliver('evt_s_old', 'subscription.updated', afinaSubsState(['occurred_at' => '2026-12-06T09:59:00.000Z']));
    afinaSubsDeliver('evt_s_old_again', 'subscription.updated', afinaSubsState(['occurred_at' => '2026-12-06T09:58:00.000Z', 'local_ref' => 'member-43']));

    $changed = afinaSubsEvents(SubscriptionContract::CHANGED);
    $state = afinaSubsStates()->find($this->connection->id(), 'sub_1');

    expect($changed)->toHaveCount(2)
        ->and($changed[0]->payload)->not->toHaveKey('local_ref')
        ->and($changed[1]->payload)->toMatchArray(['status' => 'past_due', 'revision' => 2, 'local_ref' => 'member-42',
            'observed_at' => '2026-12-06T10:00:00.000Z'])
        ->and([$state->status, $state->observedAt, $state->localRef, $state->customerRef])->toBe(['past_due', '2026-12-06T10:00:00.000Z', 'member-42', 'cus_1']);
});

it('orders subscription states by provider time and numbers each change', function () {
    afinaSubsDeliver('evt_s_1', 'subscription.updated', afinaSubsState());
    afinaSubsDeliver('evt_s_old', 'subscription.updated', afinaSubsState(['status' => 'incomplete', 'occurred_at' => '2026-12-06T09:58:00.000Z']));
    afinaSubsDeliver('evt_s_same', 'subscription.updated', afinaSubsState(['occurred_at' => '2026-12-06T09:59:10.000Z']));
    afinaSubsDeliver('evt_s_down', 'subscription.updated', afinaSubsState(['occurred_at' => '2026-12-06T09:59:20.000Z',
        'pending_price' => 'price_silver_m', 'pending_at' => '2027-01-06T00:00:00.000Z']));

    $events = afinaSubsEvents(SubscriptionContract::CHANGED);

    expect($events)->toHaveCount(2)
        ->and($events[0]->payload)->toEqual([
            'subscription_id' => 'sub_1', 'provider' => 'mock', 'provider_account' => 'acct_demo', 'environment' => 'test', 'status' => 'active',
            'plan_ref' => 'prod_gold', 'price_ref' => 'price_gold_m', 'current_period_start' => '2026-12-06T00:00:00.000Z',
            'current_period_end' => '2027-01-06T00:00:00.000Z', 'cancel_at_period_end' => false, 'trial' => false, 'local_ref' => 'member-42',
            'revision' => 1, 'observed_at' => '2026-12-06T09:59:00.000Z'])
        ->and($events[1]->payload)->toMatchArray(['revision' => 2, 'previous_status' => 'active',
            'pending_change' => ['price_ref' => 'price_silver_m', 'effective_at' => '2027-01-06T00:00:00.000Z']])
        ->and($events[1]->source_entity_id)->toBe($events[0]->source_entity_id)
        ->and($this->app->make(SubscriptionStates::class)->find($this->connection->id(), 'sub_1')->observedAt)->toBe('2026-12-06T09:59:20.000Z');
});

it('lets the status further in the lifecycle win at the same instant, as the Buy Me a Coffee state does', function () {
    $states = $this->app->make(SubscriptionStates::class);
    $at = '2026-12-06T09:59:00.000Z';

    $first = $states->apply($this->connection, new SubscriptionState('sub_1', 'past_due', $at, localRef: 'member-42'), 'test');
    $lower = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', $at), 'test');
    $higher = $states->apply($this->connection, new SubscriptionState('sub_1', 'canceled', $at), 'test');

    expect([$first, $lower, $higher])->toBe([SubscriptionStates::APPLIED, SubscriptionStates::STALE, SubscriptionStates::APPLIED])
        ->and($states->revision($this->connection->id(), 'sub_1'))->toBe(2)
        ->and($states->find($this->connection->id(), 'sub_1')->localRef)->toBe('member-42');
});

it('changes the price now, at the period end, cancels and resumes through the provider, once per key', function () {
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2026-12-06T09:00:00.000Z', 'prod_silver', 'price_silver_m',
        '2026-12-06T00:00:00.000Z', '2027-01-06T00:00:00.000Z', localRef: 'member-42');
    $recurring = afinaSubsRecurring();
    $context = afinaSubsContext();

    $up = $recurring->changePriceNow($context, 'sub_1', 'price_gold_m', 'upgrade:1');
    $again = $recurring->changePriceNow($context, 'sub_1', 'price_gold_m', 'upgrade:1');
    afinaAdvance(1);
    $down = $recurring->schedulePriceChange($context, 'sub_1', 'price_silver_m', 'downgrade:1');
    afinaAdvance(1);
    $cancel = $recurring->cancel($context, 'sub_1', true, 'cancel:1');
    afinaAdvance(1);
    $resume = $recurring->resume($context, 'sub_1', 'resume:1');
    $changed = afinaSubsEvents(SubscriptionContract::CHANGED);

    expect($up->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and($up->state->priceRef)->toBe('price_gold_m')
        ->and($again->state->priceRef)->toBe('price_gold_m')
        ->and(array_column($this->mock->subscriptionCalls, 'method'))->toBe(['changePriceNow', 'schedulePriceChange', 'cancel', 'resume'])
        ->and($this->mock->subscriptionCalls[0]['request'])->toMatchArray(['subscription_ref' => 'sub_1', 'price_ref' => 'price_gold_m'])
        ->and($down->state->pendingChange)->toEqual(new PendingChange('price_silver_m', '2027-01-06T00:00:00.000Z'))
        ->and($down->state->priceRef)->toBe('price_gold_m')
        ->and($cancel->state->cancelAtPeriodEnd)->toBeTrue()
        ->and($resume->state->cancelAtPeriodEnd)->toBeFalse()
        ->and(array_map(static fn ($e) => $e->payload['revision'], $changed))->toBe([1, 2, 3, 4])
        ->and($changed[1]->payload['pending_change'])->toEqual(['price_ref' => 'price_silver_m', 'effective_at' => '2027-01-06T00:00:00.000Z'])
        ->and($changed[2]->payload['cancel_at_period_end'])->toBeTrue();
});

it('reports a refused change without effect, and cancels at once', function () {
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2026-12-06T09:00:00.000Z', 'prod_silver', 'price_silver_m');
    $this->mock->nextSubscriptionOutcome = OutcomeStatus::REJECTED;

    $refused = afinaSubsRecurring()->changePriceNow(afinaSubsContext(), 'sub_1', 'price_gold_m', 'upgrade:1');
    $this->mock->nextSubscriptionOutcome = OutcomeStatus::CONFIRMED;
    $missing = afinaSubsRecurring()->cancel(afinaSubsContext(), 'sub_404', false, 'cancel:404');
    $now = afinaSubsRecurring()->cancel(afinaSubsContext(), 'sub_1', false, 'cancel:1');

    expect($refused->status)->toBe(OutcomeStatus::REJECTED)
        ->and($refused->errorCode)->toBe('card_declined')
        ->and($missing->errorCode)->toBe('resource_missing')
        ->and($now->state->status)->toBe('canceled')
        ->and($now->state->canceledAt)->toBe('2026-12-06T10:00:00.000Z')
        ->and(array_map(static fn ($e) => $e->payload['status'], afinaSubsEvents(SubscriptionContract::CHANGED)))->toBe(['canceled']);
});

it('never calls the provider twice for one key, after a refusal or an unknown outcome either', function () {
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2026-12-06T09:00:00.000Z', 'prod_silver', 'price_silver_m');
    $recurring = afinaSubsRecurring();

    $this->mock->nextSubscriptionOutcome = OutcomeStatus::REJECTED;
    $refused = $recurring->changePriceNow(afinaSubsContext(), 'sub_1', 'price_gold_m', 'upgrade:1');
    $this->mock->nextSubscriptionOutcome = OutcomeStatus::UNKNOWN;
    $unclear = $recurring->cancel(afinaSubsContext(), 'sub_1', true, 'cancel:1');
    $this->mock->nextSubscriptionOutcome = OutcomeStatus::CONFIRMED;
    $refusedAgain = $recurring->changePriceNow(afinaSubsContext(), 'sub_1', 'price_gold_m', 'upgrade:1');
    $unclearAgain = $recurring->cancel(afinaSubsContext(), 'sub_1', true, 'cancel:1');

    expect([$refused->status, $refusedAgain->status])->toBe([OutcomeStatus::REJECTED, OutcomeStatus::REJECTED])
        ->and([$unclear->status, $unclearAgain->status])->toBe([OutcomeStatus::UNKNOWN, OutcomeStatus::UNKNOWN])
        ->and(array_column($this->mock->subscriptionCalls, 'method'))->toBe(['changePriceNow', 'cancel'])
        ->and(afinaSubsEvents(SubscriptionContract::CHANGED))->toBe([]);
});

it('fans subscription events out by environment and gives a consumer with the policy every member', function () {
    $registry = $this->app->make(\Elcreator\aFina\Events\SubscriptionRegistry::class);
    $registry->subscribe('subs/live', [SubscriptionContract::CHANGED]);
    $registry->subscribe('subs/test', [SubscriptionContract::CHANGED], '', 'test');

    afinaSubsDeliver('evt_s_1', 'subscription.updated', afinaSubsState(['pending_price' => 'price_silver_m', 'pending_at' => '2027-01-06T00:00:00.000Z']));

    $event = afinaSubsEvents(SubscriptionContract::CHANGED)[0];
    $view = (new Minimiser(['subs/test' => SubscriptionContract::MINIMISATION]))->project(EventRecord::forEvent($event, 1, 'local'), 'subs/test');
    $members = array_values(array_unique(array_merge(...array_values(SubscriptionContract::MEMBERS))));

    expect(DB::table('afina_deliveries')->where('event_id', $event->event_id)->pluck('consumer_id')->all())->toBe(['subs/test'])
        ->and($view->event->payload)->toEqual($event->payload)
        ->and($view->redactions)->toBe([])
        ->and(SubscriptionContract::MINIMISATION['allow'])->toEqualCanonicalizing(array_map(static fn ($m) => '/' . $m, $members));
});

it('opens a hosted checkout and reads a subscription into the kept state', function () {
    $checkout = afinaSubsRecurring()->checkout(afinaSubsContext(), 'member-42', 'price_gold_m', 'https://shop.example/thanks', 'https://shop.example/plans', 'join:42');
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2026-12-06T09:00:00.000Z', 'prod_gold', 'price_gold_m', localRef: 'member-42');
    $state = afinaSubsRecurring()->subscription(afinaSubsContext(), 'sub_1');

    expect($checkout->status)->toBe(OutcomeStatus::PENDING)
        ->and($checkout->redirectUrl)->toStartWith('https://mock.invalid/checkout/mock_cs_')
        ->and($this->mock->subscriptionCalls[0]['request'])->toMatchArray(['local_ref' => 'member-42', 'price_ref' => 'price_gold_m', 'quantity' => 1])
        ->and($state->priceRef)->toBe('price_gold_m')
        ->and($this->app->make(SubscriptionStates::class)->revision($this->connection->id(), 'sub_1'))->toBe(1)
        ->and(fn () => afinaSubsRecurring()->checkout(afinaSubsContext(), 'member-42', 'price_gold_m', 'javascript:alert(1)', 'https://shop.example', 'join:43'))
        ->toThrow(FinanceException::class);
});

it('refuses calls for another environment, an inactive or provisional connection or a provider without recurring', function () {
    $repo = $this->app->make(ConnectionRepository::class);
    $live = afinaFinanceConnectionFor('live');
    $wrong = new ExecutionContext('test', $live->id(), $live->accountKey(), AFINA_FINANCE_CORRELATION);
    $this->app->make(ProviderRegistry::class)->registerProvider((new AfinaSubsPlainProvider())->manifest(), AfinaSubsPlainProvider::class);
    $plain = $repo->upsert(new ConnectionChange('plain', 'payment', 'test', 'acct_plain', 'active'));
    $plainContext = new ExecutionContext('test', $plain->id(), 'acct_plain', AFINA_FINANCE_CORRELATION);

    $waiting = $repo->upsert(new ConnectionChange('mock', 'payment', 'test', '', 'active', provisionalAccount: true));
    $waitingContext = new ExecutionContext('test', $waiting->id(), $waiting->accountKey(), AFINA_FINANCE_CORRELATION);

    expect(fn () => afinaSubsRecurring()->cancel($wrong, 'sub_1', true, 'k'))->toThrow(FinanceException::class, 'environment')
        ->and(fn () => afinaSubsRecurring()->cancel($plainContext, 'sub_1', true, 'k'))->toThrow(FinanceException::class, 'does not bill subscriptions')
        ->and(fn () => afinaSubsRecurring()->cancel($waitingContext, 'sub_1', true, 'k'))->toThrow(FinanceException::class, 'no bound account');

    $repo->transitionStatus($this->connection->id(), 'disabled');
    $repo->transitionStatus($waiting->id(), 'disabled');

    expect(fn () => afinaSubsRecurring()->cancel(afinaSubsContext(), 'sub_1', true, 'k'))->toThrow(FinanceException::class, 'not active')
        ->and(fn () => afinaSubsRecurring()->cancel($waitingContext, 'sub_1', true, 'k'))->toThrow(FinanceException::class, 'not active')
        ->and($this->mock->subscriptionCalls)->toBe([]);
});

it('refuses a subscription event that breaks the contract and keeps the observe view thin', function () {
    $payload = ['subscription_id' => 'sub_1', 'provider' => 'mock', 'provider_account' => 'acct_demo', 'environment' => 'test', 'status' => 'paused',
        'plan_ref' => '', 'price_ref' => 'price_1', 'cancel_at_period_end' => false, 'revision' => 1, 'observed_at' => '2026-12-06T09:59:00.000Z'];
    $valid = SubscriptionEvents::event(SubscriptionContract::CHANGED, ['status' => 'active'] + $payload, 'afina', $this->connection->id(), '2026-12-06T09:59:00.000Z');
    $raw = new IntegrationEvent(IntegrationEvent::newId(), SubscriptionContract::CHANGED, 1, 'afina', 'subscription', 'c:sub_1', null,
        '2026-12-06T09:59:00.000Z', '2026-12-06T10:00:00.000Z', AFINA_FINANCE_CORRELATION, null, $payload + ['email' => 'x']);
    $record = EventRecord::forEvent($valid, 1, 'local');
    $view = (new Minimiser())->project($record, 'anyone')->event->payload;

    expect(fn () => SubscriptionEvents::event(SubscriptionContract::CHANGED, $payload, 'afina', $this->connection->id(), '2026-12-06T09:59:00.000Z'))
        ->toThrow(InvalidEventException::class, '/payload/status')
        ->and(fn () => $this->app->make(EventPublisher::class)->publish($raw))->toThrow(InvalidEventException::class, '/payload/email')
        ->and(SubscriptionContract::errors(SubscriptionContract::INVOICE_PAID, ['amount_minor' => 1]))->toHaveKey('/currency')
        ->and(array_keys($view))->toBe(['id', 'status', 'occurred_at', 'environment'])
        ->and($view['status'])->toBe('active');
});

it('carries the service periods of an invoice in its paid event once, apart from the billing period and the payment', function () {
    $sold = new ServicePeriod('mock', 'line-2', start: '2026-12-06T00:00:00.000Z', end: '2027-01-01T00:00:00.000Z', endIncluded: false, timeZone: 'UTC',
        subscriptionId: 'sub_1', reason: 'upgrade', amount: new Money(2490, 'EUR'));
    $ended = new ServicePeriod('mock', 'line-1', ServicePeriod::ENDED, $sold->start, $sold->end, false, 'UTC', original: 'mock:line-0', amount: new Money(-1000, 'EUR'));
    $data = afinaSubsInvoice(extra: ['billing_reason' => 'update', 'service_periods' => ServicePeriod::arrays([$ended, $sold])]);

    afinaSubsDeliver('evt_1', 'invoice.paid', $data);
    afinaSubsDeliver('evt_1', 'invoice.paid', $data);
    afinaSubsDeliver('evt_2', 'invoice.paid', $data);
    afinaSubsDeliver('evt_3', 'invoice.paid', afinaSubsInvoice('in_2', 'ch_2'));
    [$paid, $silent] = afinaSubsEvents(SubscriptionContract::INVOICE_PAID);
    $payload = json_decode((string) json_encode($paid->payload), true);

    expect(afinaSubsEvents(SubscriptionContract::INVOICE_PAID))->toHaveCount(2)
        ->and(array_map(ServicePeriod::fromArray(...), $payload['service_periods']))->toEqual([$ended, $sold])
        ->and([$payload['period_start'], $payload['period_end'], $payload['paid_at']])->toBe([$data['period_start'], $data['period_end'], $data['occurred_at']])
        ->and($silent->payload)->not->toHaveKey('service_periods');

    $errors = static fn (mixed $periods) => SubscriptionContract::errors(SubscriptionContract::INVOICE_PAID, ['service_periods' => $periods])['/service_periods'] ?? null;
    expect($errors([]))->toBeNull()->and($errors([$sold->toArray()]))->toBeNull()
        ->and($errors('x'))->not->toBeNull()
        ->and($errors([$sold->toArray(), $sold->toArray()]))->toContain('twice')
        ->and($errors([['email' => 'x'] + $sold->toArray()]))->toContain('members')
        ->and($errors([array_diff_key($sold->toArray(), ['end' => 1])]))->toContain('members')
        ->and($errors([['start' => 'soon'] + $sold->toArray()]))->toContain('start and end')
        ->and(fn () => new SubscriptionInvoice('in', 'sub', servicePeriods: [$sold, $sold]))->toThrow(FinanceException::class);
});

it('keeps the subscription JSON Schema and the PHP contract in step', function () {
    $schema = json_decode((string) file_get_contents(afinaPath('resources/schemas/subscription-events.v1.json')), true, 512, JSON_THROW_ON_ERROR);
    $defs = $schema['$defs'];

    expect($schema['properties']['event_type']['enum'])->toBe(SubscriptionContract::TYPES)
        ->and($schema['properties']['schema_version']['const'])->toBe(SubscriptionContract::VERSION)
        ->and($schema['properties']['source_entity_type']['const'])->toBe(SubscriptionContract::ENTITY)
        ->and($defs['status']['enum'])->toBe(SubscriptionContract::STATUSES)
        ->and($defs['billing_reason']['enum'])->toBe(SubscriptionContract::BILLING_REASONS)
        ->and($defs['ref']['maxLength'])->toBe(SubscriptionContract::MAX_REF)
        ->and('/' . $defs['provider']['pattern'] . '/D')->toBe(SubscriptionContract::PROVIDER)
        ->and(array_keys($defs[SubscriptionContract::CHANGED]['properties']['pending_change']['properties']))->toBe(SubscriptionContract::PENDING_CHANGE_MEMBERS)
        ->and(array_keys($defs[SubscriptionContract::CHANGED]['properties']['pending_update']['properties']))->toBe(SubscriptionContract::PENDING_UPDATE_MEMBERS);

    $period = $defs['service_period']['properties'];
    expect(array_keys($period))->toBe(ServicePeriod::MEMBERS)
        ->and($defs['service_period']['required'])->toBe(ServicePeriod::MEMBERS)
        ->and($period['kind']['enum'])->toBe(ServicePeriod::KINDS)
        ->and($period['reason']['enum'])->toBe([...ServicePeriod::REASONS, null])
        ->and('/' . $period['source']['pattern'] . '/D')->toBe(ServicePeriod::SOURCE)
        ->and($period['proration']['properties']['method']['enum'])->toBe(Proration::METHODS)
        ->and(array_keys($period['proration']['properties']))->toBe(array_keys((new Proration(Proration::NONE))->toArray()));

    foreach (SubscriptionContract::TYPES as $type) {
        expect($defs[$type]['required'])->toBe(SubscriptionContract::REQUIRED[$type])
            ->and(array_keys($defs[$type]['properties']))->toBe(SubscriptionContract::MEMBERS[$type])
            ->and($defs[$type]['additionalProperties'])->toBeFalse();
    }
});

it('resolves the recurring services from the Finance service provider', function () {
    (new \Elcreator\aFina\Finance\FinanceServiceProvider($this->app))->register();

    expect($this->app->make(RecurringPayments::class))->toBe($this->app->make(RecurringPayments::class))
        ->and($this->app->make(SubscriptionInvoices::class))->toBeInstanceOf(SubscriptionInvoices::class)
        ->and($this->app->make(\Elcreator\aFina\Finance\Webhooks\ReceiptProcessor::class))->toBeInstanceOf(\Elcreator\aFina\Finance\Webhooks\ReceiptProcessor::class);
});

it('creates the subscription tables idempotently next to the 0.1.7 Finance tables', function () {
    (require afinaPath('database/migrations/2026_12_18_000001_create_afina_finance_subscriptions.php'))->up();

    expect(DB::getSchemaBuilder()->hasColumns('afina_subscriptions', ['connection_id', 'subscription_ref', 'status', 'pending_price_ref', 'observed_at', 'revision']))->toBeTrue()
        ->and(DB::getSchemaBuilder()->hasColumns('afina_subscription_invoices', ['connection_id', 'invoice_ref', 'payment_id', 'allocated_at']))->toBeTrue()
        ->and(DB::getSchemaBuilder()->hasColumns('afina_subscription_invoice_failures', ['invoice_id', 'attempt']))->toBeTrue()
        ->and(DB::getSchemaBuilder()->hasColumns('afina_payment_remote_locks', ['connection_id', 'remote_payment_id']))->toBeTrue();
});

// ---------------------------------------------------------------- K49: a tie at the same instant

it('keeps the stored state when another one with the same status and no sequence is observed at the same instant', function () {
    $states = $this->app->make(SubscriptionStates::class);
    $at = '2026-12-06T09:59:00.000Z';

    $first = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', $at, 'prod_gold', 'price_gold_m', localRef: 'member-42'), 'test');
    $intermediate = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', $at, 'prod_gold', 'price_silver_m'), 'test');
    $again = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', $at, 'prod_gold', 'price_gold_m', localRef: 'member-42'), 'test');
    $later = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', '2026-12-06T09:59:01.000Z', 'prod_gold', 'price_silver_m'), 'test');

    expect([$first, $intermediate, $again, $later])->toBe([SubscriptionStates::APPLIED, SubscriptionStates::STALE, SubscriptionStates::STALE, SubscriptionStates::APPLIED])
        ->and(array_map(static fn ($e) => $e->payload['price_ref'], afinaSubsEvents(SubscriptionContract::CHANGED)))->toBe(['price_gold_m', 'price_silver_m'])
        ->and($states->revision($this->connection->id(), 'sub_1'))->toBe(2);
});

it('orders two states of the same instant by the provider sequence, before the lifecycle rank', function () {
    $states = $this->app->make(SubscriptionStates::class);
    $at = '2026-12-06T09:59:00.000Z';
    $state = static fn (string $status, string $price, ?int $sequence) => new SubscriptionState('sub_1', $status, $at, 'prod_gold', $price, sequence: $sequence);

    $results = [
        $states->apply($this->connection, $state('past_due', 'price_gold_m', 5), 'test'),
        $states->apply($this->connection, $state('active', 'price_gold_m', 4), 'test'),        // older version: stale
        $states->apply($this->connection, $state('active', 'price_gold_m', 6), 'test'),        // newer version wins over a further status
        $states->apply($this->connection, $state('active', 'price_silver_m', 6), 'test'),      // same version: the stored one stays
        $states->apply($this->connection, $state('active', 'price_silver_m', null), 'test'),   // nothing to compare: the stored one stays
        $states->apply($this->connection, $state('canceled', 'price_gold_m', null), 'test'),   // nothing to compare: the further status wins
    ];
    $changed = afinaSubsEvents(SubscriptionContract::CHANGED);

    expect($results)->toBe([SubscriptionStates::APPLIED, SubscriptionStates::STALE, SubscriptionStates::APPLIED, SubscriptionStates::STALE,
        SubscriptionStates::STALE, SubscriptionStates::APPLIED])
        ->and(array_map(static fn ($e) => [$e->payload['status'], $e->payload['price_ref'], $e->payload['revision']], $changed))
        ->toBe([['past_due', 'price_gold_m', 1], ['active', 'price_gold_m', 2], ['canceled', 'price_gold_m', 3]])
        ->and($changed[0]->payload)->not->toHaveKey('sequence')
        ->and($states->find($this->connection->id(), 'sub_1')->sequence)->toBeNull();
});

it('moves the stored sequence with every newer observation, so an old version never outranks a later instant', function () {
    $states = $this->app->make(SubscriptionStates::class);

    $states->apply($this->connection, new SubscriptionState('sub_1', 'active', '2026-12-06T09:59:00.000Z', priceRef: 'price_gold_m', sequence: 9), 'test');
    // A later instant with the same content and a lower counter (the provider reset it): only time and sequence move.
    $unchanged = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', '2026-12-06T09:59:01.000Z', priceRef: 'price_gold_m', sequence: 2), 'test');
    $next = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', '2026-12-06T09:59:01.000Z', priceRef: 'price_silver_m', sequence: 3), 'test');

    expect([$unchanged, $next])->toBe([SubscriptionStates::UNCHANGED, SubscriptionStates::APPLIED])
        ->and($states->find($this->connection->id(), 'sub_1'))->toMatchObject(['priceRef' => 'price_silver_m', 'sequence' => 3, 'observedAt' => '2026-12-06T09:59:01.000Z']);
});

it('reads the sequence from notifications and keeps it out of the content and of a state without one', function () {
    afinaSubsDeliver('evt_seq_1', 'subscription.updated', afinaSubsState(['sequence' => 7]));
    afinaSubsDeliver('evt_seq_0', 'subscription.updated', afinaSubsState(['sequence' => 6, 'price' => 'price_silver_m']));
    afinaSubsDeliver('evt_seq_2', 'subscription.updated', afinaSubsState(['sequence' => 8, 'price' => 'price_silver_m']));
    $plain = new SubscriptionState('sub_2', 'active', '2026-12-06T09:59:00.000Z');
    $versioned = new SubscriptionState('sub_2', 'active', '2026-12-06T09:59:00.000Z', sequence: 4);

    expect(array_map(static fn ($e) => $e->payload['price_ref'], afinaSubsEvents(SubscriptionContract::CHANGED)))->toBe(['price_gold_m', 'price_silver_m'])
        ->and(afinaSubsStates()->find($this->connection->id(), 'sub_1')->sequence)->toBe(8)
        ->and($plain->toArray())->not->toHaveKey('sequence')
        ->and($versioned->toArray()['sequence'])->toBe(4)
        ->and($versioned->content())->toBe($plain->content())
        ->and(SubscriptionState::fromArray($versioned->toArray()))->toEqual($versioned)
        ->and(SubscriptionState::fromArray($plain->toArray()))->toEqual($plain)
        ->and(fn () => new SubscriptionState('sub_2', 'active', '2026-12-06T09:59:00.000Z', sequence: -1))->toThrow(FinanceException::class, 'sequence');
});

it('counts the simulated subscription version up with each change of a versioned subscription', function () {
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2026-12-06T09:00:00.000Z', 'prod_silver', 'price_silver_m', sequence: 1);
    $recurring = afinaSubsRecurring();
    $context = afinaSubsContext();

    // Both answers are observed at the same frozen instant: the version orders them.
    $up = $recurring->changePriceNow($context, 'sub_1', 'price_gold_m', 'upgrade:1');
    $cancel = $recurring->cancel($context, 'sub_1', true, 'cancel:1');

    expect([$up->state->sequence, $cancel->state->sequence])->toBe([2, 3])
        ->and(afinaSubsStates()->find($this->connection->id(), 'sub_1'))->toMatchObject(['priceRef' => 'price_gold_m', 'cancelAtPeriodEnd' => true, 'sequence' => 3])
        ->and(array_map(static fn ($e) => $e->payload['revision'], afinaSubsEvents(SubscriptionContract::CHANGED)))->toBe([1, 2]);
});

it('lets answers to the site calls of one second follow each other, never a replayed answer or a late notification', function () {
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2026-12-06T09:00:00.000Z', 'prod_silver', 'price_silver_m',
        '2026-12-06T00:00:00.000Z', '2027-01-06T00:00:00.000Z', localRef: 'member-42');
    $recurring = afinaSubsRecurring();
    $context = afinaSubsContext();
    $now = '2026-12-06T10:00:00.000Z';

    // All at the frozen 10:00:00.000, as a provider clock of whole seconds reports them.
    $cancel = $recurring->cancel($context, 'sub_1', true, 'cancel:1');
    $resume = $recurring->resume($context, 'sub_1', 'resume:1');
    $replayed = $recurring->cancel($context, 'sub_1', true, 'cancel:1'); // the stored first answer
    afinaSubsDeliver('evt_late_cancel', 'subscription.updated', afinaSubsState(['plan' => 'prod_silver', 'price' => 'price_silver_m',
        'period_start' => '2026-12-06T00:00:00.000Z', 'period_end' => '2027-01-06T00:00:00.000Z', 'cancel_at_period_end' => true, 'occurred_at' => $now]));
    $stored = afinaSubsStates()->find($this->connection->id(), 'sub_1');

    expect([$cancel->state->cancelAtPeriodEnd, $resume->state->cancelAtPeriodEnd, $replayed->state->cancelAtPeriodEnd])->toBe([true, false, true])
        ->and(array_map(static fn ($r) => $r->state->sequence, [$cancel, $resume]))->toBe([null, null])
        ->and($stored)->toMatchObject(['cancelAtPeriodEnd' => false, 'observedAt' => $now, 'origin' => SubscriptionState::ORIGIN_WEBHOOK])
        ->and(array_map(static fn ($e) => $e->payload['cancel_at_period_end'], afinaSubsEvents(SubscriptionContract::CHANGED)))->toBe([true, false])
        ->and(DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_late_cancel')->value('status'))->toBe('done');
});

it('lets an answer to a call win a tie over any stored state, and a notification only with a further status', function () {
    $states = afinaSubsStates();
    $at = '2026-12-06T09:59:00.000Z';
    $state = static fn (string $status, string $price, string $origin, ?int $sequence = null) => new SubscriptionState('sub_1', $status, $at, 'prod_gold', $price,
        sequence: $sequence, origin: $origin);
    $call = SubscriptionState::ORIGIN_CALL;
    $hook = SubscriptionState::ORIGIN_WEBHOOK;

    $results = [
        $states->apply($this->connection, $state('past_due', 'price_gold_m', $hook), 'test'),
        $states->apply($this->connection, $state('active', 'price_gold_m', $call), 'test'),        // a call over a stored notification, even back in the lifecycle
        $states->apply($this->connection, $state('active', 'price_silver_m', $call), 'test'),      // a call over a stored call
        $states->apply($this->connection, $state('active', 'price_gold_m', $hook), 'test'),        // a notification at the same status: stays
        $states->apply($this->connection, $state('canceled', 'price_silver_m', $hook), 'test'),    // a notification with a further status
        $states->apply($this->connection, $state('canceled', 'price_silver_m', $call, 7), 'test'), // same content: unchanged
        $states->apply($this->connection, $state('active', 'price_gold_m', $call, 6), 'test'),     // both versioned: the version decides first
    ];

    expect($results)->toBe([SubscriptionStates::APPLIED, SubscriptionStates::APPLIED, SubscriptionStates::APPLIED, SubscriptionStates::STALE,
        SubscriptionStates::APPLIED, SubscriptionStates::UNCHANGED, SubscriptionStates::STALE])
        ->and(array_map(static fn ($e) => [$e->payload['status'], $e->payload['price_ref']], afinaSubsEvents(SubscriptionContract::CHANGED)))
        ->toBe([['past_due', 'price_gold_m'], ['active', 'price_gold_m'], ['active', 'price_silver_m'], ['canceled', 'price_silver_m']])
        ->and(afinaSubsEvents(SubscriptionContract::CHANGED)[0]->payload)->not->toHaveKey('origin')
        ->and(fn () => new SubscriptionState('sub_1', 'active', $at, origin: 'dashboard'))->toThrow(FinanceException::class, 'webhook or a call')
        ->and($state('active', 'p', $call)->content())->toBe($state('active', 'p', $hook)->content())
        ->and(SubscriptionState::fromArray($state('active', 'p', $call)->toArray())->origin)->toBe($call)
        ->and($state('active', 'p', $hook)->toArray())->not->toHaveKey('origin');
});

it('inserts the first report before it locks anything, and applies a report whose row another worker inserted', function () {
    $states = afinaSubsStates();
    $statements = [];
    DB::listen(static function ($query) use (&$statements) {
        if (str_contains($query->sql, 'afina_subscriptions')) {
            $statements[] = strtok(strtolower(ltrim($query->sql)), ' ');
        }
    });

    $first = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', '2026-12-06T09:59:00.000Z', priceRef: 'price_gold_m'), 'test');
    $firstStatements = $statements;
    $statements = [];
    $second = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', '2026-12-06T09:59:01.000Z', priceRef: 'price_silver_m'), 'test');

    expect([$first, $second])->toBe([SubscriptionStates::APPLIED, SubscriptionStates::APPLIED])
        ->and($firstStatements)->toBe(['insert'])
        ->and(array_slice($statements, 0, 2))->toBe(['insert', 'select'])
        ->and(DB::table('afina_subscriptions')->count())->toBe(1)
        ->and($states->revision($this->connection->id(), 'sub_1'))->toBe(2)
        ->and(file_get_contents(afinaPath('src/Finance/Subscriptions/SubscriptionStates.php')))->not->toContain('UniqueConstraintViolationException');
});

it('keeps the stored state for the same instant and the same provider version, whatever the status or origin', function () {
    $states = afinaSubsStates();
    $at = '2026-12-06T09:59:00.000Z';

    $first = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', $at, priceRef: 'price_gold_m', sequence: 4), 'test');
    $further = $states->apply($this->connection, new SubscriptionState('sub_1', 'canceled', $at, priceRef: 'price_gold_m', sequence: 4), 'test');
    $call = $states->apply($this->connection, new SubscriptionState('sub_1', 'active', $at, priceRef: 'price_silver_m', sequence: 4,
        origin: SubscriptionState::ORIGIN_CALL), 'test');

    expect([$first, $further, $call])->toBe([SubscriptionStates::APPLIED, SubscriptionStates::STALE, SubscriptionStates::STALE])
        ->and($states->find($this->connection->id(), 'sub_1'))->toMatchObject(['status' => 'active', 'priceRef' => 'price_gold_m', 'sequence' => 4])
        ->and(afinaSubsEvents(SubscriptionContract::CHANGED))->toHaveCount(1);
});

// ---------------------------------------------------------------- K51b: refunds of periods, held() pages

it('names the invoice of a refunded period in PaymentRefunded and finds its refunds by the invoice', function () {
    afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
    afinaSubsDeliver('evt_inv_2', 'invoice.paid', afinaSubsInvoice('in_2', 'ch_2', extra: ['occurred_at' => '2026-12-06T09:59:30.000Z']));
    afinaSubsInvoices()->allocate($this->connection->id(), 'in_1', 'scommerce', 'order', '501');
    afinaSubsInvoices()->allocate($this->connection->id(), 'in_2', 'scommerce', 'order', '502');

    $outcome = afinaSubsRefund(afinaSubsPayment('in_2')->uuid, 1490, 'afsub:refund:p2');
    $queries = $this->app->make(\Elcreator\aFina\Finance\Refunds\RefundQueries::class);
    $records = $queries->forInvoice('in_2');

    expect(afinaSubsEvents('PaymentRefunded')[0]->payload['invoice_ref'])->toBe('in_2')
        ->and(array_map(static fn ($r) => [$r->uuid, $r->idempotencyKey, $r->invoiceRef], $records))->toBe([[$outcome->refundId, 'afsub:refund:p2', 'in_2']])
        ->and($queries->forInvoice('in_2', $this->connection->id()))->toHaveCount(1)
        ->and($queries->forInvoice('in_2', afinaFinanceConnectionFor('live')->id()))->toBe([])
        ->and($queries->forInvoice('in_1'))->toBe([])
        ->and($queries->forInvoice('in_unknown'))->toBe([])
        ->and($queries->forInvoice(''))->toBe([])
        ->and($queries->forPayment(afinaSubsPayment('in_2')->uuid)[0]->invoiceRef)->toBe('in_2');
});

it('pages held invoices by id and filters them by the commerce source of their allocation', function () {
    foreach (['in_1', 'in_2', 'in_3'] as $i => $invoice) {
        afinaSubsDeliver("evt_$invoice", 'invoice.paid', afinaSubsInvoice($invoice, "ch_$i", extra: ['occurred_at' => "2026-12-06T09:59:0$i.000Z"]));
    }

    $all = afinaSubsInvoices()->held();
    $first = afinaSubsInvoices()->held(2);
    $next = afinaSubsInvoices()->held(2, end($first)['id']);

    expect(array_column($all, 'invoice_ref'))->toBe(['in_1', 'in_2', 'in_3'])
        ->and(array_column($first, 'invoice_ref'))->toBe(['in_1', 'in_2'])
        ->and(array_column($next, 'invoice_ref'))->toBe(['in_3'])
        ->and(afinaSubsInvoices()->held(2, end($next)['id']))->toBe([])
        ->and(array_column(afinaSubsInvoices()->held(10, null, ''), 'invoice_ref'))->toBe(['in_1', 'in_2', 'in_3'])
        ->and(afinaSubsInvoices()->held(10, null, 'subscriptions'))->toBe([]);
});

// ---------------------------------------------------------------- K51b: checkout expiry, paid upgrades, trials

/** A recurring provider built before the optional capabilities: no checkout expiry, no price change only once paid. */
final class AfinaSubsBasicRecurringProvider implements PaymentProviderInterface, WebhookPaymentProvider, \Elcreator\aFina\Finance\Contracts\RecurringProvider
{
    public static int $calls = 0;
    public static ?\Elcreator\aFina\Finance\Data\SubscriptionCheckoutRequest $last = null;

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: 'basicrec', name: 'Basic', sdkVersion: '1.0', package: 'tests', version: '0.0.0', webhookAuth: 'signature',
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS, ProviderManifest::CAPABILITY_RECURRING]);
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true);
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'basic_1');
    }

    public function verify(WebhookRequest $request): VerifiedNotification
    {
        throw new RuntimeException('not used');
    }

    public function normalize(VerifiedNotification $notification): ProviderFacts
    {
        return ProviderFacts::none();
    }

    public function checkout(\Elcreator\aFina\Finance\Data\SubscriptionCheckoutRequest $request): \Elcreator\aFina\Finance\Data\SubscriptionCheckout
    {
        self::$calls++;
        self::$last = $request;

        return new \Elcreator\aFina\Finance\Data\SubscriptionCheckout(OutcomeStatus::PENDING, 'cs_basic', 'https://basic.invalid/cs');
    }

    public function changePriceNow(\Elcreator\aFina\Finance\Data\SubscriptionRequest $request): \Elcreator\aFina\Finance\Data\SubscriptionResult
    {
        self::$calls++;

        return \Elcreator\aFina\Finance\Data\SubscriptionResult::unknown();
    }

    public function schedulePriceChange(\Elcreator\aFina\Finance\Data\SubscriptionRequest $request): \Elcreator\aFina\Finance\Data\SubscriptionResult
    {
        return $this->changePriceNow($request);
    }

    public function cancel(\Elcreator\aFina\Finance\Data\SubscriptionRequest $request): \Elcreator\aFina\Finance\Data\SubscriptionResult
    {
        return $this->changePriceNow($request);
    }

    public function resume(\Elcreator\aFina\Finance\Data\SubscriptionRequest $request): \Elcreator\aFina\Finance\Data\SubscriptionResult
    {
        return $this->changePriceNow($request);
    }

    public function subscription(\Elcreator\aFina\Finance\Data\SubscriptionRequest $request): SubscriptionState
    {
        throw new RuntimeException('not used');
    }
}

function afinaSubsBasicContext(): ExecutionContext
{
    Container::getInstance()->make(ProviderRegistry::class)
        ->registerProvider((new AfinaSubsBasicRecurringProvider())->manifest(), AfinaSubsBasicRecurringProvider::class);
    $basic = Container::getInstance()->make(ConnectionRepository::class)->upsert(new ConnectionChange('basicrec', 'payment', 'test', 'acct_basic', 'active'));
    AfinaSubsBasicRecurringProvider::$calls = 0;

    return new ExecutionContext('test', $basic->id(), 'acct_basic', AFINA_FINANCE_CORRELATION);
}

/** Rebinds SubscriptionStates (and RecurringPayments on it) with `subscriptions.trialing_as_active` set to $on. */
function afinaSubsTrialingAsActive(bool $on): void
{
    $app = Container::getInstance();
    $app->singleton(SubscriptionStates::class, static fn ($app) => new SubscriptionStates($app->make(\Elcreator\aFina\Events\EventPublisher::class), $on));
    $app->singleton(RecurringPayments::class);
}

it('hands the payer\'s address to the provider only, and refuses an incomplete one before anything is sent', function () {
    $this->app->singleton(AddressRule::class);
    // The binding of a site, not the one this file makes.
    (new FinanceServiceProvider($this->app))->register();
    $context = afinaSubsBasicContext();
    $open = static fn (string $key, ?PostalAddress ...$address) => afinaSubsRecurring()->checkout($context, 'member-42', 'price_gold_m',
        'https://shop.example/thanks', 'https://shop.example/plans', $key, null, 1, ['plan' => 'gold'], ...$address);
    $full = new PostalAddress(line1: 'Tajna 7', city: 'Kosice', postcode: '04001', country: 'SK');
    $partial = new PostalAddress(city: 'Kosice', country: 'SK');
    $rule = $this->app->make(AddressRule::class);
    DB::table('afina_order_address_rule')->where('id', 1)->update(['enforced_at' => null]);

    // Off: as given.
    expect($open('off', $partial)->status)->toBe(OutcomeStatus::PENDING)
        ->and(AfinaSubsBasicRecurringProvider::$last->billingAddress)->toBe($partial);

    $rule->switchOn('manager:5');
    $operations = DB::table('afina_operations')->count();
    expect(fn () => $open('on', $partial))->toThrow(AddressRequiredException::class, 'street, postcode')
        ->and(AfinaSubsBasicRecurringProvider::$calls)->toBe(1)
        ->and(DB::table('afina_operations')->count())->toBe($operations);

    $open('on', $full);
    $request = AfinaSubsBasicRecurringProvider::$last;
    $dump = print_r($request, true);

    expect($request->billingAddress)->toBe($full)
        ->and(json_encode([$request->toArray(), DB::table('afina_operations')->get(), DB::table('afina_events')->get()]))->not->toContain('Tajna')->not->toContain('04001')
        ->and($dump)->not->toContain('Tajna')->toContain('[redacted]')
        // Another address is not another intent, and without one nothing is checked.
        ->and($open('on', new PostalAddress(line1: 'Ina 1', city: 'Brno', postcode: '60200', country: 'CZ'))->checkoutRef)->toBe('cs_basic')
        ->and(AfinaSubsBasicRecurringProvider::$calls)->toBe(2)
        ->and($open('none')->status)->toBe(OutcomeStatus::PENDING)
        ->and(AfinaSubsBasicRecurringProvider::$last->billingAddress)->toBeNull();
});

it('returns the checkout a key has opened whatever address a retry gives, and asks for one where nothing was sent', function () {
    $this->app->singleton(AddressRule::class);
    (new FinanceServiceProvider($this->app))->register();
    $context = afinaSubsBasicContext();
    $partial = new PostalAddress(city: 'Kosice', country: 'SK');
    $open = static fn (string $key) => afinaSubsRecurring()->checkout($context, 'member-42', 'price_gold_m',
        'https://shop.example/thanks', 'https://shop.example/plans', $key, billingAddress: $partial);
    DB::table('afina_order_address_rule')->where('id', 1)->update(['enforced_at' => null]);
    $open('before');
    $this->app->make(AddressRule::class)->switchOn('manager:5');

    expect($open('before')->checkoutRef)->toBe('cs_basic');

    // The outcome of the call is not known: it may have opened a checkout.
    DB::table('afina_operations')->update(['state' => 'unknown', 'result' => null]);
    expect($open('before')->status)->toBe(OutcomeStatus::UNKNOWN);

    // The provider refused it before any effect, so the next call would send the address.
    DB::table('afina_operations')->update(['state' => 'pending']);
    expect(fn () => $open('before'))->toThrow(AddressRequiredException::class, 'street, postcode');

    // The same, but the first call ended only after the state was read.
    DB::table('afina_operations')->update(['state' => 'unknown']);
    $done = false;
    DB::listen(function ($query) use (&$done): void {
        if (!$done && str_contains(afinaPlainSql($query->sql), 'select idempotency_key, state')) {
            $done = true;
            DB::table('afina_operations')->update(['state' => 'pending']);
        }
    });
    expect(fn () => $open('before'))->toThrow(AddressRequiredException::class, 'street, postcode')
        ->and($done)->toBeTrue()
        ->and(DB::table('afina_operations')->value('state'))->toBe('pending')
        ->and(AfinaSubsBasicRecurringProvider::$calls)->toBe(1);
});

it('tells when a checkout expires, keeps it for a repeated key and reads an answer stored before the field', function () {
    $open = static fn () => afinaSubsRecurring()->checkout(afinaSubsContext(), 'member-42', 'price_gold_m', 'https://shop.example/thanks',
        'https://shop.example/plans', 'join:42');

    $checkout = $open();
    afinaAdvance(60);
    $again = $open();
    $old = \Elcreator\aFina\Finance\Data\SubscriptionCheckout::fromArray(['status' => 'pending', 'checkout_ref' => 'cs_1', 'redirect_url' => 'https://x.invalid']);

    expect($checkout->expiresAt?->format(DATE_ATOM))->toBe('2026-12-07T10:00:00+00:00')
        ->and($checkout->toArray()['expires_at'])->toBe('2026-12-07T10:00:00.000Z')
        ->and($again->expiresAt)->toEqual($checkout->expiresAt)
        ->and($old->expiresAt)->toBeNull()
        ->and($old->toArray()['expires_at'])->toBeNull();
});

it('expires a checkout once per key through a provider that can, and reports one the customer finished', function () {
    $recurring = afinaSubsRecurring();
    $this->mock->completedCheckouts = ['cs_done'];

    $expired = $recurring->expireCheckout(afinaSubsContext(), 'cs_open', 'expire:1');
    $again = $recurring->expireCheckout(afinaSubsContext(), 'cs_open', 'expire:1');
    $finished = $recurring->expireCheckout(afinaSubsContext(), 'cs_done', 'expire:2');

    expect($recurring->canExpireCheckout(afinaSubsContext()))->toBeTrue()
        ->and([$expired->status, $expired->checkoutRef])->toBe([OutcomeStatus::CONFIRMED, 'cs_open'])
        ->and($again->status)->toBe(OutcomeStatus::CONFIRMED)
        ->and([$finished->status, $finished->errorCode, $finished->checkoutRef])->toBe([OutcomeStatus::REJECTED, 'checkout_completed', 'cs_done'])
        ->and($this->mock->expiredCheckouts)->toBe(['cs_open'])
        ->and(array_column($this->mock->subscriptionCalls, 'method'))->toBe(['expireCheckout', 'expireCheckout'])
        ->and($this->mock->subscriptionCalls[0]['request'])->toMatchArray(['checkout_ref' => 'cs_open']);
});

it('keeps a recurring provider without the optional capabilities working and refuses only what it cannot do', function () {
    $context = afinaSubsBasicContext();
    $recurring = afinaSubsRecurring();

    $checkout = $recurring->checkout($context, 'member-42', 'price_gold_m', 'https://shop.example/thanks', 'https://shop.example/plans', 'join:1');

    expect($checkout->status)->toBe(OutcomeStatus::PENDING)
        ->and($checkout->expiresAt)->toBeNull()
        ->and($recurring->canExpireCheckout($context))->toBeFalse()
        ->and($recurring->canChangePriceWhenPaid($context))->toBeFalse()
        ->and(fn () => $recurring->expireCheckout($context, 'cs_basic', 'expire:1'))->toThrow(FinanceException::class, 'cannot expire')
        ->and(fn () => $recurring->changePriceNow($context, 'sub_1', 'price_gold_m', 'upgrade:1', whenPaid: true))->toThrow(FinanceException::class)
        ->and(AfinaSubsBasicRecurringProvider::$calls)->toBe(1);
});

it('raises the price only once the top-up is paid, publishing the unpaid update invoice meanwhile', function () {
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2026-12-06T09:00:00.000Z', 'prod_silver', 'price_silver_m',
        '2026-12-06T00:00:00.000Z', '2027-01-06T00:00:00.000Z', localRef: 'member-42');
    $recurring = afinaSubsRecurring();

    $up = $recurring->changePriceNow(afinaSubsContext(), 'sub_1', 'price_gold_m', 'upgrade:1', whenPaid: true);
    $again = $recurring->changePriceNow(afinaSubsContext(), 'sub_1', 'price_gold_m', 'upgrade:1', whenPaid: true);
    $invoice = $up->state->pendingUpdate->invoiceRef;
    $kept = afinaSubsStates()->find($this->connection->id(), 'sub_1');
    afinaAdvance(5);
    $this->mock->payUpdateInvoice('sub_1');
    afinaSubsDeliver('evt_s_paid', 'subscription.updated', afinaSubsState(['price' => 'price_gold_m', 'occurred_at' => '2026-12-06T10:00:05.000Z']));
    $changed = afinaSubsEvents(SubscriptionContract::CHANGED);

    expect($recurring->canChangePriceWhenPaid(afinaSubsContext()))->toBeTrue()
        ->and($up->status)->toBe(OutcomeStatus::PENDING)
        ->and($up->state->priceRef)->toBe('price_silver_m')
        ->and($up->state->pendingUpdate)->toEqual(new \Elcreator\aFina\Finance\Data\PendingUpdate('price_gold_m', $invoice))
        ->and($again->state->pendingUpdate?->invoiceRef)->toBe($invoice)
        ->and(array_column($this->mock->subscriptionCalls, 'method'))->toBe(['changePriceWhenPaid'])
        ->and($kept->pendingUpdate?->invoiceRef)->toBe($invoice)
        ->and($kept->priceRef)->toBe('price_silver_m')
        ->and($changed)->toHaveCount(2)
        ->and($changed[0]->payload['price_ref'])->toBe('price_silver_m')
        ->and($changed[0]->payload['pending_update'])->toBe(['invoice_id' => $invoice, 'price_ref' => 'price_gold_m'])
        ->and($changed[1]->payload['price_ref'])->toBe('price_gold_m')
        ->and($changed[1]->payload)->not->toHaveKey('pending_update')
        ->and($this->mock->subscriptions['sub_1']->priceRef)->toBe('price_gold_m');
});

it('leaves the price as it is when the top-up charge is refused', function () {
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2026-12-06T09:00:00.000Z', 'prod_silver', 'price_silver_m');
    $this->mock->nextSubscriptionOutcome = OutcomeStatus::REJECTED;

    $up = afinaSubsRecurring()->changePriceNow(afinaSubsContext(), 'sub_1', 'price_gold_m', 'upgrade:1', whenPaid: true);

    expect([$up->status, $up->errorCode])->toBe([OutcomeStatus::REJECTED, 'card_declined'])
        ->and($this->mock->subscriptions['sub_1']->priceRef)->toBe('price_silver_m')
        ->and(afinaSubsEvents(SubscriptionContract::CHANGED))->toBe([]);
});

it('keeps a trial as trialing and shows it as active with trial true by default, the first payment an ordinary change', function () {
    afinaSubsDeliver('evt_s_trial', 'subscription.updated', afinaSubsState(['status' => 'trialing', 'trial_end' => '2026-12-20T00:00:00.000Z']));
    $during = afinaSubsStates()->find($this->connection->id(), 'sub_1');
    afinaSubsDeliver('evt_s_paid', 'subscription.updated', afinaSubsState(['trial_end' => '2026-12-20T00:00:00.000Z', 'occurred_at' => '2026-12-06T09:59:30.000Z']));
    $changed = afinaSubsEvents(SubscriptionContract::CHANGED);

    expect(DB::table('afina_subscriptions')->value('status'))->toBe('active')
        ->and($during->status)->toBe('active')
        ->and($during->trial())->toBeTrue()
        ->and($during->trialEndsAt)->toBe('2026-12-20T00:00:00.000Z')
        ->and($changed)->toHaveCount(2)
        ->and($changed[0]->payload)->toMatchArray(['status' => 'active', 'trial' => true, 'trial_ends_at' => '2026-12-20T00:00:00.000Z'])
        ->and($changed[1]->payload)->toMatchArray(['status' => 'active', 'previous_status' => 'active', 'trial' => false, 'revision' => 2])
        ->and(afinaSubsStates()->find($this->connection->id(), 'sub_1')->trial())->toBeFalse();
});

it('shows trialing itself when trialing_as_active is off, in events, reads and call answers', function () {
    afinaSubsTrialingAsActive(false);
    afinaSubsDeliver('evt_s_trial', 'subscription.updated', afinaSubsState(['status' => 'trialing', 'trial_end' => '2026-12-20T00:00:00.000Z']));
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'trialing', '2026-12-06T09:59:40.000Z', 'prod_gold', 'price_gold_m',
        trialEndsAt: '2026-12-20T00:00:00.000Z');

    $read = afinaSubsRecurring()->subscription(afinaSubsContext(), 'sub_1');

    expect(afinaSubsEvents(SubscriptionContract::CHANGED)[0]->payload)->toMatchArray(['status' => 'trialing', 'trial' => true])
        ->and(afinaSubsStates()->find($this->connection->id(), 'sub_1')->status)->toBe('trialing')
        ->and($read->status)->toBe('trialing')
        ->and($read->trial())->toBeTrue();
});

it('shows a trialing answer to a call as active by default and keeps trialing stored', function () {
    afinaSubsTrialingAsActive(true);
    $this->mock->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'trialing', '2026-12-06T09:00:00.000Z', 'prod_silver', 'price_silver_m',
        trialEndsAt: '2026-12-20T00:00:00.000Z');

    $up = afinaSubsRecurring()->changePriceNow(afinaSubsContext(), 'sub_1', 'price_gold_m', 'upgrade:1');

    expect([$up->state->status, $up->state->trial(), $up->state->trialEndsAt])->toBe(['active', true, '2026-12-20T00:00:00.000Z'])
        ->and(DB::table('afina_subscriptions')->value('status'))->toBe('trialing')
        ->and(fn () => new SubscriptionState('sub_1', 'past_due', '2026-12-06T09:00:00.000Z', trialAsActive: true))->toThrow(FinanceException::class);
});

it('ranks trialing between incomplete and active in the lifecycle and keeps old states readable', function () {
    $old = SubscriptionState::fromArray(['subscription_ref' => 'sub_1', 'status' => 'active', 'observed_at' => '2026-12-06T09:00:00.000Z']);

    expect(SubscriptionContract::STATUSES)->toBe(['incomplete', 'trialing', 'active', 'past_due', 'canceled'])
        ->and([$old->trialEndsAt, $old->pendingUpdate, $old->trial()])->toBe([null, null, false])
        ->and($old->toArray())->not->toHaveKeys(['trial_ends_at', 'pending_update', 'trial_as_active'])
        ->and(SubscriptionState::fromArray($old->with(trialEndsAt: '2026-12-20T00:00:00.000Z')->toArray())->trialEndsAt)->toBe('2026-12-20T00:00:00.000Z');
});

it('keeps the trial end and an unpaid update through a stale report that fills a reference', function () {
    afinaSubsDeliver('evt_s_1', 'subscription.updated', afinaSubsState(['status' => 'trialing', 'trial_end' => '2026-12-20T00:00:00.000Z',
        'update_price' => 'price_plat_m', 'update_invoice' => 'in_upd_1', 'local_ref' => '']));
    afinaSubsDeliver('evt_s_old', 'subscription.updated', afinaSubsState(['occurred_at' => '2026-12-06T09:58:00.000Z']));
    $state = afinaSubsStates()->find($this->connection->id(), 'sub_1');
    $changed = afinaSubsEvents(SubscriptionContract::CHANGED);

    expect($state->localRef)->toBe('member-42')
        ->and($state->trialEndsAt)->toBe('2026-12-20T00:00:00.000Z')
        ->and($state->pendingUpdate?->invoiceRef)->toBe('in_upd_1')
        ->and($changed)->toHaveCount(2)
        ->and($changed[1]->payload)->toMatchArray(['local_ref' => 'member-42', 'trial' => true, 'trial_ends_at' => '2026-12-20T00:00:00.000Z',
            'pending_update' => ['invoice_id' => 'in_upd_1', 'price_ref' => 'price_plat_m']]);
});

it('accepts SubscriptionChanged without the new members and checks them when present', function () {
    $payload = ['subscription_id' => 'sub_1', 'provider' => 'mock', 'provider_account' => 'acct_demo', 'environment' => 'test', 'status' => 'active',
        'plan_ref' => '', 'price_ref' => 'price_1', 'cancel_at_period_end' => false, 'revision' => 1, 'observed_at' => '2026-12-06T09:59:00.000Z'];

    expect(SubscriptionContract::errors(SubscriptionContract::CHANGED, $payload))->toBe([])
        ->and(SubscriptionContract::errors(SubscriptionContract::CHANGED, array_merge($payload, ['status' => 'trialing', 'trial' => true])))->toBe([])
        ->and(array_keys(SubscriptionContract::errors(SubscriptionContract::CHANGED, $payload + ['trial' => 'yes', 'trial_ends_at' => '2026-12-20',
            'pending_update' => ['price_ref' => 'p', 'invoice_id' => 'in_1']])))->toBe(['/trial', '/trial_ends_at', '/pending_update']);
});

it('reads subscriptions.trialing_as_active from the configuration through the Finance service provider', function () {
    $this->app['config']->set('cms.settings.aFina.subscriptions.trialing_as_active', false);
    (new \Elcreator\aFina\Finance\FinanceServiceProvider($this->app))->register();
    $states = $this->app->make(SubscriptionStates::class);

    $states->apply($this->connection, new SubscriptionState('sub_1', 'trialing', '2026-12-06T09:59:00.000Z', 'prod_gold', 'price_gold_m'), 'test');

    expect($states->find($this->connection->id(), 'sub_1')->status)->toBe('trialing')
        ->and(afinaSubsEvents(SubscriptionContract::CHANGED)[0]->payload['status'])->toBe('trialing');
});

it('tells since when an invoice is paid by its moment when the website moved', function () {
    Carbon::setTestNow('2026-12-31T23:30:00Z');
    afinaSiteZone('Europe/Bratislava');

    try {
        afinaSubsDeliver('evt_inv_1', 'invoice.paid', afinaSubsInvoice());
        afinaSiteZone('Pacific/Auckland');

        expect(afinaSubsInvoices()->held()[0]['paid_since'])->toBe('2026-12-31T23:30:00.000Z')
            ->and(afinaSubsPayment())->toMatchObject(['day_zone' => 'Europe/Bratislava', 'day_zone_from' => 'recorded']);
    } finally {
        afinaSiteZone(null);
    }
});
