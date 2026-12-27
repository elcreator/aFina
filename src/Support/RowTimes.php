<?php

namespace Elcreator\aFina\Support;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The times of reviews, agent decisions and the posting log (Support\EventTime): `<name>_ts` beside an older `<name>`
 * column in the website's local time. Every method works before the migration of the seconds ran.
 */
final class RowTimes
{
    /**
     * The columns of a moment to write; null empties them.
     *
     * @param bool $zoned whether the row also keeps the zone of this event (`day_zone`)
     * @return array<string, mixed>
     */
    public static function at(string $table, string $name, ?\DateTimeInterface $at, bool $zoned = false): array
    {
        if (!DB::connection()->getSchemaBuilder()->hasColumn($table, self::seconds($name))) {
            return [$name => $at === null ? null : Carbon::instance($at)->setTimezone(date_default_timezone_get())];
        }

        return EventTime::columns($name, $at, EventTime::EARLIER) + ($zoned && $at !== null ? EventTime::zone() : []);
    }

    /**
     * When it happened (UTC); null without a time. `<name>` is read in $zone where there are no seconds: the website's,
     * unless the row keeps the zone of this very event.
     */
    public static function told(object $row, string $name, ?string $zone = null): ?\DateTimeImmutable
    {
        if (($row->{$name} ?? null) === null) {
            return null;
        }

        return isset($row->{self::seconds($name)}) ? EventTime::fixed($row, $name, EventTime::EARLIER)
            : EventTime::read($row, $name, EventTime::EARLIER, $zone ?? SiteDay::zone());
    }

    /**
     * Narrows to the rows whose `<name>` is at or after $since.
     *
     * @param string $column `<name>`, qualified as the query needs it
     */
    public static function since(Builder $query, string $table, string $column, \DateTimeInterface $since): Builder
    {
        $local = Carbon::instance($since)->setTimezone(date_default_timezone_get());
        $seconds = self::seconds($column);

        if (!DB::connection()->getSchemaBuilder()->hasColumn($table, substr((string) strrchr('.' . $seconds, '.'), 1))) {
            return $query->where($column, '>=', $local);
        }

        return $query->where(static fn (Builder $q) => $q->where($seconds, '>=', $since->getTimestamp())
            ->orWhere(static fn (Builder $q) => $q->whereNull($seconds)->where($column, '>=', $local)));
    }

    private static function seconds(string $column): string
    {
        return substr($column, 0, -3) . '_ts';
    }
}
