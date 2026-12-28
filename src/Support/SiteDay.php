<?php

namespace Elcreator\aFina\Support;

use Carbon\Carbon;
use EvolutionCMS\Support\SiteTimezone;

/**
 * Calendar days in the website's time zone (the EVO setting `site_timezone`): what "today" is for the shop, and the time
 * of a payment whose service tells only its day. The zone is read on every call, as the setting may change. Accounting
 * dates have a time zone of their own, see Periods\AccountingDate.
 */
final class SiteDay
{
    /** The website's time zone, an IANA name; the server's when the setting names none, as EVO does. */
    public static function zone(): string
    {
        return SiteTimezone::resolve(function_exists('evo') ? evo()->getConfig('site_timezone') : null);
    }

    /**
     * The calendar day (`2027-01-31`) a moment falls on at the website.
     *
     * @param string|null $zone an IANA name to take the day in instead, such as the one kept with an event (EventTime)
     */
    public static function of(\DateTimeInterface $at, ?string $zone = null): string
    {
        return \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone($zone ?? self::zone()))->format('Y-m-d');
    }

    /** The day it is at the website now. */
    public static function today(): string
    {
        return self::of(Carbon::now());
    }

    /**
     * Whether the day has begun at the website. A payment dated later is still ahead: Finance refuses its time.
     *
     * @param string|null $zone an IANA name to ask in instead, such as the one a movement names (ExternalMovement::$dayZone)
     * @throws \InvalidArgumentException
     */
    public static function hasBegun(string $day, ?string $zone = null): bool
    {
        return self::start($day, $zone) <= Carbon::now();
    }

    /**
     * A time (UTC) that stands for the day: on that day at the website, and never ahead of now once the day has begun
     * there. It is midnight UTC where that is so, else the first moment of the day at the website. A day that has not
     * begun gives a time ahead.
     *
     * @param string|null $zone an IANA name to take the day in instead of the website's zone of today, such as the one
     *        kept with a movement
     * @throws \InvalidArgumentException
     */
    public static function at(string $day, ?string $zone = null): \DateTimeImmutable
    {
        $start = self::start($day, $zone);
        // West of UTC, midnight UTC is still the day before; east of it, it may be hours ahead while the day has begun.
        $midnight = new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('UTC'));

        return $midnight >= $start && $midnight <= Carbon::now() ? $midnight : $start;
    }

    /** Whether the text is a calendar day that exists, such as `2027-01-31`. */
    public static function isDay(string $day): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function start(string $day, ?string $zone = null): \DateTimeImmutable
    {
        if (!self::isDay($day)) {
            throw new \InvalidArgumentException('A day is written as 2027-01-31.');
        }

        // Where the clocks skip midnight the day starts at the first moment that exists.
        return (new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone($zone ?? self::zone())))->setTimezone(new \DateTimeZone('UTC'));
    }
}
