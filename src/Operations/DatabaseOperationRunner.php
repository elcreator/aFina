<?php

namespace Elcreator\aFina\Operations;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OperationRunner on afina_operations.
 *
 * 1. The request is authorized, then recorded as `pending` with its hash in its
 *    own committed write, before anything is sent.
 * 2. A conditional UPDATE on state, attempts and lease token claims it: `running`
 *    with a fresh lease. Exactly one caller gets the row; a lock wait or deadlock
 *    counts as not acquired, as in the delivery worker.
 * 3. The claim that hands the row to the effect stamps last_dispatched_at. The
 *    effect runs outside any transaction. Its outcome is written by an UPDATE
 *    fenced on the lease token, so a caller whose lease was taken over cannot
 *    record anything.
 *
 * A `running` row whose lease ran out is never claimed again: the remote may have
 * been called, so it becomes `unknown`. From `unknown` only the recovery callback
 * moves on: found or failed settles it, and only proven absence lets the effect
 * run again. Without recovery it stays unknown for an operator.
 */
final class DatabaseOperationRunner implements OperationRunner
{
    use DetectsConcurrencyErrors;

    private const TABLE = 'afina_operations';

    /** The redacted request has to fit a MySQL TEXT column (64 KiB). */
    private const REQUEST_LIMIT = 60000;

    public function __construct(private int $leaseSeconds = 300, private ?string $connection = null)
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('Lease seconds are positive.');
        }
    }

    public function run(OperationRequest $request, callable $effect, ?callable $recover = null): OperationResult
    {
        if ($request->recovery === RecoveryStrategy::QUERY && $recover === null) {
            throw new \InvalidArgumentException('The request declares query recovery but no recovery callback was given.');
        }

        if ($request->recovery === RecoveryStrategy::NONE && $recover !== null) {
            throw new \InvalidArgumentException('The request declares no recovery; declare RecoveryStrategy::QUERY to pass a recovery callback.');
        }

        $row = $this->expire($this->open($request));

        return match (OperationState::from($row->state)) {
            OperationState::PENDING => $this->execute($row, $request, $effect),
            OperationState::UNKNOWN => $recover === null ? $this->result($row) : $this->recover($row, $request, $effect, $recover),
            default => $this->result($row),
        };
    }

    /** Records the request as pending without running it, or returns its recorded state. */
    public function prepare(OperationRequest $request): OperationResult
    {
        return $this->result($this->expire($this->open($request)));
    }

    /** Finds or records the operation and checks that the key belongs to this request. */
    private function open(OperationRequest $request): object
    {
        if ($request->class === OperationClass::IRREVERSIBLE && $request->authorization === null) {
            throw new UnauthorizedOperationException("Operation {$request->idempotencyKey} is irreversible and needs an explicit local authorization.");
        }

        $db = $this->db();

        // A caller's rollback would erase the record of a call that was already sent.
        if ($db->transactionLevel() > 0) {
            throw new OperationException('Run operations outside database transactions, so their state is committed before the remote call.');
        }

        $row = $this->find($request->idempotencyKey);

        if ($row === null) {
            $now = Carbon::now();

            try {
                // A request built before its connection was bound still carries the provisional key.
                $db->transaction(fn (DbConnection $db) => $db->table(self::TABLE)->insert([
                    'id' => (string) Str::uuid(),
                    'idempotency_key' => $request->idempotencyKey,
                    'class' => $request->class->value,
                    'scope' => $request->scope,
                    'connection_id' => $request->connectionId,
                    'environment' => $request->environment,
                    'account_key' => ConnectionRepository::currentAccountKey($db, $request->accountKey),
                    'target' => $request->target,
                    'request_hash' => $request->hash,
                    'request' => self::storedRequest($request),
                    'state' => OperationState::PENDING->value,
                    'correlation_id' => $request->correlationId,
                    'causation_id' => $request->causationId,
                    'actor_id' => $request->actorId,
                    'recovery_strategy' => $request->recovery->value,
                    'attempts' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            } catch (UniqueConstraintViolationException) {
                // Another caller recorded the same key first.
            } catch (QueryException $e) {
                if (!$this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }

            $row = $this->find($request->idempotencyKey) ?? throw new OperationException("Operation {$request->idempotencyKey} could not be recorded.");
        }

        // Strict comparison as well: MySQL collations pad trailing spaces.
        if ((string) $row->idempotency_key !== $request->idempotencyKey
            || (!hash_equals((string) $row->request_hash, $request->hash) && !self::recordedBeforeBinding($row, $request)
                && !self::retriedWithStaleKey($db, $row, $request))) {
            throw new OperationConflictException("Idempotency key {$request->idempotencyKey} is already used by a different request.");
        }

        return $row;
    }

    /**
     * The same request recorded while its connection still held the provisional account key: binding the real key
     * moves the row (ConnectionRepository::bindAccountKey()) but cannot rehash it, so a retry hashes differently.
     * Only a retry under the key the row was bound to matches; any other account is a different request.
     */
    private static function recordedBeforeBinding(object $row, OperationRequest $request): bool
    {
        return $request->connectionId !== '' && (string) $row->connection_id === $request->connectionId
            && (string) $row->account_key === $request->accountKey
            && hash_equals((string) $row->request_hash, $request->hashWith(Connection::provisionalAccountKey($request->connectionId)));
    }

    /**
     * The same request from a caller that loaded its connection before the binding, while the row was first recorded
     * after it under the bound key: the retry matches under the key its provisional key resolves to now.
     */
    private static function retriedWithStaleKey(DbConnection $db, object $row, OperationRequest $request): bool
    {
        if ($request->connectionId === '' || (string) $row->connection_id !== $request->connectionId
            || $request->accountKey !== Connection::provisionalAccountKey($request->connectionId)) {
            return false;
        }

        $current = ConnectionRepository::currentAccountKey($db, $request->accountKey);

        return $current !== $request->accountKey && (string) $row->account_key === $current
            && hash_equals((string) $row->request_hash, $request->hashWith($current));
    }

    /** A running row whose lease ran out may have reached the remote: it becomes unknown, never claimable. */
    private function expire(object $row): object
    {
        if ($row->state !== OperationState::RUNNING->value || self::leaseLive($row)) {
            return $row;
        }

        $this->update($this->guard($row), [
            'state' => OperationState::UNKNOWN->value,
            'lease_token' => null,
            'lease_until' => null,
            'last_error' => "The lease expired during attempt {$row->attempts}; the remote may have applied the effect.",
            'updated_at' => Carbon::now(),
        ]);

        return $this->find((string) $row->idempotency_key) ?? $row;
    }

    private function execute(object $row, OperationRequest $request, callable $effect): OperationResult
    {
        $lease = $this->claim($row, OperationState::RUNNING, (int) $row->attempts + 1);

        return $lease === null ? $this->current($row) : $this->invoke($lease, $request, $effect, self::createdAt($row));
    }

    private function recover(object $row, OperationRequest $request, callable $effect, callable $recover): OperationResult
    {
        // Another caller is recovering it right now.
        if (self::leaseLive($row)) {
            return $this->result($row);
        }

        $lease = $this->claim($row, OperationState::UNKNOWN, (int) $row->attempts);

        if ($lease === null) {
            return $this->current($row);
        }

        try {
            $outcome = $recover(new OperationContext($lease->operationId, $request->idempotencyKey, $lease->attempts, $request, self::createdAt($row),
                self::time($row->last_dispatched_at ?? null)));

            if (!$outcome instanceof Recovery) {
                throw new \UnexpectedValueException('A recovery callback returns a ' . Recovery::class . '.');
            }
        } catch (\Throwable $e) {
            $outcome = Recovery::inconclusive('Recovery failed: ' . self::describe($e));
        }

        if ($outcome->kind === Recovery::FOUND) {
            return $this->finish($lease, OperationState::UNKNOWN, OperationState::SUCCEEDED, $outcome->result, null, false, true);
        }

        if ($outcome->kind === Recovery::FAILED) {
            return $this->finish($lease, OperationState::UNKNOWN, OperationState::FAILED, null, $outcome->reason, false, true);
        }

        if ($outcome->kind === Recovery::INCONCLUSIVE) {
            return $this->finish($lease, OperationState::UNKNOWN, OperationState::UNKNOWN, null, $outcome->reason, false, false);
        }

        // Proven absent: the same lease moves on to a new attempt of the effect.
        $now = Carbon::now();
        $until = $now->copy()->addSeconds($this->leaseSeconds);
        $updated = $this->update(
            $this->db()->table(self::TABLE)->where('id', $lease->operationId)
                ->where('state', OperationState::UNKNOWN->value)->where('lease_token', $lease->token),
            [
                'state' => OperationState::RUNNING->value,
                'attempts' => $lease->attempts + 1,
                'lease_until' => $until,
                'last_error' => null,
                'last_dispatched_at' => $now,
                'updated_at' => $now,
            ],
        );

        if ($updated !== 1) {
            return $this->current($row, fenced: true);
        }

        return $this->invoke(new OperationLease($lease->operationId, $lease->token, $lease->attempts + 1, $until, $now->toDateTimeImmutable()), $request, $effect, self::createdAt($row));
    }

    private function invoke(OperationLease $lease, OperationRequest $request, callable $effect, ?\DateTimeImmutable $createdAt): OperationResult
    {
        $context = new OperationContext($lease->operationId, $request->idempotencyKey, $lease->attempts, $request, $createdAt, $lease->dispatchedAt);

        try {
            $value = $effect($context);
        } catch (OperationNotSentException $e) {
            return $this->finish($lease, OperationState::RUNNING, OperationState::PENDING, null, self::describe($e), true, false);
        } catch (OperationRejectedException $e) {
            return $this->finish($lease, OperationState::RUNNING, OperationState::FAILED, null, self::describe($e), true, false);
        } catch (\Throwable $e) {
            // A timeout or crash after sending looks the same as one before it.
            return $this->finish($lease, OperationState::RUNNING, OperationState::UNKNOWN, null, self::describe($e), true, false);
        }

        return $this->finish($lease, OperationState::RUNNING, OperationState::SUCCEEDED, $value, null, true, false);
    }

    /**
     * Moves a leased row on, if the lease is still current. Database errors propagate:
     * the row then stays leased and becomes unknown when the lease runs out.
     */
    private function finish(
        OperationLease $lease,
        OperationState $from,
        OperationState $to,
        mixed $value,
        ?string $error,
        bool $executed,
        bool $recovered,
    ): OperationResult {
        $now = Carbon::now();
        $values = [
            'state' => $to->value,
            'lease_token' => null,
            'lease_until' => null,
            'last_error' => $error === null ? null : ErrorCode::redact($error),
            'updated_at' => $now,
        ];

        if ($to->isTerminal()) {
            $values['finished_at'] = $now;
        }

        if ($to === OperationState::SUCCEEDED) {
            $values['result'] = self::encodeResult($value);
        }

        $updated = $this->db()->table(self::TABLE)
            ->where('id', $lease->operationId)
            ->where('state', $from->value)
            ->where('lease_token', $lease->token)
            ->update($values);

        $row = $this->db()->table(self::TABLE)->where('id', $lease->operationId)->first()
            ?? throw new OperationException("Operation {$lease->operationId} disappeared.");

        return $this->result($row, $executed, $updated === 1 && $recovered, $updated !== 1);
    }

    /**
     * Takes a lease on the row as read, or null when another caller changed it first. A claim to
     * running hands the row to the effect, so it stamps last_dispatched_at in the same write.
     */
    private function claim(object $row, OperationState $to, int $attempts): ?OperationLease
    {
        $now = Carbon::now();
        $token = bin2hex(random_bytes(16));
        $until = $now->copy()->addSeconds($this->leaseSeconds);
        $dispatch = $to === OperationState::RUNNING;

        $updated = $this->update($this->guard($row), [
            'state' => $to->value,
            'lease_token' => $token,
            'lease_until' => $until,
            'attempts' => $attempts,
            'updated_at' => $now,
        ] + ($dispatch ? ['last_dispatched_at' => $now] : []));

        return $updated === 1 ? new OperationLease((string) $row->id, $token, $attempts, $until, $dispatch ? $now->toDateTimeImmutable() : null) : null;
    }

    /** Matches the row only while state, attempts and lease token are as read. */
    private function guard(object $row): Builder
    {
        $query = $this->db()->table(self::TABLE)->where('id', $row->id)
            ->where('state', $row->state)->where('attempts', (int) $row->attempts);

        return $row->lease_token === null ? $query->whereNull('lease_token') : $query->where('lease_token', $row->lease_token);
    }

    /**
     * A conditional update; a lock wait or deadlock means another caller has the row.
     *
     * @param array<string, mixed> $values
     */
    private function update(Builder $query, array $values): int
    {
        try {
            return $query->update($values);
        } catch (QueryException $e) {
            if ($this->causedByConcurrencyError($e)) {
                return 0;
            }

            throw $e;
        }
    }

    private function current(object $row, bool $fenced = false): OperationResult
    {
        return $this->result($this->find((string) $row->idempotency_key) ?? $row, fenced: $fenced);
    }

    private function find(string $key): ?object
    {
        return $this->db()->table(self::TABLE)->where('idempotency_key', $key)->first();
    }

    private function result(object $row, bool $executed = false, bool $recovered = false, bool $fenced = false): OperationResult
    {
        return new OperationResult(
            (string) $row->id,
            (string) $row->idempotency_key,
            OperationState::from($row->state),
            $row->result === null ? null : json_decode((string) $row->result, true),
            (int) $row->attempts,
            $row->last_error === null ? null : (string) $row->last_error,
            $executed,
            $recovered,
            $fenced,
        );
    }

    /** When the row was first recorded, read in the timezone it was written in (the application's). */
    private static function createdAt(object $row): ?\DateTimeImmutable
    {
        return self::time($row->created_at);
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        return $value === null || $value === '' ? null : Carbon::parse((string) $value)->toDateTimeImmutable();
    }

    private static function leaseLive(object $row): bool
    {
        return $row->lease_token !== null && $row->lease_until !== null
            && Carbon::parse($row->lease_until)->greaterThanOrEqualTo(Carbon::now());
    }

    /** Never throws: the remote effect has happened, so an odd result must not keep it from being recorded. */
    private static function encodeResult(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return $json === false ? null : $json;
    }

    /** The body with secrets masked, plus the local authorization; the hash keeps the original. */
    private static function storedRequest(OperationRequest $request): string
    {
        $flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $document = ['body' => SecretMask::tree($request->body, $request->secretKeys)];

        if ($request->authorization !== null) {
            $document['authorization'] = [
                'actor_id' => $request->authorization->actorId,
                'reason' => SecretMask::redact($request->authorization->reason, 500),
            ];
        }

        $json = (string) json_encode($document, $flags);

        if (strlen($json) > self::REQUEST_LIMIT) {
            $document['body'] = '[omitted: ' . strlen($json) . ' bytes]';
            $json = (string) json_encode($document, $flags);
        }

        return $json;
    }

    /** Class and message only: traces and request bodies stay out of the stored error. */
    private static function describe(\Throwable $e): string
    {
        return (new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
