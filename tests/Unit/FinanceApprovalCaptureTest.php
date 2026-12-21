<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Finance\Console\RecoverCommand;
use Elcreator\aFina\Finance\Contracts\CapturesApproval;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Data\ApprovalCaptureRequest;
use Elcreator\aFina\Finance\Data\ApprovalCaptureResult;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\ApprovalCaptures;
use Elcreator\aFina\Finance\Payments\CaptureErrors;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Outbox\EventStore;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A provider whose payer approves at the provider and whose merchant captures afterwards; answers are scripted per test. */
final class AfinaApprovalProvider implements PaymentProviderInterface, CapturesApproval
{
    /** @var list<array<string, mixed>> */
    public static array $captures = [];
    /** @var list<array<string, mixed>> */
    public static array $finds = [];
    /** @var list<ApprovalCaptureResult|\Closure(ApprovalCaptureRequest): ApprovalCaptureResult> */
    public static array $answers = [];
    /** @var list<ApprovalCaptureResult|\Closure(ApprovalCaptureRequest): ?ApprovalCaptureResult|null> */
    public static array $found = [];

    public static function reset(): void
    {
        self::$captures = self::$finds = self::$answers = self::$found = [];
    }

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: 'approve', name: 'Approve', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'order_' . substr(hash('sha256', $request->idempotencyKey), 0, 10), 'https://pay.example.test/approve');
    }

    public function captureApproval(ApprovalCaptureRequest $request): ApprovalCaptureResult
    {
        self::$captures[] = $request->toArray();
        $answer = array_shift(self::$answers) ?? afinaApprovalCaptured($request->paymentId, $request->remotePaymentId);

        return $answer instanceof \Closure ? $answer($request) : $answer;
    }

    public function findApprovalCapture(ApprovalCaptureRequest $request): ?ApprovalCaptureResult
    {
        self::$finds[] = $request->toArray();
        $found = array_shift(self::$found);

        return $found instanceof \Closure ? $found($request) : $found;
    }
}

/** The real runner with a hook that runs first, e.g. a notification recorded after claim() and before the dispatch. */
final class AfinaApprovalHookRunner implements OperationRunner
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

/** ApprovalCaptures whose runner calls $before ahead of each operation. */
function afinaApprovalCapturesHooked(\Closure $before): ApprovalCaptures
{
    $app = Container::getInstance();

    return new ApprovalCaptures($app->make(ConnectionRepository::class), $app->make(ProviderRegistry::class),
        new AfinaApprovalHookRunner($app->make(OperationRunner::class), $before), $app->make(PaymentJournal::class));
}

function afinaApprovalCaptureFact(string $uuid, string $remote, string $id = 'cap_A', int $amount = 6000): ProviderFact
{
    return new ProviderFact(FactKind::CAPTURE, $id, $remote, $uuid, new Money($amount, 'EUR'), '2026-12-06T09:59:30.000Z', 'paypal',
        fees: [new PaymentFee(new Money(210, 'EUR'))]);
}

function afinaApprovalCaptured(string $uuid, string $remote): ApprovalCaptureResult
{
    return ApprovalCaptureResult::captured(afinaApprovalCaptureFact($uuid, $remote));
}

function afinaApprovalConnection(): Connection
{
    $repo = Container::getInstance()->make(ConnectionRepository::class);

    return array_values($repo->list('approve'))[0];
}

/** A pending payment of 60.00 EUR opened through the approval provider; returns its uuid. */
function afinaApprovalPayment(string $order = '900'): string
{
    $connection = afinaApprovalConnection();
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION);

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context, new Money(6000, 'EUR'), 'scommerce', 'order', $order, 'checkout:' . $order, 'final', 'paypal'))->paymentId;
}

/** Applies a fact as a verified notification would. */
function afinaApprovalApply(ProviderFact $fact, ?ConnectionInterface $connection = null): string
{
    return DB::transaction(fn () => Container::getInstance()->make(PaymentJournal::class)
        ->apply($connection ?? afinaApprovalConnection(), $fact, 'finance-receipt:1'));
}

function afinaApprovalApprove(string $uuid): string
{
    $payment = afinaFinancePayment($uuid);

    return afinaApprovalApply(new ProviderFact(FactKind::APPROVED, 'approved:' . $payment->remote_payment_id, (string) $payment->remote_payment_id,
        $uuid, null, '2026-12-06T09:59:10.000Z'));
}

function afinaApprovalReturned(string $uuid): string
{
    return Container::getInstance()->make(ApprovalCaptures::class)
        ->captureReturned(afinaApprovalConnection(), (string) afinaFinancePayment($uuid)->remote_payment_id);
}

function afinaApprovalSweep(): int
{
    return Container::getInstance()->make(ApprovalCaptures::class)->sweep();
}

function afinaApprovalEvents(string $type): array
{
    return DB::table('afina_events')->where('event_type', $type)->orderBy('stream_seq')->pluck('event_id')
        ->map(static fn ($id) => (new EventStore())->find($id)->event)->all();
}

function afinaApprovalOperation(string $uuid): ?object
{
    return DB::table('afina_operations')->where('scope', ApprovalCaptures::SCOPE)->where('target', 'payment:' . $uuid)->first();
}

/** An operator's cancel of the payment in $state, as PaymentCancels leaves it while its provider call is on its way. */
function afinaApprovalCancelOperation(string $uuid, string $state, ?Carbon $leaseUntil): void
{
    $payment = afinaFinancePayment($uuid);
    $target = 'payment:' . $uuid;

    if (!DB::table('afina_operations')->where('scope', PaymentCancels::SCOPE)->where('target', $target)->exists()) {
        (new DatabaseOperationRunner(60))->prepare(new OperationRequest(
            idempotencyKey: 'afina.payment.cancel:' . $payment->connection_id . ':' . $uuid,
            class: OperationClass::FINANCIAL_WRITE,
            body: ['payment_id' => $uuid],
            scope: PaymentCancels::SCOPE,
            connectionId: $payment->connection_id,
            environment: $payment->environment,
            accountKey: $payment->account_key,
            target: $target,
            recovery: RecoveryStrategy::QUERY,
        ));
    }

    DB::table('afina_operations')->where('scope', PaymentCancels::SCOPE)->where('target', $target)
        ->update(['state' => $state, 'lease_until' => $leaseUntil]);
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    AfinaApprovalProvider::reset();
    $this->app->make(ProviderRegistry::class)->registerProvider((new AfinaApprovalProvider())->manifest(), AfinaApprovalProvider::class);
    $repo = $this->app->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange('approve', 'payment', 'test', 'acct_approve', 'active'));
    $repo->replaceCredentials($connection->id(), 0, ['client_secret' => 'demo_fixture']);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('queues an approved payment and records the money from the capture answer once', function () {
    $uuid = afinaApprovalPayment();

    expect(afinaApprovalApprove($uuid))->toBe(PaymentJournal::APPLIED);
    $queued = afinaFinancePayment($uuid);

    expect([$queued->status, $queued->pending_stage, $queued->capture_due_at])->toBe([PaymentStatus::PENDING, PaymentStatus::PROCESSING, '2026-12-06 10:00:00'])
        ->and(afinaApprovalSweep())->toBe(1);

    $payment = afinaFinancePayment($uuid);
    $rows = DB::table('afina_transactions')->where('payment_id', $payment->id)->get();
    $events = afinaApprovalEvents('PaymentCaptured');

    expect(AfinaApprovalProvider::$captures)->toHaveCount(1)
        ->and(AfinaApprovalProvider::$captures[0])->toMatchArray(['payment_id' => $uuid, 'remote_payment_id' => $payment->remote_payment_id,
            'money' => ['amount_minor' => 6000, 'currency' => 'EUR'], 'method_code' => 'paypal',
            'idempotency_key' => 'afina.payment.capture:' . afinaApprovalConnection()->id() . ':' . $uuid])
        ->and(AfinaApprovalProvider::$captures[0])->not->toHaveKey('credentials')
        ->and([$payment->status, (int) $payment->captured_minor, $payment->capture_due_at, $payment->capture_error])->toBe([PaymentStatus::CAPTURED, 6000, null, null])
        ->and($rows)->toHaveCount(1)
        ->and([$rows[0]->provider_fact_id, $rows[0]->causation_id])->toBe(['cap_A', 'capture:' . $uuid])
        ->and($events)->toHaveCount(1)
        ->and($events[0]->payload['fees'])->toBe([['amount_minor' => 210, 'currency' => 'EUR', 'kind' => 'processing']]);

    // Nothing is owed any more: no trigger reaches the provider again.
    expect(afinaApprovalSweep())->toBe(0)
        ->and(afinaApprovalReturned($uuid))->toBe(ApprovalCaptures::SKIPPED)
        ->and(afinaApprovalApprove($uuid))->toBe(PaymentJournal::UNCHANGED)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1);
});

it('locks the money of the order before the payment when it records the capture answer', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    $seen = afinaLockedStatements();
    afinaApprovalSweep();
    $locks = array_values(array_filter($seen->getArrayCopy(), static fn (string $q) => str_contains($q, 'for update')
        && preg_match('/from afina_(subscription_invoices|order_money|payments) /', $q) === 1));
    $tables = array_map(static fn (string $q) => preg_replace('/^.* from afina_(\\w+) .*$/s', '$1', $q), $locks);

    // The first payment lock is the claim, a transaction of its own that records no money.
    expect(array_slice(array_values(array_diff($tables, ['subscription_invoices'])), 0, 3))->toBe(['payments', 'order_money', 'payments']);
});

it('captures from the browser return and keeps the capture key unused while the payer has not approved', function () {
    $uuid = afinaApprovalPayment();
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::notApproved()];

    expect(afinaApprovalReturned($uuid))->toBe(ApprovalCaptures::NOT_APPROVED);
    $waiting = afinaFinancePayment($uuid);

    expect([$waiting->status, $waiting->captured_minor, (int) $waiting->capture_attempts, $waiting->capture_due_at])
        ->toBe([PaymentStatus::PENDING, 0, 1, '2026-12-06 10:01:00'])
        ->and(afinaApprovalOperation($uuid)->state)->toBe('pending')
        ->and(afinaApprovalSweep())->toBe(0); // not due before its backoff

    // The payer approves and comes back: the same key captures now.
    expect(afinaApprovalReturned($uuid))->toBe(ApprovalCaptures::CAPTURED)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(2)
        ->and(AfinaApprovalProvider::$captures[1]['idempotency_key'])->toBe(AfinaApprovalProvider::$captures[0]['idempotency_key'])
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED)
        ->and(afinaApprovalOperation($uuid)->state)->toBe('succeeded');
});

it('gives up a capture the payer never approves after the most tries, until an approval queues it again', function () {
    $uuid = afinaApprovalPayment();
    AfinaApprovalProvider::$answers = array_fill(0, 30, ApprovalCaptureResult::notApproved());
    afinaApprovalReturned($uuid);

    for ($i = 0; $i < 30 && afinaFinancePayment($uuid)->capture_due_at !== null; $i++) {
        afinaAdvance(3600);
        afinaApprovalSweep();
    }

    expect(AfinaApprovalProvider::$captures)->toHaveCount(24)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull()
        ->and(afinaFinancePayment($uuid)->capture_error)->toBeNull();

    AfinaApprovalProvider::$answers = [];
    afinaApprovalApprove($uuid);

    expect(afinaApprovalSweep())->toBe(1)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('counts only not-approved answers in a row towards giving up, not unknown outcomes', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    // 23 unknown outcomes (one capture, then lookups that stay unclear), then a lookup proves it absent and the
    // capture answers not approved once.
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::unknown(), ApprovalCaptureResult::notApproved()];
    AfinaApprovalProvider::$found = array_merge(array_fill(0, 22, null), [ApprovalCaptureResult::absent()]);

    for ($i = 0; $i < 24; $i++) {
        afinaApprovalSweep();
        afinaAdvance(3600);
    }

    $waiting = afinaFinancePayment($uuid);

    expect(AfinaApprovalProvider::$captures)->toHaveCount(2)
        ->and([(int) $waiting->capture_attempts, (int) $waiting->capture_not_approved])->toBe([24, 1])
        ->and($waiting->capture_due_at)->not->toBeNull();

    // The payer approves later without another notification: the next sweep still captures.
    expect(afinaApprovalSweep())->toBe(1)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('keeps an approval that arrives while the last not-approved try is in flight', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = array_fill(0, 23, ApprovalCaptureResult::notApproved());
    AfinaApprovalProvider::$answers[] = function (ApprovalCaptureRequest $request) use ($uuid) {
        afinaApprovalApprove($uuid);

        return ApprovalCaptureResult::notApproved();
    };

    for ($i = 0; $i < 24; $i++) {
        afinaApprovalSweep();
        afinaAdvance(3600);
    }

    $waiting = afinaFinancePayment($uuid);

    expect(AfinaApprovalProvider::$captures)->toHaveCount(24)
        ->and((int) $waiting->capture_not_approved)->toBe(1)
        ->and($waiting->capture_due_at)->not->toBeNull()
        ->and(afinaApprovalSweep())->toBe(1)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('keeps a capture due at once when the approval arrives while a not-approved try is in flight', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = array_fill(0, 6, ApprovalCaptureResult::notApproved());
    AfinaApprovalProvider::$answers[] = function (ApprovalCaptureRequest $request) use ($uuid) {
        afinaApprovalApprove($uuid);

        return ApprovalCaptureResult::notApproved();
    };

    for ($i = 0; $i < 7; $i++) {
        afinaAdvance($i === 0 ? 0 : 3600);
        afinaApprovalSweep();
    }

    $waiting = afinaFinancePayment($uuid);

    expect(AfinaApprovalProvider::$captures)->toHaveCount(7)
        ->and(Carbon::parse($waiting->capture_due_at)->isFuture())->toBeFalse()
        ->and(afinaApprovalSweep())->toBe(1)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('makes a queued capture due at once when the approval arrives during its backoff', function () {
    $uuid = afinaApprovalPayment();
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::notApproved()];

    expect(afinaApprovalReturned($uuid))->toBe(ApprovalCaptures::NOT_APPROVED);
    afinaAdvance(10);
    afinaApprovalApprove($uuid);

    expect(afinaApprovalSweep())->toBe(1)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(2)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('reaches the provider once for repeated and concurrent triggers', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    $inner = null;
    AfinaApprovalProvider::$answers = [function (ApprovalCaptureRequest $request) use (&$inner) {
        $inner = afinaApprovalReturned($request->paymentId); // a second trigger while the first runs

        return ApprovalCaptureResult::captured(new ProviderFact(FactKind::PENDING, 'capture_pending:cap_P', $request->remotePaymentId,
            $request->paymentId, null, '2026-12-06T09:59:40.000Z'));
    }];

    expect(afinaApprovalReturned($uuid))->toBe(ApprovalCaptures::PENDING)
        ->and($inner)->toBe(ApprovalCaptures::BUSY)
        ->and(afinaApprovalReturned($uuid))->toBe(ApprovalCaptures::PENDING)
        ->and(afinaApprovalSweep())->toBe(0)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull();

    // The money arrives later by notification.
    expect(afinaApprovalApply(afinaApprovalCaptureFact($uuid, (string) afinaFinancePayment($uuid)->remote_payment_id)))->toBe(PaymentJournal::APPLIED)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('records one capture when the notification follows the capture answer', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    afinaApprovalSweep();
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;

    expect(afinaApprovalApply(afinaApprovalCaptureFact($uuid, $remote)))->toBe(PaymentJournal::DUPLICATE)
        ->and(DB::table('afina_transactions')->where('provider_fact_id', 'cap_A')->count())->toBe(1)
        ->and(afinaApprovalEvents('PaymentCaptured'))->toHaveCount(1);
});

it('records one capture when the notification arrives while the capture answer is on its way', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [function (ApprovalCaptureRequest $request) {
        afinaApprovalApply(afinaApprovalCaptureFact($request->paymentId, $request->remotePaymentId));

        return afinaApprovalCaptured($request->paymentId, $request->remotePaymentId);
    }];

    expect(afinaApprovalSweep())->toBe(1)
        ->and(DB::table('afina_transactions')->where('provider_fact_id', 'cap_A')->count())->toBe(1)
        ->and(afinaApprovalEvents('PaymentCaptured'))->toHaveCount(1)
        ->and([afinaFinancePayment($uuid)->status, afinaFinancePayment($uuid)->capture_due_at])->toBe([PaymentStatus::CAPTURED, null]);
});

it('fails the payment once when the provider refuses the capture', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::rejected('instrument_declined')];

    expect(afinaApprovalSweep())->toBe(1);
    $payment = afinaFinancePayment($uuid);
    $events = afinaApprovalEvents('PaymentFailed');

    expect([$payment->status, $payment->failure_code, $payment->failure_outcome, $payment->failure_fact_id, $payment->capture_due_at])
        ->toBe([PaymentStatus::FAILED, 'instrument_declined', 'failure', 'capture_rejected:' . $uuid, null])
        ->and($events)->toHaveCount(1)
        ->and($events[0]->payload)->toMatchArray(['reason' => 'instrument_declined', 'outcome' => 'failure'])
        ->and(afinaApprovalReturned($uuid))->toBe(ApprovalCaptures::SKIPPED)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1)
        ->and(DB::table('afina_transactions')->where('payment_id', $payment->id)->count())->toBe(0);
});

it('looks an unknown capture up and adopts the capture it finds without sending again', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::unknown()];

    expect(afinaApprovalSweep())->toBe(0)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBe('2026-12-06 10:01:00')
        ->and(afinaApprovalOperation($uuid)->state)->toBe('unknown');

    afinaAdvance(60);
    AfinaApprovalProvider::$found = [afinaApprovalCaptured($uuid, (string) afinaFinancePayment($uuid)->remote_payment_id)];

    expect(afinaApprovalSweep())->toBe(1)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1)
        ->and(AfinaApprovalProvider::$finds)->toHaveCount(1)
        ->and(AfinaApprovalProvider::$finds[0]['operation_created_at'])->toBe('2026-12-06T10:00:00.000Z')
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('keeps a captured answer without facts unknown until a lookup gives the capture', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [fn () => ApprovalCaptureResult::captured()];
    AfinaApprovalProvider::$found = [fn () => ApprovalCaptureResult::captured(),
        fn (ApprovalCaptureRequest $request) => afinaApprovalCaptured($request->paymentId, $request->remotePaymentId)];

    expect(afinaApprovalSweep())->toBe(0)
        ->and(afinaApprovalOperation($uuid)->state)->toBe('unknown')
        ->and(afinaFinancePayment($uuid)->capture_due_at)->not->toBeNull();

    afinaAdvance(120);
    expect(afinaApprovalSweep())->toBe(0)
        ->and(afinaApprovalOperation($uuid)->state)->toBe('unknown')
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING);

    afinaAdvance(240);
    expect(afinaApprovalSweep())->toBe(1)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1)
        ->and(AfinaApprovalProvider::$finds)->toHaveCount(2)
        ->and([afinaFinancePayment($uuid)->status, afinaFinancePayment($uuid)->capture_due_at])->toBe([PaymentStatus::CAPTURED, null])
        ->and(fn () => ApprovalCaptureResult::fromArray(['status' => ApprovalCaptureResult::CAPTURED, 'facts' => []]))->toThrow(FinanceException::class);
});

it('keeps an unclear capture unknown with a backoff and captures again only when the provider proves it absent', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::unknown()];
    afinaApprovalSweep();

    afinaAdvance(60);
    AfinaApprovalProvider::$found = [null];

    expect(afinaApprovalSweep())->toBe(0)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1)
        ->and([(int) afinaFinancePayment($uuid)->capture_attempts, afinaFinancePayment($uuid)->capture_due_at])->toBe([2, '2026-12-06 10:03:00']);

    afinaAdvance(120);
    AfinaApprovalProvider::$found = [ApprovalCaptureResult::absent()];

    expect(afinaApprovalSweep())->toBe(1)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(2)
        ->and(AfinaApprovalProvider::$captures[1]['idempotency_key'])->toBe(AfinaApprovalProvider::$captures[0]['idempotency_key'])
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED)
        ->and(DB::table('afina_transactions')->where('type', 'capture')->count())->toBe(1);
});

it('records nothing from a capture answer about another payment and stops sweeping it', function () {
    $uuid = afinaApprovalPayment();
    $other = afinaApprovalPayment('901');
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [afinaApprovalCaptured($other, (string) afinaFinancePayment($other)->remote_payment_id)];

    expect(afinaApprovalSweep())->toBe(1);

    expect([afinaFinancePayment($uuid)->status, afinaFinancePayment($uuid)->capture_error, afinaFinancePayment($uuid)->capture_due_at])
        ->toBe([PaymentStatus::PENDING, 'capture_fact_mismatch', null])
        ->and(afinaFinancePayment($other)->status)->toBe(PaymentStatus::PENDING)
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(afinaApprovalApprove($uuid))->toBe(PaymentJournal::UNCHANGED)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull()
        ->and(afinaApprovalReturned($uuid))->toBe(ApprovalCaptures::SKIPPED);
});

it('stops for an operator when a capture answer reuses the capture id of another payment', function () {
    $other = afinaApprovalPayment('901');
    afinaApprovalApply(afinaApprovalCaptureFact($other, (string) afinaFinancePayment($other)->remote_payment_id));
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [afinaApprovalCaptured($uuid, (string) afinaFinancePayment($uuid)->remote_payment_id)];

    expect(afinaApprovalSweep())->toBe(1)
        ->and([afinaFinancePayment($uuid)->status, afinaFinancePayment($uuid)->capture_error, afinaFinancePayment($uuid)->capture_due_at])
        ->toBe([PaymentStatus::PENDING, 'capture_fact_conflict', null])
        ->and(DB::table('afina_transactions')->where('type', 'capture')->count())->toBe(1)
        ->and(afinaFinancePayment($other)->status)->toBe(PaymentStatus::CAPTURED);
});

it('keeps the code of a capture answer the journal refuses, for an operator', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::captured(afinaApprovalCaptureFact($uuid, (string) afinaFinancePayment($uuid)->remote_payment_id, amount: 7000))];

    expect(afinaApprovalSweep())->toBe(1)
        ->and([afinaFinancePayment($uuid)->capture_error, afinaFinancePayment($uuid)->capture_due_at])->toBe(['over_capture', null])
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(afinaApprovalSweep())->toBe(0);
});

it('does not queue a capture for a payment the provider failed', function () {
    $uuid = afinaApprovalPayment();
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;
    afinaApprovalApply(new ProviderFact(FactKind::CANCELED, 'reversed:' . $remote, $remote, $uuid, null, '2026-12-06T09:59:00.000Z', reason: 'approval_reversed'));

    expect(afinaApprovalApprove($uuid))->toBe(PaymentJournal::UNCHANGED)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull()
        ->and(afinaApprovalSweep())->toBe(0)
        ->and(AfinaApprovalProvider::$captures)->toBe([]);
});

it('takes a payment off the capture queue once the provider failed or captured it otherwise', function () {
    $canceled = afinaApprovalPayment();
    afinaApprovalApprove($canceled);
    $remote = (string) afinaFinancePayment($canceled)->remote_payment_id;
    afinaApprovalApply(new ProviderFact(FactKind::CANCELED, 'reversed:' . $remote, $remote, $canceled, null, '2026-12-06T09:59:50.000Z', reason: 'approval_reversed'));

    $unknown = afinaApprovalPayment('901');
    afinaApprovalApprove($unknown);
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::unknown()];
    afinaApprovalSweep();
    afinaApprovalApply(afinaApprovalCaptureFact($unknown, (string) afinaFinancePayment($unknown)->remote_payment_id));
    afinaAdvance(120);

    expect(afinaFinancePayment($canceled)->capture_due_at)->toBeNull()
        ->and(afinaFinancePayment($unknown)->capture_due_at)->toBeNull()
        ->and(afinaApprovalSweep())->toBe(0)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1)
        ->and(AfinaApprovalProvider::$finds)->toBe([]);
});

it('settles an unclear capture from its lookup after a partial capture notification', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [function (ApprovalCaptureRequest $request) {
        afinaApprovalApply(afinaApprovalCaptureFact($request->paymentId, $request->remotePaymentId, 'cap_A', 3000));

        return ApprovalCaptureResult::unknown();
    }];
    afinaApprovalSweep();
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;
    AfinaApprovalProvider::$found = [ApprovalCaptureResult::captured(
        afinaApprovalCaptureFact($uuid, $remote, 'cap_A', 3000), afinaApprovalCaptureFact($uuid, $remote, 'cap_B', 3000))];

    expect(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PARTIALLY_CAPTURED);
    afinaAdvance(120);

    expect(afinaApprovalSweep())->toBe(1)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1)
        ->and(AfinaApprovalProvider::$finds)->toHaveCount(1)
        ->and(DB::table('afina_transactions')->whereIn('provider_fact_id', ['cap_A', 'cap_B'])->count())->toBe(2)
        ->and([afinaFinancePayment($uuid)->status, afinaFinancePayment($uuid)->capture_due_at])->toBe([PaymentStatus::CAPTURED, null]);
});

it('never sends a new capture for a queued payment a notification captured in part', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    afinaApprovalApply(afinaApprovalCaptureFact($uuid, (string) afinaFinancePayment($uuid)->remote_payment_id, 'cap_A', 3000));

    expect(afinaFinancePayment($uuid)->capture_due_at)->not->toBeNull()
        ->and(afinaApprovalSweep())->toBe(0)
        ->and(AfinaApprovalProvider::$captures)->toBe([])
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull()
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PARTIALLY_CAPTURED);
});

it('sends no capture for a payment a notification captured or failed after it was claimed', function (string $kind) {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;
    $captures = afinaApprovalCapturesHooked(fn () => afinaApprovalApply($kind === 'capture'
        ? afinaApprovalCaptureFact($uuid, $remote, 'cap_A', 3000)
        : new ProviderFact(FactKind::FAILURE, 'failed:' . $remote, $remote, $uuid, null, '2026-12-06T09:59:20.000Z', reason: 'payer_action_required')));

    expect($captures->sweep())->toBe(0)
        ->and(AfinaApprovalProvider::$captures)->toBe([])
        ->and(afinaFinancePayment($uuid)->status)->toBe($kind === 'capture' ? PaymentStatus::PARTIALLY_CAPTURED : PaymentStatus::FAILED)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull();
})->with(['capture', 'failure']);

it('holds a capture back while a cancel of the payment is in flight and still once the cancel ends unclear', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;
    AfinaApprovalProvider::$answers = [afinaApprovalCaptured($uuid, $remote)];
    // The cancel goes running after claim() and before the capture is dispatched.
    $captures = afinaApprovalCapturesHooked(fn () => afinaApprovalCancelOperation($uuid, 'running', Carbon::now()->addMinutes(5)));

    expect($captures->captureReturned(afinaApprovalConnection(), $remote))->toBe(ApprovalCaptures::BUSY)
        ->and(AfinaApprovalProvider::$captures)->toBe([])
        ->and(afinaApprovalOperation($uuid)->state)->toBe('pending');
    $waiting = afinaFinancePayment($uuid);
    expect([$waiting->status, $waiting->capture_due_at, (int) $waiting->capture_not_approved])->toBe([PaymentStatus::PENDING, '2026-12-06 10:01:00', 0]);

    afinaApprovalCancelOperation($uuid, 'unknown', null);
    Carbon::setTestNow(Carbon::now()->addMinutes(2));

    // The cancel may still take effect at the provider (FinanceCancelCaptureTest covers how it is settled).
    afinaApprovalSweep();

    expect(AfinaApprovalProvider::$captures)->toBe([])
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING);
});

it('is held back by a running cancel whose lease ran out', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;
    AfinaApprovalProvider::$answers = [afinaApprovalCaptured($uuid, $remote)];
    afinaApprovalCancelOperation($uuid, 'running', Carbon::now()->subSecond());
    afinaApprovalSweep();

    expect(AfinaApprovalProvider::$captures)->toBe([])
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING);
});

it('runs a due capture behind queue entries that no longer owe one', function () {
    $stale = [afinaApprovalPayment('901'), afinaApprovalPayment('902')];

    foreach ($stale as $uuid) {
        afinaApprovalApprove($uuid);
        DB::table('afina_payments')->where('uuid', $uuid)->update(['status' => PaymentStatus::FAILED]); // e.g. stored by older code
    }

    afinaAdvance(60);
    $owed = afinaApprovalPayment();
    afinaApprovalApprove($owed);

    expect(Container::getInstance()->make(ApprovalCaptures::class)->sweep(1))->toBe(1)
        ->and(afinaFinancePayment($owed)->status)->toBe(PaymentStatus::CAPTURED)
        ->and(AfinaApprovalProvider::$captures)->toHaveCount(1);
});

it('keeps a capture whose provider call throws unknown and runs the next one', function () {
    $first = afinaApprovalPayment('901');
    afinaApprovalApprove($first);
    $second = afinaApprovalPayment();
    afinaApprovalApprove($second);
    AfinaApprovalProvider::$answers = [fn () => throw new \LogicException('provider bug')];

    expect(afinaApprovalSweep())->toBe(1)
        ->and(afinaFinancePayment($first)->capture_due_at)->toBe('2026-12-06 10:01:00')
        ->and(afinaFinancePayment($second)->status)->toBe(PaymentStatus::CAPTURED);
});

it('queues an approval from a verified notification and stops for a provider without CapturesApproval', function () {
    $uuid = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_approved_1', 'payment.approved', $uuid));

    expect(afinaFinancePayment($uuid)->pending_stage)->toBe(PaymentStatus::PROCESSING)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBe('2026-12-06 10:00:00')
        ->and(afinaApprovalSweep())->toBe(1)
        ->and([afinaFinancePayment($uuid)->status, afinaFinancePayment($uuid)->capture_error])->toBe([PaymentStatus::PENDING, 'capture_unsupported']);
});

it('counts a notification delivered again as the same approval', function () {
    $uuid = afinaFinancePay();
    $body = afinaFinanceBody('evt_approved_1', 'payment.approved', $uuid);
    afinaFinanceDeliver($body);
    afinaAdvance(30);
    afinaFinanceDeliver($body);

    expect((int) afinaFinancePayment($uuid)->capture_approvals)->toBe(1)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBe('2026-12-06 10:00:00');
});

it('runs owed captures from afina:finance:recover', function () {
    $uuid = afinaApprovalPayment();
    afinaApprovalApprove($uuid);

    $command = new RecoverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput(['--limit' => '10'], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    expect($command->handle($this->app->make(PaymentRefunder::class), captures: $this->app->make(ApprovalCaptures::class)))->toBe(0)
        ->and(trim($output->fetch()))->toBe('[afina:finance:recover] resolved 0. Captures settled: 1.')
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
});

it('records a capture reversal as a refund made outside aFina, once', function () {
    $uuid = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_1', 'payment.captured', $uuid));
    $body = afinaFinanceBody('evt_rev_1', 'capture.reversed', $uuid, ['reversal_id' => 'rev_1', 'amount_minor' => 12500]);

    afinaFinanceDeliver($body);
    afinaFinanceDeliver(afinaFinanceBody('evt_rev_1b', 'capture.reversed', $uuid, ['reversal_id' => 'rev_1', 'amount_minor' => 12500]));
    $payment = afinaFinancePayment($uuid);
    $rows = DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', 'refund')->get();
    $capture = DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', 'capture')->first();
    $events = afinaApprovalEvents('PaymentRefunded');

    expect($rows)->toHaveCount(1)
        ->and([$rows[0]->provider_fact_id, $rows[0]->effect_code, $rows[0]->parent_fact_id, (int) $rows[0]->amount_minor])
        ->toBe(['rev_1', 'reversed', $capture->fact_id, 12500])
        ->and([(int) $payment->refunded_minor, $payment->status])->toBe([12500, PaymentStatus::CAPTURED])
        ->and(DB::table('afina_refunds')->where('payment_id', $payment->id)->value('reason'))->toBe('capture_reversed')
        ->and($events)->toHaveCount(1)
        ->and($events[0]->payload)->toMatchArray(['reason' => 'capture_reversed', 'provider_ref' => 'rev_1', 'parent_provider_ref' => 'cap_1']);
});

it('quarantines a capture reversal over the captured amount', function () {
    $uuid = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_1', 'payment.captured', $uuid));
    afinaFinanceDeliver(afinaFinanceBody('evt_rev_1', 'capture.reversed', $uuid, ['reversal_id' => 'rev_1', 'amount_minor' => 12500]));
    afinaFinanceDeliver(afinaFinanceBody('evt_rev_2', 'capture.reversed', $uuid, ['reversal_id' => 'rev_2', 'amount_minor' => 100]));

    expect(DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_rev_2')->value('last_error_code'))->toBe('over_refund')
        ->and((int) afinaFinancePayment($uuid)->refunded_minor)->toBe(12500)
        ->and(afinaApprovalEvents('PaymentRefunded'))->toHaveCount(1);
});

it('quarantines a capture reversal before its capture is recorded', function () {
    $uuid = afinaFinancePay();
    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;

    expect(fn () => DB::transaction(fn () => Container::getInstance()->make(PaymentJournal::class)->apply(afinaFinanceConnectionFor('test'),
        new ProviderFact(FactKind::CAPTURE_REVERSED, 'rev_1', $remote, $uuid, new Money(100, 'EUR'), '2026-12-06T09:59:00.000Z', captureRef: 'cap_1'), 'test')))
        ->toThrow(QuarantineException::class);
});

it('round-trips a provider fact without secrets and validates the new kinds', function () {
    $fact = new ProviderFact(FactKind::CAPTURE, 'cap_A', 'order_1', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', new Money(6000, 'EUR'),
        '2026-12-06T09:59:30.000Z', 'paypal', ['status' => 'COMPLETED'], fees: [new PaymentFee(new Money(210, 'EUR'))]);

    expect(ProviderFact::fromArray($fact->toArray()))->toEqual($fact)
        ->and(ApprovalCaptureResult::fromArray(ApprovalCaptureResult::captured($fact)->toArray()))->toEqual(ApprovalCaptureResult::captured($fact))
        ->and(fn () => new ProviderFact(FactKind::CAPTURE_REVERSED, 'rev_1', 'order_1', null, null, '2026-12-06T09:59:30.000Z'))->toThrow(FinanceException::class)
        ->and(fn () => new ProviderFact(FactKind::CAPTURE_REVERSED, 'rev_1', 'order_1', null, new Money(1, 'EUR'), '2026-12-06T09:59:30.000Z', refundRef: 'r'))
        ->toThrow(FinanceException::class)
        ->and(fn () => ApprovalCaptureResult::captured(new ProviderFact(FactKind::REFUND, 're_1', 'order_1', null, new Money(1, 'EUR'), '2026-12-06T09:59:30.000Z')))
        ->toThrow(FinanceException::class)
        ->and(fn () => ApprovalCaptureResult::rejected('Declined!'))->toThrow(FinanceException::class);
});

/** A payment the capture sweep stopped with capture_fact_mismatch: the answer named another payment. */
function afinaApprovalStopped(string $order = '900'): string
{
    $uuid = afinaApprovalPayment($order);
    $other = afinaApprovalPayment('8' . $order);
    afinaApprovalApprove($uuid);
    AfinaApprovalProvider::$answers = [afinaApprovalCaptured($other, (string) afinaFinancePayment($other)->remote_payment_id)];
    afinaApprovalSweep();

    return $uuid;
}

it('lists payments whose capture answer was not recorded for review, by code and since when', function () {
    $reviews = new CaptureErrors();
    $first = afinaApprovalStopped();
    Carbon::setTestNow('2026-12-06 10:30:00');
    $second = afinaApprovalPayment('901');
    afinaApprovalApprove($second);
    AfinaApprovalProvider::$answers = [ApprovalCaptureResult::captured(afinaApprovalCaptureFact($second, (string) afinaFinancePayment($second)->remote_payment_id, amount: 7000))];
    afinaApprovalSweep();

    $items = array_map(static fn ($i) => $i->toArray(), $reviews->open(1));

    expect($reviews->openCount())->toBe(2)
        ->and($reviews->openCount(Carbon::parse('2026-12-06 10:20:00')))->toBe(1)
        ->and(array_column($items, 'id'))->toBe([$first . '@1', $second . '@1'])
        ->and(array_column($items, 'code'))->toBe(['capture_fact_mismatch', 'over_capture'])
        ->and($items[0])->toMatchArray(['subject' => 'order:900', 'created_at' => '2026-12-06T10:00:00Z'])
        ->and($items[0]['title'])->toContain('60.00 EUR')->toContain('capture_fact_mismatch')
        ->and($items[1]['details'])->toMatchArray(['payment' => $second, 'provider' => 'approve', 'capture_error' => 'over_capture',
            'amount_minor' => '6000', 'remote_payment_id' => (string) afinaFinancePayment($second)->remote_payment_id,
            'connection' => afinaApprovalConnection()->id()])
        ->and(array_column(array_map(static fn ($i) => $i->toArray(), $reviews->open(1, ['code' => 'over_capture'])), 'id'))->toBe([$second . '@1'])
        ->and($reviews->open(1, ['code' => 'other']))->toBe([])
        ->and($reviews->open(2))->toBe([]);
});

it('retries a stopped capture on resolve, records the decision and opens the review again when it stops anew', function () {
    $reviews = new CaptureErrors();
    $uuid = afinaApprovalStopped();
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(fn () => $reviews->resolve($uuid . '@1', '42', ' '))->toThrow(ReviewException::class)
        ->and(fn () => $reviews->resolve($uuid . '@0', '42', 'stale'))->toThrow(ReviewException::class)
        ->and(fn () => $reviews->resolve($uuid, '42', 'no counter'))->toThrow(ReviewException::class);

    $reviews->resolve($uuid . '@1', '42', 'The provider fixed the capture.');
    $row = afinaFinancePayment($uuid);

    expect($reviews->openCount())->toBe(0)
        ->and([$row->capture_error, $row->capture_due_at, (int) $row->capture_attempts])->toBe([null, '2026-12-06 10:10:00', 0])
        ->and([$row->capture_error_review, $row->capture_error_reviewed_by, $row->capture_error_review_reason])
        ->toBe(['retried', '42', 'The provider fixed the capture.'])
        ->and($row->capture_error_reviewed_at)->not->toBeNull()
        ->and(fn () => $reviews->dismiss($uuid . '@1', '42', 'again'))->toThrow(ReviewException::class);

    // The sweep asks again; the stored answer still names another payment, so it stops anew and the review reopens.
    expect(afinaApprovalSweep())->toBe(1)
        ->and(afinaFinancePayment($uuid)->capture_error)->toBe('capture_fact_mismatch')
        ->and(array_map(static fn ($i) => $i->id, $reviews->open(1)))->toBe([$uuid . '@2'])
        ->and(fn () => $reviews->dismiss($uuid . '@1', '42', 'decided on the first error'))->toThrow(ReviewException::class);
});

it('dismisses a stopped capture: the payment stays stopped and the review closed', function () {
    $reviews = new CaptureErrors();
    $uuid = afinaApprovalStopped();
    $reviews->dismiss($uuid . '@1', '7', 'Captured by hand at the provider.');
    $row = afinaFinancePayment($uuid);

    expect($reviews->openCount())->toBe(0)->and($reviews->open(1))->toBe([])
        ->and([$row->capture_error, $row->capture_due_at, $row->capture_error_review, $row->capture_error_reviewed_by, $row->capture_error_review_reason])
        ->toBe(['capture_fact_mismatch', null, 'dismissed', '7', 'Captured by hand at the provider.'])
        ->and(afinaApprovalApprove($uuid))->toBe(PaymentJournal::UNCHANGED)
        ->and(afinaApprovalSweep())->toBe(0)
        ->and(fn () => $reviews->dismiss($uuid . '@1', '7', 'again'))->toThrow(ReviewException::class);
});

it('registers the capture error review with the Finance services and explains its codes in English', function () {
    $loader = new Illuminate\Translation\FileLoader(new Illuminate\Filesystem\Filesystem(), afinaPath('lang'));
    $loader->addNamespace('aFina', afinaPath('lang'));
    $translator = new Illuminate\Translation\Translator($loader, 'en');
    $this->app->instance('translator', $translator);
    (new Elcreator\aFina\Finance\FinanceServiceProvider($this->app))->register();
    $this->app->make(ProviderRegistry::class)->registerProvider((new AfinaApprovalProvider())->manifest(), AfinaApprovalProvider::class);
    $uuid = afinaApprovalStopped();
    $source = $this->app->make(ReviewSources::class)->get(CaptureErrors::KEY);
    $item = $source->open(1)[0]->toArray();
    $codes = ['capture_fact_conflict', 'capture_mismatch', 'capture_fact_mismatch', 'capture_unsupported', 'over_capture', 'currency_mismatch',
        'remote_payment_mismatch', 'environment_mismatch', 'other'];

    expect($source)->toBeInstanceOf(CaptureErrors::class)
        ->and($translator->get($source->label()))->toBe('Capture errors')
        ->and($item['id'])->toBe($uuid . '@1')
        ->and($item['title'])->toBe('A capture of 60.00 EUR was not recorded: the capture answer describes another payment')
        ->and($item['remedy'])->not->toBe('')->not->toContain('aFina::')
        ->and(array_filter($codes, static fn ($c) => $translator->get('aFina::global.review_capture_error_code_' . $c) === 'aFina::global.review_capture_error_code_' . $c))->toBe([]);

    DB::table('afina_payments')->where('uuid', $uuid)->update(['capture_error' => 'invalid_event']);

    expect($source->open(1)[0]->title)->toBe('A capture of 60.00 EUR was not recorded: the provider\'s answer could not be recorded (invalid_event)');
});

it('retries a capture the return route started without an approval fact', function () {
    $reviews = new CaptureErrors();
    $uuid = afinaApprovalPayment();
    $other = afinaApprovalPayment('901');
    AfinaApprovalProvider::$answers = [afinaApprovalCaptured($other, (string) afinaFinancePayment($other)->remote_payment_id)];
    afinaApprovalReturned($uuid);
    $reviews->resolve($uuid . '@1', '42', 'Checked with the provider.');

    expect((int) afinaFinancePayment($uuid)->capture_approvals)->toBe(0)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->not->toBeNull()
        ->and(afinaApprovalSweep())->toBe(1);
});

it('requeues the capture on resolve when the return route met a provider that cannot capture', function () {
    $reviews = new CaptureErrors();
    $uuid = afinaFinancePay();
    Container::getInstance()->make(ApprovalCaptures::class)
        ->captureReturned(afinaFinanceConnectionFor('test'), (string) afinaFinancePayment($uuid)->remote_payment_id);

    expect(afinaFinancePayment($uuid)->capture_error)->toBe('capture_unsupported')
        ->and(DB::table('afina_operations')->where('scope', ApprovalCaptures::SCOPE)->exists())->toBeFalse();

    $reviews->resolve($uuid . '@1', '42', 'The provider now supports captures.');

    expect(afinaFinancePayment($uuid)->capture_due_at)->not->toBeNull()
        ->and(afinaApprovalSweep())->toBe(1)
        ->and(array_map(static fn ($i) => $i->id, $reviews->open(1)))->toBe([$uuid . '@2']);
});

it('does not requeue a resolved capture that a newer error stopped again during the decision', function () {
    $reviews = new CaptureErrors();
    $uuid = afinaApprovalStopped();
    $stopped = false;
    DB::listen(static function ($query) use ($uuid, &$stopped): void {
        if (!$stopped && preg_match('/capture_error_review[`"]/', $query->sql)) {
            $stopped = true;
            CaptureErrors::store(DB::table('afina_payments')->where('uuid', $uuid), 'capture_mismatch');
        }
    });

    $reviews->resolve($uuid . '@1', '42', 'The provider fixed the capture.');
    $row = afinaFinancePayment($uuid);

    expect($stopped)->toBeTrue()
        ->and([$row->capture_error, $row->capture_due_at, $row->capture_error_reviewed_at])->toBe(['capture_mismatch', null, null])
        ->and(array_map(static fn ($i) => $i->id, $reviews->open(1)))->toBe([$uuid . '@2']);
});
