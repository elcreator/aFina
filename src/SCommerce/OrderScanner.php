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
 */
final class OrderScanner
{
    private const CONSUMER = 'scommerce.order-scan';
    private const CURSOR_TYPE = 'updated_at_id';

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
        $at = $cursor['updated_at'];

        $rows = $this->adapter->orders()
            ->where(static fn ($q) => $q->where('updated_at', '>', $at)->orWhere(static fn ($q) => $q->where('updated_at', $at)->where('id', '>', $cursor['id'])))
            ->orderBy('updated_at')->orderBy('id')->limit(max(1, $limit))->get();

        $published = 0;

        foreach ($rows as $order) {
            $published += $this->ingest->ingest($order->getAttributes()) === null ? 0 : 1;
        }

        if ($rows->count() >= max(1, $limit)) {
            $last = $rows->last();
            $this->save(['updated_at' => $this->format($last->updated_at ?? $last->created_at), 'id' => (int) $last->getKey()]);
        } else {
            $this->save(['updated_at' => Carbon::now()->subSeconds($this->overlapSeconds)->format('Y-m-d H:i:s'), 'id' => 0]);
        }

        return $published;
    }

    /** @return array{updated_at: string, id: int} */
    private function cursor(): array
    {
        $json = $this->scope()->value('cursor');
        $cursor = is_string($json) ? json_decode($json, true) : null;

        return ['updated_at' => (string) ($cursor['updated_at'] ?? '1970-01-01 00:00:00'), 'id' => (int) ($cursor['id'] ?? 0)];
    }

    /** @param array{updated_at: string, id: int} $cursor */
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
