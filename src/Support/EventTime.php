<?php

namespace Elcreator\aFina\Support;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;

/**
 * How a row keeps when something happened: the moment as whole seconds since 1970 UTC in `<name>_ts` (or in a column
 * that holds UTC), and the time zone it is told in as `day_zone`, an IANA name. The calendar day of the moment is taken
 * in that kept zone, never in the website's zone of today. See docs/integration.md, "Times and their zone".
 *
 * An older column `<name>` in the website's local time stays beside `<name>_ts` and is still written for older readers.
 * Beside one named `<name>_at` the seconds are in `<name>_ts`: `created_at` and `created_ts`.
 */
final class EventTime
{
    /** `day_zone_from`: the zone was kept when the event was recorded, or is a guess for a row that has none. */
    public const RECORDED = 'recorded';
    public const ASSUMED = 'assumed';

    /** Which way whole seconds round, and which time counts when a row allows more than one. */
    public const EARLIER = 'earlier';
    public const LATER = 'later';

    /** Whether the text is an IANA zone name. An offset such as `+02:00` fixes a moment but names no zone. */
    public static function isZone(string $zone): bool
    {
        return in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    /**
     * The zone columns of an event recorded now.
     *
     * @param string|null $zone the zone the source of the event works in; null for the website's
     * @return array{day_zone: string, day_zone_from: string}
     * @throws \InvalidArgumentException when it is no IANA name
     */
    public static function zone(?string $zone = null, string $from = self::RECORDED): array
    {
        if ($zone !== null && !self::isZone($zone)) {
            throw new \InvalidArgumentException('A time zone is an IANA name such as Europe/Bratislava.');
        }

        return ['day_zone' => $zone ?? SiteDay::zone(), 'day_zone_from' => $from];
    }

    /** The zone kept with the row; the website's when it has none, or one this PHP does not know. */
    public static function zoneOf(object $row): string
    {
        $zone = (string) ($row->day_zone ?? '');

        return self::isZone($zone) ? $zone : SiteDay::zone();
    }

    /** The calendar day of a column that holds UTC, in the zone kept with the row; null without a time. */
    public static function dayOf(object $row, string $utcColumn): ?string
    {
        $time = $row->{$utcColumn} ?? null;

        return $time === null ? null : SiteDay::of(new \DateTimeImmutable((string) $time, new \DateTimeZone('UTC')), self::zoneOf($row));
    }

    /**
     * The value of `<name>_ts`.
     *
     * @param string $side where a fraction goes: LATER for a time until which something is held, so it never ends early
     */
    public static function seconds(\DateTimeInterface $at, string $side): int
    {
        return $at->getTimestamp() + (self::isLater($side) && (int) $at->format('u') > 0 ? 1 : 0);
    }

    /**
     * Both columns of a moment, to write together: `<name>` in the application's time zone, as it always was, and its
     * seconds. Null empties both.
     *
     * @param string $side see seconds()
     * @return array<string, Carbon|int|null>
     */
    public static function columns(string $name, ?\DateTimeInterface $at, string $side): array
    {
        return [
            $name => $at === null ? null : Carbon::instance($at)->setTimezone(date_default_timezone_get()),
            self::secondsColumn($name) => $at === null ? null : self::seconds($at, $side),
        ];
    }

    /**
     * Narrows a query to the rows whose `<name>` may have passed, or that have none. Only a first choice: a stale() row and
     * the repeated hour are told apart by read(), so ask it before acting on a row.
     */
    public static function maybePassed(Builder $query, string $name, \DateTimeInterface $now): Builder
    {
        $seconds = self::secondsColumn($name);

        return $query->where(static fn (Builder $q) => $q->where($seconds, '<', self::seconds($now, self::LATER))
            ->orWhere(static fn (Builder $q) => $q->whereNull($seconds)
                ->where(static fn (Builder $q) => $q->whereNull($name)->orWhere($name, '<', $now))));
    }

    /**
     * The moment (UTC) of `<name>_ts`; without one, of the older local-time column `<name>`. Where the row allows more
     * than one moment (the hour the clocks repeat in autumn, a stale() row, or columns up to a second apart, which may be
     * rounding or the change of an older worker) $side chooses: take the one with which nothing is sent, paid or
     * released twice.
     *
     * @param string|null $zone the zone `<name>` was written in. Name it when that is not the zone kept with the row, as for
     *        an event with the zone of its source: else its `<name>` reads as another moment, and the row as stale
     */
    public static function read(object $row, string $name, string $side, ?string $zone = null): ?\DateTimeImmutable
    {
        $later = self::isLater($side);
        $seconds = self::secondsOf($row, $name);
        $moments = self::older($row, $name, $zone);

        if ($seconds !== null && !self::stale($row, $name, $zone)) {
            // In the repeated hour the seconds tell which of the two was meant.
            $moments = array_filter($moments, static fn (\DateTimeImmutable $moment) => self::near($moment, (int) $seconds));
        }

        if ($seconds !== null) {
            $moments[] = new \DateTimeImmutable('@' . (int) $seconds);
        }

        return $moments === [] ? null : ($later ? max($moments) : min($moments))->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The moment (UTC) of `<name>_ts` alone, whatever `<name>` reads as in the website's zone of now; read() for a row
     * without seconds. For a deadline that is written back: with read() each change of the zone could move it.
     *
     * @param string $side see read()
     */
    public static function fixed(object $row, string $name, string $side): ?\DateTimeImmutable
    {
        $seconds = self::secondsOf($row, $name);

        return $seconds === null ? self::read($row, $name, $side) : (new \DateTimeImmutable('@' . (int) $seconds))->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * When a past event happened (UTC), to show or publish: fixed(), and of the two moments of the repeated hour the
     * earlier. Null when `<name>` is empty, also when an older worker emptied it alone.
     *
     * Write the seconds with EARLIER, so that an event is never ahead of the clock.
     */
    public static function told(object $row, string $name): ?\DateTimeImmutable
    {
        return ($row->{$name} ?? null) === null ? null : self::fixed($row, $name, self::EARLIER);
    }

    /**
     * Whether `<name>` was changed without `<name>_ts`, as a worker of an older version does. A `<name>` it emptied is
     * stale too; read() still gives the moment of `<name>_ts` then.
     *
     * @param string|null $zone see read()
     */
    public static function stale(object $row, string $name, ?string $zone = null): bool
    {
        $seconds = self::secondsOf($row, $name);

        if ($seconds === null || !property_exists($row, $name)) {
            return false;
        }

        foreach (self::older($row, $name, $zone) as $moment) {
            if (self::near($moment, (int) $seconds)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The moments (UTC) at which the clocks of a zone show a local time, earliest first: two in the hour repeated in autumn,
     * which the text alone cannot tell apart. A time skipped in spring gives the one moment PHP makes of it.
     *
     * @return non-empty-list<\DateTimeImmutable>
     */
    public static function moments(string $local, string $zone): array
    {
        $utc = new \DateTimeZone('UTC');
        $named = new \DateTimeZone($zone);
        $clock = new \DateTimeImmutable($local, $utc);
        $found = [];

        // The offsets of the day before and the day after are all that can apply.
        foreach (['-1 day', '+1 day'] as $near) {
            $offset = $named->getOffset($clock->modify($near));
            $moment = $clock->modify(sprintf('%+d seconds', -$offset));

            if ($named->getOffset($moment) === $offset) {
                $found[$moment->getTimestamp()] = $moment;
            }
        }

        ksort($found);

        return $found === [] ? [(new \DateTimeImmutable($local, $named))->setTimezone($utc)] : array_values($found);
    }

    /** `lease_until_ts` of `lease_until`, `created_ts` of `created_at`. */
    private static function secondsColumn(string $name): string
    {
        return (str_ends_with($name, '_at') ? substr($name, 0, -3) : $name) . '_ts';
    }

    private static function secondsOf(object $row, string $name): int|string|null
    {
        return $row->{$name . '_ts'} ?? $row->{self::secondsColumn($name)} ?? null;
    }

    /** @return list<\DateTimeImmutable> */
    private static function older(object $row, string $name, ?string $zone): array
    {
        $local = $row->{$name} ?? null;

        return $local === null ? [] : self::moments((string) $local, $zone ?? self::zoneOf($row));
    }

    /** Either column may be rounded to a whole second, up or down. */
    private static function near(\DateTimeImmutable $moment, int $seconds): bool
    {
        return abs((float) $moment->format('U.u') - $seconds) <= 1;
    }

    private static function isLater(string $side): bool
    {
        return match ($side) {
            self::LATER => true,
            self::EARLIER => false,
            default => throw new \InvalidArgumentException('A side is earlier or later.'),
        };
    }
}
