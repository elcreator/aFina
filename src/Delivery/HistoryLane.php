<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

/**
 * Shared state of each consumer's history lane, kept with its pause state in
 * afina_consumer_pauses so every worker process sees it:
 *
 * - throttle: one worker at a time takes a history batch slot, and the next slot opens
 *   after rows * 60 / $maxPerMinute seconds, so no more than $maxPerMinute history rows
 *   are claimed per minute whatever the number of workers;
 * - operator pause of the history lane (DeliveryOperations::pauseHistory()); live
 *   deliveries are not affected;
 * - slow-down: after a batch the service took only partly, deferring the rest with a
 *   Retry-After, no delivery of the consumer is claimed before that time; after such a
 *   history batch, only the history lane waits (holdHistory()).
 */
final class HistoryLane
{
    private LoggerInterface $logger;

    public function __construct(
        private int $maxPerMinute = 60,
        ?LoggerInterface $logger = null,
        private ?string $connection = null,
    ) {
        if ($maxPerMinute < 1) {
            throw new \InvalidArgumentException('The history rate is at least 1 per minute.');
        }

        $this->logger = $logger ?? new NullLogger();
    }

    /** @param array<string, mixed> $config the `transport.history` settings */
    public static function fromConfig(array $config, ?LoggerInterface $logger = null): self
    {
        return new self(max(1, (int) ($config['max_per_minute'] ?? 60)), $logger);
    }

    public function maxPerMinute(): int
    {
        return $this->maxPerMinute;
    }

    /** Most history records in one batch: the consumer's batch size, within the per-minute limit. */
    public function batchSize(int $consumerBatchSize): int
    {
        return max(1, min($consumerBatchSize, $this->maxPerMinute));
    }

    /**
     * Consumers held back by a slow-down at $now.
     *
     * @param list<string> $consumers
     * @return list<string>
     */
    public function slowed(array $consumers, Carbon $now): array
    {
        return $consumers === [] ? [] : $this->db()->table('afina_consumer_pauses')
            ->whereIn('consumer_id', $consumers)->where('slow_until', '>', $now)
            ->pluck('consumer_id')->map(static fn ($id) => (string) $id)->all();
    }

    /**
     * Consumers whose history lane an operator paused.
     *
     * @param list<string> $consumers
     * @return list<string>
     */
    public function paused(array $consumers): array
    {
        return $consumers === [] ? [] : $this->db()->table('afina_consumer_pauses')
            ->whereIn('consumer_id', $consumers)->whereNotNull('history_paused_at')
            ->pluck('consumer_id')->map(static fn ($id) => (string) $id)->all();
    }

    /**
     * Consumers whose history lane may take a batch at $now: not paused by an operator, slot due.
     *
     * @param list<string> $consumers
     * @return list<string>
     */
    public function open(array $consumers, Carbon $now): array
    {
        if ($consumers === []) {
            return [];
        }

        $closed = $this->db()->table('afina_consumer_pauses')->whereIn('consumer_id', $consumers)
            ->where(static fn ($q) => $q->whereNotNull('history_paused_at')->orWhere('history_next_at', '>', $now))
            ->pluck('consumer_id')->map(static fn ($id) => (string) $id)->all();

        return array_values(array_diff($consumers, $closed));
    }

    /** Takes the consumer's history slot for $rows rows; true for exactly one caller while the slot is due. */
    public function take(string $consumerId, int $rows, Carbon $now): bool
    {
        $db = $this->db();
        $db->table('afina_consumer_pauses')->insertOrIgnore(['consumer_id' => $consumerId, 'waits' => 0, 'deferred' => 0]);

        return $db->table('afina_consumer_pauses')
            ->where('consumer_id', $consumerId)
            ->whereNull('history_paused_at')
            ->where(static fn ($q) => $q->whereNull('history_next_at')->orWhere('history_next_at', '<=', $now))
            ->update(['history_next_at' => $now->copy()->addSeconds($this->interval($rows)), 'updated_at' => $now]) === 1;
    }

    /** Gives back the part of a slot taken at $takenAt for $reserved rows that $used rows did not need. */
    public function release(string $consumerId, int $reserved, int $used, Carbon $takenAt): void
    {
        if ($used >= $reserved) {
            return;
        }

        $this->db()->table('afina_consumer_pauses')
            ->where('consumer_id', $consumerId)
            ->where('history_next_at', '<=', $takenAt->copy()->addSeconds($this->interval($reserved)))
            ->update(['history_next_at' => $used > 0 ? $takenAt->copy()->addSeconds($this->interval($used)) : null]);
    }

    /** Claims none of the consumer's deliveries for $seconds, unless a longer slow-down is already set. */
    public function slowDown(string $consumerId, int $seconds, Carbon $now): void
    {
        $db = $this->db();
        $until = $now->copy()->addSeconds(max(1, $seconds));
        $db->table('afina_consumer_pauses')->insertOrIgnore(['consumer_id' => $consumerId, 'waits' => 0, 'deferred' => 0]);
        $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)
            ->where(static fn ($q) => $q->whereNull('slow_until')->orWhere('slow_until', '<', $until))
            ->update(['slow_until' => $until, 'updated_at' => $now]);
    }

    /** Takes no history batch of the consumer for $seconds, unless its next slot is later already. */
    public function holdHistory(string $consumerId, int $seconds, Carbon $now): void
    {
        $db = $this->db();
        $until = $now->copy()->addSeconds(max(1, $seconds));
        $db->table('afina_consumer_pauses')->insertOrIgnore(['consumer_id' => $consumerId, 'waits' => 0, 'deferred' => 0]);
        $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)
            ->where(static fn ($q) => $q->whereNull('history_next_at')->orWhere('history_next_at', '<', $until))
            ->update(['history_next_at' => $until, 'updated_at' => $now]);
    }

    /** The authoritative check while claiming a history row, after the delivery row is locked. */
    public function isPaused(DbConnection $db, string $consumerId): bool
    {
        $row = $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)->sharedLock()->first(['history_paused_at']);

        return $row !== null && $row->history_paused_at !== null;
    }

    /**
     * Pauses the consumer's history lane under the row lock.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>|null null when it was paused already
     */
    public function pauseLocked(DbConnection $db, string $consumerId, Carbon $now): ?array
    {
        $db->table('afina_consumer_pauses')->insertOrIgnore(['consumer_id' => $consumerId, 'waits' => 0, 'deferred' => 0]);
        $row = $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)->lockForUpdate()->first();

        if ($row->history_paused_at !== null) {
            return null;
        }

        $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)->update(['history_paused_at' => $now, 'updated_at' => $now]);

        return [[LogLevel::INFO, 'aFina delivery history lane paused', ['consumer_id' => $consumerId]]];
    }

    /**
     * Lifts an operator pause of the history lane under the row lock.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>|null null when it was not paused
     */
    public function resumeLocked(DbConnection $db, string $consumerId, Carbon $now): ?array
    {
        $row = $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)->lockForUpdate()->first();

        if ($row === null || $row->history_paused_at === null) {
            return null;
        }

        $db->table('afina_consumer_pauses')->where('consumer_id', $consumerId)->update(['history_paused_at' => null, 'updated_at' => $now]);

        return [[LogLevel::INFO, 'aFina delivery history lane resumed', [
            'consumer_id' => $consumerId,
            'paused_seconds' => (int) Carbon::parse($row->history_paused_at)->diffInSeconds($now, true),
        ]]];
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

    private function interval(int $rows): int
    {
        return (int) ceil(max(1, $rows) * 60 / $this->maxPerMinute);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
