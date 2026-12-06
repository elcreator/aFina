<?php

use Elcreator\aFina\aFinaServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const AFINA_KERNEL_TABLES = [
    'afina_connections', 'afina_events', 'afina_deliveries', 'afina_external_refs',
    'afina_mappings', 'afina_operations', 'afina_checkpoints', 'afina_jobs',
];

beforeEach(function () {
    $this->app = afinaBoot();
});

function afinaMigration(): object
{
    return require afinaPath('database/migrations/2026_12_06_000001_create_afina_kernel_tables.php');
}

it('creates the kernel tables', function () {
    foreach (AFINA_KERNEL_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }
});

it('is idempotent', function () {
    afinaMigration()->up();

    expect(Schema::hasTable('afina_jobs'))->toBeTrue();
});

it('keeps data on down', function () {
    DB::table('afina_jobs')->insert(['id' => 'j1', 'job_type' => 't', 'status' => 'queued']);

    afinaMigration()->down();

    expect(DB::table('afina_jobs')->count())->toBe(1);
});

it('registers the migrations path with the migrator', function () {
    $migrator = new class {
        public array $paths = [];

        public function path(string $path): void
        {
            $this->paths[] = $path;
        }
    };
    $this->app->instance('migrator', $migrator);

    (new aFinaServiceProvider($this->app))->boot();

    expect($migrator->paths)->toHaveCount(1)
        ->and(str_replace('\\', '/', $migrator->paths[0]))->toEndWith('database/migrations');
});

it('has the claim and unique indexes', function () {
    $indexes = fn (string $table) => array_column(Schema::getIndexes($table), 'name');

    expect($indexes('afina_deliveries'))->toContain('afina_deliveries_claim', 'afina_deliveries_event_consumer_unique')
        ->and($indexes('afina_jobs'))->toContain('afina_jobs_claim')
        ->and($indexes('afina_operations'))->toContain('afina_operations_idempotency_key_unique');
});

it('rejects a duplicate default-scope mapping', function () {
    $row = fn (string $id) => ['id' => $id, 'domain' => 'tax', 'source_key' => 'vat20'];

    DB::table('afina_mappings')->insert($row('m1'));

    expect(fn () => DB::table('afina_mappings')->insert($row('m2')))->toThrow(QueryException::class);
});

it('cannot bypass default-scope uniqueness with NULL', function (string $table, array $row) {
    DB::table($table)->insert($row + ['id' => 'a']);

    // NULL is not an accepted scope value, so it cannot slip past the unique key.
    expect(fn () => DB::table($table)->insert($row + ['id' => 'b', 'connection_id' => null]))
        ->toThrow(QueryException::class);
    expect(fn () => DB::table($table)->insert($row + ['id' => 'c', 'environment' => null]))
        ->toThrow(QueryException::class);
    expect(fn () => DB::table($table)->insert($row + ['id' => 'd']))->toThrow(QueryException::class);

    expect(DB::table($table)->count())->toBe(1);
})->with([
    'mappings' => ['afina_mappings', ['domain' => 'tax', 'source_key' => 'vat20']],
    'checkpoints' => ['afina_checkpoints', ['consumer_id' => 'c', 'cursor_type' => 'poll']],
    'external refs' => ['afina_external_refs', [
        'provider' => 'p', 'entity_type' => 'invoice', 'local_type' => 'order', 'local_id' => '1', 'external_id' => 'x',
    ]],
]);

it('still separates distinct scopes', function () {
    $row = ['domain' => 'tax', 'source_key' => 'vat20'];

    DB::table('afina_mappings')->insert($row + ['id' => 'a']);
    DB::table('afina_mappings')->insert($row + ['id' => 'b', 'connection_id' => 'conn-1']);
    DB::table('afina_mappings')->insert($row + ['id' => 'c', 'environment' => 'sandbox']);

    expect(DB::table('afina_mappings')->count())->toBe(3);
});

it('enforces one delivery per event and consumer', function () {
    $row = ['event_id' => 'e1', 'consumer_id' => 'c1', 'status' => 'queued'];

    DB::table('afina_deliveries')->insert($row + ['id' => 'a']);

    expect(fn () => DB::table('afina_deliveries')->insert($row + ['id' => 'b']))->toThrow(QueryException::class);
});
