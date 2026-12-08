<?php

namespace Elcreator\aFina\Documents;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Watches the deadlines packages recorded on documents (`afina:documents:deadlines`, from the CMS
 * scheduler). A deadline within `documents.deadlines.warn_before` hours of its end (per kind, else
 * `default`, 24 by default) moves to `warned` and publishes `DocumentDeadlineApproaching`; one whose last
 * day ended moves to `overdue` and publishes `DocumentDeadlineMissed`, without the warning when it was
 * never warned. Each move is one transaction: a conditional update from the state the run read, and the
 * event in the outbox only when that update changed the row, so concurrent runs publish each event once.
 * Fulfilled and waived deadlines are never moved.
 */
final class DeadlineWatcher
{
    public const DEFAULT_WARN_HOURS = 24;

    /** Most deadlines one run moves. */
    public const BATCH = 500;

    public const APPROACHING = 'approaching';
    public const OVERDUE = 'overdue';
    public const FILTERS = [self::APPROACHING, self::OVERDUE];

    /** @var array<string, int> hours per kind, `default` for the rest */
    private array $warnBefore;

    /** @param array<string, int|string> $warnBefore hours per deadline kind, `default` for the others */
    public function __construct(private ?EventPublisher $publisher = null, array $warnBefore = [], private ?DocumentQueries $queries = null,
        private ?string $connection = null)
    {
        $this->warnBefore = ['default' => self::DEFAULT_WARN_HOURS];

        foreach ($warnBefore as $kind => $hours) {
            if (!is_numeric($hours) || (int) $hours < 0) {
                throw new \InvalidArgumentException("documents.deadlines.warn_before.{$kind} is a number of hours, 0 or more.");
            }

            $this->warnBefore[(string) $kind] = (int) $hours;
        }
    }

    /** @param array<string, mixed> $documents the `documents` settings */
    public static function fromSettings(array $documents, ?EventPublisher $publisher = null): self
    {
        return new self($publisher, (array) ($documents['deadlines']['warn_before'] ?? []));
    }

    /** Hours before its end a deadline of this kind warns. */
    public function warnHours(string $kind): int
    {
        return $this->warnBefore[$kind] ?? $this->warnBefore['default'];
    }

    /**
     * Moves the deadlines that are due: missed ones first, so one already past publishes only its miss.
     *
     * @return array{warned: int, overdue: int, failed: int, errors: list<string>}
     */
    public function run(int $limit = self::BATCH, ?CarbonInterface $now = null): array
    {
        $report = ['warned' => 0, 'overdue' => 0, 'failed' => 0, 'errors' => []];
        $db = $this->db();

        if (!DeadlineStore::installed($db)) {
            return $report;
        }

        $now = Carbon::instance($now ?? Carbon::now());
        $limit = max(1, $limit);
        $missed = $this->scope($db->table(DeadlineStore::TABLE), self::OVERDUE, $now)->whereIn('state', [WatchedDeadline::OPEN, WatchedDeadline::WARNED])
            ->orderBy('due_at')->orderBy('id')->limit($limit)->get()->all();
        $warn = count($missed) >= $limit ? [] : $this->scope($db->table(DeadlineStore::TABLE), self::APPROACHING, $now)->where('state', WatchedDeadline::OPEN)
            ->orderBy('due_at')->orderBy('id')->limit($limit - count($missed))->get()->all();

        foreach ([[WatchedDeadline::OVERDUE, $missed], [WatchedDeadline::WARNED, $warn]] as [$to, $rows]) {
            foreach ($rows as $row) {
                try {
                    if ($this->advance($db, $row, $to, $now)) {
                        $report[$to === WatchedDeadline::OVERDUE ? 'overdue' : 'warned']++;
                    }
                } catch (\Throwable $e) {
                    $report['failed']++;
                    $report['errors'][] = "{$row->kind} of document row {$row->document_id}: {$e->getMessage()}";
                }
            }
        }

        return $report;
    }

    /**
     * Narrows a query of `afina_document_deadlines` to deadlines approaching (watched, within their warning
     * time, not yet ended) or overdue (watched, ended), by the clock rather than the stored state, so a list is
     * right even before the watcher ran.
     */
    public function scope(Builder $query, string $filter, ?CarbonInterface $now = null): Builder
    {
        $now = Carbon::instance($now ?? Carbon::now());
        $at = DeadlineStore::column($now);

        if ($filter === self::OVERDUE) {
            return $query->whereIn('state', WatchedDeadline::WATCHED)->where('due_at', '<=', $at);
        }

        if ($filter !== self::APPROACHING) {
            throw new \InvalidArgumentException('A deadline filter is ' . implode(' or ', self::FILTERS) . '.');
        }

        $kinds = array_diff_key($this->warnBefore, ['default' => true]);

        return $query->whereIn('state', [WatchedDeadline::OPEN, WatchedDeadline::WARNED])->where('due_at', '>', $at)
            ->where(function (Builder $q) use ($kinds, $now) {
                foreach ($kinds as $kind => $hours) {
                    $q->orWhere(static fn (Builder $q) => $q->where('kind', (string) $kind)->where('due_at', '<=', DeadlineStore::column($now->copy()->addHours($hours))));
                }

                $q->orWhere(fn (Builder $q) => $q->whereNotIn('kind', array_map('strval', array_keys($kinds)))
                    ->where('due_at', '<=', DeadlineStore::column($now->copy()->addHours($this->warnBefore['default']))));
            });
    }

    /** @return bool whether this run moved it */
    private function advance(DbConnection $db, object $row, string $to, Carbon $now): bool
    {
        return $db->transaction(function (DbConnection $db) use ($row, $to, $now) {
            // The document first, as the registry locks it, so both take their locks in the same order.
            $document = $db->table('afina_documents')->where('id', $row->document_id)->lockForUpdate()->first();
            $eventId = IntegrationEvent::newId();
            $missed = $to === WatchedDeadline::OVERDUE;
            $announced = $missed ? ['overdue_at' => DeadlineStore::column($now), 'missed_event_id' => $eventId]
                : ['warned_at' => DeadlineStore::column($now), 'approaching_event_id' => $eventId];
            $moved = $db->table(DeadlineStore::TABLE)->where('id', $row->id)->where('state', $row->state)->where('due_at', $row->due_at)
                ->update($announced + ['state' => $to, 'announced' => DeadlineStore::announce($row, $announced), 'updated_at' => $now]);

            // Another run moved it, the package fulfilled it or replaced its end since this run read it.
            if ($moved !== 1) {
                return false;
            }

            if ($document !== null) {
                $document = ($this->queries ?? new DocumentQueries($this->connection))->hydrateMany([$document])[0];
                $deadline = DeadlineStore::hydrateDeadline($row);
                $this->publisher()->publish($missed
                    ? DocumentEvents::deadlineMissed($document, $deadline, $eventId)
                    : DocumentEvents::deadlineApproaching($document, $deadline, $eventId, Timestamp::format($now)));
            }

            return true;
        });
    }

    private function publisher(): EventPublisher
    {
        return $this->publisher ??= Container::getInstance()->make(EventPublisher::class);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
