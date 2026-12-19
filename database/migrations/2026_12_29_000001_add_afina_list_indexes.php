<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the lists, counters and last-task lookups of packages, which read and sorted every row of a
 * connection or a consumer, or the whole task table. Every index is checked on its own, so a run that stopped halfway continues.
 * They hold no data, so down() removes them.
 */
return new class extends Migration {
    /** @var array<string, array<string, list<string>>> table => index => columns */
    private const INDEXES = [
        // Newest operations of a connection in one scope, page by page.
        'afina_operations' => ['afina_operations_list' => ['connection_id', 'scope', 'created_at', 'id']],
        // The last task of a type for one deduplication key. Unfinished and failed ones are found by afina_jobs_claim.
        'afina_jobs' => ['afina_jobs_last' => ['job_type', 'deduplication_key', 'created_at', 'updated_at']],
        // Counts by status in all lanes; afina_deliveries_lane has the lane in between.
        'afina_deliveries' => ['afina_deliveries_consumer_status' => ['consumer_id', 'status']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            foreach ($indexes as $index => $columns) {
                if (Schema::hasTable($name) && !Schema::hasIndex($name, $index)) {
                    Schema::table($name, static fn (Blueprint $table) => $table->index($columns, $index));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            foreach (array_keys($indexes) as $index) {
                if (Schema::hasTable($name) && Schema::hasIndex($name, $index)) {
                    Schema::table($name, static fn (Blueprint $table) => $table->dropIndex($index));
                }
            }
        }
    }
};
