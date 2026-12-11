<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rows an erasure left for an operator to review (location => primary keys and reasons, never content). Null on
 * older rows. Idempotent and a no-op down(), as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_erasures', 'needs_review')) {
            return;
        }

        Schema::table('afina_erasures', function (Blueprint $table) {
            $table->json('needs_review')->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
