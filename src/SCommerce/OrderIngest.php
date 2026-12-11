<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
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

    public function __construct(
        private EventPublisher $publisher,
        private OrderMapper $mapper = new OrderMapper(),
        private ?string $connection = null,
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

        return $db->transaction(function () use ($db, $row, $backfill): ?PublishResult {
            $draft = $this->mapper->snapshot($row);
            $scope = ['source' => OrderMapper::SOURCE, 'environment' => $draft->environment, 'local_type' => self::TYPE, 'local_id' => $draft->localId];
            $state = $db->table('afina_source_state')->where($scope)->lockForUpdate()->first();

            // An order stored under the other environment (the rule changed for a context without one) stays there: no second OrderCreated.
            if ($state === null) {
                $other = $db->table('afina_source_state')->where(['source' => OrderMapper::SOURCE, 'local_type' => self::TYPE, 'local_id' => $draft->localId])
                    ->where('environment', '!=', $draft->environment)->lockForUpdate()->first();

                if ($other !== null) {
                    $draft = $this->mapper->snapshot($row, 0, $other->environment);
                    $scope['environment'] = $other->environment;
                    $state = $other;
                }
            }

            $fingerprint = $draft->fingerprint();

            if ($backfill && $state !== null) {
                return null;
            }

            if ($state !== null && $state->last_fingerprint === $fingerprint) {
                return null;
            }

            $now = Carbon::now();

            // Stored by an earlier version (before K22 or K40) and unchanged since: take the new fingerprint without a revision or an event.
            if ($state !== null && in_array($state->last_fingerprint, $draft->priorFingerprints(), true)) {
                $db->table('afina_source_state')->where('id', $state->id)->update(['last_fingerprint' => $fingerprint,
                    'last_snapshot' => json_encode($draft->withRevision((int) $state->revision)->toArray(), JSON_THROW_ON_ERROR), 'updated_at' => $now]);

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
            ]);

            // A concurrent path won the same mutation identity.
            if ($created === 0) {
                return null;
            }

            $result = $this->publisher->publish($this->event($snapshot, $revision === 1, $backfill));
            $db->table('afina_source_journal')->where('mutation_key', $mutationKey)->update(['event_id' => $result->record->event->event_id]);

            $values = ['revision' => $revision, 'last_fingerprint' => $fingerprint,
                'last_snapshot' => json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR),
                'deleted_at' => $snapshot->deleted ? $now : null, 'updated_at' => $now];

            if ($state === null) {
                $db->table('afina_source_state')->insert($scope + $values + ['created_at' => $now]);
            } else {
                $db->table('afina_source_state')->where('id', $state->id)->update($values);
            }

            return $result;
        });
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
