<?php

namespace Elcreator\aFina\Periods;

use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Timestamp;

/**
 * One business date: a calendar day in a named time zone, with where it came from. It is never converted to another
 * zone. There is no way to ask for today: a date nobody gave is null (AccountingDates).
 */
final readonly class AccountingDate
{
    /** The source wrote the calendar day itself. */
    public const STATED = 'stated';
    /** The calendar day of a recorded instant in the time zone. */
    public const DERIVED = 'derived';
    /** A person entered it. */
    public const ENTERED = 'entered';
    public const ORIGINS = [self::STATED, self::DERIVED, self::ENTERED];

    /**
     * @param string $date Y-m-d
     * @param string $timeZone IANA zone the day is meant in, such as Europe/Bratislava
     * @param string $source who says so: a system's field or a person's role, such as `zoho_invoice`; no personal data
     * @param string|null $instant the recorded instant (RFC 3339 UTC) a DERIVED date was taken from
     */
    public function __construct(public string $date, public string $timeZone, public string $source, public string $origin = self::STATED, public ?string $instant = null)
    {
        if (!DocumentDates::date($date)) {
            throw new \InvalidArgumentException('An accounting date is a calendar date Y-m-d.');
        }

        new DocumentDates($timeZone); // checks the zone

        if (!EventValidator::boundedString($source, 1, 64) || !in_array($origin, self::ORIGINS, true)) {
            throw new \InvalidArgumentException('An accounting date names its source in 1 to 64 characters and is stated, derived or entered.');
        }

        $at = $instant === null ? null : Timestamp::parse($instant);

        if (($origin === self::DERIVED) !== ($at !== null) || ($at === null && $instant !== null)) {
            throw new \InvalidArgumentException('A derived date, and no other, names the instant it comes from as an RFC 3339 UTC time with milliseconds.');
        }

        if ($at !== null && $at->setTimezone(new \DateTimeZone($timeZone))->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException("The instant is another day than {$date} in {$timeZone}.");
        }
    }

    /**
     * The calendar day of a recorded instant in the time zone of the books. Pass the time of the event, never the
     * current time: a retry after midnight would be another day.
     */
    public static function ofInstant(\DateTimeInterface|string $instant, string $timeZone, string $source): self
    {
        $at = is_string($instant) ? Timestamp::parse($instant) : $instant;

        if ($at === null) {
            throw new \InvalidArgumentException('The instant is an RFC 3339 UTC time with milliseconds.');
        }

        new DocumentDates($timeZone);

        return new self(\DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone($timeZone))->format('Y-m-d'), $timeZone, $source,
            self::DERIVED, Timestamp::format($at));
    }

    /** Whether it is the same day in the same zone, whoever said so. */
    public function sameDay(self $other): bool
    {
        return $this->date === $other->date && $this->timeZone === $other->timeZone;
    }

    /** Whether the day starts and ends at the same moments in another zone, as Prague's does in Bratislava. */
    public function sameMidnightIn(string $timeZone): bool
    {
        // One expression, not modify('+1 day'): after a midnight that does not exist that would give 01:00 of the next day.
        $bounds = fn (string $zone): array => array_map(static fn (string $at) => (new \DateTimeImmutable($at, new \DateTimeZone($zone)))->getTimestamp(),
            [$this->date, "{$this->date} +1 day"]);

        return $timeZone === $this->timeZone || $bounds($this->timeZone) === $bounds($timeZone);
    }

    /** @return array{date: string, time_zone: string, source: string, origin: string, instant: ?string} */
    public function toArray(): array
    {
        return ['date' => $this->date, 'time_zone' => $this->timeZone, 'source' => $this->source, 'origin' => $this->origin, 'instant' => $this->instant];
    }

    /** @param array{date: string, time_zone: string, source: string, origin?: string, instant?: ?string} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['date'], $data['time_zone'], $data['source'], $data['origin'] ?? self::STATED, $data['instant'] ?? null);
    }
}
