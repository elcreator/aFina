<?php

namespace Elcreator\aFina\Support;

use Elcreator\aFina\Periods\BusinessZoneSetting;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Schema;

/**
 * The time zone the business keeps its books in, for packages that take a day for the books from a moment. While the
 * owner has not set it, it is the website's zone and $isSet is false.
 *
 * Ask once per record, take the day with the same object, and keep the zone and the day with the record: the setting may
 * change, and a retry has to send the day it had. aFina itself takes no day with it, see docs/business-time-zone.md.
 */
final readonly class BusinessZone
{
    /** @param string $zone an IANA name */
    private function __construct(public string $zone, public bool $isSet)
    {
    }

    /** As it is set now. */
    public static function current(): self
    {
        // Asked first: on PostgreSQL a failed query would break the transaction of the caller.
        $zone = Schema::hasTable('afina_settings') ? Container::getInstance()->make(BusinessZoneSetting::class)->value(BusinessZoneSetting::key()) : null;

        return is_string($zone) && EventTime::isZone($zone) ? new self($zone, true) : new self(SiteDay::zone(), false);
    }

    /** The calendar day (`2027-01-31`) of a moment in this zone. */
    public function dayOf(\DateTimeInterface $at): string
    {
        return SiteDay::of($at, $this->zone);
    }

    /** Whether every moment of about now has the same day in the other zone, as in Europe/Prague and Europe/Bratislava. */
    public function sameDaysAs(string $zone): bool
    {
        return $zone === $this->zone || self::offsets($zone) === self::offsets($this->zone);
    }

    /** @return array<int, int> offset from UTC by the moment it starts, from a year ago to two years ahead */
    private static function offsets(string $zone): array
    {
        $now = intdiv(time(), 86400) * 86400;
        $offsets = [];

        foreach ((new \DateTimeZone($zone))->getTransitions($now - 366 * 86400, $now + 731 * 86400) ?: [] as $transition) {
            if ($offsets === [] || end($offsets) !== $transition['offset']) {
                $offsets[$transition['ts']] = $transition['offset'];
            }
        }

        return $offsets;
    }
}
