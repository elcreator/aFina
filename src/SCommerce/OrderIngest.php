<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressRequests;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\PublishResult;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The one path from a sCommerce order change to an integration event, shared by the model
 * observers, the legacy hook and the scan.
 *
 * A change has a normalized mutation identity, `scommerce:<environment>:order:<id>:<revision>`,
 * where the revision counts content changes (fingerprints) of the order. The journal row with that
 * unique key, the source state and the event are written in one transaction, so the second of two
 * paths that see the same change finds the state already at that fingerprint and emits nothing.
 */
final class OrderIngest
{
    public const TYPE = 'order';

    private bool $remembersLocal = false;

    public function __construct(
        private EventPublisher $publisher,
        private OrderMapper $mapper = new OrderMapper(),
        private ?string $connection = null,
        private ?AddressRequests $addresses = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row raw `s_orders` attributes
     * @param bool $backfill an order that existed before aFina: published only if aFina never saw it,
     *        as `OrderCreated` with `backfill: true` in the payload (not in the stored snapshot)
     * @return PublishResult|null null when this change was already published
     */
    public function ingest(array $row, bool $backfill = false): ?PublishResult
    {
        $db = $this->db();

        $published = null;
        $result = $db->transaction(function () use ($db, $row, $backfill, &$published): ?PublishResult {
            $published = null;
            $draft = $this->mapper->snapshot($row);
            $scope = ['source' => OrderMapper::SOURCE, 'environment' => $draft->environment, 'local_type' => self::TYPE, 'local_id' => $draft->localId];
            $state = $db->table('afina_source_state')->where($scope)->lockForUpdate()->first();
            $read = $draft->createdAt;
            $draft = self::kept($draft, $state, $row);
            $fingerprint = $draft->fingerprint();
            $local = $this->remembersLocal() ? ['local_created_at' => self::local($row)] : [];

            if ($backfill && $state !== null) {
                return null;
            }

            if ($state !== null && $state->last_fingerprint === $fingerprint) {
                // Recorded before the column was there, or edited to a local time that reads as the same moment now.
                if ($local !== [] && $state->local_created_at !== $local['local_created_at'] && $draft->createdAt === $read) {
                    $db->table('afina_source_state')->where('id', $state->id)->update($local);
                }

                return null;
            }

            $now = Carbon::now();

            // Stored by an earlier version (before K22 or K40) and unchanged since: take the new fingerprint without a revision or an event.
            if ($state !== null && in_array($state->last_fingerprint, $draft->priorFingerprints(), true)) {
                $db->table('afina_source_state')->where('id', $state->id)->update(['last_fingerprint' => $fingerprint,
                    'last_snapshot' => json_encode($draft->withRevision((int) $state->revision)->toArray(), JSON_THROW_ON_ERROR), 'updated_at' => $now] + $local);

                return null;
            }

            $revision = $state === null ? 1 : (int) $state->revision + 1;
            $snapshot = $draft->withRevision($revision);
            $mutationKey = sprintf('scommerce:%s:order:%s:%d', $snapshot->environment, $snapshot->localId, $revision);

            $created = $db->table('afina_source_journal')->insertOrIgnore([
                'source' => OrderMapper::SOURCE,
                'environment' => $snapshot->environment,
                'aggregate_key' => self::TYPE . ':' . $snapshot->localId,
                'revision' => $revision,
                'mutation_key' => $mutationKey,
                'before' => $state?->last_snapshot,
                'after' => json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR),
                'fingerprint' => $fingerprint,
                'created_at' => $now,
                'recorded_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.v'),
            ]);

            // A concurrent path won the same mutation identity.
            if ($created === 0) {
                return null;
            }

            $result = $this->publisher->publish($this->event($snapshot, $revision === 1, $backfill));
            $db->table('afina_source_journal')->where('mutation_key', $mutationKey)->update(['event_id' => $result->record->event->event_id]);

            $values = ['revision' => $revision, 'last_fingerprint' => $fingerprint,
                'last_snapshot' => json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR),
                'deleted_at' => $snapshot->deleted ? $now : null, 'updated_at' => $now] + $local;

            if ($state === null) {
                $db->table('afina_source_state')->insert($scope + $values + ['created_at' => $now]);
            } else {
                $db->table('afina_source_state')->where('id', $state->id)->update($values);
            }

            $published = $snapshot;

            return $result;
        });

        // After the event is stored: whatever happens here, the order and its event stay.
        if ($published !== null && !$backfill) {
            $this->addresses?->seen($published);
        }

        return $result;
    }

    /**
     * Stored revisions of many orders in one query, keyed `<environment>:<localId>`; absent: never ingested.
     *
     * @param list<string> $localIds
     * @return array<string, int>
     */
    public function revisions(array $localIds): array
    {
        if ($localIds === []) {
            return [];
        }

        return $this->db()->table('afina_source_state')->where(['source' => OrderMapper::SOURCE, 'local_type' => self::TYPE])
            ->whereIn('local_id', $localIds)->get(['environment', 'local_id', 'revision'])
            ->mapWithKeys(static fn ($row) => [$row->environment . ':' . $row->local_id => (int) $row->revision])->all();
    }

    /**
     * Orders as read from the shop, with their stored revision (0: never ingested) and the creation time they were
     * first recorded with, read in one query.
     *
     * @param list<OrderSnapshot> $drafts
     * @param list<array<string, mixed>> $rows the raw `s_orders` attributes of each draft, in the same order
     * @return list<OrderSnapshot>
     */
    public function recorded(array $drafts, array $rows): array
    {
        $states = $drafts === [] ? collect() : $this->db()->table('afina_source_state')->where(['source' => OrderMapper::SOURCE, 'local_type' => self::TYPE])
            ->whereIn('local_id', array_map(static fn (OrderSnapshot $draft) => $draft->localId, $drafts))
            ->get(['environment', 'local_id', 'revision', 'last_snapshot', ...($this->remembersLocal() ? ['local_created_at'] : [])])->keyBy(static fn (object $row) => $row->environment . ':' . $row->local_id);

        return array_map(static function (OrderSnapshot $draft, array $row) use ($states) {
            $state = $states->get($draft->environment . ':' . $draft->localId);

            return self::kept($draft, $state, $row)->withRevision((int) ($state->revision ?? 0));
        }, $drafts, $rows);
    }

    /**
     * The shop stores the creation time without a zone, so after a change of the website's zone the same order would read
     * as created at another moment. The first one stays while the shop's own value is the same: another value was edited in
     * the shop and is read anew. An erasure removes the first one with the snapshot.
     *
     * @param array<string, mixed> $row
     */
    private static function kept(OrderSnapshot $draft, ?object $state, array $row): OrderSnapshot
    {
        if (($state->local_created_at ?? null) !== null && $state->local_created_at !== self::local($row)) {
            return $draft;
        }

        $stored = ($state->last_snapshot ?? null) === null ? null : json_decode((string) $state->last_snapshot, true);
        $createdAt = is_array($stored) ? $stored['created_at'] ?? null : null;

        return is_string($createdAt) && Timestamp::parse($createdAt) !== null ? $draft->withCreatedAt($createdAt) : $draft;
    }

    /** The creation time as the shop stores it, without a zone. @param array<string, mixed> $row */
    private static function local(array $row): ?string
    {
        $value = $row['created_at'] ?? null;

        return $value === null ? null : ($value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value))->format('Y-m-d H:i:s');
    }

    /** False until its migration ran: an edited creation time then counts as a change of the zone. */
    private function remembersLocal(): bool
    {
        return $this->remembersLocal = $this->remembersLocal || $this->db()->getSchemaBuilder()->hasColumn('afina_source_state', 'local_created_at');
    }

    /** The stored revision, 0 for an order never ingested. */
    public function revision(string $environment, string $localId): int
    {
        return (int) $this->db()->table('afina_source_state')->where([
            'source' => OrderMapper::SOURCE, 'environment' => $environment, 'local_type' => self::TYPE, 'local_id' => $localId,
        ])->value('revision');
    }

    private function event(OrderSnapshot $snapshot, bool $created, bool $backfill = false): IntegrationEvent
    {
        $now = Timestamp::now();

        return new IntegrationEvent(
            IntegrationEvent::newId(),
            $created ? 'OrderCreated' : 'OrderUpdated',
            1,
            OrderMapper::SOURCE,
            self::TYPE,
            $snapshot->localId,
            null,
            $created ? min($snapshot->createdAt, $now) : $now,
            $now,
            IntegrationEvent::newId(),
            null,
            $snapshot->toArray() + ($backfill ? ['backfill' => true] : []),
        );
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
