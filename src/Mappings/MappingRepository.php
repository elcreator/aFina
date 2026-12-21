<?php

namespace Elcreator\aFina\Mappings;

use Carbon\Carbon;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingRecorder;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Storage for `afina_mappings`: typed JSON values with a revision, scoped by
 * connection, environment and source. Mappings are never deleted; removal is a
 * versioned tombstone so a replay cannot resurrect them. An operator's delete()
 * is also recorded in `afina_mapping_actions`.
 */
final class MappingRepository
{
    private const TABLE = 'afina_mappings';
    private const ACTIONS = 'afina_mapping_actions';

    public const DELETE = 'delete';

    /** @var list<callable(MappingSaved): void> */
    private array $listeners = [];

    /** @var list<callable(MappingDeleted): void> */
    private array $deleteListeners = [];

    /** @param ?SettingRecorder $recorder keeps the versions of the mappings; null keeps none */
    public function __construct(private ?SettingRecorder $recorder = null)
    {
    }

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

    /**
     * Registers a "mapping deleted" listener. Same rules as onSaved(): it runs after the commit
     * and must only schedule work. Saved listeners are not told about a delete.
     *
     * @param callable(MappingDeleted): void $listener
     */
    public function onDeleted(callable $listener): void
    {
        $this->deleteListeners[] = $listener;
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

    /** Exact scope and key only: no wildcard, no default; tombstones are returned. $lock holds the row for the caller's transaction. */
    public function getExact(MappingQuery $query, bool $lock = false): ?MappingValue
    {
        $row = $this->scope($this->db(), $query->domain, $query->sourceKey, $query->connectionId, $query->environment, $query->source)
            ->when($lock, static fn ($q) => $q->lockForUpdate())->first();

        return $row ? $this->hydrate($row) : null;
    }

    /** The largest page of page(). */
    public const MAX_PAGE = 1000;

    /**
     * Live mappings of one connection and environment (tombstones left out), by domain and key:
     * the first $limit only. For all of them, use page().
     *
     * @param ?list<string> $domains only these domains; null takes every domain, an empty list none
     * @return list<MappingValue>
     */
    public function list(string $connectionId, string $environment, int $limit = 200, ?array $domains = null): array
    {
        if ($domains === []) {
            return [];
        }

        return $this->live($connectionId, $environment, $domains)
            ->limit(max(1, $limit))
            ->get()->map(fn (object $row) => $this->hydrate($row))->all();
    }

    /**
     * One page of the live mappings of a connection and environment, in the order of list().
     * Start without a cursor and pass each page's nextCursor until it is null: every mapping that
     * stays comes once, and one saved meanwhile comes if it sorts after the cursor.
     *
     * @param ?list<string> $domains only these domains; null takes every domain, an empty list none
     * @param ?string $cursor the nextCursor of the page before; null for the first page
     * @throws MappingException for a cursor this method did not give out
     */
    public function page(string $connectionId, string $environment, int $limit = 200, ?array $domains = null, ?string $cursor = null): MappingPage
    {
        if ($domains === []) {
            return new MappingPage([], null);
        }

        $limit = max(1, min(self::MAX_PAGE, $limit));
        $query = $this->live($connectionId, $environment, $domains);

        if ($cursor !== null && $cursor !== '') {
            $after = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

            if (!is_array($after) || count($after) !== 4 || array_filter($after, 'is_string') !== $after) {
                throw new MappingException('The mapping cursor is not valid; start again without one.');
            }

            [$domain, $key, $source, $id] = array_values($after);
            // Keyset on the full sort order, id last: no row twice, none skipped, whatever the collation ties.
            $query->where(static fn ($q) => $q->where('domain', '>', $domain)
                ->orWhere(static fn ($q) => $q->where('domain', $domain)->where('source_key', '>', $key))
                ->orWhere(static fn ($q) => $q->where('domain', $domain)->where('source_key', $key)->where('source', '>', $source))
                ->orWhere(static fn ($q) => $q->where('domain', $domain)->where('source_key', $key)->where('source', $source)->where('id', '>', $id)));
        }

        $rows = $query->limit($limit + 1)->get()->all();
        $next = null;

        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $last = end($rows);
            $next = rtrim(strtr(base64_encode(json_encode([(string) $last->domain, (string) $last->source_key, (string) $last->source, (string) $last->id], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        }

        return new MappingPage(array_map(fn (object $row) => $this->hydrate($row), $rows), $next);
    }

    /** @param ?list<string> $domains */
    private function live(string $connectionId, string $environment, ?array $domains): \Illuminate\Database\Query\Builder
    {
        return $this->db()->table(self::TABLE)
            ->where('connection_id', $connectionId)
            ->where('environment', $environment)
            ->where('tombstone', false)
            ->when($domains !== null, static fn ($q) => $q->whereIn('domain', array_values(array_map('strval', $domains ?? []))))
            ->orderBy('domain')->orderBy('source_key')->orderBy('source')->orderBy('id');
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

                return [$this->recorded(null, $this->hydrate($db->table(self::TABLE)->where('id', $id)->first()), self::decision($change)), true];
            }

            if ($row->managed_by !== $change->managedBy) {
                throw new MappingException("Mapping {$row->id} is managed by {$row->managed_by}.", MappingException::MANAGED);
            }

            if ($change->remoteVersion !== null && $row->remote_version !== null && $change->remoteVersion <= (int) $row->remote_version) {
                return [$this->hydrate($row), false]; // stale remote replay
            }

            if ($change->expectedRevision !== (int) $row->revision) {
                throw new MappingException("Mapping {$row->id} changed: revision conflict.", MappingException::REVISION);
            }

            $db->table(self::TABLE)->where('id', $row->id)->update($fields + ['revision' => (int) $row->revision + 1]);

            return [$this->recorded($this->readable($row), $this->hydrate($db->table(self::TABLE)->where('id', $row->id)->first()), self::decision($change)), true];
        });

        [$value, $written] = $saved;

        // A previewed decision changes the setting only: listeners would run work that stopped before.
        if ($written && $change->decision?->isPreviewed() !== true) {
            $this->notify($value);
        }

        return $value;
    }

    /**
     * Deletes one local mapping by an operator: a tombstone with the next revision, recorded with
     * the actor and reason in `afina_mapping_actions` in the same transaction. The revision must
     * be the current one; config- or hosted-managed mappings are refused.
     *
     * @throws MappingException missing, already deleted, managed elsewhere or revision conflict
     */
    public function delete(string $connectionId, string $environment, string $domain, string $sourceKey, int $expectedRevision, string $actorId, string $reason, string $source = ''): MappingValue
    {
        $actorId = trim($actorId);
        $reason = trim($reason);

        if ($actorId === '' || strlen($actorId) > 64) {
            throw new MappingException('An operator id is 1 to 64 bytes.');
        }

        if ($reason === '') {
            throw new MappingException('A reason is required.');
        }

        $value = $this->db()->transaction(function (DbConnection $db) use ($connectionId, $environment, $domain, $sourceKey, $expectedRevision, $actorId, $reason, $source) {
            $row = $this->scope($db, $domain, $sourceKey, $connectionId, $environment, $source)->lockForUpdate()->first();

            if ($row === null || (bool) $row->tombstone) {
                throw new MappingException("Mapping {$domain}:{$sourceKey} does not exist.", MappingException::MISSING);
            }

            if ($row->managed_by !== 'local') {
                throw new MappingException("Mapping {$row->id} is managed by {$row->managed_by}.", MappingException::MANAGED);
            }

            if ($expectedRevision !== (int) $row->revision) {
                throw new MappingException("Mapping {$row->id} changed: revision conflict.", MappingException::REVISION);
            }

            $now = Carbon::now();
            $revision = (int) $row->revision + 1;
            $db->table(self::TABLE)->where('id', $row->id)->update([
                'target_value' => null,
                'origin' => 'local',
                'tombstone' => true,
                'deleted_at' => $now,
                'revision' => $revision,
                'updated_at' => $now,
            ]);
            $db->table(self::ACTIONS)->insert([
                'id' => (string) Str::uuid(),
                'mapping_id' => $row->id,
                'action' => self::DELETE,
                'domain' => $row->domain,
                'source_key' => $row->source_key,
                'connection_id' => $row->connection_id,
                'environment' => $row->environment,
                'source' => $row->source,
                'revision' => $revision,
                'actor_id' => $actorId,
                'reason' => SecretMask::redact($reason, 500),
                'created_at' => $now,
            ]);

            return $this->recorded($this->readable($row), $this->hydrate($db->table(self::TABLE)->where('id', $row->id)->first()), new SettingDecision($actorId, $reason));
        });

        $this->afterCommit(fn () => $this->dispatch($this->deleteListeners, new MappingDeleted(
            $value->id, $value->revision, $value->domain, $value->sourceKey, $value->connectionId, $value->environment, $value->source, $actorId,
        )));

        return $value;
    }

    private function recorded(?MappingValue $before, MappingValue $after, SettingDecision $decision): MappingValue
    {
        $this->recorder?->record(MappingSettingKind::key($after->domain, $after->sourceKey, $after->connectionId, $after->environment, $after->source),
            MappingSettingKind::state($before), MappingSettingKind::state($after), $decision);

        return $after;
    }

    /** The row before a write; null when its JSON is broken, which the write may repair. */
    private function readable(object $row): ?MappingValue
    {
        try {
            return $this->hydrate($row);
        } catch (\JsonException) {
            return null;
        }
    }

    private static function decision(MappingChange $change): SettingDecision
    {
        $said = static fn (string $key) => is_string($change->metadata[$key] ?? null) ? $change->metadata[$key] : null;

        return $change->decision ?? new SettingDecision($said('saved_by'), $said('reason'), match (true) {
            $change->managedBy === 'config' => SettingDecision::FILE,
            $change->managedBy === 'hosted', $change->origin === 'remote' => SettingDecision::REMOTE,
            default => SettingDecision::DIRECT,
        });
    }

    private function notify(MappingValue $value): void
    {
        $event = new MappingSaved($value->id, $value->revision, $value->domain, $value->sourceKey, $value->connectionId, $value->environment, $value->source);

        $this->afterCommit(fn () => $this->dispatch($this->listeners, $event));
    }

    private function afterCommit(callable $dispatch): void
    {
        // Joined to a caller's transaction: wait for its outermost commit.
        if ($this->db()->transactionLevel() > 0) {
            $this->db()->afterCommit($dispatch);

            return;
        }

        $dispatch();
    }

    /** @param list<callable> $listeners */
    private function dispatch(array $listeners, MappingSaved|MappingDeleted $event): void
    {
        $failure = null;

        foreach ($listeners as $listener) {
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
