<?php

namespace Elcreator\aFina\Facts;

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;

/**
 * Looks up accepted facts that CanonicalFactRegistry recorded, for packages, which never query `afina_facts` or
 * `afina_event_aliases` themselves. Quarantined records are never returned.
 */
final class FactQueries
{
    public function __construct(private ?string $connection = null)
    {
    }

    /** The accepted fact of this identity, as FactCandidate names it. */
    public function find(string $provider, string $accountKey, string $environment, string $kind, string $receiptId): ?StoredFact
    {
        $row = $this->db()->table('afina_facts')
            ->where('provider', $provider)->where('account_key', $accountKey)->where('environment', $environment)
            ->where('kind', $kind)->where('receipt_id', $receiptId)->where('quarantine_key', '')
            ->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * The accepted fact one of whose verified aliases (FactCandidate::$aliases, or `receipt` for its receipt id) is
     * this value.
     */
    public function findByAlias(string $provider, string $accountKey, string $environment, string $kind, string $aliasType, string $aliasValue): ?StoredFact
    {
        $factId = $this->db()->table('afina_event_aliases')
            ->where('provider', $provider)->where('account_key', $accountKey)->where('environment', $environment)
            ->where('kind', $kind)->where('alias_type', $aliasType)->where('alias_value', $aliasValue)
            ->value('fact_id');
        $row = $factId === null ? null : $this->db()->table('afina_facts')->where('fact_id', $factId)->where('quarantine_key', '')->first();

        return $row === null ? null : self::hydrate($row);
    }

    private static function hydrate(object $row): StoredFact
    {
        return new StoredFact(
            (string) $row->fact_id,
            (string) $row->canonical_event_id,
            (string) $row->kind,
            (string) $row->provider,
            (string) $row->account_key,
            (string) $row->environment,
            (string) $row->receipt_id,
            Money::fromArray((array) json_decode((string) $row->money, true)),
            // Stored as UTC without a zone (DatabaseFactRegistry).
            Timestamp::format(Carbon::parse((string) $row->occurred_at, 'UTC')),
        );
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
