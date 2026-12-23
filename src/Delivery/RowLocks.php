<?php

namespace Elcreator\aFina\Delivery;

use Illuminate\Database\Connection as DbConnection;

/** @internal The row lock of a worker's claim. */
final class RowLocks
{
    /**
     * What Builder::lock() takes for an exclusive lock that leaves out rows another transaction holds, where the
     * server can (PostgreSQL 9.5, MySQL 8.0.1, MariaDB 10.6); a plain exclusive lock, which waits, elsewhere.
     */
    public static function skippingHeld(DbConnection $db): string|bool
    {
        $minimum = match ($db->getDriverName()) {
            'pgsql' => '9.5',
            'mysql' => method_exists($db, 'isMaria') && $db->isMaria() ? '10.6' : '8.0.1',
            'mariadb' => '10.6',
            default => null,
        };

        return $minimum !== null && version_compare($db->getServerVersion(), $minimum, '>=') ? 'for update skip locked' : true;
    }
}
