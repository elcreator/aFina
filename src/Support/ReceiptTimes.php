<?php

namespace Elcreator\aFina\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The times of a payment webhook receipt (Support\EventTime). Here and not in Finance: the connection binding writes them
 * too. Every method works before the migration of the seconds ran.
 */
final class ReceiptTimes
{
    public const TABLE = 'afina_finance_webhook_receipts';
    private const COLUMNS = ['received_ts', 'quarantined_ts', 'replayed_ts', 'dismissed_ts', 'day_zone', 'day_zone_from'];

    public static function timed(?string $connection = null): bool
    {
        return DB::connection($connection)->getSchemaBuilder()->hasColumns(self::TABLE, self::COLUMNS);
    }

    /** @return list<string> the columns told() and zone() need beside the older ones */
    public static function columns(?string $connection = null): array
    {
        return self::timed($connection) ? self::COLUMNS : [];
    }

    /** @return array<string, mixed> the columns of a time to write; null empties both */
    public static function at(string $name, ?\DateTimeInterface $at, ?string $connection = null): array
    {
        return self::timed($connection) ? EventTime::columns($name, $at, EventTime::EARLIER) : [$name => $at];
    }

    /** @return array<string, mixed> the columns of a receipt that has just arrived */
    public static function arrival(\DateTimeInterface $at): array
    {
        return self::at('received_at', $at) + (self::timed() ? EventTime::zone() : []);
    }

    /** When it happened (UTC); null without a time. */
    public static function told(object $row, string $name): ?\DateTimeImmutable
    {
        return EventTime::told($row, $name);
    }

    /**
     * Narrows to the receipts that arrived before $cutoff, or else ($before false) at or after it: each one exactly once.
     */
    public static function arrived(Builder $query, \DateTimeInterface $cutoff, bool $before, ?string $connection = null): Builder
    {
        $operator = $before ? '<' : '>=';

        if (!self::timed($connection)) {
            return $query->where('received_at', $operator, $cutoff);
        }

        // Up to the next whole second: a receipt of the cutoff's own second counts as too old and is never released late.
        return $query->where(static fn (Builder $q) => $q->where('received_ts', $operator, EventTime::seconds($cutoff, EventTime::LATER))
            ->orWhere(static fn (Builder $q) => $q->whereNull('received_ts')->where('received_at', $operator, $cutoff)));
    }
}
