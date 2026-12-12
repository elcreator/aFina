<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\CancelsPayment;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentCancelResult;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\ApprovalCaptures;
use Elcreator\aFina\Finance\Payments\LateCaptures;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Payments\PaymentCancelException;
use Elcreator\aFina\Payments\PaymentCancellations;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** Cancels and reports the status of its payments; answers are scripted per test. */
final class AfinaCancelStatusProvider implements PaymentProviderInterface, CancelsPayment, ReportsPaymentStatus
{
    public const ID = 'cancelstatus';

    /** @var list<PaymentCancelResult> */
    public static array $cancelAnswers = [];
    /** @var list<\Closure(PaymentStatusRequest): ProviderFacts> */
    public static array $statusAnswers = [];
    public static int $cancels = 0;
    public static int $lookups = 0;

    public static function reset(): void
    {
        self::$cancelAnswers = self::$statusAnswers = [];
        self::$cancels = self::$lookups = 0;
    }

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: self::ID, name: 'Cancel status', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'cs_' . substr(hash('sha256', $request->idempotencyKey), 0, 12), 'https://pay.example.test/cs');
    }

    public function cancelPayment(PaymentStatusRequest $request, string $idempotencyKey): PaymentCancelResult
    {
        self::$cancels++;

        return array_shift(self::$cancelAnswers) ?? PaymentCancelResult::unknown();
    }

    public function paymentStatus(PaymentStatusRequest $request): ProviderFacts
    {
        self::$lookups++;
        $answer = array_shift(self::$statusAnswers);

        return $answer === null ? ProviderFacts::none() : $answer($request);
    }
}

/** The real runner with a hook that runs first, e.g. an approval queued between the check and the dispatch. */
final class AfinaCancelHookRunner implements OperationRunner
{
    public function __construct(private OperationRunner $inner, private \Closure $before)
    {
    }

    public function run(OperationRequest $request, callable $effect, ?callable $recover = null): OperationResult
    {
        ($this->before)();

        return $this->inner->run($request, $effect, $recover);
    }
}

function afinaCancel(string $uuid, ?PaymentCancels $cancels = null): string
{
    return ($cancels ?? Container::getInstance()->make(PaymentCancels::class))->cancel($uuid, 'manager:7', 'customer pays by bank transfer');
}

/** The refusal code, or null when the cancel went through. */
function afinaCancelRefusal(string $uuid): ?string
{
    try {
        afinaCancel($uuid);
    } catch (PaymentCancelException $e) {
        return $e->reason;
    }

    return null;
}

function afinaCancelEvents(string $type): int
{
    return DB::table('afina_events')->where('event_type', $type)->count();
}

function afinaCancelOperation(string $uuid): ?object
{
    return DB::table('afina_operations')->where('scope', PaymentCancels::SCOPE)->where('target', 'payment:' . $uuid)->first();
}

/** Records an approval capture operation of the payment in $state, as ApprovalCaptures would. */
function afinaCancelCaptureOperation(string $uuid, string $state): void
{
    $payment = afinaFinancePayment($uuid);
    (new DatabaseOperationRunner(60))->prepare(new OperationRequest(
        idempotencyKey: 'afina.payment.capture:' . $payment->connection_id . ':' . $uuid,
        class: OperationClass::FINANCIAL_WRITE,
        body: ['payment_id' => $uuid],
        scope: ApprovalCaptures::SCOPE,
        connectionId: $payment->connection_id,
        environment: $payment->environment,
        accountKey: $payment->account_key,
        target: 'payment:' . $uuid,
        recovery: RecoveryStrategy::QUERY,
    ));
    DB::table('afina_operations')->where('scope', ApprovalCaptures::SCOPE)->where('target', 'payment:' . $uuid)->update(['state' => $state]);
}

function afinaCancelStatusPayment(): string
{
    $connection = array_values(Container::getInstance()->make(ConnectionRepository::class)->list(AfinaCancelStatusProvider::ID))[0];
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION);

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context, new Money(5000, 'EUR'), 'scommerce', 'order', '77', 'checkout:77', 'final', 'card'))->paymentId;
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    AfinaCancelStatusProvider::reset();
    $this->app->make(ProviderRegistry::class)->registerProvider((new AfinaCancelStatusProvider())->manifest(), AfinaCancelStatusProvider::class);
    $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange(AfinaCancelStatusProvider::ID, 'payment', 'test', 'acct_cs', 'active'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('cancels a pending payment once: one provider call, one PaymentFailed, audited, and the next checkout opens a new attempt', function () {
    $uuid = afinaFinancePay();
    $mock = afinaFinanceMock();

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::CANCELED);
    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, $payment->failure_outcome, $payment->failure_fact_id])->toBe([PaymentStatus::FAILED, 'canceled', 'canceled:' . $payment->remote_payment_id])
        ->and([$payment->cancel_requested_by, $payment->cancel_reason])->toBe(['manager:7', 'customer pays by bank transfer'])
        ->and($payment->cancel_requested_at)->not->toBeNull()
        ->and($mock->cancels)->toBe([['payment_id' => $uuid, 'remote_payment_id' => $payment->remote_payment_id,
            'idempotency_key' => 'afina.payment.cancel:' . $payment->connection_id . ':' . $uuid]])
        ->and(afinaCancelOperation($uuid)->state)->toBe('succeeded')
        ->and(afinaCancelEvents('PaymentFailed'))->toBe(1);

    // Again: the stored answer is replayed; the provider was asked once.
    expect(afinaCancel($uuid))->toBe(PaymentCancellations::CANCELED)
        ->and($mock->cancels)->toHaveCount(1)
        ->and(afinaCancelEvents('PaymentFailed'))->toBe(1);

    // The provider's own notification of the cancel records nothing more.
    afinaFinanceDeliver(afinaFinanceBody('evt_cancel_1', 'payment.canceled', $uuid));

    expect(afinaCancelEvents('PaymentFailed'))->toBe(1);

    $next = afinaFinancePay();

    expect($next)->not->toBe($uuid)
        ->and(afinaFinancePayment($next)->status)->toBe(PaymentStatus::PENDING)
        ->and(afinaFinancePayment($next)->create_operation_key)->toEndWith(PaymentInitiator::ATTEMPT . '2');
});

it('records its own cancel fact when the provider gives none', function () {
    $uuid = afinaFinancePay();
    afinaFinanceMock()->cancelAnswers = [PaymentCancelResult::canceled()];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::CANCELED)
        ->and(afinaFinancePayment($uuid))->toMatchObject(['status' => PaymentStatus::FAILED, 'failure_outcome' => 'canceled',
            'failure_code' => 'canceled_by_operator', 'failure_fact_id' => 'operator_cancel:' . $uuid]);
});

it('records money the provider had captured already instead of canceling, once with its notification', function () {
    $uuid = afinaFinancePay();
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;
    afinaFinanceMock()->cancelAnswers = [PaymentCancelResult::alreadyFinal(
        new ProviderFact(FactKind::CAPTURE, 'cap_1', $remote, $uuid, new Money(12500, 'EUR'), '2026-12-06T09:59:00.000Z', 'card'))];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::CAPTURED);
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_1', 'payment.captured', $uuid));
    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, (int) $payment->captured_minor, $payment->failure_outcome, $payment->late_captured_at])
        ->toBe([PaymentStatus::CAPTURED, 12500, null, null])
        ->and(DB::table('afina_transactions')->where('payment_id', $payment->id)->count())->toBe(1)
        ->and(afinaCancelEvents('PaymentCaptured'))->toBe(1)
        ->and(afinaCancelEvents('PaymentFailed'))->toBe(0);
});

it('records nothing and flags the payment for review when a cancel answer reports a capture recorded on another payment', function () {
    $capture = fn (string $uuid) => PaymentCancelResult::alreadyFinal(new ProviderFact(FactKind::CAPTURE, 'cap_1',
        (string) afinaFinancePayment($uuid)->remote_payment_id, $uuid, new Money(12500, 'EUR'), '2026-12-06T09:59:00.000Z', 'card'));
    $other = afinaFinancePay(order: '814');
    afinaFinanceMock()->cancelAnswers = [$capture($other)];
    expect(afinaCancel($other))->toBe(PaymentCancellations::CAPTURED);

    $uuid = afinaFinancePay(order: '815');
    afinaFinanceMock()->cancelAnswers = [$capture($uuid)];
    $payment = afinaFinancePayment($uuid);

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::UNKNOWN)
        ->and(afinaFinancePayment($uuid))->toMatchObject(['status' => PaymentStatus::PENDING, 'captured_minor' => 0, 'capture_error' => 'capture_fact_conflict', 'capture_error_seq' => 1])
        ->and(afinaFinancePayment($uuid)->capture_error_at)->not->toBeNull()
        ->and(DB::table('afina_transactions')->where('payment_id', $payment->id)->count())->toBe(0)
        ->and(DB::table('afina_transactions')->where('payment_id', afinaFinancePayment($other)->id)->count())->toBe(1)
        ->and(afinaCancelEvents('PaymentCaptured'))->toBe(1);
});

it('records a failure the provider had reported already', function () {
    $uuid = afinaFinancePay();
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;
    afinaFinanceMock()->cancelAnswers = [PaymentCancelResult::alreadyFinal(
        new ProviderFact(FactKind::EXPIRED, 'expired:' . $remote, $remote, $uuid, null, '2026-12-06T09:59:00.000Z'))];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::FAILED)
        ->and(afinaFinancePayment($uuid)->failure_outcome)->toBe('expired');
});

it('keeps the payment pending on an unclear outcome and never sends the cancel again without a lookup', function () {
    $uuid = afinaFinancePay();
    $mock = afinaFinanceMock();
    $mock->cancelAnswers = [PaymentCancelResult::unknown()];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::UNKNOWN)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING)
        ->and(afinaCancelOperation($uuid)->state)->toBe('unknown')
        // The mock cannot report a status: the operation stays unknown and the provider is not asked to cancel again.
        ->and(afinaCancel($uuid))->toBe(PaymentCancellations::UNKNOWN)
        ->and($mock->cancels)->toHaveCount(1)
        ->and(afinaCancelEvents('PaymentFailed'))->toBe(0);

    // A notification settles it as usual.
    afinaFinanceDeliver(afinaFinanceBody('evt_cancel_2', 'payment.canceled', $uuid));

    expect(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::FAILED);
});

it('recovers an unclear cancel through the status lookup', function () {
    $uuid = afinaCancelStatusPayment();
    AfinaCancelStatusProvider::$cancelAnswers = [PaymentCancelResult::unknown()];
    $fact = static fn (FactKind $kind) => static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact($kind, $kind->value . ':' . $r->payment->remotePaymentId,
        (string) $r->payment->remotePaymentId, null, $kind === FactKind::CAPTURE ? new Money(5000, 'EUR') : null, '2026-12-06T10:00:00.000Z'));
    AfinaCancelStatusProvider::$statusAnswers = [
        static fn () => ProviderFacts::none(), // still open: proves nothing
        $fact(FactKind::CANCELED),
    ];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::UNKNOWN)
        ->and(afinaCancel($uuid))->toBe(PaymentCancellations::UNKNOWN)
        ->and(afinaCancel($uuid))->toBe(PaymentCancellations::CANCELED)
        ->and([AfinaCancelStatusProvider::$cancels, AfinaCancelStatusProvider::$lookups])->toBe([1, 2])
        ->and(afinaFinancePayment($uuid)->failure_outcome)->toBe('canceled')
        ->and(afinaCancelOperation($uuid)->state)->toBe('succeeded');
});

it('recovers an unclear cancel of a payment the lookup proves captured as money', function () {
    $uuid = afinaCancelStatusPayment();
    AfinaCancelStatusProvider::$cancelAnswers = [PaymentCancelResult::unknown()];
    AfinaCancelStatusProvider::$statusAnswers = [static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE, 'cap_cs',
        (string) $r->payment->remotePaymentId, null, new Money(5000, 'EUR'), '2026-12-06T10:00:00.000Z'))];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::UNKNOWN)
        ->and(afinaCancel($uuid))->toBe(PaymentCancellations::CAPTURED)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('answers unknown when the status lookup of an unclear cancel fails', function () {
    $uuid = afinaCancelStatusPayment();
    AfinaCancelStatusProvider::$cancelAnswers = [PaymentCancelResult::unknown()];
    AfinaCancelStatusProvider::$statusAnswers = [static fn () => throw new \RuntimeException('timeout')];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::UNKNOWN)
        ->and(afinaCancel($uuid))->toBe(PaymentCancellations::UNKNOWN)
        ->and([AfinaCancelStatusProvider::$cancels, AfinaCancelStatusProvider::$lookups])->toBe([1, 1])
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING)
        ->and(afinaCancelOperation($uuid)->state)->toBe('unknown');
});

it('keeps the money when a capture notification is recorded while the cancel is in flight', function () {
    $uuid = afinaFinancePay();
    $mock = afinaFinanceMock();
    $mock->cancelAnswers = [function (PaymentStatusRequest $r) use ($uuid) {
        afinaFinanceDeliver(afinaFinanceBody('evt_cap_race', 'payment.captured', $uuid));
        $remote = (string) $r->payment->remotePaymentId;

        return PaymentCancelResult::canceled(new ProviderFact(FactKind::CANCELED, 'canceled:' . $remote, $remote, $uuid, null, '2026-12-06T10:00:00.000Z'));
    }];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::CAPTURED)
        ->and(afinaFinancePayment($uuid))->toMatchObject(['status' => PaymentStatus::CAPTURED, 'captured_minor' => 12500, 'failure_outcome' => null])
        ->and(afinaCancelEvents('PaymentFailed'))->toBe(0);
});

it('keeps its operation running with a live lease while the provider call is on its way, which holds an approval capture back', function () {
    $uuid = afinaFinancePay();
    $seen = null;
    afinaFinanceMock()->cancelAnswers = [function (PaymentStatusRequest $r) use ($uuid, &$seen) {
        $op = afinaCancelOperation($uuid);
        $seen = [$op->state, Carbon::parse($op->lease_until)->isFuture()];
        $remote = (string) $r->payment->remotePaymentId;

        return PaymentCancelResult::canceled(new ProviderFact(FactKind::CANCELED, 'canceled:' . $remote, $remote, $uuid, null, '2026-12-06T10:00:00.000Z'));
    }];

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::CANCELED)
        ->and($seen)->toBe(['running', true]);
});

it('sends a capture notified after the cancel to the late capture review', function () {
    $uuid = afinaFinancePay();

    expect(afinaCancel($uuid))->toBe(PaymentCancellations::CANCELED);
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_late', 'payment.captured', $uuid));
    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, (int) $payment->captured_minor, $payment->failure_outcome])->toBe([PaymentStatus::CAPTURED, 12500, 'canceled'])
        ->and($payment->late_captured_at)->not->toBeNull()
        ->and((new LateCaptures())->openCount())->toBe(1);
});

it('refuses while an approval capture is queued or may be in flight, but not for one never dispatched', function () {
    $mock = afinaFinanceMock();
    $queued = afinaFinancePay(order: '901');
    DB::table('afina_payments')->where('uuid', $queued)->update(['capture_due_at' => Carbon::now()]);

    expect(afinaCancelRefusal($queued))->toBe(PaymentCancelException::CAPTURE_IN_PROGRESS);

    foreach (['running', 'unknown', 'succeeded'] as $i => $state) {
        $uuid = afinaFinancePay(order: '91' . $i);
        afinaCancelCaptureOperation($uuid, $state);

        expect(afinaCancelRefusal($uuid))->toBe(PaymentCancelException::CAPTURE_IN_PROGRESS, $state);
    }

    expect($mock->cancels)->toBe([])
        ->and(afinaFinancePayment($queued)->cancel_requested_at)->toBeNull();

    // The payer came back without approving: the capture key stays pending, its queue entry was dropped.
    $unapproved = afinaFinancePay(order: '920');
    afinaCancelCaptureOperation($unapproved, 'pending');

    expect(afinaCancel($unapproved))->toBe(PaymentCancellations::CANCELED)
        ->and($mock->cancels)->toHaveCount(1);
});

it('checks again right before sending, so an approval queued meanwhile stops the cancel', function () {
    $uuid = afinaFinancePay();
    $app = Container::getInstance();
    $cancels = new PaymentCancels($app->make(ConnectionRepository::class), $app->make(ProviderRegistry::class),
        new AfinaCancelHookRunner($app->make(OperationRunner::class), static fn () => DB::table('afina_payments')->where('uuid', $uuid)
            ->update(['capture_due_at' => Carbon::now()])), $app->make(PaymentJournal::class));

    expect(fn () => afinaCancel($uuid, $cancels))->toThrow(PaymentCancelException::class, 'An approval capture')
        ->and(afinaFinanceMock()->cancels)->toBe([])
        ->and(afinaCancelOperation($uuid)->state)->toBe('pending')
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING)
        ->and(afinaFinancePayment($uuid)->cancel_requested_at)->toBeNull(); // nothing sent, nothing audited on the payment
});

it('refuses payments that are not pending, of a provider that cannot cancel, or of an inactive connection', function () {
    expect(afinaCancelRefusal('0192a4f0-0000-7000-8000-000000000000'))->toBe(PaymentCancelException::NOT_FOUND);

    $captured = afinaFinancePay(order: '930');
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_930', 'payment.captured', $captured));

    expect(afinaCancelRefusal($captured))->toBe(PaymentCancelException::NOT_PENDING);

    $unsupported = afinaFinancePay(order: '931');
    DB::table('afina_payments')->where('uuid', $unsupported)->update(['provider' => 'gone']);

    expect(afinaCancelRefusal($unsupported))->toBe(PaymentCancelException::UNSUPPORTED)
        ->and(Container::getInstance()->make(PaymentCancels::class)->cancellable('mock'))->toBeTrue()
        ->and(Container::getInstance()->make(PaymentCancels::class)->cancellable('gone'))->toBeFalse();

    $disabled = afinaFinancePay(order: '932');
    DB::table('afina_connections')->where('id', afinaFinancePayment($disabled)->connection_id)->update(['status' => 'disabled']);

    expect(afinaCancelRefusal($disabled))->toBe(PaymentCancelException::CONNECTION_UNAVAILABLE)
        ->and(afinaFinanceMock()->cancels)->toBe([]);
});

it('never cancels at the provider when a checkout replaces a closed attempt', function () {
    $uuid = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_exp_1', 'payment.expired', $uuid));
    $next = afinaFinancePay();

    expect($next)->not->toBe($uuid)
        ->and(afinaFinanceMock()->cancels)->toBe([])
        ->and(DB::table('afina_operations')->where('scope', PaymentCancels::SCOPE)->count())->toBe(0);
});

it('accepts only final facts of a payment in a cancel answer', function () {
    $fact = static fn (FactKind $kind) => new ProviderFact($kind, 'f', 'r', null, $kind === FactKind::CAPTURE ? new Money(1, 'EUR') : null, '2026-12-06T10:00:00.000Z');

    expect(fn () => PaymentCancelResult::alreadyFinal())->toThrow(FinanceException::class)
        ->and(fn () => PaymentCancelResult::canceled($fact(FactKind::CAPTURE)))->toThrow(FinanceException::class)
        ->and(fn () => PaymentCancelResult::alreadyFinal($fact(FactKind::PENDING)))->toThrow(FinanceException::class)
        ->and(PaymentCancelResult::fromArray(PaymentCancelResult::alreadyFinal($fact(FactKind::CAPTURE))->toArray())->facts[0]->kind)->toBe(FactKind::CAPTURE);
});
