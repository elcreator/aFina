<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Console\RecoverCommand;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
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
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Payments\CaptureErrors;
use Elcreator\aFina\Finance\Payments\LateCaptures;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PendingPayment;
use Elcreator\aFina\Finance\Payments\PendingPayments;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/../finance.php';

/** A provider that reports the status of a pending payment (ReportsPaymentStatus) and sends no notifications. */
class AfinaPolledPaymentProvider implements PaymentProviderInterface, ReportsPaymentStatus
{
    public const ID = 'polled';

    /** @var \Closure(PaymentStatusRequest): ProviderFacts|null what the next lookups answer; null: still open */
    public ?\Closure $answer = null;

    /** @var list<PaymentStatusRequest> */
    public array $asked = [];

    public OutcomeStatus $nextOutcome = OutcomeStatus::PENDING;

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: self::ID, name: 'Polled', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['card']);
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
        return new PaymentResult($this->nextOutcome, 'pol_' . substr(hash('sha256', $request->idempotencyKey), 0, 12), 'https://pay.example.test/' . $request->paymentId);
    }

    public function paymentStatus(PaymentStatusRequest $request): ProviderFacts
    {
        $this->asked[] = $request;

        return $this->answer === null ? ProviderFacts::none() : ($this->answer)($request);
    }

    /** A fact about the payment asked, by its remote id. */
    public static function fact(PaymentStatusRequest $request, FactKind $kind, ?string $paymentRef = null): ProviderFact
    {
        $remote = (string) $request->payment->remotePaymentId;

        return new ProviderFact($kind, $kind->value . ':' . $remote, $remote, $paymentRef,
            $kind === FactKind::CAPTURE ? new Money($request->payment->amountMinor, $request->payment->currency) : null, '2026-12-06T10:00:00.000Z');
    }
}

/** The same provider under another id, declaring poll_max_minutes 30. */
final class AfinaCappedPollProvider extends AfinaPolledPaymentProvider
{
    public const ID = 'capped_poll';

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: self::ID, name: 'Capped', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['card'],
            limits: [ProviderManifest::LIMIT_POLL_MAX_MINUTES => 30]);
    }

    public function manifest(): ProviderManifest
    {
        return self::manifestDefinition();
    }
}

function afinaCappedPay(string $order): string
{
    $list = Container::getInstance()->make(ConnectionRepository::class)->list(AfinaCappedPollProvider::ID);

    return afinaPolledPay($order, $list[0]);
}

function afinaPolled(string $id = AfinaPolledPaymentProvider::ID): AfinaPolledPaymentProvider
{
    return Container::getInstance()->make(ProviderRegistry::class)->provider($id);
}

function afinaPolledConnection(): Connection
{
    $list = Container::getInstance()->make(ConnectionRepository::class)->list(AfinaPolledPaymentProvider::ID);

    return $list[0];
}

function afinaPolledPay(string $order = '901', ?Connection $connection = null): string
{
    $connection ??= afinaPolledConnection();
    $context = new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION);

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context, new Money(4000, 'EUR'), 'scommerce', 'order', $order, 'checkout:' . $order, 'final', 'card',
    ))->paymentId;
}

function afinaPolledEvents(string $type): int
{
    return DB::table('afina_events')->where('event_type', $type)->count();
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaPolledPaymentProvider::manifestDefinition(), AfinaPolledPaymentProvider::class);
    $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange(AfinaPolledPaymentProvider::ID, 'payment', 'test', 'acct_polled', 'active'));
    $this->app->instance(PendingPayments::class, new PendingPayments(
        $this->app->make(ConnectionRepository::class), $this->app->make(ProviderRegistry::class), $this->app->make(PaymentJournal::class), 10, 360,
    ));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lists the pending payments of a connection with their remote ids and age, oldest first', function () {
    $first = afinaPolledPay('901');
    Carbon::setTestNow('2026-12-06 10:05:00');
    $second = afinaPolledPay('902');
    afinaFinancePay(); // another connection
    Carbon::setTestNow('2026-12-06 10:20:00');
    $queries = new PaymentQueries();

    $all = $queries->pending(afinaPolledConnection()->id());
    $old = $queries->pending(afinaPolledConnection()->id(), olderThanMinutes: 18);

    expect(array_map(static fn (PendingPayment $p) => $p->id, $all))->toBe([$first, $second])
        ->and($all[0]->remotePaymentId)->toStartWith('pol_')
        ->and($all[0]->stage)->toBe('awaiting_customer')
        ->and($all[0]->amountMinor)->toBe(4000)
        ->and($all[0]->ageSeconds(Carbon::now()))->toBe(1200)
        ->and(array_map(static fn (PendingPayment $p) => $p->id, $old))->toBe([$first])
        ->and($queries->pending(afinaPolledConnection()->id(), stage: 'processing'))->toBe([]);
});

it('looks a pending payment up only once it is old enough, then backs off while nothing changes', function () {
    $payment = afinaPolledPay();
    $pending = $this->app->make(PendingPayments::class);

    expect($pending->poll())->toBe(0)->and(afinaPolled()->asked)->toBe([]);

    Carbon::setTestNow('2026-12-06 10:10:00');
    $pending->poll();
    $pending->poll(); // not due yet

    expect(afinaPolled()->asked)->toHaveCount(1)
        ->and(afinaPolled()->asked[0]->payment->id)->toBe($payment)
        ->and(afinaPolled()->asked[0]->context->connectionId)->toBe(afinaPolledConnection()->id())
        ->and(afinaFinancePayment($payment)->poll_attempts)->toEqual(1)
        ->and((string) afinaFinancePayment($payment)->poll_next_at)->toStartWith('2026-12-06 10:11:00');

    Carbon::setTestNow('2026-12-06 10:11:00');
    $pending->poll();

    expect(afinaPolled()->asked)->toHaveCount(2)
        ->and((string) afinaFinancePayment($payment)->poll_next_at)->toStartWith('2026-12-06 10:13:00');
});

it('asks a young payment whose lookup was scheduled for now, as a resolved capture error does', function () {
    $payment = afinaPolledPay();
    Carbon::setTestNow('2026-12-06 10:02:00');
    DB::table('afina_payments')->where('uuid', $payment)->update(['poll_next_at' => Carbon::now()]);

    $this->app->make(PendingPayments::class)->poll();

    expect(afinaPolled()->asked)->toHaveCount(1)
        ->and(afinaPolled()->asked[0]->payment->id)->toBe($payment);
});

it('caps the pause between lookups and asks payments never looked up first', function () {
    $old = afinaPolledPay('901');
    DB::table('afina_payments')->where('uuid', $old)->update(['poll_attempts' => 30, 'poll_next_at' => '2026-12-06 10:10:00']);
    Carbon::setTestNow('2026-12-06 10:15:00');
    $fresh = afinaPolledPay('902');
    DB::table('afina_payments')->where('uuid', $fresh)->update(['created_at' => '2026-12-06 10:00:00', 'created_ts' => 1796551200]);

    $this->app->make(PendingPayments::class)->poll(1);

    expect(afinaPolled()->asked[0]->payment->id)->toBe($fresh);

    $this->app->make(PendingPayments::class)->poll(1);

    expect(afinaPolled()->asked[1]->payment->id)->toBe($old)
        ->and((string) afinaFinancePayment($old)->poll_next_at)->toStartWith('2026-12-06 16:15:00');
});

it('caps the pause at the provider limit when it is below the global one, and not above it', function () {
    $registry = $this->app->make(ProviderRegistry::class);
    $registry->registerProvider(AfinaCappedPollProvider::manifestDefinition(), AfinaCappedPollProvider::class);
    $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange(AfinaCappedPollProvider::ID, 'payment', 'test', 'acct_capped', 'active'));
    Carbon::setTestNow('2026-12-06 10:15:00');
    $capped = afinaCappedPay('911');
    $plain = afinaPolledPay('912');
    DB::table('afina_payments')->whereIn('uuid', [$capped, $plain])->update(['poll_attempts' => 30, 'poll_next_at' => '2026-12-06 10:10:00']);

    $this->app->make(PendingPayments::class)->poll();

    expect((string) afinaFinancePayment($capped)->poll_next_at)->toStartWith('2026-12-06 10:45:00')
        ->and((string) afinaFinancePayment($plain)->poll_next_at)->toStartWith('2026-12-06 16:15:00');

    // A limit above the global pause does not stretch it.
    $this->app->instance(PendingPayments::class, new PendingPayments(
        $this->app->make(ConnectionRepository::class), $registry, $this->app->make(PaymentJournal::class), 10, 20,
    ));
    DB::table('afina_payments')->where('uuid', $capped)->update(['poll_next_at' => '2026-12-06 10:10:00']);
    $this->app->make(PendingPayments::class)->poll();

    expect((string) afinaFinancePayment($capped)->poll_next_at)->toStartWith('2026-12-06 10:35:00');
});

it('derives when it was last asked from the same provider limit', function () {
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaCappedPollProvider::manifestDefinition(), AfinaCappedPollProvider::class);
    $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange(AfinaCappedPollProvider::ID, 'payment', 'test', 'acct_capped', 'active'));
    Carbon::setTestNow('2026-12-06 10:15:00');
    $capped = afinaCappedPay('913');
    // Asked at 10:14 with the 30-minute pause: due 10:44. Without the limit the schedule would imply 04:44 (360 minutes).
    DB::table('afina_payments')->where('uuid', $capped)->update(['poll_attempts' => 30, 'poll_next_at' => '2026-12-06 10:44:00']);

    expect($this->app->make(PendingPayments::class)->refresh($capped, 120))->toBeFalse()
        ->and(afinaPolled(AfinaCappedPollProvider::ID)->asked)->toBe([]);
});

it('asks at once when a lower poll_max_minutes made the inferred last lookup lie in the future, and not again within the window', function () {
    $this->app->make(ProviderRegistry::class)->registerProvider(AfinaCappedPollProvider::manifestDefinition(), AfinaCappedPollProvider::class);
    $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange(AfinaCappedPollProvider::ID, 'payment', 'test', 'acct_capped', 'active'));
    Carbon::setTestNow('2026-12-06 10:15:00');
    $capped = afinaCappedPay('914');
    // Scheduled six hours out under the old 360-minute pause; the 30-minute cap came later.
    DB::table('afina_payments')->where('uuid', $capped)->update(['poll_attempts' => 30, 'poll_next_at' => '2026-12-06 16:15:00']);
    $pending = $this->app->make(PendingPayments::class);

    $pending->refresh($capped, 60);
    $pending->refresh($capped, 60);

    expect(afinaPolled(AfinaCappedPollProvider::ID)->asked)->toHaveCount(1)
        ->and((string) afinaFinancePayment($capped)->poll_next_at)->toStartWith('2026-12-06 10:45:00');
});

it('asks once more than needed when the cap was raised, then not again within the window', function () {
    Carbon::setTestNow('2026-12-06 10:15:00');
    $payment = afinaPolledPay('915');
    // Asked at 10:14 under a 30-minute pause that no longer applies (360 minutes now).
    DB::table('afina_payments')->where('uuid', $payment)->update(['poll_attempts' => 30, 'poll_next_at' => '2026-12-06 10:44:00']);
    $pending = $this->app->make(PendingPayments::class);

    $pending->refresh($payment, 120);
    $pending->refresh($payment, 120);

    expect(afinaPolled()->asked)->toHaveCount(1);
});

it('rejects a poll_max_minutes limit that is not a whole number of minutes from 1', function (mixed $value) {
    new ProviderManifest(id: 'bad_poll', name: 'Bad', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['card'],
        limits: [ProviderManifest::LIMIT_POLL_MAX_MINUTES => $value]);
})->with([0, -5, 'x', true])->throws(\Elcreator\aFina\Finance\ProviderException::class);

it('falls back to the global pause for a provider no longer registered', function () {
    Carbon::setTestNow('2026-12-06 10:15:00');
    $id = afinaPolledPay('914');
    DB::table('afina_payments')->where('uuid', $id)->update(['provider' => 'gone', 'poll_attempts' => 30, 'poll_next_at' => '2026-12-06 04:00:00']);

    expect($this->app->make(PendingPayments::class)->refresh($id, 60))->toBeFalse();
});

it('records money a lookup proves once, even when the notification of it arrives too', function () {
    $payment = afinaPolledPay();
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::CAPTURE));
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($this->app->make(PendingPayments::class)->poll())->toBe(1);

    $row = afinaFinancePayment($payment);
    $notification = new ProviderFact(FactKind::CAPTURE, 'capture:' . $row->remote_payment_id, $row->remote_payment_id, $payment, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z');
    $again = DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(), $notification, 'finance-receipt:1'));

    expect($again)->toBe(PaymentJournal::DUPLICATE)
        ->and($row->status)->toBe('captured')
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(afinaPolledEvents('PaymentCaptured'))->toBe(1)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentCaptured')->value('causation_id'))->toBe('payment-status:' . $payment);

    afinaPolled()->asked = [];
    Carbon::setTestNow('2026-12-06 12:00:00');
    $this->app->make(PendingPayments::class)->poll();

    expect(afinaPolled()->asked)->toBe([]); // captured: no longer pending
});

it('moves a payment the customer finished to processing and starts the backoff over', function () {
    $payment = afinaPolledPay();
    DB::table('afina_payments')->where('uuid', $payment)->update(['poll_attempts' => 5]);
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::PENDING));
    Carbon::setTestNow('2026-12-06 10:10:00');

    $this->app->make(PendingPayments::class)->poll();

    expect(afinaFinancePayment($payment)->pending_stage)->toBe('processing')
        ->and(afinaFinancePayment($payment)->poll_attempts)->toEqual(0)
        ->and((string) afinaFinancePayment($payment)->poll_next_at)->toStartWith('2026-12-06 10:11:00');
});

it('ignores facts a lookup reports for another payment, refund facts, and keeps a failing lookup for later', function () {
    $payment = afinaPolledPay('901');
    $other = afinaPolledPay('902');
    $otherRemote = afinaFinancePayment($other)->remote_payment_id;
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(
        new ProviderFact(FactKind::EXPIRED, 'expired:' . $otherRemote, $otherRemote, null, null, '2026-12-06T10:00:00.000Z'),
        new ProviderFact(FactKind::CANCELED, 'canceled:x', 'x', $other, null, '2026-12-06T10:00:00.000Z'),
        new ProviderFact(FactKind::REFUND, 'refund:1', (string) $r->payment->remotePaymentId, null, new Money(100, 'EUR'), '2026-12-06T10:00:00.000Z'),
    );
    Carbon::setTestNow('2026-12-06 10:10:00');

    $this->app->make(PendingPayments::class)->refresh($payment);

    expect(afinaFinancePayment($other)->status)->toBe('pending')
        ->and(afinaFinancePayment($payment)->status)->toBe('pending')
        ->and(DB::table('afina_refunds')->count())->toBe(0);

    afinaPolled()->answer = static fn () => throw new RuntimeException('timeout');

    expect($this->app->make(PendingPayments::class)->refresh($payment))->toBeFalse()
        ->and(afinaFinancePayment($payment)->poll_attempts)->toEqual(2);
});

it('does not ask through a connection that is no longer active', function () {
    afinaPolledPay();
    $repo = $this->app->make(ConnectionRepository::class);
    $connection = afinaPolledConnection();
    DB::table('afina_connections')->where('id', $connection->id())->update(['status' => 'disabled']);
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($this->app->make(PendingPayments::class)->poll())->toBe(0)
        ->and(afinaPolled()->asked)->toBe([])
        ->and($repo->get($connection->id())->status())->toBe('disabled');
});

it('replaces a checkout the provider reports expired when the order is paid again, and never one the customer finished', function () {
    $first = afinaPolledPay();

    Carbon::setTestNow('2026-12-06 10:05:00');
    expect(afinaPolledPay())->toBe($first)->and(afinaPolled()->asked)->toBe([]); // too young to ask

    Carbon::setTestNow('2026-12-06 10:20:00');
    expect(afinaPolledPay())->toBe($first)->and(afinaPolled()->asked)->toHaveCount(1); // still open
    expect(afinaPolledPay())->toBe($first)->and(afinaPolled()->asked)->toHaveCount(1); // asked within the minute

    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::EXPIRED));
    Carbon::setTestNow('2026-12-06 10:22:00');
    $second = afinaPolledPay();

    expect($second)->not->toBe($first)
        ->and(afinaFinancePayment($first)->status)->toBe('failed')
        ->and(afinaFinancePayment($first)->failure_outcome)->toBe('expired')
        ->and(afinaFinancePayment($second)->status)->toBe('pending')
        ->and(afinaFinancePayment($second)->create_operation_key)->toEndWith(':attempt-2')
        ->and(afinaPolledEvents('PaymentFailed'))->toBe(1);

    // The customer finished the second checkout: it is never asked about or replaced at checkout.
    DB::table('afina_payments')->where('uuid', $second)->update(['pending_stage' => 'processing']);
    afinaPolled()->asked = [];
    Carbon::setTestNow('2026-12-06 11:00:00');

    expect(afinaPolledPay())->toBe($second)->and(afinaPolled()->asked)->toBe([]);
});

it('records a late capture of a replaced attempt and reports it for review', function () {
    $seen = new ArrayObject();
    $this->app->instance('events', new Dispatcher($this->app));
    $this->app->make('events')->listen(SoftEvents::PAYMENT_CAPTURED_AFTER_FAILURE, static function (array $payload) use ($seen): void {
        $seen[] = $payload;
    });
    $first = afinaPolledPay();
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::EXPIRED));
    Carbon::setTestNow('2026-12-06 10:20:00');
    $second = afinaPolledPay();
    $remote = afinaFinancePayment($first)->remote_payment_id;

    $late = new ProviderFact(FactKind::CAPTURE, 'capture:' . $remote, $remote, $first, new Money(4000, 'EUR'), '2026-12-06T10:21:00.000Z');
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(), $late, 'finance-receipt:9'));

    expect(afinaFinancePayment($first)->status)->toBe('captured')
        ->and(afinaFinancePayment($second)->status)->toBe('pending')
        ->and(afinaPolledEvents('PaymentCaptured'))->toBe(1)
        ->and($seen->getArrayCopy())->toHaveCount(1)
        ->and($seen[0])->toMatchArray(['payment_id' => $first, 'provider' => 'polled', 'order_local_id' => '901', 'failure_outcome' => 'expired', 'replaced' => true]);

    // A capture of a payment that never failed reports nothing.
    $row = afinaFinancePayment($second);
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:' . $row->remote_payment_id, $row->remote_payment_id, $second, new Money(4000, 'EUR'), '2026-12-06T10:22:00.000Z'), 'finance-receipt:10'));

    expect($seen->getArrayCopy())->toHaveCount(1);
});

it('fails an unknown create a verified failure names by reference, so the next attempt opens', function () {
    afinaPolled()->nextOutcome = OutcomeStatus::UNKNOWN;
    $payment = afinaPolledPay();
    afinaPolled()->nextOutcome = OutcomeStatus::PENDING;

    expect(afinaFinancePayment($payment)->status)->toBe('unknown');

    $canceled = new ProviderFact(FactKind::CANCELED, 'canceled:gp_1', 'gp_1', $payment, null, '2026-12-06T10:01:00.000Z');
    $applied = DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(), $canceled, 'finance-receipt:1'));

    expect($applied)->toBe(PaymentJournal::APPLIED)
        ->and(afinaFinancePayment($payment)->status)->toBe('failed')
        ->and(afinaFinancePayment($payment)->remote_payment_id)->toBe('gp_1')
        ->and(afinaPolledEvents('PaymentFailed'))->toBe(1)
        ->and(afinaPolledPay())->not->toBe($payment);
});

it('keeps a payment a provider failed before its create answer arrived failed', function () {
    // The create answer is slow: the failure notification lands while the create is still unknown.
    afinaPolled()->nextOutcome = OutcomeStatus::UNKNOWN;
    $payment = afinaPolledPay();
    $canceled = new ProviderFact(FactKind::CANCELED, 'canceled:late', 'pol_late', $payment, null, '2026-12-06T10:01:00.000Z');
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(), $canceled, 'finance-receipt:1'));

    // Now the create's own answer is recorded as pending.
    $record = new ReflectionMethod(PaymentInitiator::class, 'record');
    $status = $record->invoke($this->app->make(PaymentInitiator::class), (int) afinaFinancePayment($payment)->id, 'op-1', 'pending',
        new PaymentResult(OutcomeStatus::PENDING, 'pol_late'), null);

    expect($status)->toBe('failed')
        ->and(afinaFinancePayment($payment)->status)->toBe('failed')
        ->and(afinaFinancePayment($payment)->pending_stage)->toBeNull();
});

it('looks pending payments up from afina:finance:recover', function () {
    $payment = afinaPolledPay();
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::CANCELED));
    Carbon::setTestNow('2026-12-06 10:10:00');
    $command = new RecoverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput([], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    expect($command->handle($this->app->make(PaymentRefunder::class), null, $this->app->make(PendingPayments::class)))->toBe(0)
        ->and(afinaFinancePayment($payment)->status)->toBe('failed')
        ->and(trim($output->fetch()))->toBe('[afina:finance:recover] resolved 0. Pending payments changed: 1.');
});

it('skips a fact the journal cannot apply safely and asks again after the pause', function () {
    $payment = afinaPolledPay();
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE, 'capture:x',
        (string) $r->payment->remotePaymentId, null, new Money(4000, 'USD'), '2026-12-06T10:00:00.000Z'));
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($this->app->make(PendingPayments::class)->poll())->toBe(0)
        ->and(afinaFinancePayment($payment)->status)->toBe('pending')
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(afinaFinancePayment($payment)->poll_attempts)->toEqual(1);
});

it('stops for an operator when a lookup reports a capture id journaled for another payment', function () {
    $other = afinaPolledPay('900');
    $payment = afinaPolledPay();
    $otherRemote = (string) afinaFinancePayment($other)->remote_payment_id;
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:shared', $otherRemote, $other, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'), 'finance-receipt:1'));
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE, 'capture:shared',
        (string) $r->payment->remotePaymentId, null, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'));
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($this->app->make(PendingPayments::class)->refresh($payment))->toBeFalse()
        ->and(afinaFinancePayment($payment)->status)->toBe('pending')
        ->and(afinaFinancePayment($payment)->capture_error)->toBe('capture_fact_conflict')
        ->and(DB::table('afina_transactions')->count())->toBe(1);
});

it('leaves a payment that changed during the lookup to its new state instead of stopping it for an operator', function () {
    $other = afinaPolledPay('900');
    $payment = afinaPolledPay();
    $otherRemote = (string) afinaFinancePayment($other)->remote_payment_id;
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:shared', $otherRemote, $other, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'), 'finance-receipt:1'));
    afinaPolled()->answer = static function (PaymentStatusRequest $r) use ($payment) {
        // A capture worker schedules a capture while the provider is being asked.
        DB::table('afina_payments')->where('uuid', $payment)->update(['capture_due_at' => '2026-12-06 11:00:00']);

        return new ProviderFacts(new ProviderFact(FactKind::CAPTURE, 'capture:shared',
            (string) $r->payment->remotePaymentId, null, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'));
    };
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($this->app->make(PendingPayments::class)->refresh($payment))->toBeFalse()
        ->and(afinaFinancePayment($payment)->capture_error)->toBeNull()
        ->and(afinaFinancePayment($payment)->capture_error_at)->toBeNull()
        ->and((string) afinaFinancePayment($payment)->capture_due_at)->toBe('2026-12-06 11:00:00');
});

it('stops for an operator when a lookup reports a journaled capture id in another currency', function () {
    $payment = afinaPolledPay();
    $remote = (string) afinaFinancePayment($payment)->remote_payment_id;
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:same', $remote, $payment, new Money(1000, 'EUR'), '2026-12-06T10:00:00.000Z'), 'finance-receipt:1'));
    // Kept pending so the lookup still asks; only the replayed capture id matters here.
    DB::table('afina_payments')->where('uuid', $payment)->update(['status' => 'pending']);
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE, 'capture:same',
        (string) $r->payment->remotePaymentId, null, new Money(1000, 'USD'), '2026-12-06T10:00:00.000Z'));
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($this->app->make(PendingPayments::class)->refresh($payment))->toBeFalse()
        ->and(afinaFinancePayment($payment)->capture_error)->toBe('capture_mismatch')
        ->and(DB::table('afina_transactions')->count())->toBe(1);
});

it('keeps a late capture whose id is journaled for another payment out of the journal and the late capture review', function () {
    $other = afinaPolledPay('900');
    $payment = afinaPolledPay();
    $otherRemote = (string) afinaFinancePayment($other)->remote_payment_id;
    $remote = (string) afinaFinancePayment($payment)->remote_payment_id;
    $journal = $this->app->make(PaymentJournal::class);
    DB::transaction(fn () => $journal->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:shared', $otherRemote, $other, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'), 'finance-receipt:1'));
    DB::transaction(fn () => $journal->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CANCELED, 'canceled:' . $remote, $remote, $payment, null, '2026-12-06T10:01:00.000Z'), 'finance-receipt:2'));

    expect(fn () => DB::transaction(fn () => $journal->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:shared', $remote, $payment, new Money(4000, 'EUR'), '2026-12-06T10:02:00.000Z'), 'finance-receipt:3')))
        ->toThrow(QuarantineException::class, 'capture_fact_conflict');

    expect(afinaFinancePayment($payment)->status)->toBe('failed')
        ->and(afinaFinancePayment($payment)->late_captured_at)->toBeNull()
        ->and(DB::table('afina_transactions')->count())->toBe(1);
});

it('schedules no lookup for a provider that cannot report a status', function () {
    $payment = afinaFinancePay();
    Carbon::setTestNow('2026-12-06 10:30:00');

    expect(afinaFinancePay())->toBe($payment)
        ->and($this->app->make(PendingPayments::class)->refresh($payment))->toBeFalse()
        ->and(afinaFinancePayment($payment)->poll_attempts)->toEqual(0)
        ->and(afinaFinancePayment($payment)->poll_next_at)->toBeNull();
});

it('keeps polling healthy providers when another cannot be resolved', function () {
    // Its class reports another manifest id, so resolving it throws.
    $this->app->make(ProviderRegistry::class)->registerProvider(
        new ProviderManifest(id: 'broken', name: 'Broken', sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['card']),
        AfinaPolledPaymentProvider::class,
    );
    $payment = afinaPolledPay();
    Carbon::setTestNow('2026-12-06 10:10:00');

    $this->app->make(PendingPayments::class)->poll();

    expect(afinaPolled()->asked)->toHaveCount(1)
        ->and(afinaPolled()->asked[0]->payment->id)->toBe($payment);
});

it('opens the next attempt when a notification failed the payment while the checkout retry asked about it', function () {
    $first = afinaPolledPay();
    // The lookup still sees it open, but a notification fails the payment meanwhile.
    afinaPolled()->answer = static function (PaymentStatusRequest $r): ProviderFacts {
        DB::table('afina_payments')->where('uuid', $r->payment->id)->update([
            'status' => 'failed', 'failure_code' => 'canceled', 'failure_outcome' => 'canceled', 'failure_fact_id' => 'evt_concurrent',
            'failed_at' => '2026-12-06 10:19:00.000',
        ]);

        return ProviderFacts::none();
    };
    Carbon::setTestNow('2026-12-06 10:20:00');

    $second = afinaPolledPay();

    expect(afinaPolled()->asked)->toHaveCount(1)
        ->and($second)->not->toBe($first)
        ->and(afinaFinancePayment($second)->create_operation_key)->toEndWith(':attempt-2');
});

it('opens a fresh attempt when a concurrent retry replaced the payment and its attempt failed during the lookup', function () {
    $first = afinaPolledPay();
    // Meanwhile another retry fails attempt 1, opens attempt 2, and attempt 2 fails too.
    afinaPolled()->answer = static function (PaymentStatusRequest $r): ProviderFacts {
        $failed = ['status' => 'failed', 'failure_code' => 'canceled', 'failure_outcome' => 'canceled', 'failed_at' => '2026-12-06 10:19:00.000'];
        DB::table('afina_payments')->where('uuid', $r->payment->id)->update($failed + ['failure_fact_id' => 'evt_concurrent_1']);
        $row = (array) DB::table('afina_payments')->where('uuid', $r->payment->id)->first();
        unset($row['id']);
        DB::table('afina_payments')->insert(array_merge($row, $failed, [
            'uuid' => (string) Str::uuid(), 'create_operation_key' => $row['create_operation_key'] . ':attempt-2',
            'remote_payment_id' => null, 'failure_fact_id' => 'evt_concurrent_2',
        ]));

        return ProviderFacts::none();
    };
    Carbon::setTestNow('2026-12-06 10:20:00');

    $third = afinaPolledPay();

    expect($third)->not->toBe($first)
        ->and(afinaFinancePayment($third)->create_operation_key)->toEndWith(':attempt-3')
        ->and(afinaFinancePayment($third)->status)->not->toBe('failed');
});

it('reports each partial capture that arrives after a failure', function () {
    $seen = new ArrayObject();
    $this->app->instance('events', new Dispatcher($this->app));
    $this->app->make('events')->listen(SoftEvents::PAYMENT_CAPTURED_AFTER_FAILURE, static function (array $payload) use ($seen): void {
        $seen[] = $payload;
    });
    $payment = afinaPolledPay();
    $remote = afinaFinancePayment($payment)->remote_payment_id;
    $journal = $this->app->make(PaymentJournal::class);
    DB::transaction(fn () => $journal->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CANCELED, 'canceled:' . $remote, $remote, $payment, null, '2026-12-06T10:01:00.000Z'), 'finance-receipt:1'));

    foreach (['a', 'b'] as $i => $part) {
        DB::transaction(fn () => $journal->apply(afinaPolledConnection(),
            new ProviderFact(FactKind::CAPTURE, 'capture-' . $part . ':' . $remote, $remote, $payment, new Money(1500, 'EUR'), '2026-12-06T10:0' . ($i + 2) . ':00.000Z'), 'finance-receipt:' . ($i + 2)));
    }

    expect(afinaFinancePayment($payment)->status)->toBe('partially_captured')
        ->and($seen->getArrayCopy())->toHaveCount(2)
        ->and(array_column($seen->getArrayCopy(), 'failure_outcome'))->toBe(['canceled', 'canceled']);
});

it('keeps asking about a partially captured payment until the rest is captured', function () {
    $payment = afinaPolledPay();
    $part = static fn (string $id, int $minor) => static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE,
        $id . ':' . $r->payment->remotePaymentId, $r->payment->remotePaymentId, null, new Money($minor, 'EUR'), '2026-12-06T10:00:00.000Z'));
    $pending = $this->app->make(PendingPayments::class);
    afinaPolled()->answer = $part('capture-a', 1500);
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($pending->poll())->toBe(1)->and(afinaFinancePayment($payment)->status)->toBe('partially_captured');

    afinaPolled()->answer = $part('capture-b', 2500); // the rest, captured without a notification
    Carbon::setTestNow('2026-12-06 10:11:00');

    expect($pending->poll())->toBe(1)
        ->and(afinaFinancePayment($payment)->status)->toBe('captured')
        ->and(DB::table('afina_transactions')->where('payment_id', afinaFinancePayment($payment)->id)->count())->toBe(2);

    Carbon::setTestNow('2026-12-06 12:00:00');
    $pending->poll();

    expect(afinaPolled()->asked)->toHaveCount(2); // captured in full: no longer asked
});

it('asks the provider once when a poll and a checkout retry look the same payment up concurrently', function () {
    $payment = afinaPolledPay();
    $pending = $this->app->make(PendingPayments::class);
    $nested = null;
    // While the provider answers, a second poll and a checkout retry read the payment due as well.
    afinaPolled()->answer = static function (PaymentStatusRequest $r) use ($pending, &$nested): ProviderFacts {
        if ($nested === null) {
            $nested = [];
            $nested = [$pending->poll(), $pending->refresh($r->payment->id, 60)];
        }

        return ProviderFacts::none();
    };
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($pending->poll())->toBe(0)
        ->and($nested)->toBe([0, false])
        ->and(afinaPolled()->asked)->toHaveCount(1)
        ->and(afinaFinancePayment($payment)->poll_attempts)->toEqual(1)
        ->and((string) afinaFinancePayment($payment)->poll_next_at)->toStartWith('2026-12-06 10:11:00');
});

it('lets only one of the callers that read the same due payment ask the provider', function () {
    $payment = afinaPolledPay();
    $pending = $this->app->make(PendingPayments::class);
    Carbon::setTestNow('2026-12-06 10:10:00');
    $stale = DB::table('afina_payments')->where('uuid', $payment)->first();
    $pending->poll();
    $ask = new ReflectionMethod(PendingPayments::class, 'ask');

    expect($ask->invoke($pending, $stale))->toBeFalse()
        ->and(afinaPolled()->asked)->toHaveCount(1);
});

it('backs off on a partially captured payment the provider reports expired', function () {
    $open = afinaPolledPay('901');
    DB::table('afina_payments')->where('uuid', $open)->update(['status' => 'partially_captured', 'captured_minor' => 1500]);
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::EXPIRED));
    $pending = $this->app->make(PendingPayments::class);
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($pending->poll())->toBe(0);

    Carbon::setTestNow('2026-12-06 10:11:00');

    expect($pending->poll())->toBe(0)
        ->and(array_map(static fn (PaymentStatusRequest $r) => $r->payment->id, afinaPolled()->asked))->toBe([$open, $open])
        ->and(afinaFinancePayment($open)->status)->toBe('partially_captured')
        ->and(afinaFinancePayment($open)->poll_attempts)->toEqual(2)
        ->and((string) afinaFinancePayment($open)->poll_next_at)->toStartWith('2026-12-06 10:13:00');
});

it('keeps asking about a payment partially captured after a failure until the rest is captured', function () {
    $payment = afinaPolledPay();
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::FAILURE));
    $pending = $this->app->make(PendingPayments::class);
    Carbon::setTestNow('2026-12-06 10:10:00');

    expect($pending->poll())->toBe(1)->and(afinaFinancePayment($payment)->status)->toBe('failed');

    $remote = afinaFinancePayment($payment)->remote_payment_id;
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture-a:' . $remote, $remote, null, new Money(1500, 'EUR'), '2026-12-06T10:10:30.000Z'), 'finance-receipt:11'));

    expect(afinaFinancePayment($payment)->status)->toBe('partially_captured')
        ->and(afinaFinancePayment($payment)->failure_outcome)->not->toBeNull();

    // The rest is reported only by a lookup.
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE,
        'capture-b:' . $remote, $remote, null, new Money(2500, 'EUR'), '2026-12-06T10:11:00.000Z'));
    Carbon::setTestNow('2026-12-06 10:20:00');

    expect($pending->poll())->toBe(1)
        ->and(afinaFinancePayment($payment)->status)->toBe('captured')
        ->and(DB::table('afina_transactions')->where('payment_id', afinaFinancePayment($payment)->id)->count())->toBe(2);
});

/** Fails the payment of $order (canceled) and captures $minor of it afterwards, at the current test time. */
function afinaPolledLateCapture(string $payment, int $minor = 4000, string $part = 'a'): void
{
    $remote = afinaFinancePayment($payment)->remote_payment_id;
    $journal = Container::getInstance()->make(PaymentJournal::class);

    if (afinaFinancePayment($payment)->failure_fact_id === null) {
        DB::transaction(fn () => $journal->apply(afinaPolledConnection(),
            new ProviderFact(FactKind::CANCELED, 'canceled:' . $remote, $remote, $payment, null, '2026-12-06T10:01:00.000Z'), 'finance-receipt:c' . $payment));
    }

    DB::transaction(fn () => $journal->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture-' . $part . ':' . $remote, $remote, $payment, new Money($minor, 'EUR'), '2026-12-06T10:02:00.000Z'), 'finance-receipt:' . $part . $payment));
}

it('keeps a late capture open for review, by whether a newer attempt replaced the payment', function () {
    $reviews = new LateCaptures();
    $failed = afinaPolledPay('901');
    Carbon::setTestNow('2026-12-06 10:20:00');
    afinaPolledLateCapture($failed);

    $first = afinaPolledPay('902');
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::EXPIRED));
    Carbon::setTestNow('2026-12-06 10:40:00');
    $second = afinaPolledPay('902');
    afinaPolled()->answer = null;
    afinaPolledLateCapture($first);

    $items = array_map(static fn ($i) => $i->toArray(), $reviews->open(1));

    expect($second)->not->toBe($first)
        ->and($reviews->openCount())->toBe(2)
        ->and($reviews->openCount(Carbon::parse('2026-12-06 10:30:00')))->toBe(1)
        ->and(array_column($items, 'id'))->toBe([afinaLateReview($failed), afinaLateReview($first)])
        ->and(array_column($items, 'code'))->toBe([LateCaptures::AFTER_FAILURE, LateCaptures::AFTER_REPLACE])
        ->and($items[1])->toMatchArray(['subject' => 'order:902', 'title' => 'Money arrived for a replaced payment attempt: 40.00 EUR'])
        ->and($items[1]['details'])->toMatchArray(['failure_outcome' => 'expired', 'captured_minor' => '4000', 'order' => 'scommerce order 902'])
        ->and(array_column(array_map(static fn ($i) => $i->toArray(), $reviews->open(1, ['code' => LateCaptures::AFTER_REPLACE])), 'id'))->toBe([afinaLateReview($first)])
        ->and($reviews->open(1, ['code' => 'other']))->toBe([])
        ->and($reviews->open(2))->toBe([])
        // The second attempt was never failed: its capture is no review.
        ->and(afinaFinancePayment($second)->late_captured_at)->toBeNull();
});

it('resolves and dismisses a late capture once, with the actor and reason, and opens it again on a later capture', function () {
    $reviews = new LateCaptures();
    $payment = afinaPolledPay();
    afinaPolledLateCapture($payment, 1500, 'a');

    Carbon::setTestNow('2026-12-06 10:10:00');
    $reviews->resolve(afinaLateReview($payment), '42', 'Refunded the second payment at the provider.');
    $row = afinaFinancePayment($payment);

    expect($reviews->openCount())->toBe(0)
        ->and($row->late_capture_review)->toBe('resolved')
        ->and($row->late_capture_reviewed_by)->toBe('42')
        ->and($row->late_capture_review_reason)->toBe('Refunded the second payment at the provider.')
        ->and(fn () => $reviews->dismiss(afinaLateReview($payment), '42', 'again'))->toThrow(ReviewException::class)
        ->and(fn () => $reviews->resolve('no-such-payment', '42', 'x'))->toThrow(ReviewException::class);

    Carbon::setTestNow('2026-12-06 10:20:00');
    afinaPolledLateCapture($payment, 1500, 'b');

    expect($reviews->openCount())->toBe(1)->and(afinaFinancePayment($payment)->captured_minor)->toBe(3000);

    Carbon::setTestNow('2026-12-06 10:30:00');
    $reviews->dismiss(afinaLateReview($payment), '7', 'The customer paid the rest on purpose.');

    expect($reviews->openCount())->toBe(0)->and(afinaFinancePayment($payment)->late_capture_review)->toBe('dismissed');
});

/** The late capture review id as listed: the payment uuid and the captured amount the operator saw. */
function afinaLateReview(string $payment): string
{
    return $payment . LateCaptures::SEEN . afinaFinancePayment($payment)->captured_minor;
}

it('rejects a late capture decision made before a later capture, so it closes no newer capture', function () {
    $reviews = new LateCaptures();
    $payment = afinaPolledPay();
    afinaPolledLateCapture($payment, 1500, 'a');
    // The operator loads the review, then another partial capture arrives before they decide.
    $seen = $reviews->open(1)[0]->id;
    afinaPolledLateCapture($payment, 1500, 'b');

    expect($seen)->toBe($payment . '@1500')
        ->and(fn () => $reviews->resolve($seen, '42', 'Refunded the second payment.'))->toThrow(ReviewException::class)
        ->and(fn () => $reviews->dismiss($payment, '42', 'no amount seen'))->toThrow(ReviewException::class)
        ->and($reviews->openCount())->toBe(1)
        ->and(afinaFinancePayment($payment)->late_capture_review)->toBeNull();

    $reviews->resolve($reviews->open(1)[0]->id, '42', 'Refunded both captures.');

    expect($reviews->openCount())->toBe(0);
});

it('opens a reviewed late capture again on a later capture in the same second', function () {
    $reviews = new LateCaptures();
    $payment = afinaPolledPay();
    Carbon::setTestNow('2026-12-06 10:10:00.100');
    afinaPolledLateCapture($payment, 1500, 'a');
    $reviews->resolve(afinaLateReview($payment), '42', 'Refunded the second payment at the provider.');
    Carbon::setTestNow('2026-12-06 10:10:00.900');
    afinaPolledLateCapture($payment, 1500, 'b');

    expect($reviews->openCount())->toBe(1)
        ->and(array_column(array_map(static fn ($i) => $i->toArray(), $reviews->open(1, [])), 'id'))->toBe([afinaLateReview($payment)]);
});

it('shows lookups of pending payments and late captures with their review in afina.payment.list', function () {
    $pending = afinaPolledPay('901');
    $late = afinaPolledPay('902');
    afinaPolledLateCapture($late);
    Carbon::setTestNow('2026-12-06 10:20:00');
    $this->app->make(PendingPayments::class)->poll();

    AfinaTestCore::$loginUserId = 42;
    AfinaTestCore::$permissions = ['afina_view'];
    $operations = new Operations($this->app, new Access(42));
    $byId = static fn (array $list) => array_column($list['payments'], null, 'id');
    $list = $byId($operations->payments([]));

    expect($list[$pending]['poll'])->toBe(['attempts' => 1, 'next_at' => '2026-12-06T10:21:00.000Z'])
        ->and($list[$pending]['late_capture'])->toBeNull()
        ->and($list[$late]['poll'])->toBeNull()
        ->and($list[$late]['late_capture'])->toMatchArray(['at' => '2026-12-06T10:00:00.000Z', 'failure_outcome' => 'canceled', 'replaced' => false, 'open' => true, 'review' => null]);

    (new LateCaptures())->dismiss(afinaLateReview($late), '42', 'Paid on purpose.');

    expect($byId($operations->payments([]))[$late]['late_capture'])->toMatchArray(['open' => false])
        ->and($byId($operations->payments([]))[$late]['late_capture']['review'])->toMatchArray(['decision' => 'dismissed', 'by' => '42', 'reason' => 'Paid on purpose.']);
});

it('registers the late capture review source with Finance', function () {
    $this->app->singleton(ReviewSources::class);
    (new FinanceServiceProvider($this->app))->register();

    expect($this->app->make(ReviewSources::class)->get(LateCaptures::KEY))->toBeInstanceOf(LateCaptures::class);
});

it('backfills late captures stored before the review columns', function () {
    $payment = afinaPolledPay('901');
    $plain = afinaPolledPay('902');
    afinaPolledLateCapture($payment);
    // A create rejection stored before failure_outcome existed, captured afterwards.
    $legacy = afinaPolledPay('903');
    DB::table('afina_payments')->where('uuid', $legacy)->update(['status' => 'partially_captured', 'captured_minor' => 1000, 'failure_code' => 'declined']);
    $row = afinaFinancePayment($plain);
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:' . $row->remote_payment_id, $row->remote_payment_id, $plain, new Money(4000, 'EUR'), '2026-12-06T10:02:00.000Z'), 'finance-receipt:p'));

    Schema::table('afina_payments', static function (Blueprint $table) {
        $table->dropIndex('afina_payments_late_capture');
    });
    Schema::table('afina_payments', static function (Blueprint $table) {
        $table->dropColumn(['late_captured_at', 'late_capture_reviewed_at', 'late_capture_reviewed_by', 'late_capture_review', 'late_capture_review_reason']);
    });
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_24_000001_add_afina_finance_late_capture_review.php';
    $migration->up();
    $migration->up();

    expect(afinaFinancePayment($payment)->late_captured_at)->not->toBeNull()
        ->and(afinaFinancePayment($legacy)->late_captured_at)->not->toBeNull()
        ->and(afinaFinancePayment($plain)->late_captured_at)->toBeNull()
        ->and((new LateCaptures())->openCount())->toBe(2);
});

it('opens a reviewed late capture again on a later capture of a payment failed before failure_outcome existed', function () {
    $reviews = new LateCaptures();
    $payment = afinaPolledPay();
    $remote = afinaFinancePayment($payment)->remote_payment_id;
    DB::table('afina_payments')->where('uuid', $payment)->update(['status' => 'failed', 'failure_code' => 'declined']);
    $capture = fn (string $part) => DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture-' . $part . ':' . $remote, $remote, $payment, new Money(1500, 'EUR'), '2026-12-06T10:02:00.000Z'), 'finance-receipt:' . $part));

    $capture('a');
    $reviews->resolve(afinaLateReview($payment), '42', 'Refunded the second payment at the provider.');
    Carbon::setTestNow('2026-12-06 10:20:00');
    $capture('b');

    expect(afinaFinancePayment($payment)->failure_outcome)->toBeNull()
        ->and(afinaFinancePayment($payment)->captured_minor)->toBe(3000)
        ->and($reviews->openCount())->toBe(1);
});


it('keeps a dismissed capture error closed while lookups repeat its code, reopens it on another code and retries the lookup on resolve', function () {
    $reviews = new CaptureErrors();
    $other = afinaPolledPay('900');
    $payment = afinaPolledPay();
    $otherRemote = (string) afinaFinancePayment($other)->remote_payment_id;
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:shared', $otherRemote, $other, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'), 'finance-receipt:1'));
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE, 'capture:shared',
        (string) $r->payment->remotePaymentId, null, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'));
    Carbon::setTestNow('2026-12-06 10:10:00');
    $this->app->make(PendingPayments::class)->refresh($payment);
    $reviews->dismiss($payment . '@1', '7', 'Looking into it with the provider.');

    $this->app->make(PendingPayments::class)->refresh($payment);

    expect($reviews->openCount())->toBe(0)->and((int) afinaFinancePayment($payment)->capture_error_seq)->toBe(1);

    // Another code is a new error: the review opens again under a new id.
    DB::table('afina_payments')->where('uuid', $payment)->update(['capture_error' => 'capture_mismatch']);
    $this->app->make(PendingPayments::class)->refresh($payment);

    expect(array_map(static fn ($i) => $i->id, $reviews->open(1)))->toBe([$payment . '@2']);

    // The provider now reports the payment's own capture: resolve makes the next poll ask at once.
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE, 'capture:own',
        (string) $r->payment->remotePaymentId, null, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'));
    Carbon::setTestNow('2026-12-06 10:20:00');
    $reviews->resolve($payment . '@2', '7', 'The provider corrected the capture id.');

    expect(Carbon::parse(afinaFinancePayment($payment)->poll_next_at)->equalTo(Carbon::now()))->toBeTrue()
        ->and(afinaFinancePayment($payment)->capture_due_at)->toBeNull()
        ->and($this->app->make(PendingPayments::class)->poll())->toBe(1)
        ->and(afinaFinancePayment($payment)->status)->toBe('captured')
        ->and(afinaFinancePayment($payment)->capture_error)->toBeNull()
        ->and($reviews->openCount())->toBe(0);
});

it('never leaves a stopped payment with a closed review when an operator decides while a lookup stores a new code', function () {
    $reviews = new CaptureErrors();
    $other = afinaPolledPay('900');
    $payment = afinaPolledPay();
    $otherRemote = (string) afinaFinancePayment($other)->remote_payment_id;
    DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaPolledConnection(),
        new ProviderFact(FactKind::CAPTURE, 'capture:shared', $otherRemote, $other, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'), 'finance-receipt:1'));
    afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(new ProviderFact(FactKind::CAPTURE, 'capture:shared',
        (string) $r->payment->remotePaymentId, null, new Money(4000, 'EUR'), '2026-12-06T10:00:00.000Z'));
    Carbon::setTestNow('2026-12-06 10:10:00');
    DB::table('afina_payments')->where('uuid', $payment)->update(['capture_error' => 'capture_mismatch', 'capture_error_seq' => 1]);
    // The operator decides right after the lookup's first write that bumps the error counter.
    $seen = null;
    DB::listen(static function ($query) use ($reviews, $payment, &$seen): void {
        if ($seen === null && str_contains($query->sql, 'capture_error_seq + 1')) {
            $row = afinaFinancePayment($payment);
            $seen = (string) $row->capture_error;
            $reviews->dismiss($payment . '@' . $row->capture_error_seq, '7', 'Decided on what the tab showed.');
        }
    });

    $this->app->make(PendingPayments::class)->refresh($payment);
    $row = afinaFinancePayment($payment);

    expect($seen)->not->toBeNull()
        ->and($row->capture_error)->toBe('capture_fact_conflict')
        ->and($row->capture_error_reviewed_at === null || $seen === $row->capture_error)->toBeTrue()
        ->and([$seen, (int) $row->capture_error_seq])->toBe(['capture_fact_conflict', 2]);
});

it('asks about a payment, and replaces its checkout, by its moment when the website moved', function (string $from, string $to) {
    afinaSiteZone($from);

    try {
        $payment = afinaPolledPay();
        afinaPolled()->answer = static fn (PaymentStatusRequest $r) => new ProviderFacts(AfinaPolledPaymentProvider::fact($r, FactKind::EXPIRED));
        afinaSiteZone($to);
        afinaAdvance(9 * 60);
        $young = [$this->app->make(PendingPayments::class)->poll(), afinaPolledPay()];
        afinaAdvance(60);
        $due = afinaPolledPay();

        expect($young)->toBe([0, $payment])
            ->and($due)->not->toBe($payment)
            ->and(afinaPolled()->asked)->toHaveCount(1);
    } finally {
        afinaSiteZone(null);
    }
})->with([['America/New_York', 'Pacific/Auckland'], ['Pacific/Auckland', 'America/New_York']]);
