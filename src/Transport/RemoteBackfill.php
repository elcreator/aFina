<?php

namespace Elcreator\aFina\Transport;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Delivery\CatchUpInterface;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives the `remote` consumer the events published while the transport was off. Its
 * fan-out watermark lives in afina_checkpoints; while the consumer is registered and
 * the transport enabled, each catch-up creates the missing `remote` rows from there to
 * the stream head in one locked pass and moves the watermark to the head. Events that
 * already have a `remote` row, such as those published while the transport was on, are
 * left as they are.
 *
 * The look-back is bounded: at most $maxEvents positions before the head and, when
 * $maxDays is above 0, no event older than that. Older events are skipped for good.
 */
final class RemoteBackfill implements CatchUpInterface
{
    public const SOURCE = 'afina';
    public const CURSOR_TYPE = 'fanout';
    private const PAGE = 500;

    /**
     * @param int $maxEvents most stream positions looked back; 0 turns the catch-up off
     * @param int $maxDays oldest event age taken, in days; 0 means no age limit
     */
    public function __construct(
        private SubscriptionRegistry $subscriptions,
        private RemoteTransportInterface $transport,
        private CheckpointRepository $checkpoints,
        private int $maxEvents = 10000,
        private int $maxDays = 30,
        private ?string $connection = null,
    ) {
        if ($maxEvents < 0 || $maxDays < 0) {
            throw new \InvalidArgumentException('Catch-up limits are 0 or more.');
        }
    }

    public static function scope(): CheckpointScope
    {
        return new CheckpointScope(RemoteDeliverySubscriber::CONSUMER, self::CURSOR_TYPE, source: self::SOURCE);
    }

    public function catchUp(): int
    {
        if ($this->subscriptions->subscriber(RemoteDeliverySubscriber::CONSUMER) === null || !$this->transport->capabilities()->enabled) {
            return 0;
        }

        $db = $this->db();
        $stored = $this->checkpoints->get(self::scope());

        if ($stored !== null && $stored->watermark() >= (int) $db->table('afina_events')->max('stream_seq')) {
            return 0;
        }

        $created = 0;
        $this->checkpoints->locked(self::scope(), function (Checkpoint $current) use ($db, &$created) {
            $head = (int) $db->table('afina_events')->max('stream_seq');

            if ($head <= $current->watermark()) {
                return null;
            }

            $created = $this->fill($db, max($current->watermark(), $head - $this->maxEvents), $head);

            return [CheckpointRepository::WATERMARK => $head] + $current->cursor;
        });

        return $created;
    }

    /** Creates the missing `remote` rows for stream positions in ($after, $head]. */
    private function fill(DbConnection $db, int $after, int $head): int
    {
        $cutoff = $this->maxDays > 0 ? Carbon::now()->subDays($this->maxDays) : null;
        $created = 0;

        while ($after < $head) {
            $query = $db->table('afina_events')
                ->where('stream_seq', '>', $after)
                ->where('stream_seq', '<=', $head)
                ->orderBy('stream_seq')
                ->limit(self::PAGE);

            if ($cutoff !== null) {
                $query->where('created_at', '>=', $cutoff);
            }

            $rows = $query->get(['stream_seq', 'event_id', 'canonical_bytes']);

            if ($rows->isEmpty()) {
                break;
            }

            $after = (int) $rows->last()->stream_seq;
            $existing = array_flip($db->table('afina_deliveries')
                ->where('consumer_id', RemoteDeliverySubscriber::CONSUMER)
                ->whereIn('event_id', $rows->pluck('event_id')->all())
                ->pluck('event_id')->map(static fn ($id) => (string) $id)->all());
            $now = Carbon::now();
            $insert = [];

            foreach ($rows as $row) {
                if (isset($existing[(string) $row->event_id]) || !$this->matches((string) $row->canonical_bytes)) {
                    continue;
                }

                $insert[] = [
                    'id' => (string) Str::uuid(),
                    'event_id' => (string) $row->event_id,
                    'consumer_id' => RemoteDeliverySubscriber::CONSUMER,
                    'status' => DeliveryStatus::QUEUED,
                    'attempts' => 0,
                    'next_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($insert !== []) {
                $created += $db->table('afina_deliveries')->insertOrIgnore($insert);
            }
        }

        return $created;
    }

    /** The same subscription match publish() applies; an unreadable stored event is skipped. */
    private function matches(string $canonical): bool
    {
        try {
            $event = IntegrationEvent::fromJson($canonical);
        } catch (\Throwable) {
            return false;
        }

        return in_array(RemoteDeliverySubscriber::CONSUMER, $this->subscriptions->consumersFor($event), true);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
