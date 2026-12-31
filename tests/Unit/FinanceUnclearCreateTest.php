<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\InitiatedPayment;
use Elcreator\aFina\Finance\Payments\LateCaptures;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentLookups;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Payments\PaymentSettlementException;
use Elcreator\aFina\Payments\PaymentSettlements;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** Cannot tell what became of a create. */
class AfinaSilentProvider implements PaymentProviderInterface
{
    public const ID = 'silent';

    /** @var (\Closure(PaymentRequest): PaymentResult)|null null: the answer is lost */
    public static ?\Closure $create = null;
    public static int $creates = 0;

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: static::ID, name: static::ID, sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        self::$creates++;

        return self::$create === null ? throw new RuntimeException('timeout') : (self::$create)($request);
    }
}

/** Looks a create up; the answer is scripted per test. */
class AfinaCreateLookupProvider extends AfinaSilentProvider implements RecoversCreate
{
    public const ID = 'lookup';

    /** @var (\Closure(OperationContext): Recovery)|null null: absent */
    public static ?\Closure $recovery = null;
    /** @var list<PaymentRequest> */
    public static array $lookups = [];

    public function recovery(PaymentRequest $request): \Closure
    {
        return function (OperationContext $op) use ($request): Recovery {
            self::$lookups[] = $request;

            return self::$recovery === null ? Recovery::absent() : (self::$recovery)($op);
        };
    }
}

/** As PayPal: its recovery repeats the create under the same request id, which it can only with the return URLs. */
final class AfinaRepeatingProvider extends AfinaCreateLookupProvider
{
    public const ID = 'repeating';
    public static int $sent = 0;

    public function recovery(PaymentRequest $request): \Closure
    {
        return static function () use ($request): Recovery {
            if (!isset($request->metadata['success_url'])) {
                return Recovery::inconclusive('Without return URLs nothing is sent.');
            }

            self::$sent++;

            return Recovery::found((new PaymentResult(OutcomeStatus::PENDING, 'order_1', 'https://pay.example.test/1'))->toArray());
        };
    }
}

/** The real runner with a hook that runs once before the next operation, as another request in between would. */
final class AfinaUnclearHookRunner implements OperationRunner
{
    public ?\Closure $before = null;

    public function __construct(private OperationRunner $inner)
    {
    }

    public function run(OperationRequest $request, callable $effect, ?callable $recover = null): OperationResult
    {
        [$before, $this->before] = [$this->before, null];
        $before === null || $before();

        return $this->inner->run($request, $effect, $recover);
    }
}

/** The buyer's checkout of order 77. */
function afinaUnclearCheckout(string $provider = AfinaCreateLookupProvider::ID): InitiatedPayment
{
    $connection = array_values(Container::getInstance()->make(ConnectionRepository::class)->list($provider))[0];

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION, 'evo-web-user:42'),
        new Money(5000, 'EUR'), 'scommerce', 'order', '77', 'checkout:77', 'final', 'card', ['success_url' => 'https://shop.example.test/ok']));
}

/** A payment whose create answer was lost, ten minutes ago, with the two rows then put into the given states. */
function afinaUnclear(string $status = 'unknown', string $operation = 'unknown', string $provider = AfinaCreateLookupProvider::ID): string
{
    $uuid = afinaUnclearCheckout($provider)->paymentId;
    $payment = afinaFinancePayment($uuid);
    DB::table('afina_payments')->where('uuid', $uuid)->update(['status' => $status] + ($status === 'created' ? ['create_operation_id' => null] : []));
    $row = DB::table('afina_operations')->where('idempotency_key', $payment->create_operation_key);
    $lease = static fn (Carbon $until) => ['lease_token' => 'other', 'lease_until' => $until, 'lease_until_ts' => $until->getTimestamp()];
    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    match ($operation) {
        'none' => $row->delete(),
        'pending' => $row->update(['state' => 'pending', 'attempts' => 0, 'last_dispatched_at' => null, 'last_dispatched_ts' => null]),
        'running' => $row->update(['state' => 'running'] + $lease(Carbon::now()->addMinutes(2))),
        'expired' => $row->update(['state' => 'running'] + $lease(Carbon::now()->subMinute())),
        'succeeded' => $row->update(['state' => 'succeeded', 'result' => json_encode(afinaUnclearRemote()->toArray())]),
        'failed' => $row->update(['state' => 'failed', 'last_error' => 'OperationRejectedException: invalid_return_url']),
        default => null,
    };
    AfinaSilentProvider::$creates = 0;

    return $uuid;
}

function afinaUnclearRemote(OutcomeStatus $status = OutcomeStatus::PENDING, ?string $error = null): PaymentResult
{
    return new PaymentResult($status, 'remote_1', 'https://pay.example.test/1', errorCode: $error);
}

/** The outcome, or the code of the refusal. */
function afinaSettle(string $uuid): string
{
    try {
        return Container::getInstance()->make(PaymentSettlements::class)->settle($uuid);
    } catch (PaymentSettlementException $e) {
        return $e->reason;
    }
}

/** @return list<array<string, mixed>> payloads of the published PaymentFailed */
function afinaUnclearFailures(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentFailed')->orderBy('stream_seq')->pluck('payload')
        ->map(static fn ($p) => json_decode((string) $p, true))->all();
}

function afinaUnclearFact(string $uuid, FactKind $kind): string
{
    $payment = afinaFinancePayment($uuid);
    $connection = Container::getInstance()->make(ConnectionRepository::class)->get($payment->connection_id);
    $fact = new ProviderFact($kind, $kind->value . ':late', 'remote_1', $uuid, $kind === FactKind::CAPTURE ? new Money(5000, 'EUR') : null,
        Timestamp::format(Carbon::now()), 'card');

    return DB::transaction(fn () => Container::getInstance()->make(PaymentJournal::class)->apply($connection, $fact, 'receipt:late'));
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    AfinaSilentProvider::$create = AfinaCreateLookupProvider::$recovery = null;
    AfinaSilentProvider::$creates = AfinaRepeatingProvider::$sent = 0;
    AfinaCreateLookupProvider::$lookups = [];
    $this->runner = new AfinaUnclearHookRunner($this->app->make(OperationRunner::class));
    $this->app->instance(OperationRunner::class, $this->runner);
    $this->app->bind(PaymentSettlements::class, PaymentLookups::class);

    foreach ([AfinaSilentProvider::class, AfinaCreateLookupProvider::class, AfinaRepeatingProvider::class] as $class) {
        $this->app->make(ProviderRegistry::class)->registerProvider((new $class())->manifest(), $class);
        $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange($class::ID, 'payment', 'test', 'acct_' . $class::ID, 'active'));
    }
});

afterEach(function () {
    Carbon::setTestNow();
});

it('settles or leaves an unclear create by its operation and never sends it', function (string $status, string $operation, ?\Closure $recovery, string $outcome, string $after, ?string $code) {
    $uuid = afinaUnclear($status, $operation);
    AfinaCreateLookupProvider::$recovery = $recovery;

    expect(afinaSettle($uuid))->toBe($outcome)
        ->and(afinaFinancePayment($uuid))->toMatchArray(['status' => $after, 'failure_code' => $code])
        ->and(AfinaSilentProvider::$creates)->toBe(0)
        ->and(afinaUnclearFailures())->toHaveCount($code === null ? 0 : 1);
})->with(function () {
    $inside = static fn () => Recovery::inconclusive('The window is still open.');
    $never = [PaymentSettlements::ENDED, 'failed', PaymentSettlements::NEVER_ARRIVED];

    return [
        'created, no operation' => ['created', 'none', $inside, ...$never],
        'created, never dispatched' => ['created', 'pending', $inside, ...$never],
        'created, running' => ['created', 'running', null, PaymentSettlementException::IN_PROGRESS, 'created', null],
        'created, lease expired' => ['created', 'expired', null, ...$never],
        'created, unknown inside the window' => ['created', 'unknown', $inside, PaymentSettlements::UNCLEAR, 'created', null],
        'created, unknown after the window' => ['created', 'unknown', null, ...$never],
        'created, success not recorded' => ['created', 'succeeded', null, PaymentSettlements::FOUND, 'pending', null],
        'created, failure not recorded' => ['created', 'failed', null, PaymentSettlements::FAILED, 'failed', 'invalid_return_url'],
        // Its create was sent and the record is gone: that proves nothing.
        'unknown, no operation' => ['unknown', 'none', null, PaymentSettlementException::NO_LOOKUP, 'unknown', null],
        'unknown, not sent' => ['unknown', 'pending', $inside, ...$never],
        'unknown, running' => ['unknown', 'running', null, PaymentSettlementException::IN_PROGRESS, 'unknown', null],
        'unknown, lease expired' => ['unknown', 'expired', null, ...$never],
        'unknown inside the window' => ['unknown', 'unknown', $inside, PaymentSettlements::UNCLEAR, 'unknown', null],
        'unknown after the window' => ['unknown', 'unknown', null, ...$never],
        'unknown, success not recorded' => ['unknown', 'succeeded', null, PaymentSettlements::FOUND, 'pending', null],
        'unknown, failure not recorded' => ['unknown', 'failed', null, PaymentSettlements::FAILED, 'failed', 'invalid_return_url'],
    ];
});

it('asks with the stored payment only: no metadata and no payer', function () {
    $uuid = afinaUnclear();
    $key = afinaFinancePayment($uuid)->create_operation_key;

    expect(afinaSettle($uuid))->toBe(PaymentSettlements::ENDED)
        ->and(AfinaCreateLookupProvider::$lookups)->toHaveCount(1)
        ->and(get_object_vars(AfinaCreateLookupProvider::$lookups[0]))->toMatchArray(['paymentId' => $uuid, 'metadata' => [], 'payer' => null, 'idempotencyKey' => $key, 'orderLocalId' => '77'])
        ->and(AfinaCreateLookupProvider::$lookups[0]->money->amount_minor)->toBe(5000)
        ->and(AfinaCreateLookupProvider::$lookups[0]->context->correlationId)->toBe(AFINA_FINANCE_CORRELATION);
});

it('sends nothing at a provider that recovers by repeating the create, and still finds it on the buyer\'s retry', function () {
    $uuid = afinaUnclear(provider: AfinaRepeatingProvider::ID);

    expect(afinaSettle($uuid))->toBe(PaymentSettlements::UNCLEAR)
        ->and(AfinaRepeatingProvider::$sent)->toBe(0)
        ->and(afinaUnclearCheckout(AfinaRepeatingProvider::ID)->status)->toBe('pending')
        ->and(AfinaRepeatingProvider::$sent)->toBe(1);
});

it('records a found payment as the checkout would, and fails one that can no longer be paid', function () {
    $uuid = afinaUnclear();
    AfinaCreateLookupProvider::$recovery = static fn () => Recovery::found(afinaUnclearRemote()->toArray());

    expect(afinaSettle($uuid))->toBe(PaymentSettlements::FOUND)
        ->and(afinaFinancePayment($uuid))->toMatchArray(['status' => 'pending', 'remote_payment_id' => 'remote_1', 'pending_stage' => 'awaiting_customer'])
        ->and(afinaSettle($uuid))->toBe(PaymentSettlementException::NOT_UNCLEAR)
        // The buyer comes back to the same payment page.
        ->and(afinaUnclearCheckout()->result->redirectUrl)->toBe('https://pay.example.test/1');

    DB::table('afina_payments')->delete();
    DB::table('afina_operations')->delete();
    $uuid = afinaUnclear();
    AfinaCreateLookupProvider::$recovery = static fn () => Recovery::found(afinaUnclearRemote(OutcomeStatus::REJECTED, 'session_expired')->toArray());

    expect(afinaSettle($uuid))->toBe(PaymentSettlements::FAILED)
        ->and(afinaFinancePayment($uuid))->toMatchArray(['status' => 'failed', 'failure_code' => 'session_expired', 'failure_outcome' => 'rejected', 'failure_fact_id' => null]);
});

it('ends a payment once, outside the attempts limit, and the next checkout opens a new one', function () {
    $uuid = afinaUnclear();

    expect([afinaSettle($uuid), afinaSettle($uuid)])->toBe([PaymentSettlements::ENDED, PaymentSettlements::ENDED])
        ->and(afinaFinancePayment($uuid)->failure_outcome)->toBe('canceled')
        ->and(PaymentInitiator::COUNTED_OUTCOMES)->not->toContain('canceled')
        ->and(afinaUnclearFailures())->toHaveCount(1)
        ->and(afinaUnclearFailures()[0]['data'] ?? afinaUnclearFailures()[0])->toMatchArray(['payment_id' => $uuid, 'outcome' => 'canceled', 'reason' => 'create_never_arrived', 'provider_ref' => null]);

    AfinaSilentProvider::$create = static fn () => afinaUnclearRemote();
    $next = afinaUnclearCheckout();

    expect($next->status)->toBe('pending')->and($next->paymentId)->not->toBe($uuid);
});

it('changes nothing without a lookup, an active connection or a payment aFina opened', function () {
    $uuid = afinaUnclear(provider: AfinaSilentProvider::ID);

    expect(afinaSettle($uuid))->toBe(PaymentSettlementException::NO_LOOKUP)
        ->and(afinaSettle('0192a4f0-0000-7000-8000-000000000000'))->toBe(PaymentSettlementException::NOT_FOUND);

    // Never dispatched needs no lookup.
    DB::table('afina_operations')->update(['state' => 'pending']);
    expect(afinaSettle($uuid))->toBe(PaymentSettlements::ENDED);

    DB::table('afina_payments')->delete();
    DB::table('afina_operations')->delete();
    $uuid = afinaUnclear();
    $row = DB::table('afina_payments')->where('uuid', $uuid);
    $key = $row->value('create_operation_key');

    foreach ([['collection_owner' => 'external'], ['create_operation_key' => 'afina.payment.invoice:1']] as $foreign) {
        $row->update($foreign);
        expect(afinaSettle($uuid))->toBe(PaymentSettlementException::NOT_UNCLEAR);
        $row->update(['collection_owner' => 'afina', 'create_operation_key' => $key]);
    }

    $this->app->make(ConnectionRepository::class)->transitionStatus(afinaFinancePayment($uuid)->connection_id, 'disabled');

    expect(afinaSettle($uuid))->toBe(PaymentSettlementException::CONNECTION_UNAVAILABLE)
        ->and(AfinaCreateLookupProvider::$lookups)->toBe([])
        ->and(afinaFinancePayment($uuid)->status)->toBe('unknown');
});

it('keeps its hands off a very fresh payment whose create the checkout is about to send, and says until when', function () {
    $refusal = null;
    AfinaSilentProvider::$create = static fn () => afinaUnclearRemote();
    $this->runner->before = static function () use (&$refusal) {
        try {
            Container::getInstance()->make(PaymentSettlements::class)->settle((string) DB::table('afina_payments')->value('uuid'));
        } catch (PaymentSettlementException $e) {
            $refusal = $e;
        }
    };

    expect(afinaUnclearCheckout()->status)->toBe('pending')
        ->and($refusal->reason)->toBe(PaymentSettlementException::IN_PROGRESS)
        ->and($refusal->retryAt->getTimestamp())->toBe(Carbon::now()->addMinutes(PaymentLookups::FRESH_MINUTES)->getTimestamp());
});

it('leaves a create alone while the provider is answering the checkout', function () {
    $seen = null;
    AfinaSilentProvider::$create = static function (PaymentRequest $r) use (&$seen) {
        $seen = afinaSettle($r->paymentId);

        return afinaUnclearRemote();
    };

    expect(afinaUnclearCheckout()->status)->toBe('pending')
        ->and($seen)->toBe(PaymentSettlementException::IN_PROGRESS);
});

it('gives way to the buyer or another person who asks the provider at the same moment', function () {
    $uuid = afinaUnclear();
    $during = [];
    AfinaCreateLookupProvider::$recovery = static function () use (&$during, $uuid) {
        AfinaCreateLookupProvider::$recovery = null;
        $during = [afinaSettle($uuid), afinaUnclearCheckout()->status];

        return Recovery::absent();
    };

    expect(afinaSettle($uuid))->toBe(PaymentSettlements::ENDED)
        ->and($during)->toBe([PaymentSettlementException::IN_PROGRESS, 'unknown'])
        ->and(AfinaCreateLookupProvider::$lookups)->toHaveCount(1)
        ->and(AfinaSilentProvider::$creates)->toBe(0)
        ->and(afinaUnclearFailures())->toHaveCount(1);
});

it('finds the payment the buyer\'s retry opened between the check and the lookup', function () {
    $uuid = afinaUnclear();
    AfinaSilentProvider::$create = static fn () => afinaUnclearRemote();
    $this->runner->before = static fn () => afinaUnclearCheckout();

    expect(afinaSettle($uuid))->toBe(PaymentSettlements::FOUND)
        ->and(AfinaSilentProvider::$creates)->toBe(1)
        ->and(afinaFinancePayment($uuid)->status)->toBe('pending');
});

it('lets the buyer\'s retry record an ending that was interrupted, as the same ending', function () {
    $uuid = afinaUnclear();
    // The person's request died after the operation was settled, before the payment was.
    DB::table('afina_operations')->update(['state' => 'failed', 'last_error' => PaymentSettlements::NEVER_ARRIVED]);

    expect(afinaUnclearCheckout()->status)->toBe('failed')
        ->and(afinaFinancePayment($uuid))->toMatchArray(['failure_outcome' => 'canceled', 'failure_fact_id' => 'create_never_arrived:' . $uuid])
        ->and(afinaSettle($uuid))->toBe(PaymentSettlements::ENDED)
        ->and(afinaUnclearFailures())->toHaveCount(1);
});

it('keeps the remote id of a create answer that comes after the payment ended, without reviving it', function () {
    $ended = null;
    AfinaSilentProvider::$create = static function (PaymentRequest $r) use (&$ended) {
        Carbon::setTestNow(Carbon::now()->addMinutes(10)); // a frozen process: its lease runs out
        $ended = afinaSettle($r->paymentId);

        return afinaUnclearRemote();
    };
    $late = afinaUnclearCheckout();

    expect($ended)->toBe(PaymentSettlements::ENDED)
        ->and($late->status)->toBe('failed')
        ->and($late->result)->toBeNull()
        ->and(afinaFinancePayment($late->paymentId))->toMatchArray(['status' => 'failed', 'remote_payment_id' => 'remote_1', 'failure_code' => 'create_never_arrived'])
        ->and(afinaUnclearFailures())->toHaveCount(1);
});

it('does not revive an ended payment by a late notice, and sends late money to the review', function () {
    $uuid = afinaUnclear();
    afinaSettle($uuid);

    foreach ([FactKind::PENDING, FactKind::APPROVED, FactKind::EXPIRED] as $kind) {
        afinaUnclearFact($uuid, $kind);
        expect(afinaFinancePayment($uuid))->toMatchArray(['status' => 'failed', 'capture_due_at' => null], $kind->value);
    }

    expect(afinaUnclearFact($uuid, FactKind::CAPTURE))->toBe(PaymentJournal::APPLIED)
        ->and(afinaFinancePayment($uuid))->toMatchArray(['status' => 'captured', 'captured_minor' => 5000])
        ->and((new LateCaptures())->openCount())->toBe(1)
        ->and(afinaUnclearFailures())->toHaveCount(1);
});

it('believes a notification that settles the payment while the provider is asked', function () {
    $uuid = afinaUnclear();
    AfinaCreateLookupProvider::$recovery = static function () use ($uuid) {
        afinaUnclearFact($uuid, FactKind::PENDING);

        return Recovery::absent();
    };

    expect(afinaSettle($uuid))->toBe(PaymentSettlements::FOUND)
        ->and(afinaFinancePayment($uuid))->toMatchArray(['status' => 'pending', 'failure_code' => null])
        ->and(DB::table('afina_operations')->value('state'))->toBe('unknown')
        ->and(afinaUnclearFailures())->toBe([]);
});
