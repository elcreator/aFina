<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Liveness of background workers for health checks: one row per worker name, overwritten on every beat. */
final class Heartbeat
{
    /** A worker whose last beat is older than this does not run. */
    public const STALE_SECONDS = 600;

    public function __construct(private ?string $connection = null)
    {
    }

    /** @param array<string, int|string> $stats counters of the current run; never secrets */
    public function beat(string $worker, array $stats = []): void
    {
        DB::connection($this->connection)->table('afina_heartbeats')->upsert([[
            'worker' => $worker,
            'host' => substr((string) gethostname(), 0, 191),
            'pid' => getmypid() ?: null,
            'beat_at' => Carbon::now(),
            'stats' => json_encode($stats, JSON_THROW_ON_ERROR),
        ]], ['worker'], ['host', 'pid', 'beat_at', 'stats']);
    }

    /** @return array{worker: string, host: string, pid: int|null, beat_at: Carbon, stats: array<string, mixed>}|null */
    public function last(string $worker): ?array
    {
        $row = DB::connection($this->connection)->table('afina_heartbeats')->where('worker', $worker)->first();

        if ($row === null || $row->beat_at === null) {
            return null;
        }

        return [
            'worker' => (string) $row->worker,
            'host' => (string) $row->host,
            'pid' => $row->pid === null ? null : (int) $row->pid,
            'beat_at' => Carbon::parse($row->beat_at),
            'stats' => $row->stats === null ? [] : json_decode($row->stats, true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    public function isFresh(string $worker, int $maxAgeSeconds): bool
    {
        $last = $this->last($worker);

        return $last !== null && $last['beat_at']->greaterThanOrEqualTo(Carbon::now()->subSeconds($maxAgeSeconds));
    }
}
