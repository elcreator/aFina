<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why and when a connection last changed status, written by ConnectionRepository::transitionStatus()
 * and cleared by upsert() when it changes the status. Idempotent and a no-op down(), as the
 * kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_connections', 'status_reason')) {
            return;
        }

        Schema::table('afina_connections', function (Blueprint $table) {
            $table->string('status_reason', 255)->nullable();
            $table->dateTime('status_changed_at', 3)->nullable(); // UTC
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
