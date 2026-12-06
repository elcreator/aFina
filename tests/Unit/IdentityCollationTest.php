<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;

function afinaCreateSql(Illuminate\Database\Connection $connection, string $driver): string
{
    $connection->useDefaultSchemaGrammar();
    $blueprint = new Blueprint($connection, 'afina_x', function (Blueprint $table) use ($driver) {
        IdentityCollation::apply($table->string('external_id', 191), $driver);
        $table->string('provider', 64);
    });
    $blueprint->create();

    return implode(' | ', $blueprint->toSql());
}

it('emits a binary collation for identity columns on mysql and mariadb', function (string $class, string $driver) {
    $connection = new $class(fn () => null, '', '', ['driver' => $driver]);
    $sql = afinaCreateSql($connection, $driver);

    expect($sql)->toContain("`external_id` varchar(191) collate 'utf8mb4_bin' not null")
        ->and($sql)->not->toContain("`provider` varchar(64) collate");
})->with([
    'mysql' => [MySqlConnection::class, 'mysql'],
    'mariadb' => [MariaDbConnection::class, 'mariadb'],
]);

it('emits no collation on sqlite', function () {
    $connection = new SQLiteConnection(fn () => null, ':memory:', '', ['driver' => 'sqlite']);

    expect(afinaCreateSql($connection, 'sqlite'))->not->toContain('collate')
        ->and(IdentityCollation::forDriver('sqlite'))->toBeNull()
        ->and(IdentityCollation::forDriver('pgsql'))->toBeNull()
        ->and(IdentityCollation::forDriver('mysql'))->toBe('utf8mb4_bin');
});

it('applies the collation to every identity column of the migration', function () {
    $source = file_get_contents(afinaPath('database/migrations/2026_12_06_000001_create_afina_kernel_tables.php'));

    foreach (['source_entity_id', 'aggregate_key', 'external_id', 'source_key', 'idempotency_key'] as $column) {
        expect($source)->toContain("\$identity(\$table, '{$column}'");
    }
});
