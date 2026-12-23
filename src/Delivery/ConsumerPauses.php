<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

/**
 * Pause state of consumers whose service is unavailable, kept in afina_consumer_pauses
 * so every worker process sees the same state.
 *
 * A wait outcome (DeliveryOutcome::wait()) of an inactive transport pauses the consumer
 * at once; $afterWaits waits in a row without a success pause it too. While paused the
 * delivery worker claims none of its deliveries, except one probe delivery every
 * $probeSeconds, taken by exactly one worker. A probe the service answered with anything
 * but a free wait (DeliveryWorker), a success of a delivery that was already running, or an
 * operator resume lifts the pause.
 *
 * Every transition is a write under the consumer's row lock, and is logged only by the
 * caller whose write made it, so a transition is logged once whatever the number of workers.
 * Log context holds consumer, delivery and event ids, codes, counts and durations only.
 */
final class ConsumerPauses
{
    public const VIA_PROBE = 'probe';
    public const VIA_DELIVERY = 'delivery';
    public const VIA_OPERATOR = 'operator';

    private LoggerInterface $logger;

    public function __construct(
        private int $afterWaits = 10,
        private int $probeSeconds = 300,
        private int $logSeconds = 300,
        ?LoggerInterface $logger = null,
        private ?string $connection = null,
    ) {
        if ($afterWaits < 1 || $probeSeconds < 1 || $logSeconds < 1) {
            throw new \InvalidArgumentException('Pause thresholds and intervals are positive.');
        }

        $this->logger = $logger ?? new NullLogger();
    }

    /** @param array<string, mixed> $config the `delivery.pause` settings */
    public static function fromConfig(array $config, ?LoggerInterface $logger = null): self
    {
        return new self(
            max(1, (int) ($config['after_waits'] ?? 10)),
            max(1, (int) round(60 * (float) ($config['probe_minutes'] ?? 5))),
            max(1, (int) round(60 * (float) ($config['log_minutes'] ?? 5))),
            $logger,
        );
    }

    public function probeSeconds(): int
    {
        return $this->probeSeconds;
    }

    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Paused consumers among the given ones.
     *
     * @param list<string> $consumers
     * @return array<string, Carbon|null> next probe time by consumer id
     */
    public function paused(array $consumers): array
    {
        if ($consumers === []) {
            return [];
        }

        $paused = [];

        foreach ($this->db()->table('afina_consumer_pauses')->whereIn('consumer_id', $consumers)->whereNotNull('paused_at')
            ->get(['consumer_id', 'probe_at']) as $row) {
            $paused[(string) $row->consumer_id] = $row->probe_at === null ? null : Carbon::parse($row->probe_at);
        }

        return $paused;
    }

    /**
     * The authoritative check while claiming, after the delivery row is locked. The shared
     * lock waits for a pause being written, so no delivery is claimed after a pause commits.
     */
    public function isPaused(DbConnection $db, string $consumerId): bool
    {
        $row = $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)->sharedLock()->first(['paused_at']);

        return $row !== null && $row->paused_at !== null;
    }

    /**
     * Takes the probe slot of a paused consumer whose probe is due by moving the next
     * probe on; true for exactly one caller. A crashed prober only delays the next probe.
     */
    public function takeProbe(string $consumerId, Carbon $now): bool
    {
        return $this->db()->table('afina_consumer_pauses')
            ->where('consumer_id', $consumerId)
            ->whereNotNull('paused_at')
            ->where(static fn ($q) => $q->whereNull('probe_at')->orWhere('probe_at', '<=', $now))
            ->update(['probe_at' => $now->copy()->addSeconds($this->probeSeconds), 'updated_at' => $now]) === 1;
    }

    /** Gives back a probe slot taken at $takenAt that no probe used; a later probe time is left as it is. */
    public function releaseProbe(string $consumerId, Carbon $takenAt): void
    {
        $this->db()->table('afina_consumer_pauses')
            ->where('consumer_id', $consumerId)
            ->whereNotNull('paused_at')
            ->where('probe_at', '<=', $takenAt->copy()->addSeconds($this->probeSeconds))
            ->update(['probe_at' => $takenAt, 'updated_at' => $takenAt]);
    }

    /** Whether a success has anything to reset, read without a lock to keep plain successes cheap. */
    public function tracks(string $consumerId): bool
    {
        return $this->db()->table('afina_consumer_pauses')->where('consumer_id', $consumerId)
            ->where(static fn ($q) => $q->where('waits', '>', 0)->orWhereNotNull('paused_at'))
            ->exists();
    }

    /**
     * Counts a wait outcome whose fenced completion just succeeded, inside that transaction.
     * A batch push counts once, whatever the number of its deliveries that waited.
     *
     * @param int $deferred deliveries of the push that were deferred, for the deferral summary
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}> log entries to write after commit
     */
    public function waited(DbConnection $db, Lease $lease, DeliveryOutcome $outcome, Carbon $now, int $deferred = 1): array
    {
        $row = $this->lockRow($db, $lease->consumerId, true);
        $waits = (int) $row->waits + 1;
        $values = ['waits' => $waits, 'updated_at' => $now];
        $logs = [];

        if ($row->paused_at === null && ($outcome->code === DeliveryOutcome::INACTIVE || $waits >= $this->afterWaits)) {
            $values += ['paused_at' => $now, 'probe_at' => $now->copy()->addSeconds($this->probeSeconds), 'reason' => $outcome->code];
            $logs[] = [LogLevel::WARNING, 'aFina delivery consumer paused', [
                'consumer_id' => $lease->consumerId,
                'reason' => $outcome->code,
                'waits' => $waits,
                'probe_seconds' => $this->probeSeconds,
                'event_id' => $lease->eventId,
            ]];
        }

        if ($outcome->code === DeliveryOutcome::DEFERRED) {
            $deferred += (int) $row->deferred;
            $last = $row->deferred_logged_at === null ? null : Carbon::parse($row->deferred_logged_at);

            if ($last === null || $last->lessThanOrEqualTo($now->copy()->subSeconds($this->logSeconds))) {
                $logs[] = [LogLevel::INFO, 'aFina delivery deferred by the service', [
                    'consumer_id' => $lease->consumerId,
                    'deferred' => $deferred,
                    'since_seconds' => $last === null ? 0 : (int) $last->diffInSeconds($now, true),
                    'retry_after_seconds' => $outcome->retryAfterSeconds,
                ]];
                $values += ['deferred' => 0, 'deferred_logged_at' => $now];
            } else {
                $values += ['deferred' => $deferred];
            }
        }

        $db->table('afina_consumer_pauses')->where('consumer_id', $lease->consumerId)->update($values);

        return $logs;
    }

    /**
     * Resets the wait count after a success and lifts a pause, inside the completion transaction.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public function succeeded(DbConnection $db, string $consumerId, string $via, Carbon $now): array
    {
        $row = $this->lockRow($db, $consumerId, false);

        return $row === null ? [] : $this->reset($db, $row, $via, $now) ?? [];
    }

    /**
     * Lifts a pause under the row lock.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>|null null when the consumer was not paused
     */
    public function resumeLocked(DbConnection $db, string $consumerId, Carbon $now): ?array
    {
        $row = $this->lockRow($db, $consumerId, false);

        return $row === null || $row->paused_at === null ? null : $this->reset($db, $row, self::VIA_OPERATOR, $now);
    }

    /**
     * Current state of every consumer that waited, for operators and health pages.
     *
     * @return list<array{consumer_id: string, paused: bool, reason: string|null, paused_at: Carbon|null, probe_at: Carbon|null, waits: int}>
     */
    public function all(): array
    {
        return $this->db()->table('afina_consumer_pauses')->orderBy('consumer_id')->get()
            ->map(static fn ($row) => [
                'consumer_id' => (string) $row->consumer_id,
                'paused' => $row->paused_at !== null,
                'reason' => $row->reason === null ? null : (string) $row->reason,
                'paused_at' => $row->paused_at === null ? null : Carbon::parse($row->paused_at),
                'probe_at' => $row->probe_at === null ? null : Carbon::parse($row->probe_at),
                'waits' => (int) $row->waits,
            ])->values()->all();
    }

    /**
     * Writes log entries; a failing logger never breaks a delivery.
     *
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $entries
     */
    public function log(array $entries): void
    {
        foreach ($entries as [$level, $message, $context]) {
            try {
                $this->logger->log($level, $message, $context);
            } catch (\Throwable) {
                // Logging is best effort.
            }
        }
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}>|null */
    private function reset(DbConnection $db, object $row, string $via, Carbon $now): ?array
    {
        $consumerId = (string) $row->consumer_id;
        $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)
            ->update(['waits' => 0, 'paused_at' => null, 'probe_at' => null, 'reason' => null, 'updated_at' => $now]);

        if ($row->paused_at === null) {
            return null;
        }

        return [[LogLevel::INFO, 'aFina delivery consumer resumed', [
            'consumer_id' => $consumerId,
            'reason' => $row->reason === null ? null : (string) $row->reason,
            'paused_seconds' => (int) Carbon::parse($row->paused_at)->diffInSeconds($now, true),
            'via' => $via,
        ]]];
    }

    private function lockRow(DbConnection $db, string $consumerId, bool $create): ?object
    {
        $query = static fn () => $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)->lockForUpdate()->first();
        $row = $query();

        if ($row === null && $create) {
            $db->table('afina_consumer_pauses')->insertOrIgnore(['consumer_id' => $consumerId, 'waits' => 0, 'deferred' => 0]);
            $row = $query();
        }

        return $row;
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
