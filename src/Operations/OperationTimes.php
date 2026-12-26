<?php

namespace Elcreator\aFina\Operations;

use Elcreator\aFina\Support\EventTime;

/**
 * The times of an afina_operations row (Support\EventTime), in the time zone of the application. A row that allows more than
 * one moment gives the one with which nothing is sent twice.
 */
final class OperationTimes
{
    /**
     * When the operation was first recorded. A recovery searches the remote from it, so the earlier moment counts; for a
     * row without a dispatch it stands for one, so the later one does.
     */
    public static function createdAt(object $row): ?\DateTimeImmutable
    {
        return self::read($row, 'created_at', self::lastDispatchedAt($row) === null ? EventTime::LATER : EventTime::EARLIER);
    }

    /** When it was last handed to its effect; null for a row without one. */
    public static function lastDispatchedAt(object $row): ?\DateTimeImmutable
    {
        return self::read($row, 'last_dispatched_at', EventTime::LATER);
    }

    /** Whether a caller holds it. A lease ends late rather than early. */
    public static function leaseLive(object $row, \DateTimeInterface $now): bool
    {
        $until = $row->lease_token === null ? null : EventTime::read($row, 'lease_until', EventTime::LATER);

        return $until !== null && $until >= $now;
    }

    private static function read(object $row, string $column, string $side): ?\DateTimeImmutable
    {
        return EventTime::read($row, $column, $side)?->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
