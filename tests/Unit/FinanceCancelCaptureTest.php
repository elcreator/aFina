<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\CancelsPayment;
use Elcreator\aFina\Finance\Contracts\CapturesApproval;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Data\ApprovalCaptureRequest;
use Elcreator\aFina\Finance\Data\ApprovalCaptureResult;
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
use Elcreator\aFina\Finance\Payments\ApprovalCaptures;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Payments\PaymentCancellations;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** Captures approvals and cancels payments, without a status lookup; answers are scripted per test. */
class AfinaCancelCaptureProvider implements PaymentProviderInterface, CapturesApproval, CancelsPayment
{
    public const ID = 'cancelcap_nolookup';

    /** @var list<\Closure(PaymentStatusRequest): ProviderFacts> */
    public static array $statusAnswers = [];
    public static int $cancels = 0;
    public static int $captures = 0;
    public static int $lookups = 0;

    public static function reset(): void
    {
        self::$statusAnswers = [];
        self::$cancels = self::$captures = self::$lookups = 0;
    }

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: static::ID, name: 'Cancel capture', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'cc_' . substr(hash('sha256', $request->idempotencyKey), 0, 12), 'https://pay.example.test/cc');
    }

    public function cancelPayment(PaymentStatusRequest $request, string $idempotencyKey): PaymentCancelResult
    {
        self::$cancels++;

        return PaymentCancelResult::unknown(); // timed out: the provider may still apply it
    }

    public function captureApproval(ApprovalCaptureRequest $request): ApprovalCaptureResult
    {
        self::$captures++;

        return ApprovalCaptureResult::captured(new ProviderFact(FactKind::CAPTURE, 'cap_cc', $request->remotePaymentId, $request->paymentId,
            new Money(5000, 'EUR'), '2026-12-06T10:00:00.000Z', 'paypal'));
    }

    public function findApprovalCapture(ApprovalCaptureRequest $request): ?ApprovalCaptureResult
    {
        return null;
    }
}

final class AfinaCancelCaptureStatusProvider extends AfinaCancelCaptureProvider implements ReportsPaymentStatus
{
    public const ID = 'cancelcap';

    public function paymentStatus(PaymentStatusRequest $request): ProviderFacts
    {
        self::$lookups++;
        $answer = array_shift(self::$statusAnswers);

        return $answer === null ? ProviderFacts::none() : $answer($request);
    }
}

/** A pending payment whose cancel timed out and which the payer approved afterwards (capture queued). */
function afinaCancelCapturePayment(string $provider = AfinaCancelCaptureStatusProvider::ID): string
{
    $app = Container::getInstance();
    $connection = array_values($app->make(ConnectionRepository::class)->list($provider))[0];
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION);
    $uuid = $app->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context, new Money(5000, 'EUR'), 'scommerce', 'order', '88', 'checkout:88', 'final', 'paypal'))->paymentId;

    expect($app->make(PaymentCancels::class)->cancel($uuid, 'manager:7', 'customer pays by bank transfer'))->toBe(PaymentCancellations::UNKNOWN);

    $remote = (string) afinaFinancePayment($uuid)->remote_payment_id;
    DB::transaction(fn () => $app->make(PaymentJournal::class)->apply($connection,
        new ProviderFact(FactKind::APPROVED, 'approved:' . $remote, $remote, $uuid, null, '2026-12-06T10:00:01.000Z'), 'finance-receipt:1'));

    expect(afinaFinancePayment($uuid)->capture_due_at)->not->toBeNull();

    return $uuid;
}

/** A status lookup answer reporting one fact of $kind for the payment. */
function afinaCancelCaptureStatus(FactKind $kind): \Closure
{
    return static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact($kind, $kind->value . ':' . $r->payment->remotePaymentId,
        (string) $r->payment->remotePaymentId, null, $kind === FactKind::CAPTURE ? new Money(5000, 'EUR') : null, '2026-12-06T10:00:02.000Z'));
}

function afinaCancelCaptureSweep(): int
{
    return Container::getInstance()->make(ApprovalCaptures::class)->sweep();
}

function afinaCancelCaptureOp(string $uuid): object
{
    return DB::table('afina_operations')->where('scope', PaymentCancels::SCOPE)->where('target', 'payment:' . $uuid)->first();
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    AfinaCancelCaptureProvider::reset();
    $registry = $this->app->make(ProviderRegistry::class);
    $connections = $this->app->make(ConnectionRepository::class);

    foreach ([AfinaCancelCaptureStatusProvider::class, AfinaCancelCaptureProvider::class] as $class) {
        $registry->registerProvider((new $class())->manifest(), $class);
        $connections->upsert(new ConnectionChange($class::ID, 'payment', 'test', 'acct_' . $class::ID, 'active'));
    }
});

afterEach(fn () => afinaSiteZone(null));

it('holds a queued capture back while a timed out cancel may still take effect, even if the payment looks open and approved', function () {
    $uuid = afinaCancelCapturePayment();
    AfinaCancelCaptureProvider::$statusAnswers = [afinaCancelCaptureStatus(FactKind::APPROVED)];

    afinaCancelCaptureSweep();

    expect(AfinaCancelCaptureProvider::$captures)->toBe(0)
        ->and([AfinaCancelCaptureProvider::$cancels, AfinaCancelCaptureProvider::$lookups])->toBe([1, 1])
        ->and(afinaCancelCaptureOp($uuid)->state)->toBe('unknown')
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->not->toBeNull();
});

it('holds a queued capture back while a cancel runs past its lease', function () {
    $uuid = afinaCancelCapturePayment();
    DB::table('afina_operations')->where('id', afinaCancelCaptureOp($uuid)->id)
        ->update(['state' => 'running', 'lease_until' => Carbon::now()->subSecond(), 'lease_token' => 'gone']);

    afinaCancelCaptureSweep();

    expect(AfinaCancelCaptureProvider::$captures)->toBe(0)
        ->and(AfinaCancelCaptureProvider::$cancels)->toBe(1)
        ->and(afinaCancelCaptureOp($uuid)->state)->toBe('unknown');
});

it('applies a cancel that succeeded before its answer was recorded instead of capturing', function () {
    $uuid = afinaCancelCapturePayment();
    DB::table('afina_operations')->where('id', afinaCancelCaptureOp($uuid)->id)
        ->update(['state' => 'succeeded', 'result' => json_encode(PaymentCancelResult::canceled()->toArray())]);

    afinaCancelCaptureSweep();
    afinaCancelCaptureSweep();

    expect(AfinaCancelCaptureProvider::$captures)->toBe(0)
        ->and(afinaFinancePayment($uuid))->toMatchObject(['status' => PaymentStatus::FAILED, 'failure_outcome' => 'canceled', 'capture_due_at' => null]);
});

it('fails the payment instead of capturing when the lookup proves the cancel arrived', function () {
    $uuid = afinaCancelCapturePayment();
    AfinaCancelCaptureProvider::$statusAnswers = [afinaCancelCaptureStatus(FactKind::CANCELED)];

    afinaCancelCaptureSweep();
    afinaCancelCaptureSweep();

    expect(AfinaCancelCaptureProvider::$captures)->toBe(0)
        ->and(AfinaCancelCaptureProvider::$cancels)->toBe(1)
        ->and(afinaCancelCaptureOp($uuid)->state)->toBe('succeeded')
        ->and(afinaFinancePayment($uuid))->toMatchObject(['status' => PaymentStatus::FAILED, 'failure_outcome' => 'canceled', 'capture_due_at' => null]);
});

it('captures once when the payment is still open and approved well after the cancel was sent', function () {
    $uuid = afinaCancelCapturePayment();
    AfinaCancelCaptureProvider::$statusAnswers = [afinaCancelCaptureStatus(FactKind::APPROVED), afinaCancelCaptureStatus(FactKind::APPROVED)];

    afinaCancelCaptureSweep(); // within the grace: proves nothing yet
    afinaAdvance(PaymentCancels::NOT_EFFECTIVE_AFTER_MINUTES * 60);
    afinaCancelCaptureSweep();
    afinaAdvance(3600);
    afinaCancelCaptureSweep();

    expect(AfinaCancelCaptureProvider::$captures)->toBe(1)
        ->and([AfinaCancelCaptureProvider::$cancels, AfinaCancelCaptureProvider::$lookups])->toBe([1, 2])
        ->and(afinaCancelCaptureOp($uuid))->toMatchObject(['state' => 'failed', 'last_error' => PaymentCancels::NOT_EFFECTIVE])
        ->and(afinaFinancePayment($uuid))->toMatchObject(['status' => PaymentStatus::CAPTURED, 'captured_minor' => 5000]);
});

it('keeps holding the capture while the lookup shows the payment open but not approved', function () {
    $uuid = afinaCancelCapturePayment();
    afinaAdvance(PaymentCancels::NOT_EFFECTIVE_AFTER_MINUTES * 60);

    afinaCancelCaptureSweep();

    expect(AfinaCancelCaptureProvider::$captures)->toBe(0)
        ->and(AfinaCancelCaptureProvider::$lookups)->toBe(1)
        ->and(afinaCancelCaptureOp($uuid)->state)->toBe('unknown');
});

it('does not call a sent cancel unresolved early when the website moves east', function () {
    afinaSiteZone('Europe/Bratislava');
    $uuid = afinaCancelCapturePayment(AfinaCancelCaptureProvider::ID);

    afinaSiteZone('Asia/Tokyo');
    $payment = afinaFinancePayment($uuid);
    $cancels = Container::getInstance()->make(PaymentCancels::class);
    $early = $cancels->settleSent($payment);
    afinaAdvance(PaymentCancels::NOT_EFFECTIVE_AFTER_MINUTES * 60);

    expect([$early, $cancels->settleSent($payment)])->toBe([true, false]);
});

it('flags the payment for an operator when the provider cannot report what became of the cancel', function () {
    $uuid = afinaCancelCapturePayment(AfinaCancelCaptureProvider::ID);

    afinaCancelCaptureSweep();

    expect(AfinaCancelCaptureProvider::$captures)->toBe(0)
        ->and(afinaFinancePayment($uuid)->capture_error)->toBeNull();

    afinaAdvance(PaymentCancels::NOT_EFFECTIVE_AFTER_MINUTES * 60);
    afinaCancelCaptureSweep();

    expect(AfinaCancelCaptureProvider::$captures)->toBe(0)
        ->and(afinaFinancePayment($uuid))->toMatchObject(['status' => PaymentStatus::PENDING, 'capture_error' => 'cancel_unresolved', 'capture_due_at' => null]);
});
