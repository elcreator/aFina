<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * K63: a wake that found the delivery running, for its park outcome under that lease. Idempotent; down() keeps
 * the column, which older code ignores.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_deliveries') && !Schema::hasColumn('afina_deliveries', 'wake_pending_at')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->timestamp('wake_pending_at', 3)->nullable();
            });
        }
    }

    public function down(): void
    {
    }
};
