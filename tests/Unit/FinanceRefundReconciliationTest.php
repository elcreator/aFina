<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Console\RecoverCommand;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Contracts\ReportsRefunds;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\Data\RefundScanRequest;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\RefundReconciliation;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/../finance.php';

/** A provider that lists refunds (ReportsRefunds) and whose refund() always loses its answer. */
final class AfinaScannedProvider implements PaymentProviderInterface, Refundable, ReportsRefunds
{
    public const ID = 'scanned';

    /** @var \Closure(RefundScanRequest): ProviderFacts|null what the next scans answer; null: no refunds */
    public ?\Closure $answer = null;

    /** @var list<RefundScanRequest> */
    public array $asked = [];

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: self::ID, name: 'Scanned', sdkVersion: '1.0', package: 'tests', version: '0.0.0',
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_REFUND],
            limits: [ProviderManifest::LIMIT_PARTIAL_REFUND => true]);
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'scan_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        throw new RuntimeException('timeout');
    }

    public function findRefund(RefundRequest $request): ?RefundResult
    {
        return RefundResult::unknown();
    }

    public function refundsOf(RefundScanRequest $request): ProviderFacts
    {
        $this->asked[] = $request;

        return $this->answer === null ? ProviderFacts::none() : ($this->answer)($request);
    }
}

function afinaScanned(): AfinaScannedProvider
{
    return Container::getInstance()->make(ProviderRegistry::class)->provider(AfinaScannedProvider::ID);
}

function afinaScannedConnection(): Connection
{
    return Container::getInstance()->make(ConnectionRepository::class)->list(AfinaScannedProvider::ID)[0];
}

function afinaScannedApply(ProviderFact $fact): string
{
    return DB::transaction(fn () => Container::getInstance()->make(PaymentJournal::class)->apply(afinaScannedConnection(), $fact, 'finance-receipt:1'));
}

/** A payment of 60.00 EUR, captured 2026-12-06 10:00 UTC. */
function afinaScannedPay(string $order = '901', int $captured = 6000): string
{
    $connection = afinaScannedConnection();
    $uuid = Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION),
        new Money(6000, 'EUR'), 'scommerce', 'order', $order, 'checkout:' . $order, 'final', 'card'))->paymentId;
    afinaScannedApply(new ProviderFact(FactKind::CAPTURE, 'cap_' . $order, afinaFinancePayment($uuid)->remote_payment_id, $uuid,
        new Money($captured, 'EUR'), '2026-12-06T10:00:00.000Z'));

    return $uuid;
}

function afinaScannedRefund(string $payment, int $amount = 1500, string $id = 're_1', FactKind $kind = FactKind::REFUND, ?string $refundRef = null): ProviderFact
{
    return new ProviderFact($kind, $id, afinaFinancePayment($payment)->remote_payment_id, null,
        $kind === FactKind::REFUND_FAILED ? null : new Money($amount, 'EUR'), '2026-12-06T10:00:00.000Z', refundRef: $refundRef);
}

function afinaScannedAnswer(ProviderFact ...$facts): void
{
    afinaScanned()->answer = static fn () => new ProviderFacts(...$facts);
}

/** Journal refunds, refund rows and PaymentRefunded events. */
function afinaScannedCounts(): array
{
    return [DB::table('afina_transactions')->where('type', 'refund')->count(), DB::table('afina_refunds')->count(),
        DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count()];
}

function afinaScan(int $limit = 50): int
{
    return Container::getInstance()->make(RefundReconciliation::class)->scan($limit);
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->make(ProviderRegistry::class)->registerProvider((new AfinaScannedProvider())->manifest(), AfinaScannedProvider::class);
    $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange(AfinaScannedProvider::ID, 'payment', 'test', 'acct_scanned', 'active'));
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = ['afina_refund'];
    $this->log = new AfinaFinanceLog();
    $this->app->instance(RefundReconciliation::class, new RefundReconciliation($this->app->make(ConnectionRepository::class),
        $this->app->make(ProviderRegistry::class), $this->app->make(PaymentJournal::class), logger: $this->log));
    $this->timezone = date_default_timezone_get();
});

afterEach(function () {
    date_default_timezone_set($this->timezone);
    Carbon::setTestNow();
});

it('records a dashboard refund whose notification was lost once, and its late notification is a duplicate', function () {
    $payment = afinaScannedPay();
    afinaScannedAnswer(afinaScannedRefund($payment));
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect(afinaScan())->toBe(1)
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(1500)
        ->and(afinaScannedCounts())->toBe([1, 1, 1])
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->value('causation_id'))->toBe('refund-scan:' . $payment)
        ->and(afinaScanned()->asked[0]->captureRefs)->toBe(['cap_901'])
        ->and(afinaScanned()->asked[0]->payment->id)->toBe($payment);

    Carbon::setTestNow('2026-12-08 10:00:00');

    expect(afinaScan())->toBe(0)
        ->and(afinaScanned()->asked)->toHaveCount(2)
        ->and(afinaScannedApply(afinaScannedRefund($payment)))->toBe(PaymentJournal::DUPLICATE)
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(1500)
        ->and(afinaScannedCounts())->toBe([1, 1, 1]);
});

it('records nothing more for a refund its notification reported first', function () {
    $payment = afinaScannedPay();
    afinaScannedApply(afinaScannedRefund($payment));
    afinaScannedAnswer(afinaScannedRefund($payment));
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect(afinaScan())->toBe(0)
        ->and(afinaScanned()->asked)->toHaveCount(1)
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(1500)
        ->and(afinaScannedCounts())->toBe([1, 1, 1]);
});

it('confirms the refund aFina sent and lost the answer of, not a second one', function () {
    $payment = afinaScannedPay();
    $this->app->make(PaymentRefunder::class)->refund(new RefundInstruction($payment, new Money(1500, 'EUR'), 'refund/901/1', 'manager:7'));
    $refund = DB::table('afina_refunds')->first();
    afinaScannedAnswer(afinaScannedRefund($payment, refundRef: $refund->uuid));
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect($refund->status)->toBe('unknown')
        ->and(afinaScan())->toBe(1)
        ->and(DB::table('afina_refunds')->value('status'))->toBe('confirmed')
        ->and(DB::table('afina_refunds')->value('provider_refund_id'))->toBe('re_1');

    $this->app->make(PaymentRefunder::class)->recover();

    expect(afinaScannedCounts())->toBe([1, 1, 1])
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(1500);
});

it('follows a dashboard refund from pending to its outcome', function (FactKind $outcome, int $refunded, string $status) {
    $payment = afinaScannedPay();
    afinaScannedAnswer(afinaScannedRefund($payment, kind: FactKind::REFUND_PENDING));
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect(afinaScan())->toBe(1)->and(DB::table('afina_refunds')->value('status'))->toBe('pending');

    afinaScannedAnswer(afinaScannedRefund($payment, kind: $outcome));
    Carbon::setTestNow('2026-12-08 10:00:00');

    expect(afinaScan())->toBe(1)
        ->and(DB::table('afina_refunds')->pluck('status')->all())->toBe([$status])
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe($refunded);
})->with([[FactKind::REFUND, 1500, 'confirmed'], [FactKind::REFUND_FAILED, 0, 'failed']]);

it('warns about a refund over the captured amount, records the others and keeps asking', function () {
    $payment = afinaScannedPay('901');
    $other = afinaScannedPay('902');
    afinaScanned()->answer = static fn (RefundScanRequest $r) => $r->payment->id === $payment
        ? new ProviderFacts(afinaScannedRefund($payment, 6001, 're_over'), afinaScannedRefund($payment, 1000, 're_ok'))
        : new ProviderFacts(afinaScannedRefund($other, 6001, 're_other'));
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect(afinaScan())->toBe(1)
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(1000)
        ->and((int) afinaFinancePayment($other)->refunded_minor)->toBe(0)
        ->and(afinaScannedCounts())->toBe([1, 1, 1])
        ->and(array_map(static fn ($r) => [$r[0], $r[2]['payment'], $r[2]['reason']], $this->log->records))
        ->toBe([['warning', $payment, 'over_refund'], ['warning', $other, 'over_refund']])
        ->and((string) afinaFinancePayment($other)->refund_scan_next_at)->toStartWith('2026-12-08 10:00:00');
});

it('skips facts of another payment and of other kinds', function () {
    $payment = afinaScannedPay('901');
    $other = afinaScannedPay('902');
    $remote = afinaFinancePayment($payment)->remote_payment_id;
    $money = new Money(500, 'EUR');
    $time = '2026-12-06T12:00:00.000Z';
    afinaScanned()->answer = static fn (RefundScanRequest $r) => $r->payment->id !== $payment ? ProviderFacts::none() : new ProviderFacts(
        afinaScannedRefund($other),
        new ProviderFact(FactKind::REFUND, 're_ref', $remote, $other, $money, $time),
        new ProviderFact(FactKind::CAPTURE_REVERSED, 'rev_1', $remote, $payment, $money, $time, captureRef: 'cap_901'),
    );
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect(afinaScan())->toBe(0)->and(afinaScannedCounts())->toBe([0, 0, 0])->and($this->log->records)->toBe([]);
});

it('asks first a day after the capture, then after 1, 2 and at most 3 days, and starts over for a new refund', function () {
    $payment = afinaScannedPay();
    $next = static fn () => substr((string) afinaFinancePayment($payment)->refund_scan_next_at, 0, 19);

    Carbon::setTestNow('2026-12-07 09:59:59');
    afinaScan();
    expect(afinaScanned()->asked)->toBe([]);

    foreach (['2026-12-07' => '2026-12-08', '2026-12-08' => '2026-12-10', '2026-12-10' => '2026-12-13', '2026-12-13' => '2026-12-16'] as $day => $then) {
        Carbon::setTestNow($day . ' 10:00:00');
        afinaScan();
        afinaScan(); // not due again
        expect($next())->toBe($then . ' 10:00:00');
    }

    expect(afinaScanned()->asked)->toHaveCount(4);

    afinaScannedAnswer(afinaScannedRefund($payment));
    Carbon::setTestNow('2026-12-16 10:00:00');

    expect(afinaScan())->toBe(1)
        ->and($next())->toBe('2026-12-17 10:00:00')
        ->and((int) afinaFinancePayment($payment)->refund_scan_attempts)->toBe(0);
});

it('asks only until 30 days after the last capture', function () {
    $old = afinaScannedPay('901');
    $partial = afinaScannedPay('902', 3000);
    DB::table('afina_payments')->where('uuid', $old)->update(['refund_scan_attempts' => 9, 'refund_scan_next_at' => '2027-01-05 00:00:00']);
    afinaScannedApply(new ProviderFact(FactKind::CAPTURE, 'cap_902b', afinaFinancePayment($partial)->remote_payment_id, $partial,
        new Money(1000, 'EUR'), '2026-12-06T10:00:02.000Z'));
    Carbon::setTestNow('2027-01-05 10:00:01');
    afinaScan();

    expect(array_map(static fn ($r) => [$r->payment->id, $r->captureRefs], afinaScanned()->asked))->toBe([[$partial, ['cap_902', 'cap_902b']]]);
});

it('measures the time since the capture in UTC on a site in another timezone', function () {
    afinaScannedPay();
    date_default_timezone_set('Pacific/Kiritimati'); // UTC+14
    Carbon::setTestNow(Carbon::parse('2026-12-07 09:59:00', 'UTC'));
    afinaScan();
    expect(afinaScanned()->asked)->toBe([]);

    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    afinaScan();
    expect(afinaScanned()->asked)->toHaveCount(1);
});

it('does not ask about a fully refunded payment, a provider without the contract or an inactive connection', function () {
    $payment = afinaScannedPay('901');
    afinaScannedApply(afinaScannedRefund($payment, 6000));
    $mock = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_cap', 'payment.captured', $mock));
    $inactive = afinaScannedPay('902');
    DB::table('afina_connections')->where('id', afinaScannedConnection()->id())->update(['status' => 'disabled']);
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect(afinaScan())->toBe(0)
        ->and(afinaScanned()->asked)->toBe([])
        ->and(afinaFinancePayment($payment)->refund_scan_next_at)->toBeNull()
        ->and(afinaFinancePayment($mock)->status)->toBe('captured')
        ->and(afinaFinancePayment($mock)->refund_scan_next_at)->toBeNull()
        ->and(afinaFinancePayment($inactive)->refund_scan_next_at)->not->toBeNull();
});

it('never asks when the window is 0 days', function () {
    afinaScannedPay();
    Carbon::setTestNow('2026-12-07 10:00:00');
    (new RefundReconciliation($this->app->make(ConnectionRepository::class), $this->app->make(ProviderRegistry::class),
        $this->app->make(PaymentJournal::class), days: 0, firstAfterHours: 0))->scan();

    expect(afinaScanned()->asked)->toBe([]);
});

it('asks again after the pause when the provider throws, and goes on with the other payments', function () {
    $payment = afinaScannedPay('901');
    $other = afinaScannedPay('902');
    afinaScanned()->answer = static fn (RefundScanRequest $r) => $r->payment->id === $payment
        ? throw new RuntimeException('connection reset by peer') : new ProviderFacts(afinaScannedRefund($other));
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect(afinaScan())->toBe(1)
        ->and($this->log->records)->toHaveCount(1)
        ->and($this->log->records[0][2])->toBe(['payment' => $payment, 'provider' => AfinaScannedProvider::ID, 'exception' => RuntimeException::class])
        ->and((string) afinaFinancePayment($payment)->refund_scan_next_at)->toStartWith('2026-12-08 10:00:00');

    afinaScannedAnswer(afinaScannedRefund($payment, id: 're_2'));
    Carbon::setTestNow('2026-12-08 10:00:00');

    expect(afinaScan())->toBe(1)->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(1500);
});

it('schedules the next scan before it calls the provider, so a second run asks nothing', function () {
    $payment = afinaScannedPay();
    afinaScanned()->answer = static function () use ($payment) {
        expect(afinaScan())->toBe(0);

        return new ProviderFacts(afinaScannedRefund($payment));
    };
    Carbon::setTestNow('2026-12-07 10:00:00');

    expect(afinaScan())->toBe(1)->and(afinaScanned()->asked)->toHaveCount(1);
});

it('asks payments never asked first within the limit', function () {
    $asked = afinaScannedPay('901');
    DB::table('afina_payments')->where('uuid', $asked)->update(['refund_scan_attempts' => 1, 'refund_scan_next_at' => '2026-12-07 01:00:00']);
    $fresh = afinaScannedPay('902');
    Carbon::setTestNow('2026-12-07 10:00:00');
    afinaScan(1);
    afinaScan(1);

    expect(array_map(static fn ($r) => $r->payment->id, afinaScanned()->asked))->toBe([$fresh, $asked]);
});

it('runs from afina:finance:recover and reports what it found', function () {
    $payment = afinaScannedPay();
    afinaScannedAnswer(afinaScannedRefund($payment));
    Carbon::setTestNow('2026-12-07 10:00:00');
    $command = new RecoverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput([], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    expect($command->handle($this->app->make(PaymentRefunder::class), refunds: $this->app->make(RefundReconciliation::class)))->toBe(0)
        ->and(trim($output->fetch()))->toBe('[afina:finance:recover] resolved 0. Refunds found: 1.');
});

it('is built by the Finance provider with the configured window', function () {
    $providers = $this->app->make(ProviderRegistry::class);
    $this->app->forgetInstance(RefundReconciliation::class);
    (new FinanceServiceProvider($this->app))->register();
    $this->app->instance(ProviderRegistry::class, $providers);
    $this->app->instance('config', new Illuminate\Config\Repository(['cms' => ['settings' => ['aFina' => ['finance' => [
        'refund_scan_days' => 2, 'refund_scan_first_hours' => 1, 'refund_scan_max_days' => 1]]]]]));
    $payment = afinaScannedPay();

    foreach (['2026-12-06 11:00:00', '2026-12-07 11:00:00', '2026-12-08 11:00:00'] as $time) {
        Carbon::setTestNow($time);
        afinaScan();
    }

    expect(afinaScanned()->asked)->toHaveCount(2) // the third is past the 2 days
        ->and((string) afinaFinancePayment($payment)->refund_scan_next_at)->toStartWith('2026-12-08 11:00:00');
});
