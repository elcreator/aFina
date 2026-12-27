<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * MariaDB with explicit_defaults_for_timestamp off (the default up to 10.9) gave the first NOT NULL timestamp
 * of a table ON UPDATE CURRENT_TIMESTAMP, so any later update of a row replaced that time by the present one.
 * Only MySQL and MariaDB, and only a column that has the clause, so it repeats; type and values stay.
 */
return new class extends Migration {
    private const COLUMNS = [
        ['afina_facts', 'occurred_at'],
        ['afina_webhook_receipts', 'received_at'],
        ['afina_wake_signals', 'woken_at'],
        ['afina_order_addresses', 'asked_at'],
    ];

    public function up(): void
    {
        $connection = Schema::getConnection();

        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::COLUMNS as [$table, $column]) {
            $found = $connection->selectOne(
                'select column_type as type, extra as extra from information_schema.columns'
                    . ' where table_schema = database() and table_name = ? and column_name = ?',
                [$connection->getTablePrefix() . $table, $column],
                false
            );

            if ($found === null || stripos((string) $found->extra, 'on update') === false) {
                continue;
            }

            // An explicit default is what keeps the server from adding the clause again.
            $now = 'CURRENT_TIMESTAMP' . (preg_match('/\((\d)\)/', $found->type, $precision) ? "($precision[1])" : '');
            $grammar = $connection->getQueryGrammar();

            $connection->statement(
                "alter table {$grammar->wrapTable($table)} modify {$grammar->wrap($column)} {$found->type} not null default {$now}"
            );
        }
    }

    public function down(): void
    {
    }
};
