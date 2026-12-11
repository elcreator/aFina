<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every row an erasure left for review (location, primary key and reason, never content), so the rows past the first
 * page stay listable after the subject's refs are gone, and the decision on each: erase or keep, by whom, when and why.
 * Erasures made before this table keep their rows only in afina_erasures.needs_review (the first page per location):
 * those entries are copied in; the unique key skips entries already here. Idempotent and a no-op down(), as the kernel
 * tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_erasure_review')) {
            $this->create();
        }

        $this->backfill();
    }

    private function create(): void
    {
        Schema::create('afina_erasure_review', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('erasure_id', 36);
            $table->string('location', 32);
            $table->string('row_id', 64);
            $table->string('reason', 32);
            $table->string('decision', 8)->nullable(); // erase or keep; null while outstanding
            $table->string('decision_reason', 255)->nullable();
            $table->string('decided_by', 64)->nullable();
            $table->timestamp('decided_at', 3)->nullable();
            $table->unique(['erasure_id', 'location', 'row_id']);
        });
    }

    private function backfill(): void
    {
        if (!Schema::hasTable('afina_erasures') || !Schema::hasColumn('afina_erasures', 'needs_review')) {
            return;
        }

        DB::table('afina_erasures')->select(['id', 'needs_review'])->whereNotNull('needs_review')
            ->chunkById(100, function ($erasures) {
                foreach ($erasures as $erasure) {
                    $entries = [];
                    $review = json_decode((string) $erasure->needs_review, true);

                    foreach (is_array($review) ? $review : [] as $location => $page) {
                        foreach (is_array($page['rows'] ?? null) ? $page['rows'] : [] as $row) {
                            // Never truncate an id: a shortened one could name another row.
                            if (is_array($row) && is_scalar($row['id'] ?? null) && is_scalar($row['reason'] ?? null) && mb_strlen((string) $row['id']) <= 64) {
                                $entries[] = ['erasure_id' => $erasure->id, 'location' => mb_substr((string) $location, 0, 32),
                                    'row_id' => (string) $row['id'], 'reason' => mb_substr((string) $row['reason'], 0, 32)];
                            }
                        }
                    }

                    foreach (array_chunk($entries, 200) as $chunk) {
                        DB::table('afina_erasure_review')->insertOrIgnore($chunk);
                    }
                }
            }, 'id');
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
