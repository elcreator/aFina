<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const AFINA_FIRST_TIMESTAMPS = [
    ['afina_facts', 'occurred_at'], ['afina_webhook_receipts', 'received_at'],
    ['afina_wake_signals', 'woken_at'], ['afina_order_addresses', 'asked_at'],
];

beforeEach(function () {
    afinaBoot();
});

function afinaOnUpdateMigration(): object
{
    return require afinaPath('database/migrations/2027_01_19_000001_remove_afina_timestamp_on_update.php');
}

function afinaNotMySql(): bool
{
    return !in_array(getenv('AFINA_TEST_DB'), ['mysql'], true);
}

/** `table.column` of every column the server rewrites by itself on an update. */
function afinaOnUpdateColumns(): array
{
    return array_column(DB::select(
        "select concat(table_name, '.', column_name) as name from information_schema.columns"
            . " where table_schema = database() and lower(extra) like '%on update%'"
    ), 'name');
}

it('creates the first required time of a table with a default', function (string $table, string $column) {
    $found = collect(Schema::getColumns($table))->firstWhere('name', $column);

    expect($found['nullable'])->toBeFalse();

    // A DATETIME, which 2027_01_22_000002 makes of one of them, never gets the clause.
    if (strtolower($found['type_name']) !== 'datetime' || afinaNotMySql()) {
        expect(strtolower((string) $found['default']))->toContain('current_timestamp');
    }
})->with(AFINA_FIRST_TIMESTAMPS);

it('does nothing on other databases', function () {
    $before = Schema::getColumns('afina_wake_signals');

    afinaOnUpdateMigration()->up();

    expect(Schema::getColumns('afina_wake_signals'))->toBe($before);
})->skip(fn () => !afinaNotMySql(), 'MySQL and MariaDB are changed');

it('installs no column that an update rewrites', function () {
    expect(afinaOnUpdateColumns())->toBe([]);
})->skip(fn () => afinaNotMySql(), 'needs MySQL or MariaDB');

it('takes ON UPDATE away from an earlier install, repeats and keeps the values', function () {
    $told = '2020-01-02 03:04:05.123';

    foreach (AFINA_FIRST_TIMESTAMPS as [$table, $column]) {
        DB::statement("alter table {$table} modify {$column} timestamp(3) not null default current_timestamp(3) on update current_timestamp(3)");
    }

    DB::table('afina_wake_signals')->insert(['seq' => 1, 'subject_key' => 's', 'woken_at' => $told]);
    expect(afinaOnUpdateColumns())->toHaveCount(count(AFINA_FIRST_TIMESTAMPS));

    afinaOnUpdateMigration()->up();
    afinaOnUpdateMigration()->up();
    DB::table('afina_wake_signals')->update(['consumer_id' => 'c']);

    expect(afinaOnUpdateColumns())->toBe([])
        ->and(DB::table('afina_wake_signals')->value('woken_at'))->toBe($told);
})->skip(fn () => afinaNotMySql(), 'needs MySQL or MariaDB');
