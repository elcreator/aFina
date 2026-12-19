<?php

namespace Elcreator\aFina\Commerce;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Reads the source journal, where an order source keeps each change under `order:<local id>` with the snapshots around it. */
final class JournalOrderStatusHistory implements OrderStatusHistoryInterface
{
    /** The newest changes of an order lastEntered() looks at. */
    public const MAX_CHANGES = 1000;

    private const ORDER = 'order';
    private const PAGE = 50;

    public function __construct(private ?string $connection = null)
    {
    }

    public function change(IntegrationEvent $event): OrderStatusChange
    {
        if ($event->source_entity_type !== self::ORDER) {
            return new OrderStatusChange();
        }

        $row = $this->journal($event->source, $event->source_entity_id)->where('event_id', $event->event_id)->first();

        return $row === null ? new OrderStatusChange() : self::changeOf($row);
    }

    public function lastEntered(string $source, string $environment, string $localId, array $statuses): ?OrderStatusChange
    {
        $revision = null;

        for ($seen = 0; $seen < self::MAX_CHANGES; $seen += self::PAGE) {
            // By afina_source_journal_revision_unique. Rows carry whole snapshots, hence the small pages.
            $rows = $this->journal($source, $localId)->where('environment', $environment)
                ->when($revision !== null, static fn (Builder $q) => $q->where('revision', '<', $revision))
                ->orderByDesc('revision')->limit(self::PAGE)->get();

            foreach ($rows as $row) {
                $change = self::changeOf($row);
                $entered = $change->entered($statuses);

                if ($entered !== false) {
                    // Behind an unknown change only an older entry could be found, which may not be the last one.
                    return $entered ? $change : null;
                }

                $revision = $change->revision;
            }

            if ($rows->count() < self::PAGE) {
                return null;
            }
        }

        return null;
    }

    private function journal(string $source, string $localId): Builder
    {
        return $this->db()->table('afina_source_journal')
            ->select(['environment', 'revision', 'event_id', 'before', 'after', 'created_at', 'recorded_at'])
            ->where('source', $source)->where('aggregate_key', self::ORDER . ':' . $localId);
    }

    private static function changeOf(object $row): OrderStatusChange
    {
        return new OrderStatusChange(
            self::status($row->before),
            self::status($row->after),
            self::time($row),
            $row->event_id,
            (string) $row->environment,
            (int) $row->revision,
        );
    }

    private static function time(object $row): ?\DateTimeImmutable
    {
        $time = match (true) {
            $row->recorded_at !== null => Carbon::parse((string) $row->recorded_at, 'UTC'),
            // An entry from before recorded_at: in the site's time zone.
            $row->created_at !== null => Carbon::parse((string) $row->created_at)->utc(),
            default => null,
        };

        return $time?->toDateTimeImmutable();
    }

    private static function status(mixed $snapshot): ?int
    {
        $data = is_string($snapshot) ? json_decode($snapshot, true) : null;
        $status = is_array($data) ? ($data['status'] ?? null) : null;

        return is_int($status) ? $status : null;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
