<?php

namespace Elcreator\aFina\Facts;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records facts under row locks; unique indexes on the natural scope and on aliases are the
 * last line of defence, so a lost race re-reads and answers `existing` instead of duplicating.
 *
 * A candidate that clashes with an accepted identity in amount, currency or account, or whose
 * alias is claimed by another fact, is stored as a `quarantined` row and never accepted. The
 * canonical event id is allocated here; publishing the event is the caller's step.
 */
final class DatabaseFactRegistry implements CanonicalFactRegistry
{
    private const RECEIPT_ALIAS = 'receipt';

    public function record(FactCandidate $candidate): CanonicalFactResult
    {
        try {
            return $this->attempt($candidate, false);
        } catch (UniqueConstraintViolationException) {
            // A concurrent writer committed the same identity or alias first: locking reads see its rows, a plain
            // read inside the caller's transaction may not.
            return $this->attempt($candidate, true);
        }
    }

    /**
     * Fact rows are looked for with a plain read and locked only once found (or on the retry, $locking): a locking
     * read of a row not there yet takes an InnoDB gap lock that deadlocks two first inserts of one fact.
     */
    private function attempt(FactCandidate $c, bool $locking): CanonicalFactResult
    {
        return $this->db()->transaction(function (DbConnection $db) use ($c, $locking) {
            // First, as bindAccountKey() locks the connection before the facts: a candidate built before the
            // binding is stored under the bound key, never left behind under the provisional one.
            $c = self::withAccountKey($c, ConnectionRepository::currentAccountKey($db, $c->accountKey));
            $own = self::locked($db->table('afina_facts')
                ->where('provider', $c->provider)->where('account_key', $c->accountKey)
                ->where('environment', $c->environment)->where('kind', $c->kind)
                ->where('receipt_id', $c->receiptId)->where('quarantine_key', ''), $locking)?->first();

            if ($own !== null) {
                return $this->compare($db, $c, $own, 'receipt', $locking);
            }

            // Aliases are looked up across accounts: a different account for a known alias is a conflict. Always a
            // locking read: no unique key spans accounts, so only its gap lock stops two accounts adding one alias.
            $hits = [];

            foreach ($this->aliasesOf($c) as $type => $value) {
                $rows = $db->table('afina_event_aliases')
                    ->where('provider', $c->provider)->where('environment', $c->environment)
                    ->where('kind', $c->kind)->where('alias_type', $type)->where('alias_value', $value)
                    ->lockForUpdate()->get();

                foreach ($rows as $row) {
                    $hits[$row->fact_id] = $type;
                }
            }

            if (count($hits) > 1) {
                return $this->quarantine($db, $c, null, 'alias_ambiguous', ['facts' => array_keys($hits)], $locking);
            }

            if ($hits !== []) {
                $fact = $db->table('afina_facts')->where('fact_id', array_key_first($hits))->lockForUpdate()->first();

                // A different receipt behind a shared alias is only the same money if account and amount agree.
                $result = $this->compare($db, $c, $fact, 'alias:' . reset($hits), $locking);

                if ($result->status === CanonicalFactResult::EXISTING) {
                    $this->attachAliases($db, $c, $fact->fact_id, $locking);
                }

                return $result;
            }

            return $this->create($db, $c);
        });
    }

    private function compare(DbConnection $db, FactCandidate $c, object $fact, string $via, bool $locking): CanonicalFactResult
    {
        $stored = json_decode($fact->money, true);
        $diff = [];

        if ($fact->account_key !== $c->accountKey) {
            $diff[] = 'account';
        }

        if (($stored['amount_minor'] ?? null) !== $c->money->amount_minor) {
            $diff[] = 'amount';
        }

        if (($stored['currency'] ?? null) !== $c->money->currency) {
            $diff[] = 'currency';
        }

        if ($diff === []) {
            return new CanonicalFactResult($fact->fact_id, $fact->canonical_event_id, CanonicalFactResult::EXISTING);
        }

        return $this->quarantine($db, $c, $fact->fact_id, 'mismatch', ['fields' => $diff, 'via' => $via], $locking);
    }

    private function create(DbConnection $db, FactCandidate $c): CanonicalFactResult
    {
        $factId = (string) Str::uuid();
        $eventId = IntegrationEvent::newId();

        $db->table('afina_facts')->insert($this->row($c, $factId, $eventId, 'verified', '', null));
        $this->attachAliases($db, $c, $factId);

        return new CanonicalFactResult($factId, $eventId, CanonicalFactResult::CREATED);
    }

    /** @param array<string, mixed> $detail */
    private function quarantine(DbConnection $db, FactCandidate $c, ?string $against, string $reason, array $detail, bool $locking): CanonicalFactResult
    {
        $conflict = ['reason' => $reason, 'against' => $against] + $detail;
        // One row per distinct conflicting content: a repeated replay lands on the same row.
        $key = hash('sha256', Jcs::encode([
            'a' => $c->accountKey, 'm' => $c->money->toArray(), 'r' => $c->receiptId, 'x' => $reason,
        ]));

        $existing = self::locked($db->table('afina_facts')
            ->where('provider', $c->provider)->where('account_key', $c->accountKey)
            ->where('environment', $c->environment)->where('kind', $c->kind)
            ->where('receipt_id', $c->receiptId)->where('quarantine_key', $key), $locking)?->first();

        $factId = $existing->fact_id ?? (string) Str::uuid();

        if ($existing === null) {
            $db->table('afina_facts')->insert($this->row($c, $factId, null, 'quarantined', $key, $conflict));
        }

        return new CanonicalFactResult($factId, null, CanonicalFactResult::QUARANTINED, $conflict);
    }

    /** The query locking what it finds, or null when a plain read finds nothing (see attempt()). */
    private static function locked(Builder $query, bool $locking): ?Builder
    {
        return $locking || (clone $query)->exists() ? $query->lockForUpdate() : null;
    }

    private static function withAccountKey(FactCandidate $c, string $accountKey): FactCandidate
    {
        return $accountKey === $c->accountKey ? $c : new FactCandidate($c->kind, $c->producer, $c->provider, $accountKey, $c->environment,
            $c->receiptId, $c->money, $c->occurredAt, $c->evidenceHash, $c->evidenceRef, $c->aliases, $c->allocations, $c->context);
    }

    /** @return array<string, string> */
    private function aliasesOf(FactCandidate $c): array
    {
        return [self::RECEIPT_ALIAS => $c->receiptId] + $c->aliases;
    }

    /** $locking (the retry after a lost race) reads current rows: the older snapshot may miss the winner's aliases. */
    private function attachAliases(DbConnection $db, FactCandidate $c, string $factId, bool $locking = false): void
    {
        $now = Carbon::now();

        foreach ($this->aliasesOf($c) as $type => $value) {
            $query = $db->table('afina_event_aliases')
                ->where('provider', $c->provider)->where('account_key', $c->accountKey)
                ->where('environment', $c->environment)->where('kind', $c->kind)
                ->where('alias_type', $type)->where('alias_value', $value);
            $exists = $locking ? $query->lockForUpdate()->first() !== null : $query->exists();

            if (!$exists) {
                $db->table('afina_event_aliases')->insert([
                    'id' => (string) Str::uuid(), 'fact_id' => $factId, 'provider' => $c->provider,
                    'account_key' => $c->accountKey, 'environment' => $c->environment, 'kind' => $c->kind,
                    'alias_type' => $type, 'alias_value' => $value, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function row(FactCandidate $c, string $factId, ?string $eventId, string $state, string $key, ?array $conflict): array
    {
        $now = Carbon::now();

        return [
            'fact_id' => $factId, 'kind' => $c->kind, 'producer' => $c->producer, 'provider' => $c->provider,
            'account_key' => $c->accountKey, 'environment' => $c->environment, 'receipt_id' => $c->receiptId,
            'money' => Jcs::encode($c->money->toArray()),
            'occurred_at' => Timestamp::parse($c->occurredAt)?->format('Y-m-d H:i:s.v'),
            'evidence_hash' => $c->evidenceHash, 'evidence_ref' => $c->evidenceRef,
            'canonical_event_id' => $eventId, 'state' => $state, 'quarantine_key' => $key,
            'conflict' => $conflict === null ? null : json_encode($conflict),
            'context' => $c->context === [] ? null : json_encode($c->context),
            'created_at' => $now, 'updated_at' => $now,
        ];
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
