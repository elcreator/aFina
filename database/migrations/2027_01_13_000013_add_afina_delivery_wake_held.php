<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ACC-13h: a wake by the holder of a running delivery (Parking::wakeHeld()), which earns one more run past the park
 * deadline. Idempotent; down() keeps the column, which older code ignores.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_deliveries') && !Schema::hasColumn('afina_deliveries', 'wake_held_at')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->timestamp('wake_held_at', 3)->nullable();
            });
        }
    }

    public function down(): void
    {
    }
};
