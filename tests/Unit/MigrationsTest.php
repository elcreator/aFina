<?php

use Elcreator\aFina\aFinaServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const AFINA_KERNEL_TABLES = [
    'afina_connections', 'afina_events', 'afina_deliveries', 'afina_external_refs',
    'afina_mappings', 'afina_operations', 'afina_checkpoints', 'afina_jobs', 'afina_sequences',
    'afina_delivery_actions', 'afina_heartbeats', 'afina_source_journal', 'afina_source_state',
    'afina_facts', 'afina_event_aliases', 'afina_webhook_receipts', 'afina_erasures', 'afina_erasure_marks',
    'afina_consumer_pauses', 'afina_delivery_wakes', 'afina_oauth_states',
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
    (require afinaPath('database/migrations/2026_12_06_000002_create_afina_delivery_worker_tables.php'))->up();
    (require afinaPath('database/migrations/2026_12_07_000001_create_afina_consumer_pauses.php'))->up();
    (require afinaPath('database/migrations/2026_12_07_000002_add_afina_delivery_lanes.php'))->up();

    expect(Schema::hasTable('afina_jobs'))->toBeTrue()
        ->and(Schema::hasTable('afina_heartbeats'))->toBeTrue()
        ->and(Schema::hasColumns('afina_delivery_actions', ['delivery_id', 'consumer_id']))->toBeTrue()
        ->and(Schema::hasColumns('afina_consumer_pauses', ['consumer_id', 'waits', 'reason', 'paused_at', 'probe_at', 'deferred', 'deferred_logged_at']))->toBeTrue()
        ->and(Schema::hasColumns('afina_consumer_pauses', ['history_paused_at', 'history_next_at', 'slow_until']))->toBeTrue()
        ->and(Schema::hasColumn('afina_deliveries', 'lane'))->toBeTrue();
});

it('puts existing and new deliveries in the live lane unless told otherwise', function () {
    DB::table('afina_deliveries')->insert(['id' => 'a', 'event_id' => 'e1', 'consumer_id' => 'c1', 'status' => 'queued']);

    expect(DB::table('afina_deliveries')->value('lane'))->toBe('live')
        ->and(array_column(Schema::getIndexes('afina_deliveries'), 'name'))->toContain('afina_deliveries_lane');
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

    expect($indexes('afina_deliveries'))->toContain('afina_deliveries_claim', 'afina_deliveries_event_consumer_unique', 'afina_deliveries_error_code')
        ->and($indexes('afina_jobs'))->toContain('afina_jobs_claim')
        ->and(Schema::hasColumn('afina_jobs', 'remedy'))->toBeTrue()
        ->and(Schema::hasColumns('afina_mapping_actions', ['mapping_id', 'action', 'revision', 'actor_id', 'reason']))->toBeTrue()
        ->and(Schema::hasColumns('afina_jobs', ['schema_version', 'principal', 'retry_policy']))->toBeTrue()
        ->and(Schema::hasColumns('afina_connections', ['throttled_until', 'status_reason', 'status_changed_at']))->toBeTrue()
        ->and($indexes('afina_operations'))->toContain('afina_operations_idempotency_key_unique');
});

it('adds the list indexes, repeats, continues a partial run and removes them', function () {
    $migration = require afinaPath('database/migrations/2026_12_29_000001_add_afina_list_indexes.php');
    $indexes = [
        'afina_operations' => ['afina_operations_list', ['connection_id', 'scope', 'created_at', 'id']],
        'afina_jobs' => ['afina_jobs_last', ['job_type', 'deduplication_key', 'created_at', 'updated_at']],
        'afina_deliveries' => ['afina_deliveries_consumer_status', ['consumer_id', 'status']],
    ];
    $present = static fn () => array_keys(array_filter($indexes, static fn (array $index, string $table) => Schema::hasIndex($table, $index[0]), ARRAY_FILTER_USE_BOTH));
    DB::table('afina_jobs')->insert(['id' => 'j1', 'job_type' => 't', 'status' => 'queued']);

    foreach ($indexes as $table => [$name, $columns]) {
        expect(array_column(Schema::getIndexes($table), 'columns', 'name')[$name] ?? null)->toBe($columns);
    }

    $migration->up();
    expect($present())->toBe(array_keys($indexes));
    $migration->down();
    $migration->down();
    expect($present())->toBe([])
        ->and(Schema::hasIndex('afina_operations', 'afina_operations_connection_id_index'))->toBeTrue()
        ->and(Schema::hasIndex('afina_deliveries', 'afina_deliveries_lane'))->toBeTrue()
        ->and(DB::table('afina_jobs')->count())->toBe(1);

    Schema::table('afina_jobs', static fn ($table) => $table->index($indexes['afina_jobs'][1], 'afina_jobs_last'));
    $migration->up();
    expect($present())->toBe(array_keys($indexes));
});

it('adds the event index and the UTC time of the source journal, repeats and removes it', function () {
    $migration = require afinaPath('database/migrations/2026_12_30_000001_add_afina_source_journal_event_index.php');
    $columns = static fn () => array_column(Schema::getIndexes('afina_source_journal'), 'columns', 'name')['afina_source_journal_event'] ?? null;

    $time = static fn () => Schema::hasColumn('afina_source_journal', 'recorded_at');

    $migration->up();
    expect($columns())->toBe(['event_id'])->and($time())->toBeTrue();
    $migration->down();
    $migration->down();
    expect($columns())->toBeNull()->and($time())->toBeFalse();
    $migration->up();
    expect($columns())->toBe(['event_id'])->and($time())->toBeTrue();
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

it('seeds the stream counter once', function () {
    DB::table('afina_sequences')->where('name', 'stream')->update(['value' => 7]);

    afinaMigration()->up();

    // The wake signal counter is seeded by its own migration (K63b).
    expect(DB::table('afina_sequences')->orderBy('name')->get()->map(fn ($row) => (array) $row)->all())
        ->toBe([['name' => 'stream', 'value' => 7], ['name' => 'wake_signals', 'value' => 0]]);
});

it('stores every envelope member and the record metadata as event columns', function () {
    $columns = Schema::getColumnListing('afina_events');
    $envelope = ['event_id', 'event_type', 'schema_version', 'source', 'source_entity_type', 'source_entity_id',
        'connection_id', 'occurred_at', 'recorded_at', 'correlation_id', 'causation_id', 'payload'];
    $record = ['stream_seq', 'aggregate_key', 'aggregate_seq', 'payload_hash', 'residency', 'redactions'];

    expect($columns)->toContain(...$envelope, ...$record, ...['canonical_bytes', 'canonical_hash', 'published_at'])
        ->and(array_intersect(['environment', 'provider', 'account_key', 'aggregate_type', 'actor_id'], $columns))->toBe([]);
});

it('enforces one event per stream position and per aggregate position', function () {
    $row = fn (string $id, int $stream, int $aggregate) => [
        'event_id' => $id, 'event_type' => 'OrderCreated', 'schema_version' => 1, 'source' => 'shop',
        'source_entity_type' => 'order', 'source_entity_id' => '1', 'occurred_at' => '2026-10-19 10:00:00.000',
        'recorded_at' => '2026-10-19 10:00:00.000', 'correlation_id' => $id, 'payload' => '{}',
        'stream_seq' => $stream, 'aggregate_key' => 'shop/order/1', 'aggregate_seq' => $aggregate,
        'payload_hash' => 'h', 'residency' => 'eu', 'canonical_bytes' => '{}', 'canonical_hash' => 'h',
    ];

    DB::table('afina_events')->insert($row('a', 1, 1));

    expect(fn () => DB::table('afina_events')->insert($row('b', 1, 2)))->toThrow(QueryException::class)
        ->and(fn () => DB::table('afina_events')->insert($row('c', 2, 1)))->toThrow(QueryException::class);
});
