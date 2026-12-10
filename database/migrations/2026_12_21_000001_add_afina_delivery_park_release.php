<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * K51c: the condition that ends a park as done (ParkRelease). Idempotent; down() keeps the column,
 * which older code ignores.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_deliveries') && !Schema::hasColumn('afina_deliveries', 'park_release')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->json('park_release')->nullable();
            });
        }
    }

    public function down(): void
    {
    }
};
