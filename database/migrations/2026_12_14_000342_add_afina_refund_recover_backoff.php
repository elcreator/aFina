<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backoff of afina:finance:recover per refund: lookups in a row that changed nothing, and when the
 * refund is looked at next (null: at the next run). Idempotent, no foreign keys and a no-op down(),
 * as the Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_refunds') || Schema::hasColumn('afina_refunds', 'recover_next_at')) {
            return;
        }

        Schema::table('afina_refunds', function (Blueprint $table) {
            $table->unsignedInteger('recover_attempts')->default(0);
            $table->timestamp('recover_next_at', 3)->nullable();
            $table->index(['recover_next_at', 'id'], 'afina_refunds_recover');
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
