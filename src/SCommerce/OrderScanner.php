<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Recovers orders written without model events (query builder, bulk paths) and changes the
 * observers missed. Pages by (updated_at, id) and re-reads an overlap window each time a pass
 * finishes; repeating work is safe because OrderIngest ignores unchanged fingerprints. It cannot
 * see intermediate transitions or hard deletions.
 *
 * The first run publishes nothing: it records a baseline (the newest order and the highest id at
 * that moment) and moves the cursor there, so orders that existed before aFina are sent only by an
 * explicit OrderBackfill. The overlap re-read never goes below the baseline. The baseline row is the
 * newest one before the current second; rows already written in that second (or later) are kept
 * with a content hash and skipped while unchanged, so a later write in the same second is still
 * seen. A cursor saved before the baseline existed has none and keeps scanning as it did.
 */
final class OrderScanner
{
    private const CONSUMER = 'scommerce.order-scan';
    private const CURSOR_TYPE = 'updated_at_id';
    private const BASELINE_KEYS = ['baseline_at', 'baseline_id', 'baseline_updated_at', 'baseline_cursor_id', 'baseline_seen', 'baseline_seen_until'];

    public function __construct(
        private SCommerceAdapter $adapter,
        private OrderIngest $ingest,
        private int $overlapSeconds = 300,
        private ?string $connection = null,
    ) {
    }

    /** @return int orders that produced a new event */
    public function scan(int $limit = 200): int
    {
        $cursor = $this->cursor();

        if ($cursor === null) {
            $this->save($this->baselineCursor());

            return 0;
        }

        $at = (string) ($cursor['updated_at'] ?? '1970-01-01 00:00:00');
        $id = (int) ($cursor['id'] ?? 0);
        $baseline = array_intersect_key($cursor, array_flip(self::BASELINE_KEYS));

        $rows = $this->adapter->orders()
            ->where(static fn ($q) => $q->where('updated_at', '>', $at)->orWhere(static fn ($q) => $q->where('updated_at', $at)->where('id', '>', $id)))
            ->orderBy('updated_at')->orderBy('id')->limit(max(1, $limit))->get();

        $published = 0;
        $seen = (array) ($baseline['baseline_seen'] ?? []);

        foreach ($rows as $order) {
            $key = (string) $order->getKey();

            if (isset($seen[$key])) {
                // There at the baseline: only a change makes it the scan's.
                if ($seen[$key] === self::hash($order->getAttributes())) {
                    continue;
                }

                unset($seen[$key]);
            }

            $published += $this->ingest->ingest($order->getAttributes()) === null ? 0 : 1;
        }

        if ($rows->count() >= max(1, $limit)) {
            $last = $rows->last();
            $next = ['updated_at' => $this->format($last->updated_at ?? $last->created_at), 'id' => (int) $last->getKey()];
        } else {
            $next = ['updated_at' => Carbon::now()->subSeconds($this->overlapSeconds)->format('Y-m-d H:i:s'), 'id' => 0];

            // Orders at or before the baseline were there before aFina: only a backfill sends them.
            if (isset($baseline['baseline_updated_at']) && $next['updated_at'] <= (string) $baseline['baseline_updated_at']) {
                $next = ['updated_at' => (string) $baseline['baseline_updated_at'], 'id' => (int) ($baseline['baseline_cursor_id'] ?? 0)];
            }

            // The overlap re-read no longer reaches the rows kept at the baseline.
            if ($next['updated_at'] > (string) ($baseline['baseline_seen_until'] ?? '')) {
                $seen = [];
            }
        }

        unset($baseline['baseline_seen'], $baseline['baseline_seen_until']);

        if ($seen !== []) {
            $baseline += ['baseline_seen' => $seen, 'baseline_seen_until' => (string) ($cursor['baseline_seen_until'] ?? '')];
        }

        $this->save($next + $baseline);

        return $published;
    }

    /**
     * The orders that existed when the scan first ran: up to `id`, recorded `at`. Null before the
     * first run and for a cursor saved before baselines existed.
     *
     * @return array{at: string, id: int}|null
     */
    public function baseline(): ?array
    {
        $cursor = $this->cursor();

        return isset($cursor['baseline_id'], $cursor['baseline_at'])
            ? ['at' => (string) $cursor['baseline_at'], 'id' => (int) $cursor['baseline_id']]
            : null;
    }

    /** @return array<string, mixed> */
    private function baselineCursor(): array
    {
        $now = Carbon::now()->format('Y-m-d H:i:s');
        // A write later in this second keeps its updated_at, so the cursor stops before this second.
        $newest = $this->adapter->orders()->where('updated_at', '<', $now)->orderByDesc('updated_at')->orderByDesc('id')->first();
        $at = $newest === null ? '1970-01-01 00:00:00' : $this->format($newest->updated_at ?? $newest->created_at ?? '1970-01-01 00:00:00');
        $id = $newest === null ? 0 : (int) $newest->getKey();
        $seen = [];
        $until = $now;

        foreach ($this->adapter->orders()->where('updated_at', '>=', $now)->get() as $order) {
            $seen[(string) $order->getKey()] = self::hash($order->getAttributes());
            $until = max($until, $this->format($order->updated_at));
        }

        return [
            'updated_at' => $at,
            'id' => $id,
            'baseline_at' => $now,
            // The highest id, not the newest row's: an older order with a higher id was there too.
            'baseline_id' => (int) $this->adapter->orders()->max('id'),
            'baseline_updated_at' => $at,
            'baseline_cursor_id' => $id,
        ] + ($seen === [] ? [] : ['baseline_seen' => $seen, 'baseline_seen_until' => $until]);
    }

    /** @param array<string, mixed> $attributes */
    private static function hash(array $attributes): string
    {
        return substr(sha1((string) json_encode($attributes, JSON_PARTIAL_OUTPUT_ON_ERROR)), 0, 16);
    }

    /** @return array<string, mixed>|null null when the scan never ran */
    private function cursor(): ?array
    {
        $json = $this->scope()->value('cursor');
        $cursor = is_string($json) ? json_decode($json, true) : null;

        return is_array($cursor) ? $cursor : null;
    }

    /** @param array<string, mixed> $cursor */
    private function save(array $cursor): void
    {
        $json = json_encode($cursor, JSON_THROW_ON_ERROR);
        $now = Carbon::now();

        if ($this->scope()->update(['cursor' => $json, 'last_success_at' => $now, 'updated_at' => $now, 'revision' => DB::raw('revision + 1')]) === 0) {
            $this->db()->table('afina_checkpoints')->insert(['id' => (string) Str::uuid(), 'connection_id' => '', 'source' => OrderMapper::SOURCE,
                'environment' => '', 'consumer_id' => self::CONSUMER, 'cursor_type' => self::CURSOR_TYPE, 'cursor' => $json,
                'revision' => 1, 'last_success_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function scope(): \Illuminate\Database\Query\Builder
    {
        return $this->db()->table('afina_checkpoints')->where(['connection_id' => '', 'source' => OrderMapper::SOURCE,
            'environment' => '', 'consumer_id' => self::CONSUMER, 'cursor_type' => self::CURSOR_TYPE]);
    }

    private function format(mixed $time): string
    {
        return ($time instanceof \DateTimeInterface ? Carbon::instance(\DateTime::createFromInterface($time)) : Carbon::parse((string) $time))->format('Y-m-d H:i:s');
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
