<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Minimisation\PanScanner;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Console\RecoverCommand;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundOutcome;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A provider that refunds only whole captures: capability `refund` without the `partial_refund` limit. */
final class AfinaRefundsWholeProvider implements PaymentProviderInterface, Refundable
{
    /** @var list<array<string, mixed>> */
    public static array $refunds = [];

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: 'whole', name: 'Whole', sdkVersion: '1.0', package: 'tests', version: '0.0.0',
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_REFUND]);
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
        return new PaymentResult(OutcomeStatus::PENDING, 'whole_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        self::$refunds[] = $request->toArray();

        return RefundResult::confirmed('re_whole_' . count(self::$refunds), '2026-12-06T10:00:00.000Z');
    }

    public function findRefund(RefundRequest $request): ?RefundResult
    {
        return null;
    }
}

/** A provider written against the original findRefund(RefundRequest) whose refund() times out after sending. */
final class AfinaRefundsLegacyProvider implements PaymentProviderInterface, Refundable
{
    public static int $lookups = 0;

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: 'legacy', name: 'Legacy', sdkVersion: '1.0', package: 'tests', version: '0.0.0',
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_REFUND]);
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'legacy_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        throw new RuntimeException('timeout');
    }

    public function findRefund(RefundRequest $request): ?RefundResult
    {
        self::$lookups++;

        return null;
    }
}

/** The findRefund() of aFinaStripe F07: an optional second argument the core never passes. */
final class AfinaRefundsTwoArgProvider implements PaymentProviderInterface, Refundable
{
    /** @var list<array{?DateTimeImmutable, ?int}> */
    public static array $seen = [];

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: 'twoarg', name: 'Two arguments', sdkVersion: '1.0', package: 'tests', version: '0.0.0',
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_REFUND]);
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'twoarg_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        throw new RuntimeException('timeout');
    }

    public function findRefund(RefundRequest $request, ?\DateTimeImmutable $operationCreatedAt = null): ?RefundResult
    {
        self::$seen[] = [$operationCreatedAt, $request->operationCreatedAt?->getTimestamp()];

        return RefundResult::unknown();
    }
}

/** A provider without refunds. */
final class AfinaRefundsNoneProvider implements PaymentProviderInterface
{
    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: 'norefund', name: 'No refunds', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'none_' . substr(hash('sha256', $request->idempotencyKey), 0, 12));
    }
}

/** A captured mock payment of order 813: opened through the initiator, captured by a verified webhook. */
function afinaRefundsCaptured(string $environment = 'test', int $amount = 12500): string
{
    $uuid = afinaFinancePay($environment, $amount);
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_' . $uuid, 'payment.captured', $uuid, livemode: $environment === 'live'), $environment);

    return $uuid;
}

/** A captured payment of 60.00 EUR through a test provider class registered under $id. */
function afinaRefundsPaymentOf(string $class, string $id): string
{
    $app = Container::getInstance();
    $app->make(ProviderRegistry::class)->registerProvider((new $class())->manifest(), $class);
    $repo = $app->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange($id, 'payment', 'test', 'acct_' . $id, 'active'));
    $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'demo_fixture']);
    $context = new \Elcreator\aFina\Finance\Data\ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION);
    $uuid = $app->make(\Elcreator\aFina\Finance\Payments\PaymentInitiator::class)->initiate(new \Elcreator\aFina\Finance\Payments\PaymentInitiation(
        $context, new Money(6000, 'EUR'), 'scommerce', 'order', '900', 'checkout:' . $id, 'final', 'card'))->paymentId;
    DB::transaction(fn () => $app->make(PaymentJournal::class)->apply($connection, new ProviderFact(FactKind::CAPTURE, 'ch_' . $id,
        afinaFinancePayment($uuid)->remote_payment_id, $uuid, new Money(6000, 'EUR'), '2026-12-06T09:59:00.000Z'), 'test'));

    return $uuid;
}

function afinaRefund(string $payment, int $amount, string $key = 'refund/813/1/nonce-a', array $options = []): RefundOutcome
{
    return Container::getInstance()->make(PaymentRefunder::class)->refund(new RefundInstruction(
        $payment,
        new Money($amount, $options['currency'] ?? 'EUR'),
        $key,
        'manager:7',
        $options['reason'] ?? 'damaged in transit',
        $options['capture'] ?? null,
        $options['environment'] ?? null,
    ));
}

function afinaRefundRefusal(callable $call): ?string
{
    try {
        $call();
    } catch (RefundRefusedException $e) {
        return $e->reason;
    }

    return null;
}

/** A refund notification of the mock provider for the payment. */
function afinaRefundBody(string $eventId, string $type, string $payment, array $data): string
{
    return afinaFinanceBody($eventId, $type, $payment, $data);
}

function afinaRefundEvents(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentRefunded')->orderBy('stream_seq')->pluck('event_id')
        ->map(static fn ($id) => (new EventStore())->find($id)->event)->all();
}

function afinaRefundJournal(string $payment): array
{
    return DB::table('afina_transactions')->where('payment_id', afinaFinancePayment($payment)->id)->where('type', 'refund')->orderBy('id')->get()->all();
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->singleton(PaymentRefunder::class);
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = ['afina_refund'];
    $this->mock = afinaFinanceMock();
});

afterEach(fn () => afinaSiteZone(null));

it('refunds a whole capture once: one refund row in the journal, refunded_minor and one PaymentRefunded', function () {
    $payment = afinaRefundsCaptured();

    $outcome = afinaRefund($payment, 12500);
    $journal = afinaRefundJournal($payment);
    $capture = DB::table('afina_transactions')->where('type', 'capture')->first();
    $events = afinaRefundEvents();

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($outcome->providerRefundId)->toStartWith('re_mock_')
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and($this->mock->refunds[0])->toMatchArray(['refund_id' => $outcome->refundId, 'payment_id' => $payment, 'capture_ref' => 'cap_1',
            'money' => ['amount_minor' => 12500, 'currency' => 'EUR'], 'reason' => 'damaged in transit'])
        ->and($journal)->toHaveCount(1)
        ->and([(int) $journal[0]->amount_minor, $journal[0]->parent_fact_id, $journal[0]->provider_fact_id, $journal[0]->effect_code])
        ->toBe([12500, $capture->fact_id, $outcome->providerRefundId, 'refunded'])
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(12500)
        ->and(afinaFinancePayment($payment)->status)->toBe('captured')
        ->and($events)->toHaveCount(1);

    $p = $events[0]->payload;

    expect($p)->toMatchArray([
        'fact_id' => $journal[0]->fact_id, 'parent_fact_id' => $capture->fact_id, 'payment_id' => $payment, 'refund_id' => $outcome->refundId,
        'provider' => 'mock', 'provider_ref' => $outcome->providerRefundId, 'parent_provider_ref' => 'cap_1', 'amount_minor' => 12500,
        'currency' => 'EUR', 'refunded_at' => '2026-12-06T10:00:00.000Z', 'reason' => 'damaged in transit', 'environment' => 'test', 'lines' => [],
    ])
        ->and($p['context'])->toMatchArray(['environment' => 'test', 'actorId' => 'manager:7', 'causationId' => 'refund:' . $outcome->refundId])
        ->and($p['allocations'])->toHaveCount(1)
        ->and($p['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => 12500])
        ->and($events[0]->source_entity_id)->toBe($payment)
        ->and($events[0]->occurred_at)->toBe('2026-12-06T10:00:00.000Z');
});

it('refunds part, then another part down to zero, and refuses anything beyond', function () {
    $payment = afinaRefundsCaptured();

    $first = afinaRefund($payment, 2500, 'k-1');
    $second = afinaRefund($payment, 10000, 'k-2');
    $third = afinaRefundRefusal(fn () => afinaRefund($payment, 1, 'k-3'));

    expect([$first->status, $second->status])->toBe([RefundStatus::CONFIRMED, RefundStatus::CONFIRMED])
        ->and($third)->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and(array_map(static fn ($t) => (int) $t->amount_minor, afinaRefundJournal($payment)))->toBe([2500, 10000])
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(12500)
        ->and(afinaRefundEvents())->toHaveCount(2)
        ->and($this->mock->refunds)->toHaveCount(2);
});

it('calls the provider once for a repeated request with the same key and returns its state', function () {
    $payment = afinaRefundsCaptured();

    $first = afinaRefund($payment, 5000, 'refund/813/1/nonce-a');
    $again = afinaRefund($payment, 5000, 'refund/813/1/nonce-a');

    expect($again)->toEqual($first)
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 4000, 'refund/813/1/nonce-a')))->toBe(RefundRefusedException::CONFLICT)
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('keeps an unknown refund reserved, so a request with another key cannot take the same money', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;

    $unknown = afinaRefund($payment, 10000, 'k-1');
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;

    expect($unknown->status)->toBe(RefundStatus::UNKNOWN)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 12500, 'k-2')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 2501, 'k-3')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and(afinaRefund($payment, 2500, 'k-4')->status)->toBe(RefundStatus::CONFIRMED)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and($this->mock->refunds)->toHaveCount(2);
});

it('resolves a refund that timed out after sending to confirmed by looking it up, never by refunding again', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;

    $unknown = afinaRefund($payment, 12500);
    $reserved = DB::table('afina_refunds')->value('status');
    $again = afinaRefund($payment, 12500);

    expect([$unknown->status, $reserved])->toBe([RefundStatus::UNKNOWN, RefundStatus::UNKNOWN])
        ->and(afinaRefundEvents())->toHaveCount(1)
        ->and($again->status)->toBe(RefundStatus::CONFIRMED)
        ->and($again->providerRefundId)->toStartWith('re_mock_')
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and($this->mock->refundLookups)->toBe(1)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(afinaRefundEvents())->toHaveCount(1);
});

it('resolves a refund that never reached the provider to failed only once its window is over, then releases the money', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($payment, 12500, 'k-1');
    $this->mock->remoteRefunds = []; // the request was lost before the provider applied it
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;

    // Still within the time a request sent at the dispatch may take to arrive: not provably lost.
    afinaAdvance(360);
    $early = afinaRefund($payment, 12500, 'k-1');

    expect($early->status)->toBe(RefundStatus::UNKNOWN)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 12500, 'k-2')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE);

    afinaAdvance(1);
    $failed = afinaRefund($payment, 12500, 'k-1');
    $again = afinaRefund($payment, 12500, 'k-1');
    $fresh = afinaRefund($payment, 12500, 'k-2');

    expect([$failed->status, $failed->errorCode])->toBe([RefundStatus::FAILED, PaymentRefunder::NOT_RECEIVED])
        ->and($again->status)->toBe(RefundStatus::FAILED)
        ->and($fresh->status)->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds)->toHaveCount(2)
        ->and($this->mock->refundLookups)->toBe(2)
        ->and(afinaRefundJournal($payment))->toHaveCount(1);
});

it('resolves unknown and pending refunds in the background without sending one', function () {
    $a = afinaRefundsCaptured('test', 12500);
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($a, 5000, 'k-unknown');
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $pending = afinaRefund($a, 3000, 'k-pending');

    expect($pending->status)->toBe(RefundStatus::PENDING)
        ->and($pending->providerRefundId)->toStartWith('re_mock_');

    // The provider finished the pending one meanwhile.
    $key = array_key_last($this->mock->remoteRefunds);
    $this->mock->remoteRefunds[$key] = RefundResult::confirmed($pending->providerRefundId, '2026-12-06T10:00:00.000Z')->toArray();
    afinaAdvance(60);

    $changed = $this->app->make(PaymentRefunder::class)->recover();

    expect($changed)->toBe(2)
        ->and(DB::table('afina_refunds')->orderBy('id')->pluck('status')->all())->toBe([RefundStatus::CONFIRMED, RefundStatus::CONFIRMED])
        ->and($this->mock->refunds)->toHaveCount(2)
        ->and(afinaRefundJournal($a))->toHaveCount(2)
        ->and((int) afinaFinancePayment($a)->refunded_minor)->toBe(8000)
        ->and($this->app->make(PaymentRefunder::class)->recover())->toBe(0);
});

it('fails a pending refund the provider reports failed and releases its amount', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $pending = afinaRefund($payment, 12500, 'k-1');

    afinaFinanceDeliver(afinaRefundBody('evt_rf_1', 'refund.failed', $payment, ['refund_id' => $pending->providerRefundId, 'failure_code' => 'expired_card']));
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;

    expect(DB::table('afina_refunds')->where('uuid', $pending->refundId)->first())->toMatchObject(['status' => 'failed', 'error_code' => 'expired_card'])
        ->and(afinaRefund($payment, 12500, 'k-2')->status)->toBe(RefundStatus::CONFIRMED)
        ->and(afinaRefundJournal($payment))->toHaveCount(1);
});

it('releases a reservation that was never dispatched once it is stale, and nobody can send that key afterwards', function () {
    $payment = afinaRefundsCaptured();
    // As if the process died after the reservation committed and before the provider call.
    $capture = DB::table('afina_transactions')->where('type', 'capture')->first();
    DB::table('afina_refunds')->insert(['uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e70', 'payment_id' => afinaFinancePayment($payment)->id,
        'parent_fact_id' => $capture->fact_id, 'amount_minor' => 12500, 'currency' => 'EUR', 'status' => 'requested', 'reason' => '',
        'actor' => 'manager:7', 'idempotency_key' => 'afina.payment.refund:test:lost', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $refunder = $this->app->make(PaymentRefunder::class);

    expect($refunder->recover())->toBe(0)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 100, 'k-1')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE);

    afinaAdvance(901);

    expect($refunder->recover())->toBe(1)
        ->and(DB::table('afina_refunds')->where('idempotency_key', 'afina.payment.refund:test:lost')->first())
        ->toMatchObject(['status' => 'failed', 'error_code' => PaymentRefunder::NOT_DISPATCHED])
        ->and(DB::table('afina_operations')->where('idempotency_key', 'afina.payment.refund:test:lost')->value('state'))->toBe('failed')
        ->and($this->mock->refunds)->toBe([])
        ->and(afinaRefund($payment, 12500, 'k-1')->status)->toBe(RefundStatus::CONFIRMED);
});

it('confirms the same refund row when the webhook arrives before the provider answer: one refund, one event', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->beforeRefundAnswer = function (RefundRequest $request, RefundResult $applied) use ($payment) {
        afinaFinanceDeliver(afinaRefundBody('evt_rs_1', 'refund.succeeded', $payment,
            ['refund_id' => $applied->providerRefundId, 'refund_ref' => $request->refundId, 'amount_minor' => 4000]));
    };

    $outcome = afinaRefund($payment, 4000);
    // The provider retries its notification later.
    afinaFinanceDeliver(afinaRefundBody('evt_rs_2', 'refund.succeeded', $payment,
        ['refund_id' => $outcome->providerRefundId, 'refund_ref' => $outcome->refundId, 'amount_minor' => 4000]));

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(afinaRefundEvents())->toHaveCount(1)
        ->and(afinaRefundEvents()[0]->payload['refund_id'])->toBe($outcome->refundId)
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(4000);
});

it('accepts a refund made in the provider dashboard as a fact without an operation', function () {
    $payment = afinaRefundsCaptured();

    afinaFinanceDeliver(afinaRefundBody('evt_dash_1', 'refund.succeeded', $payment, ['refund_id' => 're_dash_1', 'amount_minor' => 7000]));
    $row = DB::table('afina_refunds')->first();

    expect($row)->toMatchObject(['status' => 'confirmed', 'operation_id' => null, 'idempotency_key' => null, 'actor' => null,
        'provider_refund_id' => 're_dash_1', 'amount_minor' => 7000])
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(afinaRefundEvents())->toHaveCount(1)
        ->and(afinaRefundEvents()[0]->payload['refund_id'])->toBe($row->uuid)
        ->and(afinaRefundEvents()[0]->payload['context'])->not->toHaveKey('actorId')
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 5501, 'k-1')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and(afinaRefund($payment, 5500, 'k-2')->status)->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('names the capture in refund_of and carries the fees the provider reported for a refund', function () {
    $payment = afinaRefundsCaptured();
    $capture = DB::table('afina_transactions')->where('type', 'capture')->first();

    afinaFinanceDeliver(afinaRefundBody('evt_dash_fee', 'refund.succeeded', $payment, ['refund_id' => 're_dash_fee', 'amount_minor' => 7000,
        'fees' => [['amount_minor' => 25, 'currency' => 'EUR', 'kind' => 'processing']]]));
    $event = afinaRefundEvents()[0];
    $fact = \Elcreator\aFina\Events\Payments\PaymentFact::fromEvent($event);

    expect($event->payload['refund_of'])->toBe(['fact_id' => $capture->fact_id, 'provider_ref' => 'cap_1'])
        ->and($event->payload['fees'])->toBe([['amount_minor' => 25, 'currency' => 'EUR', 'kind' => 'processing']])
        ->and($event->payload['lines'])->toBe([])
        ->and($fact->refundOf->factId)->toBe($capture->fact_id)
        ->and($fact->details['refund_id'])->toBe(DB::table('afina_refunds')->value('uuid'))
        ->and(json_decode(DB::table('afina_transactions')->where('type', 'refund')->value('metadata'), true)['fees'])->toHaveCount(1);
});

it('carries the fees of the refund answer into the PaymentRefunded', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->refundFees = [new \Elcreator\aFina\Events\Payments\PaymentFee(new Money(30, 'EUR'))];

    expect(afinaRefund($payment, 5000)->status)->toBe(RefundStatus::CONFIRMED)
        ->and(afinaRefundEvents()[0]->payload['fees'])->toBe([['amount_minor' => 30, 'currency' => 'EUR', 'kind' => 'processing']])
        ->and(\Elcreator\aFina\Finance\Data\RefundResult::fromArray(end($this->mock->remoteRefunds))->fees[0]->money->amount_minor)->toBe(30);
});

it('carries a fee the provider returned with a refund into the event and the journal, once', function () {
    $payment = afinaRefundsCaptured();
    $item = ['amount_minor' => 25, 'currency' => 'EUR', 'kind' => 'processing', 'direction' => 'returned'];
    $data = ['refund_id' => 're_dash_back', 'amount_minor' => 7000, 'fees' => [$item]];

    afinaFinanceDeliver(afinaRefundBody('evt_back_1', 'refund.succeeded', $payment, $data));

    $journal = afinaRefundJournal($payment);
    $metadata = json_decode($journal[0]->metadata, true);
    $fact = \Elcreator\aFina\Events\Payments\PaymentFact::fromEvent(afinaRefundEvents()[0]);
    $provider = new ProviderFact(FactKind::REFUND, 're_dash_back', (string) afinaFinancePayment($payment)->remote_payment_id, $payment,
        new Money(7000, 'EUR'), $fact->details['refunded_at'], fees: $fact->fees);

    expect(afinaRefundEvents()[0]->payload['fees'])->toEqual([$item])
        ->and(afinaCanon($metadata['fees']))->toBe(afinaCanon([$item]))
        ->and($fact->feesIn('EUR'))->toBe(-25)
        ->and(ProviderFact::fromArray($provider->toArray()))->toEqual($provider);

    $connection = afinaFinanceConnectionFor('test');
    $again = DB::transaction(fn () => Container::getInstance()->make(PaymentJournal::class)->apply($connection, $provider, 'finance-receipt:1'));
    afinaFinanceDeliver(afinaRefundBody('evt_back_2', 'refund.succeeded', $payment, $data));

    expect($again)->toBe(PaymentJournal::DUPLICATE)
        ->and(afinaRefundJournal($payment))->toHaveCount(1)
        ->and(afinaRefundEvents())->toHaveCount(1);
});

it('carries a returned fee of the refund answer into the PaymentRefunded', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->refundFees = [new \Elcreator\aFina\Events\Payments\PaymentFee(new Money(30, 'EUR'), direction: 'returned')];
    $item = ['amount_minor' => 30, 'currency' => 'EUR', 'kind' => 'processing', 'direction' => 'returned'];

    expect(afinaRefund($payment, 5000)->status)->toBe(RefundStatus::CONFIRMED)
        ->and(afinaRefundEvents()[0]->payload['fees'])->toEqual([$item])
        ->and(afinaCanon(json_decode(afinaRefundJournal($payment)[0]->metadata, true)['fees']))->toBe(afinaCanon([$item]))
        ->and(RefundResult::fromArray(end($this->mock->remoteRefunds))->fees[0]->direction)->toBe('returned');
});

it('quarantines a refund fact that would return more than was captured', function () {
    $payment = afinaRefundsCaptured();

    afinaFinanceDeliver(afinaRefundBody('evt_dash_2', 'refund.succeeded', $payment, ['refund_id' => 're_dash_2', 'amount_minor' => 12501]));
    $receipt = DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_dash_2')->first();

    expect([$receipt->status, $receipt->last_error_code])->toBe(['quarantined', 'over_refund'])
        ->and(afinaRefundJournal($payment))->toBe([])
        ->and(afinaRefundEvents())->toBe([]);
});

it('refuses before reserving or calling the provider', function (string $reason, Closure $call) {
    $payment = afinaRefundsCaptured();

    expect(afinaRefundRefusal(fn () => $call($payment)))->toBe($reason)
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and($this->mock->refunds)->toBe([]);
})->with([
    'no afina_refund permission' => [RefundRefusedException::PERMISSION_DENIED, function (string $payment) {
        AfinaTestCore::$permissions = ['afina_manage', 'afina_view'];

        return afinaRefund($payment, 100);
    }],
    'no signed-in manager' => [RefundRefusedException::PERMISSION_DENIED, function (string $payment) {
        AfinaTestCore::$loginUserId = 0;

        return afinaRefund($payment, 100);
    }],
    'test and live differ' => [RefundRefusedException::ENVIRONMENT_MISMATCH, fn (string $payment) => afinaRefund($payment, 100, options: ['environment' => 'live'])],
    'another currency' => [RefundRefusedException::CURRENCY_MISMATCH, fn (string $payment) => afinaRefund($payment, 100, options: ['currency' => 'USD'])],
    'more than captured' => [RefundRefusedException::EXCEEDS_REFUNDABLE, fn (string $payment) => afinaRefund($payment, 12501)],
    'another capture' => [RefundRefusedException::CAPTURE_REQUIRED, fn (string $payment) => afinaRefund($payment, 100, options: ['capture' => 'cap_other'])],
    'unknown payment' => [RefundRefusedException::PAYMENT_NOT_FOUND, fn () => afinaRefund('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e00', 100)],
    'disabled connection' => [RefundRefusedException::CONNECTION_UNAVAILABLE, function (string $payment) {
        $test = afinaFinanceConnectionFor('test');
        Container::getInstance()->make(ConnectionRepository::class)->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', 'test', 'acct_demo',
            'disabled', expectedRevision: $test->configRevision()));

        return afinaRefund($payment, 100);
    }],
]);

it('refuses a provider without refunds and a partial refund where the provider refunds only whole captures', function () {
    $registry = $this->app->make(ProviderRegistry::class);
    $repo = $this->app->make(ConnectionRepository::class);
    $journal = $this->app->make(PaymentJournal::class);

    foreach ([[AfinaRefundsWholeProvider::class, 'whole'], [AfinaRefundsNoneProvider::class, 'norefund']] as [$class, $id]) {
        $registry->registerProvider((new $class())->manifest(), $class);
        $connection = $repo->upsert(new ConnectionChange($id, 'payment', 'test', 'acct_' . $id, 'active'));
        $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'demo_fixture']);
        $context = new \Elcreator\aFina\Finance\Data\ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION);
        $uuid = $this->app->make(\Elcreator\aFina\Finance\Payments\PaymentInitiator::class)->initiate(new \Elcreator\aFina\Finance\Payments\PaymentInitiation(
            $context, new Money(6000, 'EUR'), 'scommerce', 'order', '900', 'checkout:' . $id, 'final', 'card'))->paymentId;
        DB::transaction(fn () => $journal->apply($connection, new ProviderFact(FactKind::CAPTURE, 'ch_' . $id, afinaFinancePayment($uuid)->remote_payment_id,
            $uuid, new Money(6000, 'EUR'), '2026-12-06T09:59:00.000Z'), 'test'));
        $payments[$id] = $uuid;
    }

    expect(afinaRefundRefusal(fn () => afinaRefund($payments['norefund'], 6000)))->toBe(RefundRefusedException::REFUND_UNSUPPORTED)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payments['whole'], 5999)))->toBe(RefundRefusedException::PARTIAL_UNSUPPORTED)
        ->and(AfinaRefundsWholeProvider::$refunds)->toBe([])
        ->and(afinaRefund($payments['whole'], 6000)->status)->toBe(RefundStatus::CONFIRMED)
        ->and(AfinaRefundsWholeProvider::$refunds)->toHaveCount(1);
});

it('shows observers of PaymentRefunded only id, status, amount, currency and time', function () {
    $payment = afinaRefundsCaptured();
    afinaRefund($payment, 12500);

    $view = (new Minimiser())->project(EventRecord::forEvent(afinaRefundEvents()[0], 1, 'eu', 1), 'observer');

    expect(array_keys($view->event->payload))->toBe(['id', 'status', 'amount_minor', 'currency', 'occurred_at', 'environment'])
        ->and($view->event->payload['status'])->toBe('PaymentRefunded')
        ->and($view->event->payload['amount_minor'])->toBe(12500);
});

it('wires the refunder through the Finance service provider with the manager grant, and resolves through the command', function () {
    (new FinanceServiceProvider($this->app))->register();
    $this->app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    $this->mock = afinaFinanceMock();
    $payment = afinaRefundsCaptured();
    AfinaTestCore::$permissions = ['afina_manage', 'afina_view'];

    expect(afinaRefundRefusal(fn () => afinaRefund($payment, 100, 'k-0')))->toBe(RefundRefusedException::PERMISSION_DENIED);

    AfinaTestCore::$permissions = ['afina_refund'];
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($payment, 12500, 'k-1');
    afinaAdvance(60);

    $command = new RecoverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput(['--limit' => '10'], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    expect($command->handle($this->app->make(PaymentRefunder::class)))->toBe(0)
        ->and(trim($output->fetch()))->toBe('[afina:finance:recover] resolved 1.')
        ->and(DB::table('afina_refunds')->value('status'))->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('tells refund() and findRefund() when the operation was recorded and sent, and fails a lost refund through recover only after the window', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $sent = Timestamp::format(Carbon::now());
    afinaRefund($payment, 12500, 'k-1');
    $this->mock->remoteRefunds = [];
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;
    $refunder = $this->app->make(PaymentRefunder::class);
    $runs = [];

    // Due after 1, 2 and 4 minutes; the window (360 s) is over at the fourth lookup only.
    foreach ([60, 60, 120, 120, 120] as $seconds) {
        afinaAdvance($seconds);
        $runs[] = [$refunder->recover(), DB::table('afina_refunds')->value('status'), $this->mock->refundLookups];
    }

    $row = DB::table('afina_refunds')->first();

    expect($runs)->toBe([
        [0, RefundStatus::UNKNOWN, 1],
        [0, RefundStatus::UNKNOWN, 2],
        [0, RefundStatus::UNKNOWN, 3],
        [0, RefundStatus::UNKNOWN, 3],
        [1, RefundStatus::FAILED, 4],
    ])
        ->and([$row->error_code, (int) $row->recover_attempts, $row->recover_next_at])->toBe([PaymentRefunder::NOT_RECEIVED, 0, null])
        ->and($this->mock->refunds[0])->toMatchArray(['operation_created_at' => $sent, 'operation_last_dispatched_at' => $sent])
        ->and($this->mock->refundLookupRequests[0])->toMatchArray(['operation_created_at' => $sent, 'operation_last_dispatched_at' => $sent])
        ->and(afinaRefund($payment, 12500, 'k-2')->status)->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds)->toHaveCount(2)
        ->and(afinaRefundJournal($payment))->toHaveCount(1);
});

it('never lets a second refund out while the first may still be in flight, when the website changes its zone', function (string $from, string $to) {
    Carbon::setTestNow('2026-12-31T23:30:00Z');
    afinaSiteZone($from);
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($payment, 12500, 'k-1');
    $this->mock->remoteRefunds = []; // it has not reached the provider yet
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;
    $refunder = $this->app->make(PaymentRefunder::class);

    afinaSiteZone($to);
    // A refund looked up at once, as an operator can: within PayPal's 300 s and the 360 s of the simulated provider.
    afinaAdvance(290);
    DB::table('afina_refunds')->update(['recover_next_at' => null]);

    expect($refunder->recover())->toBe(0)
        ->and(DB::table('afina_refunds')->value('status'))->toBe(RefundStatus::UNKNOWN)
        ->and(fn () => afinaRefund($payment, 12500, 'k-2'))->toThrow(RefundRefusedException::class)
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and($this->mock->refundLookupRequests)->toHaveCount(1)
        ->and($this->mock->refundLookupRequests[0]['operation_last_dispatched_at'])->not->toBeNull();
})->with([
    'east' => ['Europe/Bratislava', 'Asia/Tokyo'],
    'further east' => ['America/New_York', 'Pacific/Auckland'],
    'west' => ['Pacific/Auckland', 'America/New_York'],
]);

it('counts the window from the last dispatch, not from when the operation was recorded', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $sent = Timestamp::format(Carbon::now());
    $outcome = afinaRefund($payment, 12500, 'k-1');
    $this->mock->remoteRefunds = [];
    // Recorded an hour before it was sent, as an operation left pending and sent later.
    DB::table('afina_operations')->where('id', $outcome->operationId)->update(['created_at' => Carbon::now()->subHour()]);
    $refunder = $this->app->make(PaymentRefunder::class);

    afinaAdvance(120);

    expect($refunder->recover())->toBe(0)
        ->and(DB::table('afina_refunds')->value('status'))->toBe(RefundStatus::UNKNOWN)
        ->and($this->mock->refundLookupRequests[0])->toMatchArray(['operation_created_at' => '2026-12-06T09:00:00.000Z', 'operation_last_dispatched_at' => $sent]);

    afinaAdvance(300);

    expect($refunder->recover())->toBe(1)
        ->and(DB::table('afina_refunds')->first())->toMatchObject(['status' => RefundStatus::FAILED, 'error_code' => PaymentRefunder::NOT_RECEIVED]);
});

it('never counts the window of an operation sent before last_dispatched_at existed from when it was recorded', function () {
    $payment = afinaRefundsCaptured();
    afinaRefund($payment, 2500, 'k-done');
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $outcome = afinaRefund($payment, 10000, 'k-1');
    $this->mock->remoteRefunds = [];
    // Recorded an hour ago and sent by code that did not stamp the dispatch; the column comes with the upgrade.
    DB::table('afina_operations')->where('id', $outcome->operationId)->update(['created_at' => Carbon::now()->subHour()]);
    DB::connection()->getSchemaBuilder()->table('afina_operations', fn ($table) => $table->dropColumn('last_dispatched_at'));
    afinaAdvance(30);
    $migrated = Timestamp::format(Carbon::now());
    (require afinaPath('database/migrations/2026_12_14_000341_add_afina_operation_last_dispatched.php'))->up();
    $refunder = $this->app->make(PaymentRefunder::class);

    expect(DB::table('afina_operations')->whereNotNull('last_dispatched_at')->pluck('id')->all())->toBe([$outcome->operationId]);

    afinaAdvance(90);

    expect($refunder->recover())->toBe(0)
        ->and(DB::table('afina_refunds')->where('uuid', $outcome->refundId)->value('status'))->toBe(RefundStatus::UNKNOWN)
        ->and($this->mock->refundLookupRequests[0]['operation_last_dispatched_at'])->toBe($migrated);

    afinaAdvance(360);

    expect($refunder->recover())->toBe(1)
        ->and(DB::table('afina_refunds')->where('uuid', $outcome->refundId)->value('error_code'))->toBe(PaymentRefunder::NOT_RECEIVED);
});

it('gives the lookup of a pending refund the times of its operation', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $sent = Timestamp::format(Carbon::now());
    afinaRefund($payment, 3000, 'k-1');
    afinaAdvance(60);

    expect($this->app->make(PaymentRefunder::class)->recover())->toBe(0)
        ->and($this->mock->refundLookupRequests)->toHaveCount(1)
        ->and($this->mock->refundLookupRequests[0])->toMatchArray(['operation_created_at' => $sent, 'operation_last_dispatched_at' => $sent])
        ->and(DB::table('afina_refunds')->first())->toMatchObject(['status' => RefundStatus::PENDING, 'recover_attempts' => 1]);
});

it('looks an unclear refund up again after 1, 2, 4 minutes up to finance.recover_max_minutes, and starts over on a new status', function () {
    $this->app['config']->set('cms.settings.aFina.finance.recover_max_minutes', 4);
    (new FinanceServiceProvider($this->app))->register();
    $this->app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    $this->mock = afinaFinanceMock();
    $this->mock->refundWindowSeconds = 86400;
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($payment, 12500, 'k-1');
    // Applied by the provider but not visible to its lookups yet.
    $key = array_key_last($this->mock->remoteRefunds);
    $applied = $this->mock->remoteRefunds[$key];
    unset($this->mock->remoteRefunds[$key]);
    $refunder = $this->app->make(PaymentRefunder::class);
    $start = Carbon::now()->getTimestamp();
    $backoff = static function () use ($start): array {
        $row = DB::table('afina_refunds')->first();

        return [$row->status, (int) $row->recover_attempts, $row->recover_next_at === null ? null : Carbon::parse($row->recover_next_at)->getTimestamp() - $start];
    };
    $seen = [];

    foreach ([0, 60, 120, 240, 240] as $seconds) {
        afinaAdvance($seconds);
        $refunder->recover();
        $seen[] = $backoff();
    }

    expect($seen)->toBe([
        [RefundStatus::UNKNOWN, 1, 60],
        [RefundStatus::UNKNOWN, 2, 180],
        [RefundStatus::UNKNOWN, 3, 420],
        [RefundStatus::UNKNOWN, 4, 660],
        [RefundStatus::UNKNOWN, 5, 900],
    ])->and($this->mock->refundLookups)->toBe(5);

    afinaAdvance(60);

    expect($refunder->recover())->toBe(0)->and($this->mock->refundLookups)->toBe(5);

    $this->mock->remoteRefunds[$key] = RefundResult::pending(RefundResult::fromArray($applied)->providerRefundId)->toArray();
    afinaAdvance(180);

    expect($refunder->recover())->toBe(1)->and($backoff())->toBe([RefundStatus::PENDING, 0, null]);

    afinaAdvance(60);
    $refunder->recover();

    expect($backoff())->toBe([RefundStatus::PENDING, 1, 60 * 17]);

    $this->mock->remoteRefunds[$key] = $applied;
    afinaAdvance(60);

    expect($refunder->recover())->toBe(1)->and($backoff())->toBe([RefundStatus::CONFIRMED, 0, null])
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('does not let 60 refunds that stay unclear keep the 61st from its lookup in the next run', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;

    for ($i = 1; $i <= 61; $i++) {
        afinaRefund($payment, 100, 'k-' . $i);
    }

    $last = DB::table('afina_refunds')->orderByDesc('id')->first();
    // Only the last one reached the provider; the others stay unclear within their window.
    $this->mock->remoteRefunds = array_intersect_key($this->mock->remoteRefunds, [$last->idempotency_key => true]);
    $refunder = $this->app->make(PaymentRefunder::class);

    afinaAdvance(60);
    $first = $refunder->recover();
    $lookedAt = $this->mock->refundLookups;
    afinaAdvance(60);
    $second = $refunder->recover();

    expect([$first, $lookedAt, $second])->toBe([0, 50, 1])
        ->and(DB::table('afina_refunds')->where('id', $last->id)->value('status'))->toBe(RefundStatus::CONFIRMED)
        ->and(DB::table('afina_refunds')->where('status', RefundStatus::UNKNOWN)->count())->toBe(60)
        ->and($this->mock->refunds)->toHaveCount(61);
});

it('keeps providers with the original or the F07 findRefund signature working', function () {
    AfinaRefundsLegacyProvider::$lookups = 0;
    AfinaRefundsTwoArgProvider::$seen = [];
    $legacy = afinaRefundsPaymentOf(AfinaRefundsLegacyProvider::class, 'legacy');
    $twoArg = afinaRefundsPaymentOf(AfinaRefundsTwoArgProvider::class, 'twoarg');

    $unknown = afinaRefund($legacy, 6000, 'k-l');
    afinaAdvance(60);
    // A provider that answers null still means "never received", at once, as before.
    $failed = afinaRefund($legacy, 6000, 'k-l');

    $recorded = Carbon::now()->getTimestamp();
    afinaRefund($twoArg, 6000, 'k-t');
    afinaAdvance(60);
    $still = afinaRefund($twoArg, 6000, 'k-t');

    expect($unknown->status)->toBe(RefundStatus::UNKNOWN)
        ->and([$failed->status, $failed->errorCode, AfinaRefundsLegacyProvider::$lookups])->toBe([RefundStatus::FAILED, PaymentRefunder::NOT_RECEIVED, 1])
        ->and($still->status)->toBe(RefundStatus::UNKNOWN)
        ->and(AfinaRefundsTwoArgProvider::$seen)->toBe([[null, $recorded]]);
});

it('backs off a refund whose lookup cannot even start, and keeps it reserved', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($payment, 12500, 'k-1');
    // The connection is gone, so recover() throws before asking the provider.
    DB::table('afina_connections')->where('id', afinaFinancePayment($payment)->connection_id)->delete();
    $refunder = $this->app->make(PaymentRefunder::class);
    $attempts = static fn () => (int) DB::table('afina_refunds')->value('recover_attempts');

    $runs = [];

    foreach ([0, 30, 30] as $seconds) {
        afinaAdvance($seconds);
        $runs[] = [$refunder->recover(), $attempts()];
    }

    expect($runs)->toBe([[0, 1], [0, 1], [0, 2]])
        ->and(DB::table('afina_refunds')->value('status'))->toBe(RefundStatus::UNKNOWN)
        ->and($this->mock->refundLookups)->toBe(0);
});

// ---------------------------------------------------------------- K49: reading recorded refunds

it('reads the refunds of a payment for packages, oldest first, with their origin', function () {
    $payment = afinaRefundsCaptured();
    afinaFinanceDeliver(afinaRefundBody('evt_dash_q', 'refund.succeeded', $payment, ['refund_id' => 're_dash_q', 'amount_minor' => 2000]));
    afinaAdvance(1);
    $mine = afinaRefund($payment, 3000, 'k-mine');
    $this->mock->nextRefund = OutcomeStatus::REJECTED;
    afinaAdvance(1);
    $refused = afinaRefund($payment, 1000, 'k-refused');
    $queries = $this->app->make(\Elcreator\aFina\Finance\Refunds\RefundQueries::class);

    $records = $queries->forPayment($payment);

    expect(array_map(static fn ($r) => [$r->providerRefundId, $r->status, $r->amountMinor, $r->currency, $r->origin], $records))->toBe([
        ['re_dash_q', 'confirmed', 2000, 'EUR', 'provider'],
        [$mine->providerRefundId, 'confirmed', 3000, 'EUR', 'afina'],
        [null, 'failed', 1000, 'EUR', 'afina'],
    ])
        ->and($records[1]->uuid)->toBe($mine->refundId)
        ->and($records[2]->uuid)->toBe($refused->refundId)
        ->and($records[0]->createdAt?->format(DATE_ATOM))->toBe('2026-12-06T10:00:00+00:00')
        ->and($records[1]->createdAt?->format(DATE_ATOM))->toBe('2026-12-06T10:00:01+00:00')
        ->and($queries->forPayment('00000000-0000-4000-8000-000000000001'))->toBe([])
        ->and($queries->forPayment(''))->toBe([])
        ->and($queries->forPayment(afinaRefundsCaptured('live')))->toBe([]);
});

it('reads no refunds where Finance has no refunds table', function () {
    $payment = afinaRefundsCaptured();
    \Illuminate\Support\Facades\Schema::drop('afina_refunds');

    expect((new \Elcreator\aFina\Finance\Refunds\RefundQueries())->forPayment($payment))->toBe([]);
});

it('tells the provider which refunds of the payment aFina recorded already, never its own or failed ones', function () {
    $payment = afinaRefundsCaptured();
    afinaFinanceDeliver(afinaRefundBody('evt_dash_r', 'refund.succeeded', $payment, ['refund_id' => 're_dash_r', 'amount_minor' => 2000]));
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $pending = afinaRefund($payment, 1000, 'k-pending');
    $this->mock->nextRefund = OutcomeStatus::CONFIRMED;
    // A failed refund the provider named is not recorded money.
    DB::table('afina_refunds')->insert(['uuid' => (string) Illuminate\Support\Str::uuid(), 'payment_id' => afinaFinancePayment($payment)->id,
        'parent_fact_id' => DB::table('afina_transactions')->where('type', 'capture')->value('fact_id'), 'amount_minor' => 500, 'currency' => 'EUR',
        'status' => 'failed', 'provider_refund_id' => 're_failed', 'reason' => '', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

    $third = afinaRefund($payment, 4000, 'k-third');
    $again = afinaRefund($payment, 4000, 'k-third');
    afinaAdvance(120);
    $this->app->make(PaymentRefunder::class)->recover();

    expect($pending->status)->toBe(RefundStatus::PENDING)
        ->and($this->mock->refunds[0]['recorded_refund_refs'])->toBe(['re_dash_r'])
        ->and($this->mock->refunds[1]['recorded_refund_refs'])->toBe(['re_dash_r', $pending->providerRefundId])
        ->and([$third->status, $again->status])->toBe([RefundStatus::CONFIRMED, RefundStatus::CONFIRMED])
        ->and($this->mock->refunds)->toHaveCount(2)
        // The pending refund's lookup lists the others, not itself.
        ->and($this->mock->refundLookupRequests[0]['refund_id'])->toBe($pending->refundId)
        ->and($this->mock->refundLookupRequests[0]['recorded_refund_refs'])->toBe(['re_dash_r', $third->providerRefundId]);
});

it('keeps a request without recorded refunds compatible with providers built before them', function () {
    $connection = afinaFinanceConnectionFor('test');
    $request = new RefundRequest('r', 'p', $connection, new \Elcreator\aFina\Finance\Data\ExecutionContext('test', $connection->id(), 'acct_demo', AFINA_FINANCE_CORRELATION),
        'o', 'k', 'pi', 'cap', new Money(100, 'EUR'), '', new \Elcreator\aFina\Finance\Data\ScopedCredentials(static fn () => []));

    expect($request->recordedRefundRefs)->toBe([])
        ->and($request->toArray()['recorded_refund_refs'])->toBe([]);
});

it('gives a mock refund an id that never looks like card data, also when its hash is digits only', function () {
    // The first 16 hex digits of sha256('refund-57936') are all decimal and pass the Luhn check.
    $key = 'refund-57936';
    expect(PanScanner::hasPan('re_mock_' . substr(hash('sha256', $key), 0, 16)))->toBeTrue();
    $connection = afinaFinanceConnectionFor('test');
    $request = new RefundRequest('r', 'p', $connection, new \Elcreator\aFina\Finance\Data\ExecutionContext('test', $connection->id(), 'acct_demo', AFINA_FINANCE_CORRELATION),
        'o', $key, 'pi', 'cap', new Money(100, 'EUR'), '', new \Elcreator\aFina\Finance\Data\ScopedCredentials(static fn () => []));

    $result = $this->mock->refund($request);

    expect($result->providerRefundId)->toStartWith('re_mock_')
        ->and(PanScanner::hasPan($result->providerRefundId))->toBeFalse()
        // Any other id is the plain hash, as package tests recompute it.
        ->and($this->mock->refund(new RefundRequest(...['idempotencyKey' => 'refund-1'] + get_object_vars($request)))->providerRefundId)
        ->toBe('re_mock_' . substr(hash('sha256', 'refund-1'), 0, 16));
});

// ---------------------------------------------------------------- K51b: refund lines and the caller's key

it('carries the order lines a refund names to the provider and into PaymentRefunded, and refuses other lines for the key', function () {
    $payment = afinaRefundsCaptured();
    $lines = [new \Elcreator\aFina\Events\Payments\PaymentLine('row-1', 3000, '1'), new \Elcreator\aFina\Events\Payments\PaymentLine('row-2', 2000)];
    $refund = static fn (array $lines) => Container::getInstance()->make(PaymentRefunder::class)->refund(new RefundInstruction(
        $payment, new Money(5000, 'EUR'), 'k-lines', 'manager:7', 'returned', environment: null, lines: $lines));

    $outcome = $refund($lines);
    $event = afinaRefundEvents()[0];

    expect($outcome->status)->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds[0]['lines'])->toBe([['line_key' => 'row-1', 'quantity' => '1', 'amount_minor' => 3000], ['line_key' => 'row-2', 'amount_minor' => 2000]])
        ->and($event->payload['lines'])->toEqual([['line_key' => 'row-1', 'quantity' => '1', 'amount_minor' => 3000], ['line_key' => 'row-2', 'amount_minor' => 2000]])
        ->and($event->payload)->not->toHaveKey('invoice_ref')
        ->and($refund($lines)->refundId)->toBe($outcome->refundId)
        ->and(fn () => $refund([$lines[0]]))->toThrow(RefundRefusedException::class);
});

it('keeps lines empty in PaymentRefunded for a refund that names none, as before', function () {
    $payment = afinaRefundsCaptured();

    afinaRefund($payment, 5000);

    expect(afinaRefundEvents()[0]->payload['lines'])->toBe([])
        ->and($this->mock->refunds[0]['lines'])->toBe([]);
});

it('refuses refund lines that repeat a line key or return more than the refund', function () {
    $line = static fn (string $key, int $amount) => new \Elcreator\aFina\Events\Payments\PaymentLine($key, $amount);
    $instruction = static fn (array $lines) => new RefundInstruction('p', new Money(1000, 'EUR'), 'k', 'manager:7', lines: $lines);

    expect(fn () => $instruction([$line('a', 500), $line('a', 100)]))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => $instruction([$line('a', 600), $line('b', 500)]))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => $instruction(['a']))->toThrow(\InvalidArgumentException::class)
        ->and($instruction([$line('a', 600), $line('b', 400)])->lines)->toHaveCount(2);
});

it('reads the caller key of an aFina refund and none for a provider refund', function () {
    $payment = afinaRefundsCaptured();
    afinaFinanceDeliver(afinaRefundBody('evt_dash_k', 'refund.succeeded', $payment, ['refund_id' => 're_dash_k', 'amount_minor' => 2000]));
    afinaRefund($payment, 3000, 'refund/813/1/nonce-k');

    $records = $this->app->make(\Elcreator\aFina\Finance\Refunds\RefundQueries::class)->forPayment($payment);

    expect(array_map(static fn ($r) => [$r->origin, $r->idempotencyKey, $r->invoiceRef], $records))->toBe([
        ['provider', null, null],
        ['afina', 'refund/813/1/nonce-k', null],
    ]);
});

it('returns the refund of a replayed key after the payment gained a second capture', function () {
    $payment = afinaRefundsCaptured();
    $first = afinaRefund($payment, 5000, 'refund/813/1/nonce-a');
    $capture = (array) DB::table('afina_transactions')->where('type', 'capture')->first();
    unset($capture['id']);
    DB::table('afina_transactions')->insert(['uuid' => (string) Illuminate\Support\Str::uuid(), 'fact_id' => (string) Illuminate\Support\Str::uuid(), 'provider_fact_id' => 'cap_2'] + $capture);

    expect(afinaRefund($payment, 5000, 'refund/813/1/nonce-a'))->toEqual($first)
        ->and(afinaRefund($payment, 5000, 'refund/813/1/nonce-a', ['capture' => 'cap_1']))->toEqual($first)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 5000, 'refund/813/1/nonce-a', ['capture' => 'cap_2'])))->toBe(RefundRefusedException::CONFLICT)
        ->and(afinaRefundRefusal(fn () => afinaRefund($payment, 5000, 'refund/813/1/nonce-b')))->toBe(RefundRefusedException::CAPTURE_REQUIRED)
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('retries marking a refund unknown after a deadlock instead of surfacing the database error', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $thrown = false;
    DB::listen(function ($query) use (&$thrown) {
        if (!$thrown && str_starts_with(afinaPlainSql(strtolower($query->sql)), 'update afina_refunds set status')) {
            $thrown = true;

            throw new Illuminate\Database\QueryException('sqlite', $query->sql, $query->bindings,
                new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        }
    });

    $outcome = afinaRefund($payment, 12500);

    expect($thrown)->toBeTrue()
        ->and($outcome->status)->toBe(RefundStatus::UNKNOWN)
        ->and(DB::table('afina_refunds')->value('status'))->toBe(RefundStatus::UNKNOWN)
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('logs the exception class of a refund that failed to recover', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $unknown = afinaRefund($payment, 12500);
    DB::table('afina_payments')->where('uuid', $payment)->update(['connection_id' => 'missing']);
    $log = new AfinaFinanceLog();
    $refunder = new PaymentRefunder(
        $this->app->make(ConnectionRepository::class),
        $this->app->make(ProviderRegistry::class),
        $this->app->make(\Elcreator\aFina\Operations\OperationRunner::class),
        $this->app->make(PaymentJournal::class),
        logger: $log,
    );

    expect($refunder->recover())->toBe(0)
        ->and($log->records)->toHaveCount(1)
        ->and($log->records[0][0])->toBe('warning')
        ->and($log->records[0][2]['refund_id'])->toBe($unknown->refundId)
        ->and(is_a($log->records[0][2]['exception'], Throwable::class, true))->toBeTrue();
});

it('postpones a refund that failed to recover even when the logger throws', function () {
    $payment = afinaRefundsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaRefund($payment, 12500);
    DB::table('afina_payments')->where('uuid', $payment)->update(['connection_id' => 'missing']);
    $refunder = new PaymentRefunder(
        $this->app->make(ConnectionRepository::class),
        $this->app->make(ProviderRegistry::class),
        $this->app->make(\Elcreator\aFina\Operations\OperationRunner::class),
        $this->app->make(PaymentJournal::class),
        logger: new AfinaFinanceThrowingLog(),
    );

    expect($refunder->recover())->toBe(0)
        ->and((int) DB::table('afina_refunds')->value('recover_attempts'))->toBe(1);
});
