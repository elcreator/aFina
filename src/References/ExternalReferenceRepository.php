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
 * one remote id, and attaching never replaces it. Several local bindings may point
 * at one remote id (verified aliases), so reverse lookup returns all of them.
 */
final class ExternalReferenceRepository
{
    private const TABLE = 'afina_external_refs';

    public function find(ReferenceQuery $query): ?ExternalReference
    {
        $row = $this->localScope($query)->first();

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Idempotent for the same remote id; a different remote id on an existing
     * binding is a conflict that needs explicit resolution.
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
            throw new ReferenceException('The subject was erased; the binding is refused.');
        }

        $existing = $this->find($local);

        if ($existing === null) {
            $id = (string) Str::uuid();
            $now = Carbon::now();

            try {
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

                return $this->find($local);
            } catch (UniqueConstraintViolationException) {
                // A concurrent attach won the binding: judge it like any existing one.
                $existing = $this->find($local);
            }
        }

        if ($existing->externalId !== $binding->externalId) {
            throw new ReferenceException(
                "Binding {$local->localType}:{$local->localId} already references another {$local->entityType}; resolve explicitly."
            );
        }

        if ($binding->metadata !== null && !ConfigEquality::same($binding->metadata, $existing->metadata)) {
            $this->db()->table(self::TABLE)->where('id', $existing->id)->update([
                'metadata' => $this->encode($binding->metadata),
                'revision' => $existing->revision + 1,
                'updated_at' => Carbon::now(),
            ]);

            return $this->find($local);
        }

        return $existing;
    }

    /**
     * Every local binding that points at the remote entity, oldest first.
     *
     * @return list<ExternalReference>
     */
    public function reverse(ExternalIdentity $identity): array
    {
        $query = $this->db()->table(self::TABLE)
            ->where('provider', $identity->provider)
            ->where('connection_id', $identity->connectionId)
            ->where('environment', $identity->environment)
            ->where('entity_type', $identity->entityType)
            ->where('external_id', $identity->externalId);

        if ($identity->role !== null) {
            $query->where('role', $identity->role);
        }

        return $query->orderBy('created_at')->orderBy('id')->get()->map(fn ($row) => $this->hydrate($row))->all();
    }

    /**
     * reverse() for many remote ids of one scope at once: every local binding that points at one of them, oldest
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

    /** Whether any binding belongs to the connection, such as before deleting it; optionally of one provider only. */
    public function existsForConnection(string $connectionId, ?string $provider = null): bool
    {
        return $this->db()->table(self::TABLE)
            ->where('connection_id', $connectionId)
            ->when($provider !== null, static fn ($q) => $q->where('provider', $provider))
            ->exists();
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
        );
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
