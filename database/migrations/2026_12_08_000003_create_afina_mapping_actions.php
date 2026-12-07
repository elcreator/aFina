<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only audit of operator actions on mappings (MappingRepository::delete()): who, why and
 * the revision the action produced. Idempotent, no foreign keys and a no-op down(), for the same
 * reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_mapping_actions')) {
            Schema::create('afina_mapping_actions', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->char('mapping_id', 36);
                $table->string('action', 16); // delete
                $table->string('domain', 64);
                $table->string('source_key', 191);
                $table->char('connection_id', 36)->default('');
                $table->string('environment', 32)->default('');
                $table->string('source', 64)->default('');
                $table->unsignedBigInteger('revision'); // after the action
                $table->string('actor_id', 64);
                $table->string('reason', 500); // redacted
                $table->timestamp('created_at', 3)->nullable();

                $table->index('mapping_id');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
