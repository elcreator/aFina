<?php

namespace Elcreator\aFina\Security;

use Illuminate\Database\Connection;

/**
 * Columns that hold values encrypted with the aFina key. Packages add theirs when their provider registers, so the
 * key migration can tell a fresh install from a site whose stored values a new key could not read.
 */
final class EncryptedColumns
{
    /** @var array<string, array<string, true>> */
    private static array $columns = [
        'afina_connections' => ['credentials' => true],
        'afina_documents' => ['buyer_url' => true],
        'afina_oauth_states' => ['verifier' => true, 'pending_client' => true],
    ];

    public static function add(string $table, string ...$columns): void
    {
        foreach ($columns as $column) {
            self::$columns[$table][$column] = true;
        }
    }

    /** @return array<string, list<string>> */
    public static function all(): array
    {
        return array_map(array_keys(...), self::$columns);
    }

    /** Whether any registered column of an existing table holds a value. */
    public static function anyStored(Connection $db): bool
    {
        $schema = $db->getSchemaBuilder();

        foreach (self::all() as $table => $columns) {
            if (!$schema->hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if ($schema->hasColumn($table, $column) && $db->table($table)->whereNotNull($column)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }
}
