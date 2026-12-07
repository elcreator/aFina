<?php

namespace Elcreator\aFina\Mappings;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Storage for `afina_mappings`: typed JSON values with a revision, scoped by
 * connection, environment and source. Mappings are never deleted; removal is a
 * versioned tombstone so a replay cannot resurrect them.
 */
final class MappingRepository
{
    private const TABLE = 'afina_mappings';

    /** @var list<callable(MappingSaved): void> */
    private array $listeners = [];

    /**
     * Registers a "mapping saved" listener, e.g. to requeue UNMAPPED_* failures. It runs
     * after the commit of the saving transaction and must only schedule work.
     *
     * @param callable(MappingSaved): void $listener
     */
    public function onSaved(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function resolve(MappingQuery $query): ?MappingValue
    {
        $scopes = [[$query->connectionId, $query->environment, $query->source]];

        if ($query->allowDefault && $scopes[0] !== ['', $query->environment, '']) {
            $scopes[] = ['', $query->environment, ''];
        }

        foreach ($scopes as [$connectionId, $environment, $source]) {
            $keys = $query->sourceKey === MappingQuery::WILDCARD ? [MappingQuery::WILDCARD] : [$query->sourceKey, MappingQuery::WILDCARD];

            foreach ($keys as $key) {
                $found = $this->getExact(new MappingQuery($query->domain, $key, $connectionId, $environment, $source));

                if ($found !== null && !$found->tombstone) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** Exact scope and key only: no wildcard, no default; tombstones are returned. */
    public function getExact(MappingQuery $query): ?MappingValue
    {
        $row = $this->scope($this->db(), $query->domain, $query->sourceKey, $query->connectionId, $query->environment, $query->source)->first();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Live mappings of one connection and environment (tombstones left out), by domain and key.
     *
     * @return list<MappingValue>
     */
    public function list(string $connectionId, string $environment, int $limit = 200): array
    {
        return $this->db()->table(self::TABLE)
            ->where('connection_id', $connectionId)
            ->where('environment', $environment)
            ->where('tombstone', false)
            ->orderBy('domain')->orderBy('source_key')->orderBy('source')
            ->limit(max(1, $limit))
            ->get()->map(fn (object $row) => $this->hydrate($row))->all();
    }

    public function put(MappingChange $change): MappingValue
    {
        if (!in_array($change->managedBy, MappingChange::MANAGED_BY, true) || !in_array($change->origin, MappingChange::ORIGINS, true)) {
            throw new MappingException('Unknown mapping managed_by or origin.');
        }

        if ($change->domain === '' || $change->sourceKey === '') {
            throw new MappingException('Mapping domain and source key are required.');
        }

        $saved = $this->db()->transaction(function (DbConnection $db) use ($change) {
            $row = $this->scope($db, $change->domain, $change->sourceKey, $change->connectionId, $change->environment, $change->source)
                ->lockForUpdate()
                ->first();
            $now = Carbon::now();
            $fields = [
                'target_value' => $change->value === null ? null : json_encode($change->value, JSON_THROW_ON_ERROR),
                'origin' => $change->origin,
                'remote_version' => $change->remoteVersion,
                'managed_by' => $change->managedBy,
                'tombstone' => $change->tombstone,
                'deleted_at' => $change->tombstone ? $now : null,
                'metadata' => $change->metadata === null ? null : json_encode($change->metadata, JSON_THROW_ON_ERROR),
                'updated_at' => $now,
            ];

            if ($row === null) {
                $id = (string) Str::uuid();
                $db->table(self::TABLE)->insert($fields + [
                    'id' => $id,
                    'domain' => $change->domain,
                    'source_key' => $change->sourceKey,
                    'connection_id' => $change->connectionId,
                    'environment' => $change->environment,
                    'source' => $change->source,
                    'created_at' => $now,
                ]);

                return [$this->hydrate($db->table(self::TABLE)->where('id', $id)->first()), true];
            }

            if ($row->managed_by !== $change->managedBy) {
                throw new MappingException("Mapping {$row->id} is managed by {$row->managed_by}.");
            }

            if ($change->remoteVersion !== null && $row->remote_version !== null && $change->remoteVersion <= (int) $row->remote_version) {
                return [$this->hydrate($row), false]; // stale remote replay
            }

            if ($change->expectedRevision !== (int) $row->revision) {
                throw new MappingException("Mapping {$row->id} changed: revision conflict.");
            }

            $db->table(self::TABLE)->where('id', $row->id)->update($fields + ['revision' => (int) $row->revision + 1]);

            return [$this->hydrate($db->table(self::TABLE)->where('id', $row->id)->first()), true];
        });

        [$value, $written] = $saved;

        if ($written) {
            $this->notify($value);
        }

        return $value;
    }

    private function notify(MappingValue $value): void
    {
        $event = new MappingSaved($value->id, $value->revision, $value->domain, $value->sourceKey, $value->connectionId, $value->environment, $value->source);

        // Joined to a caller's transaction: wait for its outermost commit.
        if ($this->db()->transactionLevel() > 0) {
            $this->db()->afterCommit(fn () => $this->dispatch($event));

            return;
        }

        $this->dispatch($event);
    }

    private function dispatch(MappingSaved $event): void
    {
        $failure = null;

        foreach ($this->listeners as $listener) {
            try {
                $listener($event);
            } catch (Throwable $e) {
                $failure ??= $e; // the save is durable: let the other listeners run first
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function scope(DbConnection $db, string $domain, string $key, string $connectionId, string $environment, string $source): \Illuminate\Database\Query\Builder
    {
        return $db->table(self::TABLE)
            ->where('domain', $domain)
            ->where('source_key', $key)
            ->where('connection_id', $connectionId)
            ->where('environment', $environment)
            ->where('source', $source);
    }

    private function hydrate(object $row): MappingValue
    {
        return new MappingValue(
            $row->id,
            $row->domain,
            $row->source_key,
            $row->target_value === null ? null : json_decode($row->target_value, true, 512, JSON_THROW_ON_ERROR),
            $row->connection_id,
            $row->environment,
            $row->source,
            (int) $row->revision,
            $row->origin,
            $row->remote_version === null ? null : (int) $row->remote_version,
            $row->managed_by,
            (bool) $row->tombstone,
            $row->metadata === null ? null : json_decode($row->metadata, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
