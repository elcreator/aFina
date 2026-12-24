<?php

namespace Elcreator\aFina\References;

use Elcreator\aFina\Connections\ConfigEquality;
use Elcreator\aFina\Privacy\Erasures;
use Carbon\Carbon;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Storage for `afina_external_refs`.
 *
 * A complete local binding (scope, entity type, local identity, role) holds exactly
 * one live remote id, and attaching never replaces it. Several local bindings may point
 * at one remote id (verified aliases), so reverse lookup returns all of them.
 *
 * detach() ends a binding: the row stays, with its time and reason, for history and
 * subject exports, but find(), reverse(), reverseMany() and page() no longer return it.
 * existsForConnection() still counts it.
 */
final class ExternalReferenceRepository
{
    private const TABLE = 'afina_external_refs';

    /** Most rows page() returns at once. */
    public const PAGE_LIMIT = 500;

    /** How often attach() re-reads a binding that other workers keep changing. */
    private const ATTACH_ATTEMPTS = 5;

    /** attach() retry hint: another worker's live row of the binding exists (a unique violation said so). */
    private const RETRY_LIVE = '';

    /** The live binding, or null. */
    public function find(ReferenceQuery $query): ?ExternalReference
    {
        $row = $this->localScope($query)->where('detached_key', '')->first();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Idempotent for the same remote id; a different remote id on a live binding is a
     * conflict that needs explicit resolution. A detached binding attached to the same
     * remote id again is revived (one row); to another remote id it is a new row.
     * Writes name the row version they read: when another worker changed the binding meanwhile, the attach starts again from a
     * fresh read, and throws ReferenceContentionException after ATTACH_ATTEMPTS lost races. Inside a caller's transaction the retry reads
     * with a lock (a MySQL repeatable-read snapshot would show the old version again), but only rows known to exist: the row it
     * lost on, or the live row a unique violation reported (its id first, then the row by id), so no empty range is ever locked.
     *
     * @throws ReferenceConflictException|ReferenceErasedException|ReferenceContentionException
     * @throws ReferenceException for a missing value
     */
    public function attach(ReferenceBinding $binding): ExternalReference
    {
        $local = $binding->local;

        foreach ([$local->provider, $local->entityType, $local->localType, $local->localId, $binding->externalId] as $value) {
            if ($value === '') {
                throw new ReferenceException('Provider, entity type, local identity and external id are required.');
            }
        }

        // An erased subject is not linked again by a replayed import.
        $erasures = new Erasures();

        if ($erasures->isErased($local->localId) || $erasures->isErased($binding->externalId)) {
            throw new ReferenceErasedException('The subject was erased; the binding is refused.');
        }

        // Another worker may detach, revive or attach between the reads and writes below: every
        // write names the row version it read, and a lost race starts again from a fresh read.
        // $retry: null for a plain read, RETRY_LIVE or the id of the row the last attempt lost on.
        $retry = null;

        for ($attempt = 0; $attempt < self::ATTACH_ATTEMPTS; $attempt++) {
            $candidate = null;

            if ($retry === null) {
                $existing = $this->find($local);
            } else {
                $id = $retry === self::RETRY_LIVE ? $this->liveId($local) : $retry;
                $existing = $id === null ? null : $this->current($this->db()->table(self::TABLE)->where('id', $id));
                $retry = null;

                if ($existing !== null && !$existing->isLive()) {
                    // The lost row was detached meanwhile: revive this version of it, not the snapshot's.
                    $candidate = $existing->externalId === $binding->externalId ? $existing : null;
                    $existing = $candidate === null ? $this->find($local) : null;
                }
            }

            if ($existing === null) {
                $existing = $this->revive($binding, $candidate, $retry);

                if ($existing === false) {
                    continue;
                }
            }

            if ($existing === null) {
                $id = (string) Str::uuid();
                $now = Carbon::now();

                try {
                    $this->db()->transaction(function () use ($id, $local, $binding, $now) {
                        $this->db()->table(self::TABLE)->insert([
                            'id' => $id,
                            'provider' => $local->provider,
                            'connection_id' => $local->connectionId,
                            'environment' => $local->environment,
                            'source' => $local->source,
                            'entity_type' => $local->entityType,
                            'local_type' => $local->localType,
                            'local_id' => $local->localId,
                            'external_id' => $binding->externalId,
                            'role' => $local->role,
                            'metadata' => $this->encode($binding->metadata),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        // The live row now blocks every other attach, so a detached row of this remote id that
                        // exists now was made (attached and detached) after revive() looked: use it, not a second row.
                        if ($this->localScope($local)->where('detached_key', '<>', '')->where('external_id', $binding->externalId)->exists()) {
                            throw new \DomainException('A detached row of the remote id appeared.');
                        }
                    });
                } catch (UniqueConstraintViolationException) {
                    // A concurrent attach won the binding: judge its row.
                    $retry = self::RETRY_LIVE;

                    continue;
                } catch (\DomainException) {
                    // A detached row of the remote id appeared: judge again.
                    continue;
                }

                return $this->byId($id);
            }

            if ($existing->externalId !== $binding->externalId) {
                throw new ReferenceConflictException(
                    "Binding {$local->localType}:{$local->localId} already references another {$local->entityType}; resolve explicitly."
                );
            }

            if ($binding->metadata === null || ConfigEquality::same($binding->metadata, $existing->metadata)) {
                return $existing;
            }

            $changed = $this->db()->table(self::TABLE)->where('id', $existing->id)
                ->where('detached_key', '')->where('revision', $existing->revision)->update([
                    'metadata' => $this->encode($binding->metadata),
                    'revision' => $existing->revision + 1,
                    'updated_at' => Carbon::now(),
                ]);

            if ($changed > 0) {
                return $this->byId($existing->id);
            }

            $retry = $existing->id;
        }

        throw new ReferenceContentionException("Binding {$local->localType}:{$local->localId} keeps changing; try again.");
    }

    /**
     * Ends the live binding: the row is kept with the time and $reasonCode (at most 64
     * characters). Idempotent: an already detached binding answers its latest stored row
     * unchanged, an unknown one null. When another worker changed the live row between the read and
     * the update (such as a detach followed by a revive), nothing is ended: the row is answered as it
     * stands, live, so the caller sees from isLive() that its detach did not apply.
     */
    public function detach(ReferenceQuery $binding, string $reasonCode): ?ExternalReference
    {
        if (trim($reasonCode) === '' || mb_strlen($reasonCode) > 64) {
            throw new ReferenceException('A detach needs a reason code of at most 64 characters.');
        }

        $live = $this->find($binding);

        if ($live !== null) {
            // Only the live version that was read: a concurrent detach that won keeps its own time and
            // reason, and a detach followed by a revive leaves the new binding alone (the revision moved on).
            $this->db()->table(self::TABLE)->where('id', $live->id)->where('detached_key', '')->where('revision', $live->revision)->update([
                'detached_key' => $live->id,
                'detached_at' => Carbon::now()->format('Y-m-d H:i:s.v'),
                'detach_reason' => $reasonCode,
                'revision' => $live->revision + 1,
                'updated_at' => Carbon::now(),
            ]);

            $row = $this->db()->table(self::TABLE)->where('id', $live->id)->first();

            return $row ? $this->hydrate($row) : null;
        }

        $row = $this->localScope($binding)->where('detached_key', '<>', '')
            ->orderByDesc('detached_at')->orderByDesc('id')->first();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Every row of the local binding: the live one first, then the detached ones, latest detach first.
     *
     * @return list<ExternalReference>
     */
    public function history(ReferenceQuery $binding): array
    {
        $rows = $this->localScope($binding)->get()->map(fn ($row) => $this->hydrate($row))->all();
        usort($rows, static fn (ExternalReference $a, ExternalReference $b) => [$a->isLive() ? 1 : 0, (string) $a->detachedAt, $a->id] <=> [$b->isLive() ? 1 : 0, (string) $b->detachedAt, $b->id]);

        return array_reverse($rows);
    }

    /**
     * The live references of one scope, any source, local type and role, in a stable order by
     * id: pass the last id of a page as $afterId for the next one. At most PAGE_LIMIT a page.
     *
     * @return list<ExternalReference>
     */
    public function page(string $provider, string $entityType, string $connectionId = '', string $environment = '', string $afterId = '', int $limit = self::PAGE_LIMIT): array
    {
        return $this->db()->table(self::TABLE)
            ->where('connection_id', $connectionId)
            ->where('environment', $environment)
            ->where('entity_type', $entityType)
            ->where('provider', $provider)
            ->where('detached_key', '')
            ->when($afterId !== '', static fn ($q) => $q->where('id', '>', $afterId))
            ->orderBy('id')
            ->limit(max(1, min(self::PAGE_LIMIT, $limit)))
            ->get()->map(fn ($row) => $this->hydrate($row))->all();
    }

    /**
     * Every live local binding that points at the remote entity, oldest first. $lock takes a
     * shared lock on them, so a detach running meanwhile waits for the caller's transaction.
     *
     * @return list<ExternalReference>
     */
    public function reverse(ExternalIdentity $identity, bool $lock = false): array
    {
        $query = $this->db()->table(self::TABLE)
            ->where('detached_key', '')
            ->where('provider', $identity->provider)
            ->where('connection_id', $identity->connectionId)
            ->where('environment', $identity->environment)
            ->where('entity_type', $identity->entityType)
            ->where('external_id', $identity->externalId);

        if ($identity->role !== null) {
            $query->where('role', $identity->role);
        }

        if ($lock) {
            $query->sharedLock();
        }

        return $query->orderBy('created_at')->orderBy('id')->get()->map(fn ($row) => $this->hydrate($row))->all();
    }

    /**
     * reverse() for many remote ids of one scope at once: every live local binding that points at one of them, oldest
     * first. A null role matches every role.
     *
     * @param list<string> $externalIds
     * @return list<ExternalReference>
     */
    public function reverseMany(string $provider, string $entityType, array $externalIds, string $connectionId = '', string $environment = '', ?string $role = null): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique(array_map('strval', $externalIds))), 500) as $chunk) {
            $query = $this->db()->table(self::TABLE)
                ->where('provider', $provider)
                ->where('connection_id', $connectionId)
                ->where('environment', $environment)
                ->where('entity_type', $entityType)
                ->where('detached_key', '')
                ->whereIn('external_id', $chunk);

            if ($role !== null) {
                $query->where('role', $role);
            }

            foreach ($query->get() as $row) {
                $found[] = $row;
            }
        }

        usort($found, static fn (object $a, object $b) => [(string) $a->created_at, (string) $a->id] <=> [(string) $b->created_at, (string) $b->id]);

        return array_map(fn (object $row) => $this->hydrate($row), $found);
    }

    /**
     * Every live binding of one local entity on a connection, whatever the remote type, oldest first. The local type
     * may be named with the source (`scommerce.order`), and a binding without a source counts for every source.
     *
     * @return list<ExternalReference>
     */
    public function ofLocal(string $connectionId, string $environment, string $source, string $localType, string $localId): array
    {
        return $this->db()->table(self::TABLE)
            ->where('detached_key', '')
            ->where('connection_id', $connectionId)
            ->where('environment', $environment)
            ->whereIn('source', array_values(array_unique(['', $source])))
            ->whereIn('local_type', [$localType, $source . '.' . $localType])
            ->where('local_id', $localId)
            ->orderBy('created_at')->orderBy('id')->get()->map(fn ($row) => $this->hydrate($row))->all();
    }

    /** Whether any binding, detached ones too, belongs to the connection, such as before deleting it; optionally of one provider only. */
    public function existsForConnection(string $connectionId, ?string $provider = null): bool
    {
        return $this->db()->table(self::TABLE)
            ->where('connection_id', $connectionId)
            ->when($provider !== null, static fn ($q) => $q->where('provider', $provider))
            ->exists();
    }

    /**
     * The detached row of the binding with the same remote id made live again ($candidate, a current read of one, or
     * the latest); null when there is none; false when another worker changed the binding meanwhile, so the caller must
     * read it again as $retry says.
     */
    private function revive(ReferenceBinding $binding, ?ExternalReference $candidate, ?string &$retry): ExternalReference|null|false
    {
        $row = $candidate !== null
            ? (object) ['id' => $candidate->id, 'revision' => $candidate->revision]
            : $this->localScope($binding->local)->where('detached_key', '<>', '')->where('external_id', $binding->externalId)
                ->orderByDesc('detached_at')->orderByDesc('id')->first();

        if ($row === null) {
            return null;
        }

        try {
            // A savepoint keeps an enclosing PostgreSQL transaction usable after the unique violation;
            // the revision check skips a row that was revived and detached again meanwhile.
            // The metadata check in attach() then applies to the revived row as to any live one.
            $revived = $this->db()->transaction(fn () => $this->db()->table(self::TABLE)->where('id', $row->id)
                ->where('detached_key', '<>', '')->where('revision', (int) $row->revision)->update([
                    'detached_key' => '',
                    'detached_at' => null,
                    'detach_reason' => null,
                    'revision' => (int) $row->revision + 1,
                    'updated_at' => Carbon::now(),
                ]));
        } catch (UniqueConstraintViolationException) {
            // A concurrent attach made another row live first.
            $retry = self::RETRY_LIVE;

            return false;
        }

        if ($revived > 0) {
            return $this->byId($row->id);
        }

        $retry = $row->id;

        return false;
    }

    /**
     * The id of the live row a unique violation reported. On MySQL inside a transaction it is read with a shared lock (the
     * violation already holds one on the unique index record), selecting the id alone so the read stays in that index and
     * leaves the row itself free for current(): two losers holding a shared lock on the row would deadlock on the update.
     * Other drivers hold no lock after the violation, and a shared read followed by the exclusive one would itself be an
     * upgrade, so they read plainly.
     */
    private function liveId(ReferenceQuery $local): ?string
    {
        $query = $this->localScope($local)->where('detached_key', '');

        if ($this->db()->transactionLevel() > 0 && in_array($this->db()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->sharedLock();
        }

        $id = $query->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * The row $query selects, read with an exclusive lock inside a transaction so it is current even under a
     * repeatable-read snapshot. Only for rows known to exist: a locking read of an empty range takes an InnoDB gap lock.
     */
    private function current(\Illuminate\Database\Query\Builder $query): ?ExternalReference
    {
        if ($this->db()->transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $row = $query->first();

        return $row ? $this->hydrate($row) : null;
    }

    /** The row as it stands, live or detached: a detach right after the write must not turn an attach into an error. */
    private function byId(string $id): ExternalReference
    {
        $row = $this->db()->table(self::TABLE)->where('id', $id)->first();

        return $row ? $this->hydrate($row) : throw new ReferenceContentionException('The binding disappeared while it was attached.');
    }

    private function localScope(ReferenceQuery $q): \Illuminate\Database\Query\Builder
    {
        return $this->db()->table(self::TABLE)
            ->where('provider', $q->provider)
            ->where('connection_id', $q->connectionId)
            ->where('environment', $q->environment)
            ->where('source', $q->source)
            ->where('entity_type', $q->entityType)
            ->where('local_type', $q->localType)
            ->where('local_id', $q->localId)
            ->where('role', $q->role);
    }

    /** @param array<string, mixed>|null $metadata */
    private function encode(?array $metadata): ?string
    {
        return $metadata === null ? null : json_encode($metadata, JSON_THROW_ON_ERROR);
    }

    private function hydrate(object $row): ExternalReference
    {
        return new ExternalReference(
            $row->id,
            new ReferenceQuery(
                $row->provider, $row->entity_type, $row->local_type, $row->local_id,
                $row->connection_id, $row->environment, $row->source, $row->role,
            ),
            $row->external_id,
            $row->metadata === null ? null : json_decode($row->metadata, true, 512, JSON_THROW_ON_ERROR),
            (int) $row->revision,
            $row->detached_at === null ? null : Carbon::parse($row->detached_at)->format('Y-m-d H:i:s.v'),
            $row->detach_reason === null ? null : (string) $row->detach_reason,
        );
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
