<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../finance.php';

beforeEach(function () {
    $this->app = afinaFinanceBoot();
});

it('gives every advice state room in its column, which SQLite does not check but MySQL and PostgreSQL do', function () {
    // SQLite DDL drops lengths, so read the blueprint the migration builds instead.
    $recorder = new class {
        public array $columns = [];

        public function hasTable(string $table): bool
        {
            return false;
        }

        public function create(string $table, Closure $callback): void
        {
            $blueprint = new Blueprint(DB::connection(), $table);
            $callback($blueprint);
            foreach ($blueprint->getColumns() as $column) {
                $this->columns[$column->name] = $column->length;
            }
        }
    };
    Schema::swap($recorder);
    (require afinaPath('database/migrations/2027_01_04_000033_create_afina_advice_notes.php'))->up();

    foreach (['awaiting_response', 'owner_reported', 'confirmed', 'withdrawn'] as $state) {
        expect(strlen($state))->toBeLessThanOrEqual($recorder->columns['state']);
    }
});
