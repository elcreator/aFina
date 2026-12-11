<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Contracts\CapturesApproval;
use Elcreator\aFina\Finance\Data\ApprovalCaptureRequest;
use Elcreator\aFina\Finance\Data\ApprovalCaptureResult;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\ProviderRegistry;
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
use Illuminate\Support\Facades\DB;

/**
 * The capture a payment owes once its payer approved it at the provider (CapturesApproval). Two triggers lead here:
 * the provider's return route (captureReturned(), after the payer came back) and the payments an APPROVED fact queued
 * (afina_payments.capture_due_at, swept by afina:finance:recover). Either way:
 *
 * 1. Under the payment lock it checks the payment still owes the capture (pending, provider-owned, no capture error)
 *    and commits.
 * 2. It calls captureApproval() through the OperationRunner with one key per payment, so repeated or concurrent
 *    triggers reach the provider once; an unclear outcome is looked up with findApprovalCapture(), never sent again
 *    unless the provider proves it absent.
 * 3. The facts of a captured answer are journaled and the queue entry cleared in one transaction under the payment
 *    lock. The journal deduplicates them with the provider's later notification by providerFactId, so a settle repeated
 *    after a crash, or a notification first, records the money once. A refused capture fails the payment (one
 *    PaymentFailed). Not approved yet and unknown wait with a backoff.
 */
final class ApprovalCaptures
{
    public const SCOPE = 'finance.payment.capture';

    /** Outcomes of one trigger. */
    public const CAPTURED = 'captured';
    public const PENDING = 'pending';
    public const FAILED = 'failed';
    public const NOT_APPROVED = 'not_approved';
    public const UNKNOWN = 'unknown';
    /** Another worker runs the capture right now. */
    public const BUSY = 'busy';
    /** Nothing owed: not pending any more, unknown payment or unavailable connection. */
    public const SKIPPED = 'skipped';
    /** The answer could not be recorded (capture_error on the payment, for an operator); the payment is no longer swept. */
    public const ERROR = 'error';

    /** Tries without the payer's approval before the queue entry is dropped; a later APPROVED fact queues it again. */
    private const MAX_NOT_APPROVED = 24;
    private const MAX_BACKOFF_MINUTES = 60;
    private const CANCEL_IN_FLIGHT = 'cancel_in_flight';

    private PaymentCancels $cancels;

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private OperationRunner $runner,
        private PaymentJournal $journal,
    ) {
        $this->cancels = new PaymentCancels($connections, $providers, $runner, $journal);
    }

    /**
     * For the provider's return route: the payer came back from approving $remotePaymentId. The return proves nothing
     * by itself; the capture call to the provider decides (notApproved() changes nothing).
     */
    public function captureReturned(ConnectionInterface $connection, string $remotePaymentId): string
    {
        $id = DB::table('afina_payments')->where('connection_id', $connection->id())->where('remote_payment_id', $remotePaymentId)->value('id');

        return $id === null ? self::SKIPPED : $this->capture((int) $id, true);
    }

    /** Runs the captures that are due, oldest first; returns how many payments changed (captured, pending, failed or error). */
    public function sweep(int $limit = 50): int
    {
        $ids = DB::table('afina_payments')->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::PARTIALLY_CAPTURED])->whereNotNull('capture_due_at')
            ->where('capture_due_at', '<=', Carbon::now())->orderBy('capture_due_at')->orderBy('id')->limit(max(1, $limit))->pluck('id');
        $changed = 0;

        foreach ($ids as $id) {
            try {
                $outcome = $this->capture((int) $id, false);
            } catch (\Throwable) {
                // One payment that cannot be settled now must not hold the head of the queue.
                $outcome = $this->postpone((object) ['id' => $id], false);
            }

            $changed += in_array($outcome, [self::CAPTURED, self::PENDING, self::FAILED, self::ERROR], true) ? 1 : 0;
        }

        return $changed;
    }

    private function capture(int $paymentId, bool $returned): string
    {
        $payment = $this->claim($paymentId, $returned);

        if ($payment === null) {
            return self::SKIPPED;
        }

        $connection = $this->connection($payment);

        if ($connection === null) {
            return $this->postpone($payment, false);
        }

        $provider = $this->providers->approvalProvider($connection->provider());

        if ($provider === null) {
            return $this->stop($payment, 'capture_unsupported');
        }

        try {
            if (!$this->cancels->settleSent($payment)) {
                return $this->stop($payment, 'cancel_unresolved');
            }
        } catch (\Throwable) {
            // Not settled now: the check before the dispatch holds the capture back and a later try asks again.
        }

        $operation = $this->runner->run(
            $this->operationRequest($payment, $connection),
            function (OperationContext $op) use ($payment, $connection, $provider) {
                if (!$this->mayDispatch((int) $payment->id)) {
                    return self::answer(ApprovalCaptureResult::notApproved());
                }

                // Read after this operation went running; PaymentCancels checks the other way round, so one of two racing calls stops.
                if (self::cancelUnsettled($payment)) {
                    throw new OperationNotSentException(self::CANCEL_IN_FLIGHT);
                }

                return self::answer($provider->captureApproval($this->request($payment, $connection, $op)));
            },
            fn (OperationContext $op) => self::recovered($provider->findApprovalCapture($this->request($payment, $connection, $op))),
        );

        return $this->settle($payment, $connection, $operation);
    }

    /**
     * The payment if it still owes the capture; a return queues it, so an unclear outcome is swept later. A payment
     * that no longer owes one (captured or failed meanwhile, e.g. by a notification) leaves the queue here. A queued
     * payment a notification captured in part passes too, so a capture already sent is settled from its stored or
     * looked-up answer (mayDispatch() keeps it from being sent anew).
     */
    private function claim(int $paymentId, bool $returned): ?object
    {
        return DB::transaction(function () use ($paymentId, $returned) {
            $payment = DB::table('afina_payments')->where('id', $paymentId)->lockForUpdate()->first();

            $owes = $payment !== null && ($payment->status === PaymentStatus::PENDING
                || ($payment->status === PaymentStatus::PARTIALLY_CAPTURED && $payment->capture_due_at !== null));

            if (!$owes || $payment->collection_owner !== 'afina'
                || $payment->connection_id === '' || $payment->remote_payment_id === null || $payment->capture_error !== null) {
                if ($payment !== null && $payment->capture_due_at !== null) {
                    DB::table('afina_payments')->where('id', $paymentId)->update(['capture_due_at' => null, 'capture_attempts' => 0, 'capture_not_approved' => 0]);
                }

                return null;
            }

            if (!$returned && ($payment->capture_due_at === null || Carbon::parse($payment->capture_due_at)->isFuture())) {
                return null; // taken off the queue meanwhile
            }

            if ($returned && $payment->capture_due_at === null) {
                $now = Carbon::now();
                DB::table('afina_payments')->where('id', $paymentId)->update(['capture_due_at' => $now, 'capture_attempts' => 0, 'capture_not_approved' => 0, 'updated_at' => $now]);
            }

            return $payment;
        });
    }

    /**
     * Only a payment pending right now sends a new capture; a partly captured one may only settle a capture already sent.
     * Read fresh, not from claim(): a notification recorded since then may have captured or failed it.
     */
    private function mayDispatch(int $paymentId): bool
    {
        $row = DB::table('afina_payments')->where('id', $paymentId)->first(['status', 'capture_error']);

        return $row !== null && $row->status === PaymentStatus::PENDING && $row->capture_error === null;
    }

    private function connection(object $payment): ?Connection
    {
        try {
            $connection = $this->connections->get($payment->connection_id);
        } catch (ConnectionException) {
            return null;
        }

        // The context frozen on the payment must still name this exact binding.
        return $connection->status() === 'active' && $connection->environment() === $payment->environment
            && $connection->accountKey() === $payment->account_key ? $connection : null;
    }

    /** Built from the stored payment only, so every trigger of the payment hashes the same. */
    private function operationRequest(object $payment, Connection $connection): OperationRequest
    {
        return new OperationRequest(
            idempotencyKey: 'afina.payment.capture:' . $connection->id() . ':' . $payment->uuid,
            class: OperationClass::FINANCIAL_WRITE,
            body: [
                'payment_id' => $payment->uuid,
                'remote_payment_id' => $payment->remote_payment_id,
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => $payment->currency,
            ],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'payment:' . $payment->uuid,
            correlationId: self::context($payment)->correlationId,
            causationId: 'capture:' . $payment->uuid,
            recovery: RecoveryStrategy::QUERY,
        );
    }

    private function request(object $payment, Connection $connection, OperationContext $op): ApprovalCaptureRequest
    {
        return new ApprovalCaptureRequest(
            $payment->uuid,
            $connection,
            self::context($payment),
            $op->operationId,
            $op->idempotencyKey,
            (string) $payment->remote_payment_id,
            new Money((int) $payment->amount_minor, $payment->currency),
            (string) $payment->method_code,
            new ScopedCredentials(fn () => $this->connections->credentials($connection->id())),
            $op->createdAt,
            $op->lastDispatchedAt,
        );
    }

    /** What the runner stores: only a captured answer; not approved leaves the key unused, refused fails it, unclear keeps it unknown. */
    private static function answer(ApprovalCaptureResult $result): array
    {
        return match ($result->status) {
            ApprovalCaptureResult::CAPTURED => $result->toArray(),
            ApprovalCaptureResult::NOT_APPROVED, ApprovalCaptureResult::ABSENT => throw new OperationNotSentException('capture_not_approved'),
            ApprovalCaptureResult::REJECTED => throw new OperationRejectedException((string) $result->errorCode),
            default => throw new \RuntimeException('Provider capture outcome unknown.'),
        };
    }

    /** A lookup's answer; absent only when the provider proved nothing was captured, so the same key captures again. */
    private static function recovered(?ApprovalCaptureResult $found): Recovery
    {
        return match ($found?->status) {
            ApprovalCaptureResult::CAPTURED => Recovery::found($found->toArray()),
            ApprovalCaptureResult::REJECTED => Recovery::failed((string) $found->errorCode),
            ApprovalCaptureResult::ABSENT, ApprovalCaptureResult::NOT_APPROVED => Recovery::absent(),
            default => Recovery::inconclusive('Provider capture outcome unknown.'),
        };
    }

    private function settle(object $payment, Connection $connection, OperationResult $operation): string
    {
        return match ($operation->state) {
            OperationState::SUCCEEDED => $this->record($payment, $connection, ApprovalCaptureResult::fromArray((array) $operation->result)),
            OperationState::FAILED => $this->declined($payment, $connection, self::errorCode($operation->error)),
            OperationState::PENDING => match (true) {
                self::errorCode($operation->error) === self::CANCEL_IN_FLIGHT => $this->postpone($payment, false, self::BUSY),
                $this->mayDispatch((int) $payment->id) => $this->postpone($payment, true, self::NOT_APPROVED),
                default => $this->dequeue($payment),
            },
            OperationState::UNKNOWN => $this->postpone($payment, false, self::UNKNOWN),
            default => self::BUSY,
        };
    }

    /** Journals the answer's facts and clears the queue entry together; a fact of another payment records nothing. */
    private function record(object $payment, Connection $connection, ApprovalCaptureResult $result): string
    {
        foreach ($result->facts as $fact) {
            if ($fact->paymentRef !== null ? $fact->paymentRef !== $payment->uuid : $fact->remotePaymentId !== $payment->remote_payment_id) {
                return $this->stop($payment, 'capture_fact_mismatch');
            }
        }

        return $this->journal($payment, $connection, $result->facts);
    }

    /** A refused capture is a failure the provider proved: the payment fails once, with the provider's code. */
    private function declined(object $payment, Connection $connection, string $code): string
    {
        $fact = new ProviderFact(FactKind::FAILURE, 'capture_rejected:' . $payment->uuid, (string) $payment->remote_payment_id, $payment->uuid,
            null, Timestamp::format(Carbon::now()), (string) $payment->method_code, reason: $code);

        return $this->journal($payment, $connection, [$fact]);
    }

    /** @param list<ProviderFact> $facts */
    private function journal(object $payment, Connection $connection, array $facts): string
    {
        try {
            $status = DB::transaction(function () use ($payment, $connection, $facts) {
                DB::table('afina_payments')->where('id', $payment->id)->lockForUpdate()->first();

                foreach ($facts as $fact) {
                    // The journal reads a known capture id as a duplicate whatever payment holds it.
                    if ($fact->kind === FactKind::CAPTURE && self::capturedElsewhere($payment, $fact)) {
                        throw new QuarantineException('capture_fact_conflict');
                    }

                    $this->journal->apply($connection, $fact, 'capture:' . $payment->uuid);
                }

                DB::table('afina_payments')->where('id', $payment->id)->update(['capture_due_at' => null, 'capture_attempts' => 0, 'capture_not_approved' => 0]);

                return DB::table('afina_payments')->where('id', $payment->id)->value('status');
            }, 3);
        } catch (QuarantineException $e) {
            return $this->stop($payment, $e->reason);
        }

        return match ($status) {
            PaymentStatus::CAPTURED, PaymentStatus::PARTIALLY_CAPTURED => self::CAPTURED,
            PaymentStatus::FAILED => self::FAILED,
            default => self::PENDING,
        };
    }

    /**
     * The next try after a backoff (1 minute, doubling up to an hour). After MAX_NOT_APPROVED not-approved answers in a
     * row the entry is dropped; an unknown outcome restarts that count and is asked again for as long as it stays unknown.
     * An APPROVED fact that arrives meanwhile restarts it too (PaymentJournal), so an approval is never dropped, and one
     * recorded while this try was in flight keeps the capture due at once.
     *
     * @return string $outcome
     */
    private function postpone(object $payment, bool $mayDrop, string $outcome = self::SKIPPED): string
    {
        DB::transaction(function () use ($payment, $mayDrop) {
            $row = DB::table('afina_payments')->where('id', $payment->id)->lockForUpdate()->first();

            if ($row->capture_due_at === null) {
                return;
            }

            $attempts = (int) $row->capture_attempts;
            $notApproved = $mayDrop ? (int) $row->capture_not_approved + 1 : 0;
            // An APPROVED fact recorded since claim() made the capture due at once: this try's backoff must not delay it.
            $approved = isset($payment->capture_approvals) && (int) $row->capture_approvals !== (int) $payment->capture_approvals;
            $now = Carbon::now();
            DB::table('afina_payments')->where('id', $payment->id)->update($notApproved >= self::MAX_NOT_APPROVED && !$approved
                ? ['capture_due_at' => null, 'capture_attempts' => 0, 'capture_not_approved' => 0, 'updated_at' => $now]
                : ['capture_due_at' => $approved ? $row->capture_due_at : $now->copy()->addMinutes(min(self::MAX_BACKOFF_MINUTES, 2 ** min($attempts, 10))),
                    'capture_attempts' => $attempts + 1, 'capture_not_approved' => $notApproved, 'updated_at' => $now]);
        });

        return $outcome;
    }

    /** A partly captured payment with no capture sent owes none from aFina: it leaves the queue. */
    private function dequeue(object $payment): string
    {
        DB::table('afina_payments')->where('id', $payment->id)
            ->update(['capture_due_at' => null, 'capture_attempts' => 0, 'capture_not_approved' => 0, 'updated_at' => Carbon::now()]);

        return self::SKIPPED;
    }

    /**
     * An operator's cancel of the payment (PaymentCancels) that may still take effect: running (whatever its lease),
     * unknown, or succeeded on a payment still pending (its answer not applied yet). The capture waits until
     * PaymentCancels::settleSent() has settled it; called from the effect, where the payment is known to be pending.
     */
    private static function cancelUnsettled(object $payment): bool
    {
        return DB::table('afina_operations')->where('scope', PaymentCancels::SCOPE)->where('target', 'payment:' . $payment->uuid)
            ->whereIn('state', [OperationState::RUNNING->value, OperationState::UNKNOWN->value, OperationState::SUCCEEDED->value])->exists();
    }

    /** A capture fact whose provider id is recorded on another payment: the journal would read it as a duplicate. */
    public static function capturedElsewhere(object $payment, ProviderFact $fact): bool
    {
        return DB::table('afina_transactions')
            ->where('provider', $payment->provider)
            ->where('account_key', $payment->account_key)
            ->where('environment', $payment->environment)
            ->where('provider_fact_id', $fact->providerFactId)
            ->where('type', FactKind::CAPTURE->value)
            ->where('payment_id', '!=', $payment->id)
            ->exists();
    }

    /** Takes the payment off the queue with a code for an operator; an APPROVED fact no longer queues it. */
    private function stop(object $payment, string $code): string
    {
        DB::table('afina_payments')->where('id', $payment->id)
            ->update(['capture_due_at' => null, 'capture_error' => substr($code, 0, 64), 'updated_at' => Carbon::now()]);

        return self::ERROR;
    }

    private static function context(object $payment): ExecutionContext
    {
        return ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR));
    }

    /** The provider's code from the stored operation error ("<exception class>: <code>" or a bare recovery reason). */
    private static function errorCode(?string $error): string
    {
        $code = preg_replace('/^[A-Za-z][A-Za-z0-9]*: /', '', (string) $error);

        return preg_match(ProviderFact::REASON, $code) ? $code : 'capture_rejected';
    }
}
