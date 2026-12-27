<?php

namespace Elcreator\aFina\Events;

/** RFC 3339 UTC timestamps with exactly three fraction digits: 2026-10-19T10:00:00.000Z. */
final class Timestamp
{
    public const PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/';

    public static function format(\DateTimeInterface $time): string
    {
        return \DateTimeImmutable::createFromInterface($time)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    /** A time that a column keeps in the website's local time, as `Carbon::now()` is stored. */
    public static function fromLocal(mixed $value): ?string
    {
        return $value === null ? null : self::format(new \DateTimeImmutable((string) $value));
    }

    public static function now(): string
    {
        return self::format(new \DateTimeImmutable());
    }

    public static function parse(string $value): ?\DateTimeImmutable
    {
        if (!preg_match(self::PATTERN, $value)) {
            return null;
        }

        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $value, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();

        // Warnings catch impossible dates such as 02-30 that PHP would roll over.
        if ($time === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $time;
    }
}
