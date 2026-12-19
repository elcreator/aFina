<?php

namespace Elcreator\aFina\Settings;

/** The business date a change starts on: the first moment of that day in the time zone the business keeps its books in. */
final readonly class EffectiveDate
{
    private function __construct(public string $date, public string $timeZone, public \DateTimeImmutable $at)
    {
    }

    /**
     * @param string $date `2027-01-01`
     * @param string $timeZone an IANA name such as `Europe/Bratislava`; never guessed from the server
     */
    public static function on(string $date, string $timeZone): self
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new SettingException(SettingException::INVALID, 'The date a change starts on is written as 2027-01-31.');
        }

        // Offsets and abbreviations do not say when the clocks change.
        if (!in_array($timeZone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new SettingException(SettingException::INVALID, 'Name the time zone of the business, such as Europe/Bratislava.');
        }

        // Where the clocks skip midnight the day starts at the first moment that exists.
        return new self($date, $timeZone, (new \DateTimeImmutable($date . ' 00:00:00', new \DateTimeZone($timeZone)))->setTimezone(new \DateTimeZone('UTC')));
    }
}
