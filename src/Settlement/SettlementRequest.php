<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;

/** Which movements to report: those of one account posted from $from until right before $to. */
final readonly class SettlementRequest
{
    public string $from;
    public string $to;

    /** The IANA zone $from was given in, such as the provider's; null when it names none. */
    public ?string $zone;

    /**
     * Give $from in the zone whose days the period covers, such as the provider's: the days are told in it.
     *
     * @param array<string, mixed> $cursor of the page before; empty for the first one
     * @param string|null $zone to keep where $from is a text
     */
    public function __construct(public SettlementScope $scope, \DateTimeInterface|string $from, \DateTimeInterface|string $to, public array $cursor = [],
        ?string $zone = null)
    {
        $named = $from instanceof \DateTimeInterface ? $from->getTimezone()->getName() : '';
        // UTC is also what a time without any zone in mind comes with, so it says nothing here.
        $this->zone = $zone ?? ($named !== 'UTC' && EventTime::isZone($named) ? $named : null);
        $this->from = $from instanceof \DateTimeInterface ? Timestamp::format($from) : $from;
        $this->to = $to instanceof \DateTimeInterface ? Timestamp::format($to) : $to;

        if (Timestamp::parse($this->from) === null || Timestamp::parse($this->to) === null || $this->from >= $this->to) {
            throw new \InvalidArgumentException('A settlement period has a start before its end, both RFC 3339 UTC times with milliseconds.');
        }
    }

    /**
     * The zone the days of a period are told in: the one named; else UTC for a start at its midnight, else the website's.
     */
    public static function dayZone(?string $named, string $from): string
    {
        return $named ?? (str_ends_with($from, 'T00:00:00.000Z') ? 'UTC' : SiteDay::zone());
    }

    /** @param array<string, mixed> $cursor */
    public function at(array $cursor): self
    {
        return new self($this->scope, $this->from, $this->to, $cursor, $this->zone);
    }
}
