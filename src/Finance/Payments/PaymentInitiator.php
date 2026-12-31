<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Addresses\PaymentAddresses;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Contracts\NeedsPayerContact;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PayerContact;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Events\PaymentFailed;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Payments\PaymentSettlements;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opens a remote payment. The payment row and its immutable context are
 * committed first, then the provider is called through the OperationRunner
 * with a key derived from the business intent. A provider that implements
 * RecoversCreate is asked, on a retry, what became of an unknown create, so a
 * timeout never opens a second remote payment. Money is never recorded here:
 * captures arrive only as verified provider facts.
 *
 * An intent has one live attempt. Once that payment has failed (refused by
 * create() or failed by a provider fact), the same intent opens the next attempt
 * under the key `<intent key>:attempt-<n>`; the first keeps the plain key. After
 * $maxFailedAttempts declined or refused attempts (outcome `failure` or `rejected`, never an
 * expired or canceled checkout) within the last $windowMinutes, the intent opens no more
 * (TooManyAttemptsException) and fires `afina.PaymentAttemptRefused` (too_many_attempts).
 *
 * While every order needs an address (Addresses\AddressRule), no new attempt is opened for an order without the payer's
 * complete one (AddressRequiredException). A live attempt goes on as before: the customer may be paying it.
 *
 * A create the provider refuses fails the payment with its error code and publishes
 * one PaymentFailed with outcome `rejected`, like a failure fact does. One a person's lookup proves never arrived
 * (lookUp()) fails it with outcome `canceled`, which the attempts limit does not count.
 */
final class PaymentInitiator
{
    public const SCOPE = 'finance.payment.create';
    /** What every create_operation_key made here starts with. */
    public const KEY = 'afina.payment.create:';
    public const ATTEMPT = ':attempt-';
    private const LEDGER_KINDS = ['deposit', 'final', 'manual'];

    /** Failure outcomes the attempts limit counts: declines and refusals, not abandoned checkouts. */
    public const COUNTED_OUTCOMES = ['failure', PaymentFailed::REJECTED];

    /**
     * @param int $maxFailedAttempts counted failures after which an intent opens no more; 0: no limit
     * @param int $windowMinutes how far back failures count, by their failed_at
     * @param PaymentAddresses|null $addresses checks the payer's address; null: never asked for
     * @param PendingPayments|null $pending asks a ReportsPaymentStatus provider about a payment still waiting for the customer
     */
    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private OperationRunner $runner,
        private EventPublisher $publisher,
        private int $maxFailedAttempts = 5,
        private int $windowMinutes = 1440,
        private ?PendingPayments $pending = null,
        private ?PaymentAddresses $addresses = null,
    ) {
        if ($maxFailedAttempts < 0 || $windowMinutes < 1) {
            throw new \InvalidArgumentException('The failed attempts limit is 0 or more and its window at least a minute.');
        }
    }

    /**
     * @throws TooManyAttemptsException when the intent has failed $maxFailedAttempts times
     * @throws AddressRequiredException when the order has no complete address of the payer and needs one
     */
    public function initiate(PaymentInitiation $in): InitiatedPayment
    {
        $context = $in->context;
        $connection = $this->connections->get($context->connectionId);

        if ($connection->status() !== 'active') {
            throw new FinanceException("Connection {$connection->id()} is not active.");
        }

        if ($connection->accountKeyProvisional()) {
            // Payments copy the account into their frozen context: none before the package bound the real one.
            throw new FinanceException("Connection {$connection->id()} has no bound account yet.");
        }

        // The context is frozen on the order; it must name this exact binding.
        if ($context->environment !== $connection->environment() || $context->accountKey !== $connection->accountKey()) {
            throw new FinanceException('The execution context does not match the connection environment or account.');
        }

        if (!in_array($in->ledgerKind, self::LEDGER_KINDS, true) || $in->money->amount_minor <= 0) {
            throw new FinanceException('A payment needs a positive amount and a ledger kind of deposit, final or manual.');
        }

        // Its payment events name the order by both (payment event contract).
        if ($in->orderLocalId !== '' && $in->commerceSource === '') {
            throw new FinanceException('A payment for an order names its commerce source.');
        }

        $provider = $this->providers->provider($connection->provider());

        if (!$provider->manifest()->supportsCurrency($in->methodCode, $in->money->currency)) {
            throw new FinanceException("Provider {$connection->provider()} does not support {$in->money->currency}" . ($in->methodCode === '' ? '.' : " with {$in->methodCode}."));
        }

        $key = self::KEY . $connection->id() . ':' . hash('sha256', Jcs::encode([
            $in->commerceSource, $in->orderLocalType, $in->orderLocalId, $in->intent,
        ]));
        $payment = $this->open($key, $in, $connection->provider());

        $recovers = $provider instanceof RecoversCreate;
        // Personal data: kept out of the operation body and the payment row, so a changed contact keeps the payment.
        $payer = self::payer($provider, $payment->method_code, $in->payer);
        $build = fn (OperationContext $op): PaymentRequest => $this->paymentRequest($op, $payment, $connection, $in->context, $in->metadata, $payer);
        $answer = null;

        $operation = $this->runner->run(
            self::operationRequest($payment, $connection, $context, $recovers),
            function (OperationContext $op) use ($provider, $build, &$answer): array {
                $answer = $provider->create($build($op));

                return self::outcome($answer);
            },
            $recovers ? fn (OperationContext $op) => self::recovered(($provider->recovery($build($op)))($op)) : null,
        );

        $result = $operation->succeeded() ? PaymentResult::fromArray($operation->result) : null;
        $status = match ($operation->state) {
            OperationState::SUCCEEDED => PaymentStatus::PENDING,
            OperationState::FAILED => PaymentStatus::FAILED,
            OperationState::UNKNOWN => PaymentStatus::UNKNOWN,
            default => PaymentStatus::CREATED,
        };

        // Its lease ran out and the create was settled without this answer: the remote id is kept, so money for it is found.
        $late = $operation->fenced ? $answer?->remotePaymentId : null;

        return new InitiatedPayment($payment->uuid, $this->record($payment->id, $operation->operationId, $status, $result, $operation->error, $late), $operation, $result);
    }

    /**
     * @internal For UnclearCreates: settles the payment's create by the provider's proof, never sending it. The lookup
     * request is built from the stored payment, so it has no metadata and no payer. Only a settled operation is recorded.
     *
     * @return array{0: string, 1: OperationResult, 2: bool} the payment's status, the operation, whether the provider was asked
     */
    public function lookUp(object $payment, ConnectionInterface $connection): array
    {
        $provider = $this->providers->provider($connection->provider());
        $recovers = $provider instanceof RecoversCreate;
        $context = ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR));
        $payer = self::payer($provider, $payment->method_code, null);
        $current = static fn (): string => (string) DB::table('afina_payments')->where('id', $payment->id)->value('status');
        $open = static fn (): bool => in_array($current(), [PaymentStatus::CREATED, PaymentStatus::UNKNOWN], true);
        $asked = false;

        $operation = $this->runner->run(
            self::operationRequest($payment, $connection, $context, $recovers),
            // Reached only by an operation that was never dispatched.
            static fn () => $open() ? throw new OperationRejectedException(PaymentSettlements::NEVER_ARRIVED) : throw new OperationNotSentException('payment_settled'),
            $recovers ? function (OperationContext $op) use ($provider, $payment, $connection, $context, $payer, $open, &$asked): mixed {
                $asked = true;
                $recovery = self::recovered(($provider->recovery($this->paymentRequest($op, $payment, $connection, $context, [], $payer)))($op));

                // Absent would let the runner send the create again.
                return !$recovery instanceof Recovery || $recovery->kind !== Recovery::ABSENT ? $recovery
                    : ($open() ? Recovery::failed(PaymentSettlements::NEVER_ARRIVED) : Recovery::inconclusive('A notification settled the payment meanwhile.'));
            } : null,
        );

        $status = match ($operation->state) {
            OperationState::SUCCEEDED => $this->record($payment->id, $operation->operationId, PaymentStatus::PENDING, PaymentResult::fromArray($operation->result), null),
            OperationState::FAILED => $this->record($payment->id, $operation->operationId, PaymentStatus::FAILED, null, $operation->error),
            default => $current(),
        };

        return [$status, $operation, $asked];
    }

    /** Built from the stored payment only, so the checkout and a person's lookup are the same operation. */
    private static function operationRequest(object $payment, ConnectionInterface $connection, ExecutionContext $context, bool $recovers): OperationRequest
    {
        return new OperationRequest(
            idempotencyKey: $payment->create_operation_key,
            class: OperationClass::FINANCIAL_WRITE,
            body: [
                'payment_id' => $payment->uuid,
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => $payment->currency,
                'order' => [$payment->commerce_source, $payment->order_local_type, $payment->order_local_id],
                'ledger_kind' => $payment->ledger_kind,
                'method_code' => $payment->method_code,
            ],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'payment:' . $payment->uuid,
            actorId: $context->actorId,
            correlationId: $context->correlationId,
            causationId: $context->causationId,
            recovery: $recovers ? RecoveryStrategy::QUERY : RecoveryStrategy::NONE,
        );
    }

    /** @param array<string, mixed> $metadata */
    private function paymentRequest(OperationContext $op, object $payment, ConnectionInterface $connection, ExecutionContext $context, array $metadata, ?PayerContact $payer): PaymentRequest
    {
        return new PaymentRequest(
            $payment->uuid,
            $connection,
            $context,
            $op->operationId,
            $op->idempotencyKey,
            new Money((int) $payment->amount_minor, $payment->currency),
            $payment->commerce_source,
            $payment->order_local_type,
            $payment->order_local_id,
            $payment->ledger_kind,
            $payment->method_code,
            new ScopedCredentials(fn () => $this->connections->credentials($connection->id())),
            $metadata,
            $payer,
        );
    }

    /**
     * Only the contact fields the provider declares for the method, never null once it declares any (an order without
     * a contact gives an empty one); null for a provider that declares none.
     */
    private static function payer(object $provider, string $methodCode, ?PayerContact $payer): ?PayerContact
    {
        if (!$provider instanceof NeedsPayerContact) {
            return null;
        }

        $fields = array_values(array_intersect(PayerContact::FIELDS, $provider->payerContactFields($methodCode)));

        return $fields === [] ? null : ($payer ?? new PayerContact())->only($fields);
    }

    /** What the runner stores for a create() answer: only a usable payment counts as done. */
    private static function outcome(PaymentResult $result): array
    {
        return match ($result->status) {
            OutcomeStatus::REJECTED => throw new OperationRejectedException($result->errorCode ?? 'rejected'),
            // Ambiguous: the runner keeps it unknown instead of failing it.
            OutcomeStatus::UNKNOWN => throw new \RuntimeException('Provider outcome unknown.'),
            default => $result->toArray(),
        };
    }

    /** A found remote payment is judged like a create() answer, so an expired one fails instead of succeeding. */
    private static function recovered(mixed $recovery): mixed
    {
        if (!$recovery instanceof Recovery || $recovery->kind !== Recovery::FOUND) {
            return $recovery; // the runner rejects anything that is not a Recovery
        }

        $result = PaymentResult::fromArray(is_array($recovery->result) ? $recovery->result : []);

        return match ($result->status) {
            OutcomeStatus::REJECTED => Recovery::failed($result->errorCode ?? 'rejected'),
            OutcomeStatus::UNKNOWN => Recovery::inconclusive('Provider outcome unknown.'),
            default => Recovery::found($result->toArray()),
        };
    }

    /** Finds the live attempt of this intent or creates the next one, committed before any network call. */
    private function open(string $key, PaymentInitiation $in, string $provider): object
    {
        $latestOf = static fn (): ?object => DB::table('afina_payments')
            ->where(static fn ($q) => $q->where('create_operation_key', $key)->orWhere('create_operation_key', 'like', $key . self::ATTEMPT . '%'))
            ->orderByDesc('id')
            ->first();
        $latest = $latestOf();

        if ($latest !== null && $latest->status === PaymentStatus::PENDING) {
            $this->refresh($this->sameIntent($latest, $in));
            // Even when this refresh changed nothing: a notification may have failed it, or another retry replaced it meanwhile.
            $latest = $latestOf();
        }

        if ($latest !== null && $latest->status !== PaymentStatus::FAILED) {
            return $this->sameIntent($latest, $in);
        }

        if ($latest !== null && $this->maxFailedAttempts > 0) {
            $failed = DB::table('afina_payments')
                ->where(static fn ($q) => $q->where('create_operation_key', $key)->orWhere('create_operation_key', 'like', $key . self::ATTEMPT . '%'))
                ->where('status', PaymentStatus::FAILED)
                ->whereIn('failure_outcome', self::COUNTED_OUTCOMES)
                ->where('failed_at', '>=', Carbon::now()->subMinutes($this->windowMinutes)->setTimezone('UTC')->format('Y-m-d H:i:s.v'))
                ->count();

            if ($failed >= $this->maxFailedAttempts) {
                SoftEvents::paymentAttemptRefused('too_many_attempts', $in->orderLocalId, $in->methodCode);

                throw new TooManyAttemptsException("This payment intent failed {$failed} times in {$this->windowMinutes} minutes; no further attempt is opened.");
            }
        }

        if ($in->orderLocalId !== '' && $this->addresses !== null) {
            $missing = $this->addresses->missing(new OrderIdentity($in->context->environment, $in->commerceSource, $in->orderLocalId, $in->orderLocalType), $in->billingAddress);

            if ($missing !== []) {
                throw new AddressRequiredException($missing);
            }
        }

        $attempt = $latest === null ? 1 : self::attempt($key, $latest->create_operation_key) + 1;
        $key = $attempt === 1 ? $key : $key . self::ATTEMPT . $attempt;
        $now = Carbon::now();

        try {
            DB::table('afina_payments')->insert([
                'uuid' => (string) Str::uuid(),
                'connection_id' => $in->context->connectionId,
                'provider' => $provider,
                'account_key' => $in->context->accountKey,
                'environment' => $in->context->environment,
                'collection_owner' => $in->context->collectionOwner,
                'commerce_source' => $in->commerceSource,
                'order_local_type' => $in->orderLocalType,
                'order_local_id' => $in->orderLocalId,
                'context' => Jcs::encode($in->context->toArray()),
                'amount_minor' => $in->money->amount_minor,
                'currency' => $in->money->currency,
                'ledger_kind' => $in->ledgerKind,
                'method_code' => $in->methodCode,
                'status' => PaymentStatus::CREATED,
                'create_operation_key' => $key,
                'updated_at' => $now,
            ] + RowTimes::at('afina_payments', 'created_at', $now, true));
        } catch (UniqueConstraintViolationException) {
            // A concurrent request for the same intent won; use its row.
        }

        return $this->sameIntent(DB::table('afina_payments')->where('create_operation_key', $key)->first(), $in);
    }

    /**
     * A retry of an intent whose payment still waits for the customer asks a ReportsPaymentStatus provider first
     * (at most once a minute), so a checkout the provider reports expired or canceled is replaced by the next
     * attempt instead of handing out a dead one. A payment the customer finished (`processing`) is never asked here.
     */
    private function refresh(object $latest): void
    {
        if ($this->pending === null || ($latest->pending_stage ?? null) !== PaymentStatus::AWAITING_CUSTOMER) {
            return;
        }

        // The later moment: a checkout that may still be young is not replaced.
        $created = EventTime::fixed($latest, 'created_at', EventTime::LATER);

        if ($created !== null && $created <= Carbon::now()->subMinutes($this->pending->firstAfterMinutes())) {
            $this->pending->refresh((string) $latest->uuid, 60);
        }
    }

    private static function attempt(string $key, string $attemptKey): int
    {
        return $attemptKey === $key ? 1 : (int) substr($attemptKey, strlen($key . self::ATTEMPT));
    }

    private function sameIntent(object $payment, PaymentInitiation $in): object
    {
        if ((int) $payment->amount_minor !== $in->money->amount_minor || $payment->currency !== $in->money->currency
            || $payment->ledger_kind !== $in->ledgerKind || $payment->method_code !== $in->methodCode) {
            throw new FinanceException('This payment intent was already opened with different arguments.');
        }

        return $payment;
    }

    private function record(int $paymentId, string $operationId, string $status, ?PaymentResult $result, ?string $error, ?string $lateRemote = null): string
    {
        return DB::transaction(function () use ($paymentId, $operationId, $status, $result, $error, $lateRemote) {
            $payment = DB::table('afina_payments')->where('id', $paymentId)->lockForUpdate()->first();
            $next = PaymentStatus::advance($payment->status, $status);
            // A failure the provider proved before this create answer arrived stays: the answer never revives it.
            $next = $payment->failure_fact_id !== null && $next === PaymentStatus::PENDING ? $payment->status : $next;
            $remote = $payment->remote_payment_id ?? $result?->remotePaymentId ?? $lateRemote;
            $now = Carbon::now();
            // Read from the operation, not from the caller: after a crash the buyer's next checkout may record it.
            $code = self::failureCode($error);
            $never = $code === PaymentSettlements::NEVER_ARRIVED;
            $outcome = $never ? FactKind::CANCELED->value : PaymentFailed::REJECTED;
            $failure = $next === PaymentStatus::FAILED && $payment->failure_code === null
                ? ['failure_code' => $code, 'failure_outcome' => $outcome, 'failed_at' => $now->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.v')]
                    // Proven and told to a person: as after a failure fact, no late pending or approved notice revives it.
                    + ($never ? ['failure_fact_id' => PaymentSettlements::NEVER_ARRIVED . ':' . $payment->uuid] : [])
                : [];
            // Only when it becomes pending now: a pending fact that landed first already set processing,
            // and a payment pending before the stage existed may have its mandate submitted already.
            $stage = $next === PaymentStatus::PENDING && $payment->status !== PaymentStatus::PENDING && ($payment->pending_stage ?? null) === null
                ? ['pending_stage' => PaymentStatus::AWAITING_CUSTOMER] : [];
            $event = $failure === [] ? null : PaymentFailed::rejected($payment, $failure['failure_code'],
                ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR))->withCausation($operationId),
                IntegrationEvent::newId(), Timestamp::format($now), $outcome);

            DB::table('afina_payments')->where('id', $paymentId)->update([
                'status' => $next,
                'remote_payment_id' => $remote,
                'create_operation_id' => $operationId,
                'version' => (int) $payment->version + ($next !== $payment->status || $remote !== $payment->remote_payment_id || $stage !== [] ? 1 : 0),
                'updated_at' => $now,
            ] + $failure + $stage);

            if ($event !== null) {
                $this->publisher->publish($event);
            }

            return $next;
        });
    }

    /** The provider's error code of a refused create, e.g. `invalid_return_url`, from the stored operation error. */
    private static function failureCode(?string $error): string
    {
        // The runner stores "<exception class>: <message>"; anything but a bare code is not kept.
        $code = preg_replace('/^[A-Za-z][A-Za-z0-9]*: /', '', (string) $error);

        return preg_match(ProviderFact::REASON, $code) ? $code : 'rejected';
    }
}
