<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subject erasure audit (afina:subject:erase). Idempotent; down() keeps data.
 * No personal data here: only hashes of identifiers and counts.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('afina_events', 'erased_at')) {
            Schema::table('afina_events', function (Blueprint $table) {
                $table->timestamp('erased_at', 3)->nullable();
            });
        }

        if (!Schema::hasTable('afina_erasures')) {
            Schema::create('afina_erasures', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->string('actor_id', 64);
                $table->string('reason', 255);
                $table->json('summary'); // location => rows erased
                $table->timestamp('created_at', 3)->nullable();
            });
        }

        // One row per erased identifier, so a later import or attach can be refused.
        if (!Schema::hasTable('afina_erasure_marks')) {
            Schema::create('afina_erasure_marks', function (Blueprint $table) {
                $table->char('identifier_hash', 64)->primary(); // sha256 of the identifier
                $table->char('erasure_id', 36);
                $table->timestamp('created_at', 3)->nullable();
            });
        }
    }

    public function down(): void
    {
    }
};
