<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\CapturesApproval;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Data\ApprovalCaptureRequest;
use Elcreator\aFina\Finance\Data\ApprovalCaptureResult;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\ApprovalCaptures;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Payments\PendingPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** A provider that reports the status of its payments but captures nothing after an approval. */
class AfinaLookupProvider implements PaymentProviderInterface, ReportsPaymentStatus
{
    public const ID = 'lookup';

    /** @var list<ProviderFact|\Closure(PaymentStatusRequest): ProviderFact> what every lookup answers */
    public static array $answer = [];
    public static int $asked = 0;
    /** @var list<ApprovalCaptureResult> */
    public static array $captureAnswers = [];
    public static int $captures = 0;

    public static function reset(): void
    {
        self::$answer = self::$captureAnswers = [];
        self::$asked = self::$captures = 0;
    }

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: static::ID, name: 'Lookup', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['paypal']);
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'ord_' . substr(hash('sha256', $request->idempotencyKey), 0, 12), 'https://pay.example.test/' . $request->paymentId);
    }

    public function paymentStatus(PaymentStatusRequest $request): ProviderFacts
    {
        self::$asked++;

        return new ProviderFacts(...array_map(static fn ($f) => $f instanceof \Closure ? $f($request) : $f, self::$answer));
    }
}

/** The same provider with CapturesApproval, like PayPal: an approved order is captured by the merchant. */
final class AfinaLookupApprovalProvider extends AfinaLookupProvider implements CapturesApproval
{
    public const ID = 'lookup_approve';

    public function captureApproval(ApprovalCaptureRequest $request): ApprovalCaptureResult
    {
        self::$captures++;

        return array_shift(self::$captureAnswers) ?? ApprovalCaptureResult::captured(new ProviderFact(FactKind::CAPTURE, 'cap:' . $request->remotePaymentId,
            $request->remotePaymentId, $request->paymentId, new Money(6000, 'EUR'), '2026-12-06T10:05:00.000Z'));
    }

    public function findApprovalCapture(ApprovalCaptureRequest $request): ?ApprovalCaptureResult
    {
        return null;
    }
}

function afinaLookupConnection(string $provider): Connection
{
    return Container::getInstance()->make(ConnectionRepository::class)->list($provider)[0];
}

/** A pending payment of 60.00 EUR; returns its uuid. A repeated order retries the same checkout intent. */
function afinaLookupPay(string $provider = AfinaLookupApprovalProvider::ID, string $order = '950', string $owner = 'afina'): string
{
    $connection = afinaLookupConnection($provider);
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION, collectionOwner: $owner);

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context, new Money(6000, 'EUR'), 'scommerce', 'order', $order, 'checkout:' . $order, 'final', 'paypal'))->paymentId;
}

/** A fact about the payment asked, with the providerFactId a notification of it would carry. */
function afinaLookupFact(FactKind $kind, ?int $minor = null, ?string $id = null, ?string $captureRef = null): \Closure
{
    return static fn (PaymentStatusRequest $r) => new ProviderFact($kind, $id ?? $kind->value . ':' . $r->payment->remotePaymentId,
        (string) $r->payment->remotePaymentId, null, $minor === null ? null : new Money($minor, 'EUR'), '2026-12-06T10:05:00.000Z', captureRef: $captureRef);
}

/** Applies an APPROVED fact as a verified notification would. */
function afinaLookupNotifyApproved(string $uuid): string
{
    $payment = afinaFinancePayment($uuid);

    return DB::transaction(fn () => Container::getInstance()->make(PaymentJournal::class)->apply(afinaLookupConnection((string) $payment->provider),
        new ProviderFact(FactKind::APPROVED, 'approved:' . $payment->remote_payment_id, (string) $payment->remote_payment_id, $uuid, null, '2026-12-06T10:05:00.000Z'),
        'finance-receipt:1'));
}

function afinaLookupPoll(): int
{
    return Container::getInstance()->make(PendingPayments::class)->poll();
}

function afinaLookupSweep(): int
{
    return Container::getInstance()->make(ApprovalCaptures::class)->sweep();
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    AfinaLookupProvider::reset();
    $registry = $this->app->make(ProviderRegistry::class);
    $repo = $this->app->make(ConnectionRepository::class);

    foreach ([AfinaLookupProvider::class, AfinaLookupApprovalProvider::class] as $class) {
        $registry->registerProvider((new $class())->manifest(), $class);
        $repo->upsert(new ConnectionChange($class::ID, 'payment', 'test', 'acct_' . $class::ID, 'active'));
    }

    $this->app->instance(PendingPayments::class, new PendingPayments($repo, $registry, $this->app->make(PaymentJournal::class), 10, 360));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('queues one capture for an approval a lookup reports and captures the money once', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(afinaLookupPoll())->toBe(1);

    $queued = afinaFinancePayment($uuid);

    expect([$queued->status, $queued->pending_stage, $queued->capture_due_at, (int) $queued->capture_approvals])
        ->toBe([PaymentStatus::PENDING, PaymentStatus::PROCESSING, '2026-12-06 10:10:00', 1])
        ->and((int) $queued->poll_attempts)->toBe(0)
        ->and(AfinaLookupProvider::$captures)->toBe(0); // only the queue captures, never the lookup

    expect(afinaLookupSweep())->toBe(1)
        ->and(AfinaLookupProvider::$captures)->toBe(1)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED)
        ->and(DB::table('afina_transactions')->where('payment_id', $queued->id)->count())->toBe(1);
});

it('leaves a queued capture and its backoff as they are when every lookup repeats the approval', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    AfinaLookupProvider::$captureAnswers = [ApprovalCaptureResult::notApproved()];
    Carbon::setTestNow('2026-12-06 10:10:00');
    afinaLookupPoll();
    afinaLookupSweep();
    $waiting = afinaFinancePayment($uuid);

    expect(Carbon::parse($waiting->capture_due_at)->isFuture())->toBeTrue()
        ->and((int) $waiting->capture_not_approved)->toBe(1);

    Carbon::setTestNow('2026-12-06 10:10:30');
    afinaLookupPoll(); // not due yet
    Carbon::setTestNow('2026-12-06 10:11:00');

    expect(afinaLookupPoll())->toBe(0);

    $after = afinaFinancePayment($uuid);

    expect([$after->capture_due_at, (int) $after->capture_not_approved, (int) $after->capture_approvals, (int) $after->capture_attempts])
        ->toBe([$waiting->capture_due_at, 1, 1, (int) $waiting->capture_attempts])
        ->and((int) $after->poll_attempts)->toBe(1)
        ->and((string) $after->poll_next_at)->toStartWith('2026-12-06 10:12:00');

    Carbon::setTestNow('2026-12-06 10:12:00');
    afinaLookupPoll();

    expect((string) afinaFinancePayment($uuid)->poll_next_at)->toStartWith('2026-12-06 10:14:00')
        ->and(AfinaLookupProvider::$asked)->toBe(3);
});

it('records the approval stage of a payment the return route queued and leaves its queue entry as it is', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$captureAnswers = [ApprovalCaptureResult::notApproved()];

    expect($this->app->make(ApprovalCaptures::class)->captureReturned(afinaLookupConnection(AfinaLookupApprovalProvider::ID),
        (string) afinaFinancePayment($uuid)->remote_payment_id))->toBe(ApprovalCaptures::NOT_APPROVED);

    $waiting = afinaFinancePayment($uuid);
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($waiting->pending_stage)->toBe(PaymentStatus::AWAITING_CUSTOMER)
        ->and(afinaLookupPoll())->toBe(1);

    $after = afinaFinancePayment($uuid);

    expect($after->pending_stage)->toBe(PaymentStatus::PROCESSING)
        ->and([$after->capture_due_at, (int) $after->capture_not_approved, (int) $after->capture_approvals])
        ->toBe([$waiting->capture_due_at, (int) $waiting->capture_not_approved, (int) $waiting->capture_approvals]);

    Carbon::setTestNow('2026-12-06 10:11:00');

    expect(afinaLookupPoll())->toBe(0)
        ->and((int) afinaFinancePayment($uuid)->poll_attempts)->toBe(1);
});

it('queues no capture from a lookup for a payment aFina does not collect', function () {
    $uuid = afinaLookupPay(owner: 'scommerce');
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(afinaLookupPoll())->toBe(1)
        ->and(afinaFinancePayment($uuid)->pending_stage)->toBe(PaymentStatus::PROCESSING)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull();

    Carbon::setTestNow('2026-12-06 10:11:00');

    expect(afinaLookupPoll())->toBe(0)
        ->and((int) afinaFinancePayment($uuid)->poll_attempts)->toBe(1);
});

it('still gives up a capture the provider never takes when the lookup keeps reporting the approval, and queues it again on the next lookup', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    AfinaLookupProvider::$captureAnswers = array_fill(0, 30, ApprovalCaptureResult::notApproved());
    Carbon::setTestNow('2026-12-06 10:10:00');
    afinaLookupPoll();
    $changed = 0;

    for ($i = 0; $i < 30 && afinaFinancePayment($uuid)->capture_due_at !== null; $i++) {
        afinaLookupSweep();
        afinaAdvance(3600);
        $changed += afinaFinancePayment($uuid)->capture_due_at !== null ? afinaLookupPoll() : 0;
    }

    expect(AfinaLookupProvider::$captures)->toBe(24)
        ->and($changed)->toBe(0)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull();

    afinaAdvance(6 * 3600);

    expect(afinaLookupPoll())->toBe(1)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->not->toBeNull();
});

it('ignores an approval a lookup reports for a provider that cannot capture it', function () {
    $uuid = afinaLookupPay(AfinaLookupProvider::ID);
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(afinaLookupPoll())->toBe(0)
        ->and(AfinaLookupProvider::$asked)->toBe(1);

    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, $payment->pending_stage, $payment->capture_due_at, $payment->capture_error])
        ->toBe([PaymentStatus::PENDING, PaymentStatus::AWAITING_CUSTOMER, null, null]);
});

it('does not queue again a payment taken off the capture queue for an operator', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    Carbon::setTestNow('2026-12-06 10:10:00');
    afinaLookupPoll();
    DB::table('afina_payments')->where('uuid', $uuid)->update(['capture_due_at' => null, 'capture_error' => 'capture_unsupported']);
    Carbon::setTestNow('2026-12-06 10:11:00');

    expect(afinaLookupPoll())->toBe(0)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull()
        ->and(afinaLookupSweep())->toBe(0)
        ->and(AfinaLookupProvider::$captures)->toBe(0);
});

it('queues no capture for an approval a lookup reports of a partially captured or failed payment', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 1500, 'cap-part')];
    Carbon::setTestNow('2026-12-06 10:10:00');
    afinaLookupPoll();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    Carbon::setTestNow('2026-12-06 10:11:00');

    expect(afinaLookupPoll())->toBe(0)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PARTIALLY_CAPTURED)
        ->and(afinaFinancePayment($uuid)->capture_due_at)->toBeNull();

    // A failed payment is not asked any more; the journal keeps it so for an approval read from the remote too.
    $failed = afinaLookupPay(order: '951');
    $payment = afinaFinancePayment($failed);
    $journal = $this->app->make(PaymentJournal::class);
    $connection = afinaLookupConnection(AfinaLookupApprovalProvider::ID);
    $fact = static fn (FactKind $kind) => new ProviderFact($kind, $kind->value . ':' . $payment->remote_payment_id, (string) $payment->remote_payment_id,
        $failed, null, '2026-12-06T10:05:00.000Z');
    DB::transaction(fn () => $journal->apply($connection, $fact(FactKind::CANCELED), 'payment-status:' . $failed, true));

    expect(DB::transaction(fn () => $journal->apply($connection, $fact(FactKind::APPROVED), 'payment-status:' . $failed, true)))->toBe(PaymentJournal::UNCHANGED)
        ->and(afinaFinancePayment($failed)->capture_due_at)->toBeNull();
});

it('queues one capture for an approval reported both by a lookup and a notification, in either order', function (bool $notifiedFirst) {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    Carbon::setTestNow('2026-12-06 10:10:00');

    if ($notifiedFirst) {
        expect(afinaLookupNotifyApproved($uuid))->toBe(PaymentJournal::APPLIED)
            ->and(afinaLookupPoll())->toBe(0);
    } else {
        expect(afinaLookupPoll())->toBe(1)
            ->and(afinaLookupNotifyApproved($uuid))->toBe(PaymentJournal::APPLIED); // a notification is a new approval
    }

    expect(afinaLookupSweep())->toBe(1)
        ->and(afinaLookupSweep())->toBe(0)
        ->and(AfinaLookupProvider::$captures)->toBe(1)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::CAPTURED);
})->with(['notification first' => [true], 'lookup first' => [false]]);

it('keeps the checkout retry on the approved payment while its capture is queued', function () {
    $first = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::APPROVED)];
    AfinaLookupProvider::$captureAnswers = [ApprovalCaptureResult::notApproved()];
    Carbon::setTestNow('2026-12-06 10:20:00');

    expect(afinaLookupPay())->toBe($first)
        ->and(AfinaLookupProvider::$asked)->toBe(1);

    $queued = afinaFinancePayment($first);

    expect([$queued->status, $queued->pending_stage])->toBe([PaymentStatus::PENDING, PaymentStatus::PROCESSING])
        ->and($queued->capture_due_at)->not->toBeNull();

    afinaLookupSweep(); // not approved yet: the capture waits with a backoff
    Carbon::setTestNow('2026-12-06 10:30:00');

    expect(afinaLookupPay())->toBe($first)
        ->and(AfinaLookupProvider::$asked)->toBe(1) // a payment the customer finished is not asked at checkout
        ->and(DB::table('afina_payments')->where('order_local_id', '950')->count())->toBe(1)
        ->and(afinaFinancePayment($first)->capture_due_at)->not->toBeNull();
});

it('records a capture reversal a lookup reports of a partially captured payment once', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 2000, 'cap-part')];
    Carbon::setTestNow('2026-12-06 10:10:00');
    afinaLookupPoll();
    AfinaLookupProvider::$answer = [
        afinaLookupFact(FactKind::CAPTURE, 2000, 'cap-part'),
        afinaLookupFact(FactKind::CAPTURE_REVERSED, 2000, 'rev-1', 'cap-part'),
    ];
    Carbon::setTestNow('2026-12-06 10:11:00');

    expect(afinaLookupPoll())->toBe(1);
    Carbon::setTestNow('2026-12-06 10:13:00');

    expect(afinaLookupPoll())->toBe(0);

    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, (int) $payment->refunded_minor])->toBe([PaymentStatus::PARTIALLY_CAPTURED, 2000])
        ->and(DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', 'refund')->count())->toBe(1)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe(1);
});

it('records a reversal a lookup lists before the final capture it reverses', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 2000, 'cap-1')];
    Carbon::setTestNow('2026-12-06 10:10:00');
    afinaLookupPoll();
    AfinaLookupProvider::$answer = [
        afinaLookupFact(FactKind::CAPTURE_REVERSED, 4000, 'rev-2', 'cap-2'),
        afinaLookupFact(FactKind::CAPTURE, 2000, 'cap-1'),
        afinaLookupFact(FactKind::CAPTURE, 4000, 'cap-2'),
    ];
    Carbon::setTestNow('2026-12-06 10:11:00');

    expect(afinaLookupPoll())->toBe(1);

    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, (int) $payment->captured_minor, (int) $payment->refunded_minor])->toBe([PaymentStatus::CAPTURED, 6000, 4000])
        ->and(DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', 'refund')->count())->toBe(1);
});

it('records a reversal a lookup reports with the first partial capture of a pending payment', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [
        afinaLookupFact(FactKind::CAPTURE_REVERSED, 2000, 'rev-1', 'cap-part'),
        afinaLookupFact(FactKind::CAPTURE, 2000, 'cap-part'),
    ];
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(afinaLookupPoll())->toBe(1);

    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, (int) $payment->captured_minor, (int) $payment->refunded_minor])->toBe([PaymentStatus::PARTIALLY_CAPTURED, 2000, 2000])
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe(1);
});

it('keeps a final capture unapplied when the reversal reported with it cannot be written', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 2000, 'cap-1')];
    Carbon::setTestNow('2026-12-06 10:10:00');
    afinaLookupPoll();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 4000, 'cap-2'), afinaLookupFact(FactKind::CAPTURE_REVERSED, 4000, 'rev-2', 'cap-2')];
    // The worker fails between the capture and its reversal.
    DB::statement("CREATE TRIGGER afina_test_no_refund BEFORE INSERT ON afina_transactions WHEN NEW.type = 'refund' BEGIN SELECT RAISE(ABORT, 'down'); END");
    Carbon::setTestNow('2026-12-06 10:11:00');

    expect(afinaLookupPoll())->toBe(0)
        ->and([afinaFinancePayment($uuid)->status, (int) afinaFinancePayment($uuid)->captured_minor])->toBe([PaymentStatus::PARTIALLY_CAPTURED, 2000]);

    DB::statement('DROP TRIGGER afina_test_no_refund');
    Carbon::setTestNow('2026-12-06 10:20:00');

    expect(afinaLookupPoll())->toBe(1);

    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, (int) $payment->captured_minor, (int) $payment->refunded_minor])->toBe([PaymentStatus::CAPTURED, 6000, 4000])
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe(1);
});

it('keeps a final capture unapplied while the reversal reported with it is quarantined, and warns', function () {
    $logger = new class extends \Psr\Log\AbstractLogger {
        public array $warnings = [];

        public function log($level, \Stringable|string $message, array $context = []): void
        {
            $level === 'warning' && $this->warnings[] = $context['reason'] ?? '';
        }
    };
    $this->app->instance(PendingPayments::class, new PendingPayments($this->app->make(ConnectionRepository::class),
        $this->app->make(ProviderRegistry::class), $this->app->make(PaymentJournal::class), 10, 360, $logger));
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 6000, 'cap-all'), afinaLookupFact(FactKind::CAPTURE_REVERSED, 7000, 'rev-1', 'cap-all')];
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(afinaLookupPoll())->toBe(0)
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING)
        ->and($logger->warnings)->toBe(['over_refund']);

    Carbon::setTestNow('2026-12-06 10:12:00');

    expect(afinaLookupPoll())->toBe(0) // held for as long as the provider repeats it, warning each time
        ->and(afinaFinancePayment($uuid)->status)->toBe(PaymentStatus::PENDING)
        ->and($logger->warnings)->toBe(['over_refund', 'over_refund']);

    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 6000, 'cap-all'), afinaLookupFact(FactKind::CAPTURE_REVERSED, 1000, 'rev-1', 'cap-all')];
    Carbon::setTestNow('2026-12-06 10:20:00');

    expect(afinaLookupPoll())->toBe(1)
        ->and([afinaFinancePayment($uuid)->status, (int) afinaFinancePayment($uuid)->refunded_minor])->toBe([PaymentStatus::CAPTURED, 1000]);
});

it('applies a partial capture when the reversal reported with it is quarantined', function () {
    $uuid = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 2000, 'cap-1'), afinaLookupFact(FactKind::CAPTURE_REVERSED, 3000, 'rev-1', 'cap-1')];
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(afinaLookupPoll())->toBe(1); // still polled, so the reversal is asked about again

    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, (int) $payment->captured_minor, (int) $payment->refunded_minor])->toBe([PaymentStatus::PARTIALLY_CAPTURED, 2000, 0]);
});

it('ignores a capture reversal a lookup cannot tie to a recorded capture', function () {
    $pending = afinaLookupPay();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE_REVERSED, 1000, 'rev-1', 'cap-part')];
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(afinaLookupPoll())->toBe(0); // a pending payment has no capture to reverse

    $partial = afinaLookupPay(order: '951');
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE, 2000, 'cap-part-2')];
    Carbon::setTestNow('2026-12-06 10:20:00');
    afinaLookupPoll();
    AfinaLookupProvider::$answer = [afinaLookupFact(FactKind::CAPTURE_REVERSED, 1000, 'rev-2')]; // names no capture
    Carbon::setTestNow('2026-12-06 10:30:00');

    expect(afinaLookupPoll())->toBe(0)
        ->and((int) afinaFinancePayment($partial)->refunded_minor)->toBe(0)
        ->and(DB::table('afina_transactions')->where('type', 'refund')->count())->toBe(0)
        ->and((int) afinaFinancePayment($pending)->refunded_minor)->toBe(0);
});

it('records a reversal of a capture a notification commits while the lookup waits for the payment lock', function () {
    $uuid = afinaLookupPay();
    $armed = $fired = false;
    AfinaLookupProvider::$answer = [static function (PaymentStatusRequest $r) use (&$armed) {
        $armed = true;

        return afinaLookupFact(FactKind::CAPTURE_REVERSED, 6000, 'rev-1', 'cap-all')($r);
    }];
    // The notification holds the payment lock: the lookup's first read of the payment or its captures returns only
    // once it has committed the final capture. Fired after that read, as a lock wait ends after the commit.
    DB::listen(function ($query) use (&$armed, &$fired, $uuid) {
        if (!$armed || $fired || !preg_match('/from "afina_(payments|transactions)"/', $query->sql)) {
            return;
        }

        $fired = true;
        $payment = afinaFinancePayment($uuid);
        DB::transaction(fn () => Container::getInstance()->make(PaymentJournal::class)->apply(afinaLookupConnection((string) $payment->provider),
            new ProviderFact(FactKind::CAPTURE, 'cap-all', (string) $payment->remote_payment_id, $uuid, new Money(6000, 'EUR'), '2026-12-06T10:04:00.000Z'),
            'finance-receipt:2'));
    });
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect(afinaLookupPoll())->toBe(1)
        ->and($fired)->toBeTrue();

    $payment = afinaFinancePayment($uuid);

    expect([$payment->status, (int) $payment->captured_minor, (int) $payment->refunded_minor])->toBe([PaymentStatus::CAPTURED, 6000, 6000])
        ->and(DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', 'refund')->count())->toBe(1)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe(1);
});
