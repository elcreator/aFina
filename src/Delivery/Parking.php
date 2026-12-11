<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Parked deliveries (DeliveryOutcome::park()): their deadline, the safety recheck and the wake index.
 *
 * `afina_delivery_wakes` holds one row per subject in a delivery's `wake_on`: while it is parked, and
 * after it expired as dead `parked_expired`, so an operator finds it by the subject it waited on.
 * OutboxPublisher wakes parked ones (`next_at = now`) in the transaction that stores a new event of
 * the subject, so no worker polls for it. A delivery still running when such an event commits is
 * caught when it parks again: an event of a wake subject after the stream position read at its claim
 * makes it due at once (DeliveryWorker::syncWakes()). The recheck (1 minute, doubling up to `recheck_max_minutes`) covers anything else, such as a condition
 * that changes without an event, or a wake() call while the delivery was running.
 */
final class Parking
{
    /** The park columns of a delivery that is no longer parked. */
    public const RESET = [
        'park_code' => null,
        'park_reason' => null,
        'wake_on' => null,
        'parked_at' => null,
        'parked_until' => null,
        'park_checks' => 0,
        'park_release' => null,
    ];

    private const FIRST_RECHECK_SECONDS = 60;

    /** The longest lock wait of the wake index sync after a completion (withLockWait()). */
    public const SYNC_LOCK_WAIT_SECONDS = 3;

    /**
     * @param array<string, int> $maxDaysByConsumer days by consumer id; a key ending in `*` matches ids with that prefix
     */
    public function __construct(
        private int $maxDays = 90,
        private int $recheckMaxSeconds = 21600,
        private array $maxDaysByConsumer = [],
        private ?string $connection = null,
    ) {
        if ($maxDays < 1 || $recheckMaxSeconds < self::FIRST_RECHECK_SECONDS) {
            throw new \InvalidArgumentException('Parking needs max days >= 1 and a recheck maximum of at least a minute.');
        }
    }

    /** @param array<string, mixed> $config the `delivery.park` settings */
    public static function fromConfig(array $config): self
    {
        $byConsumer = [];

        foreach ((array) ($config['max_days_by_consumer'] ?? []) as $consumer => $days) {
            if (is_string($consumer) && $consumer !== '' && is_numeric($days)) {
                $byConsumer[$consumer] = max(1, (int) $days);
            }
        }

        return new self(
            max(1, (int) ($config['max_days'] ?? 90)),
            max(self::FIRST_RECHECK_SECONDS, (int) round(60 * (float) ($config['recheck_max_minutes'] ?? 360))),
            $byConsumer,
        );
    }

    /** The longest a delivery of this consumer stays parked: its exact id first, then the longest matching prefix. */
    public function maxDays(string $consumerId): int
    {
        if (isset($this->maxDaysByConsumer[$consumerId])) {
            return $this->maxDaysByConsumer[$consumerId];
        }

        $days = null;
        $length = -1;

        foreach ($this->maxDaysByConsumer as $pattern => $value) {
            $prefix = substr($pattern, 0, -1);

            if (str_ends_with($pattern, '*') && strlen($prefix) > $length && str_starts_with($consumerId, $prefix)) {
                [$days, $length] = [$value, strlen($prefix)];
            }
        }

        return $days ?? $this->maxDays;
    }

    /** The consumer's $until, never later than the consumer's max days after the delivery was first parked. */
    public function deadline(string $consumerId, \DateTimeInterface $parkedAt, ?\DateTimeInterface $until): Carbon
    {
        $cap = Carbon::instance($parkedAt)->addDays($this->maxDays($consumerId));

        return $until === null || Carbon::instance($until)->greaterThan($cap) ? $cap : Carbon::instance($until);
    }

    /** Seconds to the safety recheck after the given number of earlier ones: 60, 120, 240, ... up to the maximum. */
    public function recheckSeconds(int $checks): int
    {
        return (int) min($this->recheckMaxSeconds, self::FIRST_RECHECK_SECONDS * 2 ** min(max($checks, 0), 30));
    }

    /**
     * Makes parked deliveries waiting on the subject due now, for a package whose awaited condition
     * is not an event, such as an invoice it created itself. Events of the subject do this by
     * themselves. Not recorded as an operator action; see DeliveryOperations::wake() for that.
     *
     * @param Subject|array<string, mixed> $subject
     * @return int deliveries woken
     */
    public function wake(Subject|array $subject, ?string $consumerId = null): int
    {
        $subject = $subject instanceof Subject ? $subject : Subject::of($subject);

        return self::wakeKey($this->db(), $subject->key(), Carbon::now(), $consumerId);
    }

    /** Wakes the parked deliveries waiting on a subject key (an event aggregate key) that are not due yet. */
    public static function wakeKey(DbConnection $db, string $subjectKey, Carbon $now, ?string $consumerId = null): int
    {
        // A locking read sees wake rows committed after an older snapshot of the caller's transaction; the
        // update then locks only those deliveries, by primary key, not every parked row.
        $ids = $db->table('afina_delivery_wakes')->where('subject_key', $subjectKey)->sharedLock()->pluck('delivery_id')->all();
        $woken = 0;

        foreach (array_chunk($ids, 500) as $chunk) {
            $woken += $db->table('afina_deliveries')
                ->whereIn('id', $chunk)
                ->where('status', DeliveryStatus::PARKED)
                ->when($consumerId !== null, static fn (Builder $q) => $q->where('consumer_id', $consumerId))
                ->where('next_at', '>', $now)
                ->update(['next_at' => $now, 'updated_at' => $now]);
        }

        return $woken;
    }

    /**
     * Makes the wake index rows of a delivery these subjects, writing only what changed (usually nothing,
     * when a delivery parks again on the same subjects).
     *
     * @param list<Subject> $subjects
     */
    public static function remember(DbConnection $db, string $deliveryId, array $subjects): void
    {
        $wanted = array_map(static fn (Subject $s) => $s->key(), $subjects);
        $stored = $db->table('afina_delivery_wakes')->where('delivery_id', $deliveryId)->pluck('subject_key')->map(static fn ($k) => (string) $k)->all();
        $gone = array_values(array_diff($stored, $wanted));
        $new = array_values(array_diff($wanted, $stored));

        if ($gone !== []) {
            $db->table('afina_delivery_wakes')->where('delivery_id', $deliveryId)->whereIn('subject_key', $gone)->delete();
        }

        if ($new !== []) {
            $db->table('afina_delivery_wakes')->insertOrIgnore(array_map(static fn (string $key) => ['subject_key' => $key, 'delivery_id' => $deliveryId], $new));
        }
    }

    /**
     * The subjects of a stored `wake_on`; none when it is empty or unreadable.
     *
     * @return list<Subject>
     */
    public static function subjectsOf(mixed $wakeOn): array
    {
        $subjects = is_string($wakeOn) ? json_decode($wakeOn, true) : null;

        try {
            return is_array($subjects) ? Subject::list($subjects) : [];
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    /**
     * Locks the wake rows of these deliveries. Code that changes both tables calls it before it locks
     * the delivery rows: a publisher holds wake rows when it locks deliveries (wakeKey()), and the other
     * order can deadlock on InnoDB.
     *
     * @param string|list<string> $deliveryIds
     */
    public static function lock(DbConnection $db, string|array $deliveryIds): void
    {
        foreach (array_chunk((array) $deliveryIds, 500) as $chunk) {
            $db->table('afina_delivery_wakes')->whereIn('delivery_id', $chunk)->lockForUpdate()->pluck('delivery_id');
        }
    }

    /**
     * Runs the wake index sync with a lock wait of at most $seconds on MySQL, MariaDB and PostgreSQL, then
     * restores the session's setting. Its waits are behind publishers that may sit in a long shop transaction;
     * the caller treats a wait that gives up (lockWaitGaveUp()) as a possibly missed wake. Other drivers run it as it is.
     *
     * @template T
     * @param \Closure(): T $sync
     * @return T
     */
    public static function withLockWait(DbConnection $db, int $seconds, \Closure $sync): mixed
    {
        if ($db instanceof \Illuminate\Database\Connection && $db->getDriverName() === 'pgsql') {
            return self::withPostgresLockTimeout($db, $seconds, $sync);
        }

        if (!$db instanceof \Illuminate\Database\Connection || !in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $sync();
        }

        try {
            // The write PDO: the SET statements below run there, so the value to restore is its own.
            $previous = (int) ($db->selectOne('select @@session.innodb_lock_wait_timeout as lock_wait', [], false)->lock_wait ?? 50);
            $db->statement('set session innodb_lock_wait_timeout = ' . max(1, $seconds));
        } catch (\Illuminate\Database\QueryException) {
            // Not changeable here: the sync waits as long as the server lets it.
            return $sync();
        }

        try {
            return $sync();
        } finally {
            $db->statement('set session innodb_lock_wait_timeout = ' . max(1, $previous));
        }
    }

    /** Whether a query failed because a lock wait bounded by withLockWait() gave up. */
    public static function lockWaitGaveUp(\Illuminate\Database\QueryException $e): bool
    {
        // PostgreSQL's lock_timeout (55P03) is not among the errors Laravel counts as concurrency errors.
        return $e->getCode() === '55P03';
    }

    /**
     * @template T
     * @param \Closure(): T $sync
     * @return T
     */
    private static function withPostgresLockTimeout(\Illuminate\Database\Connection $db, int $seconds, \Closure $sync): mixed
    {
        // Inside a caller's transaction the setting is local to it, and the sync runs in a savepoint, so a wait
        // that gives up rolls back only the sync instead of aborting the caller's transaction.
        $nested = $db->transactionLevel() > 0;
        $local = $nested ? 'true' : 'false';

        try {
            $previous = (string) $db->selectOne("select current_setting('lock_timeout') as lock_timeout", [], false)->lock_timeout;
            $db->select("select set_config('lock_timeout', ?, {$local})", [max(1, $seconds) . 's'], false);
        } catch (\Illuminate\Database\QueryException) {
            return $sync();
        }

        try {
            return $nested ? $db->transaction($sync) : $sync();
        } finally {
            try {
                $db->select("select set_config('lock_timeout', ?, {$local})", [$previous], false);
            } catch (\Illuminate\Database\QueryException) {
                // The connection's transaction was aborted elsewhere; its rollback restores the setting.
            }
        }
    }

    /** @param string|list<string> $deliveryIds */
    public static function forget(DbConnection $db, string|array $deliveryIds): void
    {
        foreach (array_chunk((array) $deliveryIds, 500) as $chunk) {
            $db->table('afina_delivery_wakes')->whereIn('delivery_id', $chunk)->delete();
        }
    }

    /**
     * Whether an event of one of the subjects was stored after the given stream position.
     *
     * @param list<Subject> $subjects
     */
    public static function publishedAfter(DbConnection $db, array $subjects, int $streamSeq): bool
    {
        foreach ($subjects as $subject) {
            if ($db->table('afina_events')
                ->where('source', $subject->source)
                ->where('source_entity_type', $subject->entityType)
                ->where('source_entity_id', $subject->entityId)
                ->where('stream_seq', '>', $streamSeq)
                ->exists()) {
                return true;
            }
        }

        return false;
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
