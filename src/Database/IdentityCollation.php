<?php

namespace Elcreator\aFina\Database;

use Illuminate\Database\Schema\ColumnDefinition;

/**
 * Identifier columns compare case-sensitively: `pay_Ab` and `pay_aB` are different
 * ids. MySQL/MariaDB default collations are case-insensitive, so those drivers get
 * a binary collation; SQLite already compares bytewise and is left untouched.
 */
final class IdentityCollation
{
    public const MYSQL = 'utf8mb4_bin';

    public static function forDriver(string $driver): ?string
    {
        return in_array($driver, ['mysql', 'mariadb'], true) ? self::MYSQL : null;
    }

    public static function apply(ColumnDefinition $column, string $driver): ColumnDefinition
    {
        $collation = self::forDriver($driver);

        return $collation === null ? $column : $column->collation($collation);
    }
}
