<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaBoot();
});

/** @return array<string, array<string, int>> table => column => length, from both migrations */
function afinaOptionalCharColumns(): array
{
    return (require afinaPath('database/migrations/2026_12_24_000001_use_varchar_for_afina_optional_char_columns.php'))::COLUMNS
        + (require afinaPath('database/migrations/2026_12_24_000002_use_varchar_for_afina_finance_optional_char_columns.php'))::COLUMNS;
}

it('reads back an empty connection id, hash or refund id unpadded on PostgreSQL', function () {
    $padded = [];

    foreach (afinaOptionalCharColumns() as $table => $columns) {
        foreach (array_keys($columns) as $column) {
            $type = DB::selectOne(
                'select format_type(a.atttypid, a.atttypmod) as type from pg_attribute a where a.attrelid = ?::regclass and a.attname = ?',
                [$table, $column],
            )->type;

            if (DB::selectOne("select cast('' as {$type}) as value")->value !== '') {
                $padded[] = "{$table}.{$column} {$type}";
            }
        }
    }

    expect($padded)->toBe([]);
})->skip((afinaServerConnection()['driver'] ?? '') !== 'pgsql', 'PostgreSQL only');

it('leaves no other char column on PostgreSQL that defaults to an empty string', function () {
    $columns = DB::select(
        "select table_name, column_name from information_schema.columns where table_schema = current_schema()
            and data_type = 'character' and column_default like '''''%'",
    );

    expect(array_map(static fn ($c) => "{$c->table_name}.{$c->column_name}", $columns))->toBe([]);
})->skip((afinaServerConnection()['driver'] ?? '') !== 'pgsql', 'PostgreSQL only');
