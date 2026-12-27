<?php

namespace Elcreator\aFina\Support;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The times of payments, refunds, reviews, agent decisions and the posting log (Support\EventTime): `<name>_ts` beside an older `<name>`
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

        if (!DB::connection()->getSchemaBuilder()->hasColumn($table, self::bare($seconds))) {
            return $query->where($column, '>=', $local);
        }

        return $query->where(static fn (Builder $q) => $q->where($seconds, '>=', $since->getTimestamp())
            ->orWhere(static fn (Builder $q) => $q->whereNull($seconds)->where($column, '>=', $local)));
    }

    /**
     * Narrows to the rows whose `<name>` is certainly at or before $cutoff, in whole seconds. Without seconds the later moment
     * counts, so a row is never taken for older than it is: in the hour the clocks repeat, and where the row keeps another
     * zone than the website's, which can be up to 26 hours away.
     *
     * @param string $column see since(); the table keeps `day_zone`
     */
    public static function until(Builder $query, string $table, string $column, \DateTimeInterface $cutoff): Builder
    {
        $zone = date_default_timezone_get();
        $local = Carbon::instance($cutoff)->setTimezone($zone);
        $seconds = self::seconds($column);

        if (!$query->getConnection()->getSchemaBuilder()->hasColumn($table, self::bare($seconds))) {
            return $query->where($column, '<=', $local);
        }

        // In the first pass of the repeated hour a time already on the clock may still be meant for the second.
        $first = count($moments = EventTime::moments($local->format('Y-m-d H:i:s.u'), $zone)) > 1 && $moments[0]->getTimestamp() === $cutoff->getTimestamp();
        $sure = $first ? $local->copy()->subHour() : $local;
        $kept = substr($column, 0, -strlen(self::bare($column))) . 'day_zone';

        return $query->where(static fn (Builder $q) => $q->where($seconds, '<=', $cutoff->getTimestamp())
            ->orWhere(static fn (Builder $q) => $q->whereNull($seconds)->where($column, '<=', $sure)
                ->where(static fn (Builder $q) => $q->whereNull($kept)->orWhere($kept, SiteDay::zone())->orWhere($column, '<=', $local->copy()->subHours(26)))));
    }

    /**
     * Orders by `<name>`, oldest first; rows without its seconds come before the others. Add the id after it.
     *
     * @param string $column see since()
     */
    public static function oldestFirst(Builder $query, string $table, string $column): Builder
    {
        $seconds = self::seconds($column);

        if ($query->getConnection()->getSchemaBuilder()->hasColumn($table, self::bare($seconds))) {
            // Databases disagree on where NULL sorts.
            $query->orderByRaw('CASE WHEN ' . $query->getGrammar()->wrap($seconds) . ' IS NULL THEN 0 ELSE 1 END')->orderBy($seconds);
        }

        return $query->orderBy($column);
    }

    /** The column without its table. */
    private static function bare(string $column): string
    {
        return substr((string) strrchr('.' . $column, '.'), 1);
    }

    private static function seconds(string $column): string
    {
        return substr($column, 0, -3) . '_ts';
    }
}
