<?php

namespace Elcreator\aFina\Obligations;

use Carbon\Carbon;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The statements that an obligation was done by hand (`afina_obligation_marks`). A statement covers the obligation as
 * the source numbered it (its ref): a duty that comes back as a new one, such as a deadline with a new end or a review
 * on a later revision, is not covered. It writes nothing to any service and closes nothing in the source; it only
 * keeps the duty out of the work still to do until the source verifies it or a person reopens it.
 */
final class ObligationMarks
{
    public const TABLE = 'afina_obligation_marks';
    /** Most statements read at once to correct the counts of a source. */
    public const SCAN = 200;

    public function __construct(private ?string $connection = null)
    {
    }

    public static function key(string $source, string $ref): string
    {
        return hash('sha256', $source . "\n" . $ref);
    }

    public function installed(): bool
    {
        return Schema::connection($this->connection)->hasTable(self::TABLE);
    }

    /**
     * The standing statements for these obligations.
     *
     * @param list<string> $keys
     * @return array<string, object> by key
     */
    public function standing(array $keys): array
    {
        if ($keys === [] || !$this->installed()) {
            return [];
        }

        $out = [];

        foreach ($this->db()->table(self::TABLE)->whereIn('active_key', array_values(array_unique($keys)))->get() as $row) {
            $out[(string) $row->active_key] = $row;
        }

        return $out;
    }

    /** @return list<object> the newest standing statements of one source, at most {@see SCAN} */
    public function standingOf(string $source): array
    {
        return !$this->installed() ? [] : $this->db()->table(self::TABLE)->where('source', $source)->whereNotNull('active_key')->orderByDesc('id')->limit(self::SCAN)->get()->all();
    }

    /**
     * @return bool false when a statement stands already: nothing changed
     */
    public function fulfil(Obligation $obligation, string $actor, ?string $reason, ?string $evidence, ?Carbon $now = null): bool
    {
        $key = $obligation->key();

        return $this->db()->table(self::TABLE)->insertOrIgnore([
            'mark_key' => $key,
            'active_key' => $key,
            'source' => $obligation->source,
            'ref' => $obligation->ref,
            'state_at_mark' => $obligation->state,
            'reason' => $reason,
            'evidence' => $evidence,
            'actor' => $actor,
            'created_at' => ($now ?? Carbon::now())->copy()->utc(),
        ]) === 1;
    }

    /** @return bool false when no statement stands */
    public function reopen(string $source, string $ref, string $actor, ?string $reason, ?Carbon $now = null): bool
    {
        $key = self::key($source, $ref);

        return $this->db()->table(self::TABLE)->where('active_key', $key)->update([
            'active_key' => null,
            'reopened_at' => ($now ?? Carbon::now())->copy()->utc(),
            'reopened_by' => $actor,
            'reopen_reason' => $reason,
        ]) === 1;
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
