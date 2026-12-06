<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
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
 */
final class PaymentInitiator
{
    public const SCOPE = 'finance.payment.create';
    private const LEDGER_KINDS = ['deposit', 'final', 'manual'];

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private OperationRunner $runner,
    ) {
    }

    public function initiate(PaymentInitiation $in): InitiatedPayment
    {
        $context = $in->context;
        $connection = $this->connections->get($context->connectionId);

        if ($connection->status() !== 'active') {
            throw new FinanceException("Connection {$connection->id()} is not active.");
        }

        // The context is frozen on the order; it must name this exact binding.
        if ($context->environment !== $connection->environment() || $context->accountKey !== $connection->accountKey()) {
            throw new FinanceException('The execution context does not match the connection environment or account.');
        }

        if (!in_array($in->ledgerKind, self::LEDGER_KINDS, true) || $in->money->amount_minor <= 0) {
            throw new FinanceException('A payment needs a positive amount and a ledger kind of deposit, final or manual.');
        }

        $provider = $this->providers->provider($connection->provider());
        $currencies = $provider->manifest()->currencies;

        if ($currencies !== [] && !in_array($in->money->currency, $currencies, true)) {
            throw new FinanceException("Provider {$connection->provider()} does not support {$in->money->currency}.");
        }

        $key = 'afina.payment.create:' . $connection->id() . ':' . hash('sha256', Jcs::encode([
            $in->commerceSource, $in->orderLocalType, $in->orderLocalId, $in->intent,
        ]));
        $payment = $this->open($key, $in, $connection->provider());

        $recovers = $provider instanceof RecoversCreate;
        $request = new OperationRequest(
            idempotencyKey: $key,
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

        $build = fn (OperationContext $op): PaymentRequest => new PaymentRequest(
            $payment->uuid,
            $connection,
            $in->context,
            $op->operationId,
            $op->idempotencyKey,
            $in->money,
            $payment->commerce_source,
            $payment->order_local_type,
            $payment->order_local_id,
            $payment->ledger_kind,
            $payment->method_code,
            new ScopedCredentials(fn () => $this->connections->credentials($connection->id())),
            $in->metadata,
        );

        $operation = $this->runner->run(
            $request,
            fn (OperationContext $op) => self::outcome($provider->create($build($op))),
            $recovers ? fn (OperationContext $op) => self::recovered(($provider->recovery($build($op)))($op)) : null,
        );

        $result = $operation->succeeded() ? PaymentResult::fromArray($operation->result) : null;
        $status = match ($operation->state) {
            OperationState::SUCCEEDED => PaymentStatus::PENDING,
            OperationState::FAILED => PaymentStatus::FAILED,
            OperationState::UNKNOWN => PaymentStatus::UNKNOWN,
            default => PaymentStatus::CREATED,
        };

        return new InitiatedPayment($payment->uuid, $this->record($payment->id, $operation->operationId, $status, $result), $operation, $result);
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

    /** Finds or creates the payment for this intent, committed before any network call. */
    private function open(string $key, PaymentInitiation $in, string $provider): object
    {
        $existing = DB::table('afina_payments')->where('create_operation_key', $key)->first();

        if ($existing !== null) {
            return $this->sameIntent($existing, $in);
        }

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
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request for the same intent won; use its row.
        }

        return $this->sameIntent(DB::table('afina_payments')->where('create_operation_key', $key)->first(), $in);
    }

    private function sameIntent(object $payment, PaymentInitiation $in): object
    {
        if ((int) $payment->amount_minor !== $in->money->amount_minor || $payment->currency !== $in->money->currency
            || $payment->ledger_kind !== $in->ledgerKind || $payment->method_code !== $in->methodCode) {
            throw new FinanceException('This payment intent was already opened with different arguments.');
        }

        return $payment;
    }

    private function record(int $paymentId, string $operationId, string $status, ?PaymentResult $result): string
    {
        return DB::transaction(function () use ($paymentId, $operationId, $status, $result) {
            $payment = DB::table('afina_payments')->where('id', $paymentId)->lockForUpdate()->first();
            $next = PaymentStatus::advance($payment->status, $status);
            $remote = $payment->remote_payment_id ?? $result?->remotePaymentId;

            DB::table('afina_payments')->where('id', $paymentId)->update([
                'status' => $next,
                'remote_payment_id' => $remote,
                'create_operation_id' => $operationId,
                'version' => (int) $payment->version + ($next !== $payment->status || $remote !== $payment->remote_payment_id ? 1 : 0),
                'updated_at' => Carbon::now(),
            ]);

            return $next;
        });
    }
}
