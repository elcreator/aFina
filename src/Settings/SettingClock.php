<?php

namespace Elcreator\aFina\Settings;

use Carbon\Carbon;

/** Times of the history: UTC with milliseconds, whatever the site's time zone. */
final class SettingClock
{
    public static function now(): \DateTimeImmutable
    {
        return self::read(self::write(Carbon::now()));
    }

    public static function write(\DateTimeInterface $time): string
    {
        return \DateTimeImmutable::createFromInterface($time)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    public static function read(string $stored): \DateTimeImmutable
    {
        return new \DateTimeImmutable($stored, new \DateTimeZone('UTC'));
    }
}
