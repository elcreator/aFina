<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every row an erasure left for review (location, primary key and reason, never content), so the rows past the first
 * page stay listable after the subject's refs are gone, and the decision on each: erase or keep, by whom, when and why.
 * Idempotent and a no-op down(), as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_erasure_review')) {
            return;
        }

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

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
