<?php

namespace Elcreator\aFina\Transport;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Delivery\CatchUpInterface;
use Elcreator\aFina\Delivery\DeliveryAnswer;
use Elcreator\aFina\Delivery\DeliveryLane;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

/**
 * Gives the `remote` consumer older events through the history lane (DeliveryLane):
 * those from before the connection that the site owner chose to share (decideHistory()),
 * and those published while the transport was off.
 *
 * Nothing older is created until a decision is recorded. The fan-out watermark and the
 * decision live in one afina_checkpoints cursor. While the consumer is registered and the
 * transport enabled, each catch-up creates the next portion of missing `remote` rows after
 * the watermark, at most $chunk of them and only once fewer than $chunk history rows are
 * still unsent, so the backlog stays small. Events that already have a `remote` row, such
 * as those published while the transport was on, are left as they are.
 *
 * Positions up to the stream head at the decision take events recorded since the decided
 * period began. Later gaps look back at most $maxEvents positions before the head and,
 * when $maxDays is above 0, no event older than that; older events are skipped for good.
 */
final class RemoteBackfill implements CatchUpInterface
{
    public const SOURCE = 'afina';
    public const CURSOR_TYPE = 'fanout';

    /** afina_delivery_actions.action of a history decision. */
    public const ACTION = 'history';

    /** Catch-up kinds, in logs: the decided history, or a gap while the transport was off. */
    public const KIND_HISTORY = 'history';
    public const KIND_RECONNECT = 'reconnect';

    private const PAGE = 500;
    private const PAGES_PER_CALL = 20;
    private const DATE = 'Y-m-d H:i:s';

    private LoggerInterface $logger;

    /**
     * @param int $maxEvents most stream positions a later gap looks back; 0 turns gap catch-up off
     * @param int $maxDays oldest event age a later gap takes, in days; 0 means no age limit
     * @param int $chunk most history rows created at once, and the unsent backlog below which more are created
     * @param int $historyMaxDays longest period a decision may share
     * @param int $logSeconds least time between progress logs
     */
    public function __construct(
        private SubscriptionRegistry $subscriptions,
        private RemoteTransportInterface $transport,
        private CheckpointRepository $checkpoints,
        private int $maxEvents = 10000,
        private int $maxDays = 30,
        private ?string $connection = null,
        private int $chunk = 200,
        private int $historyMaxDays = 30,
        ?LoggerInterface $logger = null,
        private int $logSeconds = 300,
    ) {
        if ($maxEvents < 0 || $maxDays < 0) {
            throw new \InvalidArgumentException('Catch-up limits are 0 or more.');
        }

        if ($chunk < 1 || $historyMaxDays < 1 || $logSeconds < 1) {
            throw new \InvalidArgumentException('The history chunk, period and log interval are positive.');
        }

        $this->logger = $logger ?? new NullLogger();
    }

    public static function scope(): CheckpointScope
    {
        return new CheckpointScope(RemoteDeliverySubscriber::CONSUMER, self::CURSOR_TYPE, source: self::SOURCE);
    }

    public function historyMaxDays(): int
    {
        return $this->historyMaxDays;
    }

    /**
     * Records the owner's history decision with its actor in afina_delivery_actions, in the
     * transaction that moves the cursor. A later decision replaces it: none() also stops a
     * running catch-up and cancels its unsent and running history deliveries; days() starts from the
     * new period, requeueing history deliveries an earlier none() cancelled, except those the
     * service took while being cancelled (answer `held`).
     *
     * A running delivery that none() cancels keeps its lease, so its worker's late answer and
     * receipt are still recorded on the cancelled row (DeliveryWorker): in flight while
     * lease_until lies ahead, then `answer` tells whether the service holds it.
     *
     * @param int $floor no history at or below this stream position, e.g. what was already reported
     *                   elsewhere; the highest floor of all decisions is kept
     * @param bool $firstOnly refuse days() once any decision is recorded; none() always passes
     * @return array{from_seq: int, to_seq: int, events: int} the stream range the history covers
     * @throws \InvalidArgumentException when the period is longer than historyMaxDays() or the floor is negative
     * @throws HistoryAlreadyDecidedException with $firstOnly, for days() after a recorded decision
     */
    public function decideHistory(HistoryDecision $decision, int $floor = 0, bool $firstOnly = false): array
    {
        if ($decision->days > $this->historyMaxDays) {
            throw new \InvalidArgumentException("History goes back at most {$this->historyMaxDays} days.");
        }

        if ($floor < 0) {
            throw new \InvalidArgumentException('The history floor is 0 or more.');
        }

        $db = $this->db();
        $logs = [];
        $result = [];

        $this->checkpoints->locked(self::scope(), function (Checkpoint $current) use ($db, $decision, $floor, $firstOnly, &$logs, &$result) {
            $logs = [];
            $now = Carbon::now();
            $head = (int) $db->table('afina_events')->max('stream_seq');
            $cursor = $current->cursor;
            $previous = is_array($cursor['history'] ?? null) ? (string) ($cursor['history']['code'] ?? '') : null;
            $since = null;
            $cancelled = 0;

            if ($firstOnly && $previous !== null && $decision->mode === HistoryDecision::DAYS) {
                throw new HistoryAlreadyDecidedException('The history decision is already recorded.');
            }

            $floor = min($head, max($floor, (int) ($cursor['history']['floor'] ?? 0)));

            if ($decision->mode === HistoryDecision::NONE) {
                $from = $head;
                $watermark = $head;
                $cancelled = $db->table('afina_deliveries')
                    ->where('consumer_id', RemoteDeliverySubscriber::CONSUMER)
                    ->where('lane', DeliveryLane::HISTORY)
                    ->whereIn('status', [...DeliveryStatus::DUE, DeliveryStatus::RUNNING])
                    // A running one is cancelled too, keeping its lease for the worker's late answer.
                    ->update(['status' => DeliveryStatus::CANCELLED, 'completed_at' => $now, 'updated_at' => $now]);

                if (is_array($cursor['run'] ?? null)) {
                    $logs[] = $this->finished($cursor['run'], $now, true);
                    unset($cursor['run']);
                }
            } else {
                $since = $now->copy()->subDays($decision->days)->format(self::DATE);
                $first = (int) $db->table('afina_events')->where('stream_seq', '<=', $head)->where('created_at', '>=', $since)->min('stream_seq');
                $from = max($floor, $first > 0 ? $first - 1 : $head);
                $watermark = max($floor, $previous === null ? $from : min($current->watermark(), $from));
            }

            $events = $from >= $head ? 0 : $db->table('afina_events')->where('stream_seq', '>', $from)->where('stream_seq', '<=', $head)
                ->when($since !== null, static fn ($q) => $q->where('created_at', '>=', $since))->count();
            $cursor[CheckpointRepository::WATERMARK] = $watermark;
            $cursor['history'] = [
                'code' => $decision->code(),
                'decision' => $decision->mode,
                'days' => $decision->mode === HistoryDecision::DAYS ? $decision->days : null,
                'since' => $since,
                'to_seq' => $head,
                'floor' => $floor,
                'decided_at' => $now->format(self::DATE),
                'decided_by' => $decision->actorId,
            ];

            $db->table('afina_delivery_actions')->insert([
                'id' => (string) Str::uuid(),
                'delivery_id' => '',
                'consumer_id' => RemoteDeliverySubscriber::CONSUMER,
                'action' => self::ACTION,
                'from_status' => substr($previous ?? '', 0, 16),
                'actor_id' => $decision->actorId,
                'reason' => SecretMask::redact($decision->code() . ($decision->reason === '' ? '' : ': ' . $decision->reason), 500),
                'created_at' => $now,
            ]);

            $result = ['from_seq' => $from, 'to_seq' => $head, 'events' => $events];
            $logs[] = [LogLevel::INFO, 'aFina history decided', [
                'consumer_id' => RemoteDeliverySubscriber::CONSUMER,
                'decision' => $decision->mode,
                'days' => $cursor['history']['days'],
                'from_seq' => $from,
                'to_seq' => $head,
                'events' => $events,
                'cancelled' => $cancelled,
            ]];

            return $cursor;
        });

        $this->log($logs);

        return $result;
    }

    /**
     * The recorded decision and catch-up state, for the connection screen and health pages.
     *
     * @return array{decision: string, days: int|null, since: string|null, to_seq: int, floor: int, decided_at: string, decided_by: string, watermark: int, running: bool, created: int}|null
     *         null while no decision is recorded
     */
    public function history(): ?array
    {
        $stored = $this->checkpoints->get(self::scope());
        $history = $stored?->cursor['history'] ?? null;

        if (!is_array($history)) {
            return null;
        }

        $run = $stored->cursor['run'] ?? null;

        return [
            'decision' => (string) ($history['decision'] ?? ''),
            'days' => isset($history['days']) ? (int) $history['days'] : null,
            'since' => isset($history['since']) ? (string) $history['since'] : null,
            'to_seq' => (int) ($history['to_seq'] ?? 0),
            'floor' => (int) ($history['floor'] ?? 0),
            'decided_at' => (string) ($history['decided_at'] ?? ''),
            'decided_by' => (string) ($history['decided_by'] ?? ''),
            'watermark' => $stored->watermark(),
            'running' => is_array($run),
            'created' => is_array($run) ? (int) ($run['created'] ?? 0) : 0,
        ];
    }

    public function catchUp(): int
    {
        if ($this->subscriptions->subscriber(RemoteDeliverySubscriber::CONSUMER) === null || !$this->transport->capabilities()->enabled) {
            return 0;
        }

        $stored = $this->checkpoints->get(self::scope());

        // No decision yet: no history, and the checkpoint is not touched.
        if ($stored === null || !is_array($stored->cursor['history'] ?? null)) {
            return 0;
        }

        $db = $this->db();
        $head = (int) $db->table('afina_events')->max('stream_seq');
        $run = is_array($stored->cursor['run'] ?? null) ? $stored->cursor['run'] : null;

        if ($stored->watermark() >= $head && $run === null) {
            return 0;
        }

        // Unlocked pre-check; the locked pass decides again.
        $pending = $this->pending($db);
        $now = Carbon::now();

        if (!($stored->watermark() < $head && $pending < $this->chunk)
            && !($run !== null && $stored->watermark() >= $head && $pending === 0)
            && !($run !== null && $this->progressDue($run, $now))) {
            return 0;
        }

        $created = 0;
        $logs = [];
        $this->checkpoints->locked(self::scope(), function (Checkpoint $current) use ($db, &$created, &$logs) {
            $created = 0;
            $logs = [];
            $cursor = $current->cursor;
            $history = $cursor['history'] ?? null;

            if (!is_array($history)) {
                return null;
            }

            $now = Carbon::now();
            $head = (int) $db->table('afina_events')->max('stream_seq');
            $watermark = $current->watermark();
            $run = is_array($cursor['run'] ?? null) ? $cursor['run'] : null;
            $pending = $this->pending($db);
            $changed = false;

            if ($watermark < $head && $pending < $this->chunk) {
                $until = (int) ($history['to_seq'] ?? 0);

                if ($watermark < $until) {
                    [$kind, $from, $to, $cutoff] = [self::KIND_HISTORY, $watermark, min($head, $until), $history['since'] ?? null];
                } else {
                    $from = $this->maxEvents > 0 ? max($watermark, $head - $this->maxEvents) : $head;
                    [$kind, $to, $cutoff] = [self::KIND_RECONNECT, $head, $this->maxDays > 0 ? $now->copy()->subDays($this->maxDays)->format(self::DATE) : null];
                }

                [$created, $after] = $from < $to ? $this->fill($db, $from, $to, $cutoff) : [0, $to];

                if ($run === null && $created > 0) {
                    $run = ['kind' => $kind, 'from_seq' => $from, 'to_seq' => $to, 'started_at' => $now->format(self::DATE), 'created' => 0, 'logged_at' => $now->format(self::DATE)];
                    $logs[] = $this->started($db, $kind, $from, $to, $cutoff);
                }

                if ($run !== null) {
                    $run['created'] = (int) $run['created'] + $created;
                    $run['to_seq'] = max((int) $run['to_seq'], $to);
                }

                $watermark = $after;
                $pending += $created;
                $changed = true;
            }

            if ($run !== null && $watermark >= $head && $pending === 0) {
                $logs[] = $this->finished($run, $now, false);
                $run = null;
                $changed = true;
            } elseif ($run !== null && $this->progressDue($run, $now)) {
                $logs[] = [LogLevel::INFO, 'aFina history catch-up progress', [
                    'consumer_id' => RemoteDeliverySubscriber::CONSUMER,
                    'kind' => (string) $run['kind'],
                    'created' => (int) $run['created'],
                    'pending' => $pending,
                    'remaining' => max(0, $head - $watermark),
                    'seconds' => (int) Carbon::parse($run['started_at'])->diffInSeconds($now, true),
                ]];
                $run['logged_at'] = $now->format(self::DATE);
                $changed = true;
            }

            if (!$changed) {
                return null;
            }

            $cursor[CheckpointRepository::WATERMARK] = $watermark;
            unset($cursor['run']);

            return $run === null ? $cursor : $cursor + ['run' => $run];
        });

        $this->log($logs);

        return $created;
    }

    /**
     * Creates up to $chunk missing `remote` history rows for stream positions in ($after, $to].
     *
     * @return array{0: int, 1: int} rows created or requeued, and the last position covered
     */
    private function fill(DbConnection $db, int $after, int $to, ?string $cutoff): array
    {
        $created = 0;

        for ($pages = 0; $after < $to && $created < $this->chunk && $pages < self::PAGES_PER_CALL; $pages++) {
            $rows = $db->table('afina_events')
                ->where('stream_seq', '>', $after)
                ->where('stream_seq', '<=', $to)
                ->when($cutoff !== null, static fn ($q) => $q->where('created_at', '>=', $cutoff))
                ->orderBy('stream_seq')
                ->limit(self::PAGE)
                ->get(['stream_seq', 'event_id', 'canonical_bytes']);

            if ($rows->isEmpty()) {
                $after = $to;
                break;
            }

            $existing = [];

            foreach ($db->table('afina_deliveries')->where('consumer_id', RemoteDeliverySubscriber::CONSUMER)
                ->whereIn('event_id', $rows->pluck('event_id')->all())->get(['event_id', 'lane', 'status', 'answer']) as $row) {
                $existing[(string) $row->event_id] = $row;
            }

            $now = Carbon::now();
            $insert = [];
            $requeue = [];
            $full = false;

            foreach ($rows as $row) {
                if ($created + count($insert) + count($requeue) >= $this->chunk) {
                    $full = true;
                    break;
                }

                $after = (int) $row->stream_seq;
                $eventId = (string) $row->event_id;

                if (isset($existing[$eventId])) {
                    if ($existing[$eventId]->lane === DeliveryLane::HISTORY && $existing[$eventId]->status === DeliveryStatus::CANCELLED
                        && $existing[$eventId]->answer !== DeliveryAnswer::HELD) {
                        $requeue[] = $eventId;
                    }

                    continue;
                }

                if (!$this->matches((string) $row->canonical_bytes)) {
                    continue;
                }

                $insert[] = [
                    'id' => (string) Str::uuid(),
                    'event_id' => $eventId,
                    'consumer_id' => RemoteDeliverySubscriber::CONSUMER,
                    'status' => DeliveryStatus::QUEUED,
                    'lane' => DeliveryLane::HISTORY,
                    'attempts' => 0,
                    'next_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($insert !== []) {
                $created += $db->table('afina_deliveries')->insertOrIgnore($insert);
            }

            if ($requeue !== []) {
                $created += $db->table('afina_deliveries')
                    ->where('consumer_id', RemoteDeliverySubscriber::CONSUMER)
                    ->where('lane', DeliveryLane::HISTORY)
                    ->where('status', DeliveryStatus::CANCELLED)
                    ->whereIn('event_id', $requeue)
                    // A late answer of the cancelled lease no longer applies.
                    ->update(['status' => DeliveryStatus::QUEUED, 'attempts' => 0, 'next_at' => $now, 'completed_at' => null, 'last_error' => null,
                        'remedy' => null, 'error_code' => null, 'lease_token' => null, 'lease_until' => null, 'updated_at' => $now]);
            }

            if (!$full && $rows->count() < self::PAGE) {
                $after = $to;
                break;
            }
        }

        return [$created, $after];
    }

    /** Unsent history rows of the `remote` consumer: queued, retrying or running. */
    private function pending(DbConnection $db): int
    {
        return $db->table('afina_deliveries')
            ->where('consumer_id', RemoteDeliverySubscriber::CONSUMER)
            ->where('lane', DeliveryLane::HISTORY)
            ->whereIn('status', [...DeliveryStatus::DUE, DeliveryStatus::RUNNING])
            ->count();
    }

    /** @param array<string, mixed> $run */
    private function progressDue(array $run, Carbon $now): bool
    {
        return Carbon::parse((string) $run['logged_at'])->lessThanOrEqualTo($now->copy()->subSeconds($this->logSeconds));
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>} */
    private function started(DbConnection $db, string $kind, int $from, int $to, ?string $cutoff): array
    {
        $range = $db->table('afina_events')->where('stream_seq', '>', $from)->where('stream_seq', '<=', $to)
            ->when($cutoff !== null, static fn ($q) => $q->where('created_at', '>=', $cutoff))
            ->selectRaw('count(*) as n, min(created_at) as oldest, max(created_at) as newest')->first();

        return [LogLevel::INFO, 'aFina history catch-up started', [
            'consumer_id' => RemoteDeliverySubscriber::CONSUMER,
            'kind' => $kind,
            'from_seq' => $from,
            'to_seq' => $to,
            'events' => (int) ($range->n ?? 0),
            'since' => $range?->oldest === null ? null : Carbon::parse($range->oldest)->format(self::DATE),
            'until' => $range?->newest === null ? null : Carbon::parse($range->newest)->format(self::DATE),
        ]];
    }

    /**
     * @param array<string, mixed> $run
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function finished(array $run, Carbon $now, bool $stopped): array
    {
        return [LogLevel::INFO, 'aFina history catch-up finished', [
            'consumer_id' => RemoteDeliverySubscriber::CONSUMER,
            'kind' => (string) $run['kind'],
            'from_seq' => (int) $run['from_seq'],
            'to_seq' => (int) $run['to_seq'],
            'created' => (int) $run['created'],
            'seconds' => (int) Carbon::parse((string) $run['started_at'])->diffInSeconds($now, true),
            'stopped' => $stopped,
        ]];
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

    /** @param list<array{0: string, 1: string, 2: array<string, mixed>}> $entries */
    private function log(array $entries): void
    {
        foreach ($entries as [$level, $message, $context]) {
            try {
                $this->logger->log($level, $message, $context);
            } catch (\Throwable) {
                // Logging is best effort.
            }
        }
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
