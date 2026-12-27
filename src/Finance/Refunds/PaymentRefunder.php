<?php

namespace Elcreator\aFina\Finance\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentLine;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\BestEffortLog;
use Elcreator\aFina\Finance\Contracts\Refundable;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\OperationTimes;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Returns captured money through the provider (Finance spec section 8.2).
 *
 * 1. Checks the manager's `afina_refund`, the connection, the provider's refund capability,
 *    test/live and the currency, before anything is stored.
 * 2. Under the payment row lock, reserves the amount in afina_refunds (`requested`) and commits:
 *    the capture minus every requested, pending, unknown and confirmed refund of it is what may
 *    still go back, so a second request never takes the same money while the first is unclear.
 * 3. Calls refund() through the OperationRunner, once per key. A timeout after sending is
 *    `unknown` and keeps the reservation; the same key, or recover(), asks findRefund().
 * 4. A confirmed answer goes through PaymentJournal as a REFUND fact, the same path a webhook
 *    takes, so the answer, a webhook that came first and a later lookup give one journal row.
 *
 * Only a definitive answer releases the reservation (`failed`): a rejection, a lookup proving the
 * request never arrived, a REFUND_FAILED fact, or an operation recovery found never dispatched.
 * The provider is never called a second time for one key.
 *
 * A provider refund id links to one refund only. An answer naming one that another refund of the
 * payment holds records nothing: the refund becomes `unknown` with RECORDED_ELSEWHERE and keeps its
 * amount until findRefund() answers RefundResult::recordedElsewhere(), which releases it once aFina
 * sees that id held by the other refund.
 */
final class PaymentRefunder
{
    public const SCOPE = 'finance.payment.refund';

    /** Error codes of a released reservation: the operation was never sent, or the provider never got it. */
    public const NOT_DISPATCHED = 'not_dispatched';
    public const NOT_RECEIVED = 'not_received';
    /** Error code of a refund whose provider answer names a provider refund recorded under another refund. */
    public const RECORDED_ELSEWHERE = RefundResult::RECORDED_ELSEWHERE;
    /** Error code of a refund the provider reported pending (not sent by aFina) that stayed pending past its life. */
    public const PROVIDER_PENDING_EXPIRED = 'provider_pending_expired';

    /** @var \Closure(string): bool */
    private \Closure $permitted;

    /**
     * @param (\Closure(string): bool)|null $permitted whether the current principal holds a permission; default: the signed-in manager
     * @param int $staleSeconds after how long recover() releases a reservation whose refund was never dispatched
     * @param int $recoverMaxMinutes longest pause recover() makes between lookups of one refund that keep changing nothing
     * @param int $providerPendingMaxDays after how many days recover() hands a refund the provider reported pending, and that
     *        aFina did not send, to the operator as `unknown` (PROVIDER_PENDING_EXPIRED); it keeps its amount
     */
    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private OperationRunner $runner,
        private PaymentJournal $journal,
        ?\Closure $permitted = null,
        private int $staleSeconds = 900,
        private int $recoverMaxMinutes = 360,
        private int $providerPendingMaxDays = 30,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        $this->recoverMaxMinutes = max(1, $recoverMaxMinutes);
        $this->providerPendingMaxDays = max(1, $providerPendingMaxDays);
        // The current manager session's own grant; refund is never implied by a role default.
        $this->permitted = $permitted ?? static fn (string $permission): bool => (int) evo()->getLoginUserID('mgr') > 0
            && (bool) evo()->hasPermission($permission, 'mgr');
    }

    /** @var list<\Closure(object): array<string, int>> */
    private array $outside = [];

    /**
     * A package tells what was refunded outside aFina and recorded by a person, and the provider has not reported yet,
     * such as a refund made in the provider's dashboard and recorded in the shop: minor units by the capture's provider
     * fact id, for an `afina_payments` row. It is taken off what aFina lets refund, so the money is not returned twice.
     *
     * @param \Closure(object): array<string, int> $refunded
     */
    public function countOutside(\Closure $refunded): void
    {
        $this->outside[] = $refunded;
    }

    /** @throws RefundRefusedException before anything is reserved or sent */
    public function refund(RefundInstruction $in): RefundOutcome
    {
        if (!($this->permitted)(Permissions::REFUND)) {
            throw new RefundRefusedException(RefundRefusedException::PERMISSION_DENIED);
        }

        $payment = DB::table('afina_payments')->where('uuid', $in->paymentId)->first()
            ?? throw new RefundRefusedException(RefundRefusedException::PAYMENT_NOT_FOUND);

        // Internal sources (gift cards) have no connection and refund through their own package.
        if ($payment->connection_id === '' || $payment->collection_owner !== 'afina') {
            throw new RefundRefusedException(RefundRefusedException::NOT_REFUNDABLE);
        }

        // A renewal paid by notification is refunded as the order of its period, so that order must be known first.
        if (SubscriptionInvoices::isHeld((int) $payment->id)) {
            throw new RefundRefusedException(RefundRefusedException::ALLOCATION_PENDING);
        }

        $connection = $this->connection($payment);

        if ($in->environment !== null && $in->environment !== $payment->environment) {
            throw new RefundRefusedException(RefundRefusedException::ENVIRONMENT_MISMATCH);
        }

        $provider = $this->providers->refundProvider($connection->provider())
            ?? throw new RefundRefusedException(RefundRefusedException::REFUND_UNSUPPORTED);

        if ($in->money->currency !== $payment->currency) {
            throw new RefundRefusedException(RefundRefusedException::CURRENCY_MISMATCH);
        }

        $key = 'afina.payment.refund:' . $connection->id() . ':' . hash('sha256', Jcs::encode([$payment->uuid, $in->idempotencyKey]));
        $row = $this->reserve((int) $payment->id, $in, $key, $this->providers->manifest($connection->provider())->supportsPartialRefund());

        if (RefundStatus::isFinal($row->status)) {
            return self::outcome($row);
        }

        return $this->execute($row, $payment, $connection, $provider);
    }

    /**
     * Moves uncertain refunds on without ever dispatching one: `unknown` ones by findRefund(), `pending`
     * ones by findRefund() as well (until their fact arrives), and `requested` ones older than the stale
     * time by their operation: settled if it finished, released if it was never dispatched. An `unknown`
     * one whose answer was recorded elsewhere is looked up again too, since its operation has finished.
     *
     * A refund whose lookup changed nothing waits before the next one: 1 minute, then twice as long each
     * time up to $recoverMaxMinutes; a change of status starts over. Never-looked-at refunds come first,
     * then the longest due, so refunds that stay unclear cannot crowd the others out of $limit.
     *
     * A refund the provider reported pending that aFina did not send is never looked up (the provider holds no
     * request of aFina for it); once it is older than $providerPendingMaxDays it becomes `unknown` with
     * PROVIDER_PENDING_EXPIRED for the operator, still reserved, and its outcome fact still settles it. Those count
     * against $limit first.
     *
     * @return int refunds that changed status
     */
    public function recover(int $limit = 50): int
    {
        $now = Carbon::now();
        [$looked, $expired] = $this->expireProviderPending($now, $limit);
        // One budget for the run: provider pending refunds looked at count against $limit.
        $limit -= $looked;

        if ($limit <= 0) {
            return $expired;
        }

        $stale = $now->copy()->subSeconds($this->staleSeconds);
        $rows = DB::table('afina_refunds')
            ->whereNotNull('idempotency_key')
            ->where(static fn ($q) => $q->whereIn('status', [RefundStatus::UNKNOWN, RefundStatus::PENDING])
                ->orWhere(static fn ($q) => $q->where('status', RefundStatus::REQUESTED)->where('updated_at', '<', $stale)))
            ->where(static fn ($q) => $q->whereNull('recover_next_at')->orWhere('recover_next_at', '<=', $now))
            ->orderByRaw('CASE WHEN recover_next_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('recover_next_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
        $changed = 0;

        foreach ($rows as $row) {
            try {
                $moved = $this->recoverRow($row);
            } catch (\Throwable $e) {
                BestEffortLog::warning($this->logger, 'aFina could not recover a refund; it is asked again later.', ['refund_id' => $row->uuid, 'exception' => $e::class]);
                $moved = false; // stays reserved; asked again after the pause
            }

            if ($moved) {
                $changed++;
            } else {
                $this->postpone($row);
            }
        }

        return $changed + $expired;
    }

    /**
     * Provider-origin pending refunds past their life become `unknown` for the operator; their amount stays reserved.
     *
     * @return array{int, int} refunds looked at and refunds that changed
     */
    private function expireProviderPending(Carbon $now, int $limit): array
    {
        // A day is 24 hours, whatever the clocks do. The second: the seconds of a refund are rounded down, and it never expires early.
        $before = $now->copy()->utc()->subDays($this->providerPendingMaxDays)->subSecond();
        $pending = DB::table('afina_refunds')->whereNull('idempotency_key')->where('status', RefundStatus::PENDING);
        $ids = RowTimes::until($pending, 'afina_refunds', 'created_at', $before)->orderBy('id')->limit($limit)->pluck('id');
        $changed = 0;

        foreach ($ids as $id) {
            $changed += DB::table('afina_refunds')->where('id', $id)->whereNull('idempotency_key')->where('status', RefundStatus::PENDING)
                ->update(['status' => RefundStatus::UNKNOWN, 'error_code' => self::PROVIDER_PENDING_EXPIRED, 'updated_at' => $now] + RefundStatus::RECOVER_RESET);
        }

        return [count($ids), $changed];
    }

    /** The next lookup of a refund whose last one changed nothing; a row that moved meanwhile keeps its reset. */
    private function postpone(object $row): void
    {
        $attempts = (int) $row->recover_attempts + 1;
        $minutes = min($this->recoverMaxMinutes, 2 ** min($attempts - 1, 20));

        DB::table('afina_refunds')->where('id', $row->id)->where('status', $row->status)
            ->update(['recover_attempts' => $attempts, 'recover_next_at' => Carbon::now()->addMinutes($minutes)]);
    }

    private function recoverRow(object $row): bool
    {
        $payment = DB::table('afina_payments')->where('id', $row->payment_id)->first();
        $connection = $this->connections->get($payment->connection_id);
        $provider = $this->providers->refundProvider($connection->provider());

        if ($provider === null) {
            return false; // uninstalled provider package: it waits, reserved
        }

        // The provider answered already (its operation finished), so its refund is looked up directly.
        if ($row->status === RefundStatus::PENDING || ($row->status === RefundStatus::UNKNOWN && $row->error_code === self::RECORDED_ELSEWHERE)) {
            $operation = DB::table('afina_operations')->where('id', (string) $row->operation_id)->first();
            $found = $provider->findRefund($this->request($row, $payment, $connection, (string) $row->operation_id, (string) $row->idempotency_key,
                $operation === null ? null : OperationTimes::createdAt($operation), $operation === null ? null : OperationTimes::lastDispatchedAt($operation)));

            return match (true) {
                $found?->status === OutcomeStatus::CONFIRMED => $this->confirm($row, $payment, $connection, $found),
                $found?->isRecordedElsewhere() => $this->heldElsewhere($row, $payment, $found)
                    && $this->mark($row->id, RefundStatus::FAILED, ['error_code' => self::RECORDED_ELSEWHERE]),
                $found?->status === OutcomeStatus::REJECTED => $this->mark($row->id, RefundStatus::FAILED, ['error_code' => $found->errorCode]),
                $found?->status === OutcomeStatus::PENDING => $this->pending($row, $payment, $connection, $found),
                default => false,
            };
        }

        // A guard instead of the effect: the runner calls it only for an operation never sent, and
        // failing it under the runner's lease makes sure nobody dispatches that key afterwards.
        $operation = $this->runner->run(
            $this->operationRequest($row, $payment, $connection),
            static fn () => throw new OperationRejectedException(self::NOT_DISPATCHED),
            fn (OperationContext $op) => $this->recovered($row, $payment, $provider->findRefund($this->request($row, $payment, $connection, $op->operationId,
                $op->idempotencyKey, $op->createdAt, $op->lastDispatchedAt))),
        );

        $before = $row->status;

        return $this->settle($row, $payment, $connection, $operation)->status !== $before;
    }

    private function connection(object $payment): Connection
    {
        try {
            $connection = $this->connections->get($payment->connection_id);
        } catch (ConnectionException) {
            throw new RefundRefusedException(RefundRefusedException::CONNECTION_UNAVAILABLE);
        }

        if ($connection->status() !== 'active') {
            throw new RefundRefusedException(RefundRefusedException::CONNECTION_UNAVAILABLE);
        }

        // The context frozen on the payment must still name this exact binding.
        if ($connection->environment() !== $payment->environment || $connection->accountKey() !== $payment->account_key) {
            throw new RefundRefusedException(RefundRefusedException::ENVIRONMENT_MISMATCH);
        }

        return $connection;
    }

    /** The refund of this key, or a new reservation; committed before any network call. */
    private function reserve(int $paymentId, RefundInstruction $in, string $key, bool $partial): object
    {
        return DB::transaction(function () use ($paymentId, $in, $key, $partial) {
            $payment = DB::table('afina_payments')->where('id', $paymentId)->lockForUpdate()->first();
            $captures = DB::table('afina_transactions')->where('payment_id', $paymentId)->where('type', FactKind::CAPTURE->value);
            $named = $in->captureRef !== null ? (clone $captures)->where('provider_fact_id', $in->captureRef)->first() : null;
            // Looked up before the capture is resolved: a later capture must not turn a replay into CAPTURE_REQUIRED.
            $existing = DB::table('afina_refunds')->where('idempotency_key', $key)->first();

            if ($existing !== null) {
                if ((int) $existing->payment_id !== $paymentId || ($in->captureRef !== null && $existing->parent_fact_id !== $named?->fact_id)
                    || (int) $existing->amount_minor !== $in->money->amount_minor || $existing->currency !== $in->money->currency
                    || $existing->reason !== $in->reason || ($existing->lines ?? null) !== self::encodeLines($in->lines)) {
                    throw new RefundRefusedException(RefundRefusedException::CONFLICT);
                }

                return $existing;
            }

            $capture = $in->captureRef !== null ? $named : ((clone $captures)->count() === 1 ? (clone $captures)->first() : null);

            if ($capture === null) {
                throw new RefundRefusedException(RefundRefusedException::CAPTURE_REQUIRED);
            }

            if ($in->guard !== null) {
                ($in->guard)();
            }

            if (!$partial && $in->money->amount_minor !== (int) $capture->amount_minor) {
                throw new RefundRefusedException(RefundRefusedException::PARTIAL_UNSUPPORTED);
            }

            $reserving = DB::table('afina_refunds')->where('payment_id', $paymentId)->whereIn('status', RefundStatus::RESERVING);
            $ofCapture = (int) (clone $reserving)->where('parent_fact_id', $capture->fact_id)->sum('amount_minor');
            $ofPayment = (int) (clone $reserving)->sum('amount_minor');

            foreach ($this->outside as $refunded) {
                $held = $refunded($payment);
                $ofCapture += max(0, (int) ($held[(string) $capture->provider_fact_id] ?? 0));
                $ofPayment += array_sum(array_map(static fn ($minor) => max(0, (int) $minor), $held));
            }

            if ($in->money->amount_minor > (int) $capture->amount_minor - $ofCapture
                || $in->money->amount_minor > (int) $payment->captured_minor - $ofPayment) {
                throw new RefundRefusedException(RefundRefusedException::EXCEEDS_REFUNDABLE);
            }

            $now = Carbon::now();
            DB::table('afina_refunds')->insert([
                'uuid' => (string) Str::uuid(),
                'payment_id' => $paymentId,
                'parent_fact_id' => $capture->fact_id,
                'amount_minor' => $in->money->amount_minor,
                'currency' => $in->money->currency,
                'status' => RefundStatus::REQUESTED,
                'reason' => $in->reason,
                'actor' => $in->actorId,
                'idempotency_key' => $key,
                'request_key' => $in->idempotencyKey,
                'lines' => self::encodeLines($in->lines),
                'updated_at' => $now,
            ] + RowTimes::at('afina_refunds', 'created_at', $now, true));

            return DB::table('afina_refunds')->where('idempotency_key', $key)->first();
        });
    }

    private function execute(object $row, object $payment, Connection $connection, Refundable $provider): RefundOutcome
    {
        $operation = $this->runner->run(
            $this->operationRequest($row, $payment, $connection),
            fn (OperationContext $op) => self::answer($provider->refund($this->request($row, $payment, $connection, $op->operationId, $op->idempotencyKey,
                $op->createdAt, $op->lastDispatchedAt))),
            fn (OperationContext $op) => $this->recovered($row, $payment, $provider->findRefund($this->request($row, $payment, $connection, $op->operationId,
                $op->idempotencyKey, $op->createdAt, $op->lastDispatchedAt))),
        );

        return $this->settle($row, $payment, $connection, $operation);
    }

    /** Built from the stored refund only, so a replay of the key hashes the same. */
    private function operationRequest(object $row, object $payment, Connection $connection): OperationRequest
    {
        $context = self::context($payment);

        return new OperationRequest(
            idempotencyKey: (string) $row->idempotency_key,
            class: OperationClass::FINANCIAL_WRITE,
            body: [
                'refund_id' => $row->uuid,
                'payment_id' => $payment->uuid,
                'parent_fact_id' => $row->parent_fact_id,
                'amount_minor' => (int) $row->amount_minor,
                'currency' => $row->currency,
                'reason' => (string) $row->reason,
            ],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'refund:' . $row->uuid,
            actorId: $row->actor,
            correlationId: $context->correlationId,
            causationId: 'refund:' . $row->uuid,
            recovery: RecoveryStrategy::QUERY,
        );
    }

    private function request(
        object $row,
        object $payment,
        Connection $connection,
        string $operationId,
        string $key,
        ?\DateTimeImmutable $createdAt,
        ?\DateTimeImmutable $lastDispatchedAt,
    ): RefundRequest {
        $capture = DB::table('afina_transactions')->where('fact_id', $row->parent_fact_id)->first();

        return new RefundRequest(
            $row->uuid,
            $payment->uuid,
            $connection,
            self::context($payment)->withActor($row->actor),
            $operationId,
            $key,
            (string) $payment->remote_payment_id,
            (string) $capture->provider_fact_id,
            new Money((int) $row->amount_minor, $row->currency),
            (string) $row->reason,
            new ScopedCredentials(fn () => $this->connections->credentials($connection->id())),
            $createdAt,
            $lastDispatchedAt,
            self::recordedRefundRefs($row),
            self::lines($row),
        );
    }

    /** @param list<PaymentLine> $lines */
    private static function encodeLines(array $lines): ?string
    {
        return $lines === [] ? null : json_encode(array_map(static fn (PaymentLine $l) => $l->toArray(), $lines), JSON_THROW_ON_ERROR);
    }

    /**
     * @internal The order lines a refund row names (afina_refunds.lines); empty when it names none.
     * @return list<PaymentLine>
     */
    public static function lines(object $row): array
    {
        $lines = isset($row->lines) && $row->lines !== '' ? json_decode((string) $row->lines, true, 16, JSON_THROW_ON_ERROR) : [];

        return array_map(static fn (array $l) => PaymentLine::fromArray($l), $lines);
    }

    /** @return list<string> provider ids of the payment's other refunds that hold their amount */
    private static function recordedRefundRefs(object $row): array
    {
        return DB::table('afina_refunds')->where('payment_id', $row->payment_id)->where('id', '!=', $row->id)
            ->whereIn('status', RefundStatus::RESERVING)->whereNotNull('provider_refund_id')
            ->orderBy('id')->pluck('provider_refund_id')->map(static fn ($ref) => (string) $ref)->values()->all();
    }

    /** What the runner stores for a refund() answer; a rejection fails the operation, ambiguity keeps it unknown. */
    private static function answer(RefundResult $result): array
    {
        return match ($result->status) {
            OutcomeStatus::REJECTED => throw new OperationRejectedException($result->errorCode ?? 'rejected'),
            OutcomeStatus::UNKNOWN => throw new \RuntimeException('Provider refund outcome unknown.'),
            default => $result->toArray(),
        };
    }

    /**
     * A lookup's answer. Never Recovery::absent(): that would send refund() again for the same key.
     * Not received is final instead, and the next request with a new key may refund. Recorded elsewhere
     * is final only when aFina holds that provider refund under another refund of the payment.
     */
    private function recovered(object $row, object $payment, ?RefundResult $found): Recovery
    {
        return match (true) {
            $found === null => Recovery::failed(self::NOT_RECEIVED),
            $found->isRecordedElsewhere() => $this->heldElsewhere($row, $payment, $found)
                ? Recovery::failed(self::RECORDED_ELSEWHERE) : Recovery::inconclusive('Provider refund recorded elsewhere is not held here.'),
            $found->status === OutcomeStatus::REJECTED => Recovery::failed($found->errorCode ?? 'rejected'),
            $found->status === OutcomeStatus::UNKNOWN => Recovery::inconclusive('Provider refund outcome unknown.'),
            default => Recovery::found($found->toArray()),
        };
    }

    /** Whether another refund of the same payment holds the provider refund of a recordedElsewhere() answer and keeps its amount. */
    private function heldElsewhere(object $row, object $payment, RefundResult $found): bool
    {
        $claim = RefundClaims::holder((string) $payment->connection_id, (string) $found->providerRefundId);

        return $claim !== null && $claim->refund_uuid !== $row->uuid && (int) $claim->payment_id === (int) $row->payment_id
            && DB::table('afina_refunds')->where('uuid', $claim->refund_uuid)->where('payment_id', $row->payment_id)
                ->whereIn('status', RefundStatus::RESERVING)->exists();
    }

    /** Brings the refund row in line with its operation; safe to repeat. */
    private function settle(object $row, object $payment, Connection $connection, OperationResult $operation): RefundOutcome
    {
        if ($row->operation_id === null) {
            DB::table('afina_refunds')->where('id', $row->id)->whereNull('operation_id')->update(['operation_id' => $operation->operationId]);
        }

        match ($operation->state) {
            OperationState::SUCCEEDED => $this->succeeded($row, $payment, $connection, RefundResult::fromArray((array) $operation->result)),
            OperationState::FAILED => $this->mark($row->id, RefundStatus::FAILED, ['error_code' => self::errorCode($operation->error)]),
            OperationState::UNKNOWN => $this->mark($row->id, RefundStatus::UNKNOWN),
            // Running under someone's lease, or recorded but not sent yet: stays reserved as requested.
            default => false,
        };

        return self::outcome(DB::table('afina_refunds')->where('id', $row->id)->first());
    }

    private function succeeded(object $row, object $payment, Connection $connection, RefundResult $result): bool
    {
        return $result->status === OutcomeStatus::CONFIRMED
            ? $this->confirm($row, $payment, $connection, $result)
            : $this->pending($row, $payment, $connection, $result);
    }

    /** The confirmed answer as a REFUND fact, deduplicated with webhooks and lookups by the provider refund id. */
    private function confirm(object $row, object $payment, Connection $connection, RefundResult $result): bool
    {
        return $this->journal($row, $connection, $this->fact(FactKind::REFUND, $row, $payment, $result, (string) $result->refundedAt));
    }

    /** A pending answer with the provider's refund id goes through the journal as well, which links that id to this refund only. */
    private function pending(object $row, object $payment, Connection $connection, RefundResult $result): bool
    {
        if ($result->providerRefundId === null) {
            return $this->mark($row->id, RefundStatus::PENDING);
        }

        // A pending refund has no provider time yet; the journal stores none for it.
        return $this->journal($row, $connection, $this->fact(FactKind::REFUND_PENDING, $row, $payment, $result, Timestamp::format(Carbon::now())));
    }

    private function fact(FactKind $kind, object $row, object $payment, RefundResult $result, string $at): ProviderFact
    {
        $capture = DB::table('afina_transactions')->where('fact_id', $row->parent_fact_id)->first();

        return new ProviderFact(
            $kind,
            (string) $result->providerRefundId,
            (string) ($payment->remote_payment_id ?? $payment->uuid),
            $payment->uuid,
            new Money((int) $row->amount_minor, $row->currency),
            $at,
            $payment->method_code,
            array_filter($result->evidence, static fn ($v) => is_scalar($v) || $v === null),
            refundRef: $row->uuid,
            captureRef: $capture?->provider_fact_id,
            fees: $kind === FactKind::REFUND ? $result->fees : [],
        );
    }

    /** @return bool whether the refund changed */
    private function journal(object $row, Connection $connection, ProviderFact $fact): bool
    {
        try {
            $applied = DB::transaction(fn () => $this->journal->apply($connection, $fact, 'refund:' . $row->uuid), 3);
        } catch (QuarantineException $e) {
            // Another refund holds this provider refund: nothing is recorded for this one, it stays reserved for an operator.
            if ($e->claimedBy !== null) {
                return $this->recordedElsewhere($row->id);
            }

            // Confirmed by the provider but not safe to journal: it stays reserved for an operator.
            return $this->mark($row->id, RefundStatus::UNKNOWN, ['error_code' => $e->reason]);
        }

        return $fact->kind === FactKind::REFUND || $applied === PaymentJournal::APPLIED;
    }

    /** `unknown` with RECORDED_ELSEWHERE, from requested or pending too, so recover() looks its refund up again; never out of a final status. */
    private function recordedElsewhere(int|string $id): bool
    {
        return DB::transaction(function () use ($id) {
            $row = DB::table('afina_refunds')->where('id', $id)->lockForUpdate()->first();

            if (RefundStatus::isFinal($row->status) || ($row->status === RefundStatus::UNKNOWN && $row->error_code === self::RECORDED_ELSEWHERE)) {
                return false;
            }

            DB::table('afina_refunds')->where('id', $id)->update(['status' => RefundStatus::UNKNOWN, 'error_code' => self::RECORDED_ELSEWHERE,
                'updated_at' => Carbon::now()] + ($row->status === RefundStatus::UNKNOWN ? [] : RefundStatus::RECOVER_RESET));

            return $row->status !== RefundStatus::UNKNOWN;
        }, 3); // same deadlock retry as mark(): the provider has already answered
    }

    /** Moves the row forward only (see RefundStatus::advance), under its lock. */
    private function mark(int|string $id, string $status, array $extra = []): bool
    {
        return DB::transaction(function () use ($id, $status, $extra) {
            $row = DB::table('afina_refunds')->where('id', $id)->lockForUpdate()->first();
            $next = RefundStatus::advance($row->status, $status);
            $extra = array_filter($extra, static fn ($v) => $v !== null);

            if ($next === $row->status && array_diff_assoc($extra, (array) $row) === []) {
                return false;
            }

            DB::table('afina_refunds')->where('id', $id)->update(['status' => $next, 'updated_at' => Carbon::now()]
                + ($next === $row->status && RefundStatus::isFinal($next) ? [] : $extra)
                + ($next === $row->status ? [] : RefundStatus::RECOVER_RESET));

            return $next !== $row->status;
        }, 3); // retried on a deadlock like the journal write: it runs after the provider answered
    }

    private static function context(object $payment): ExecutionContext
    {
        return ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR));
    }

    /** The provider's code from the stored operation error ("<exception class>: <code>" or a bare recovery reason). */
    private static function errorCode(?string $error): string
    {
        $code = preg_replace('/^[A-Za-z][A-Za-z0-9]*: /', '', (string) $error);

        return preg_match(ProviderFact::REASON, $code) ? $code : 'rejected';
    }

    private static function outcome(object $row): RefundOutcome
    {
        return new RefundOutcome(
            $row->uuid,
            $row->status,
            (int) $row->amount_minor,
            $row->currency,
            $row->provider_refund_id,
            $row->error_code,
            $row->operation_id,
        );
    }
}
