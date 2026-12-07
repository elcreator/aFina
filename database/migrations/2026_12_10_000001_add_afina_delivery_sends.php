<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How often a delivery was handed out for sending (`sends`; a wait gives its attempt back but
 * not its send) and what its last send was answered (`answer`, DeliveryAnswer). Idempotent, no
 * foreign keys and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('afina_deliveries', 'sends')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->unsignedInteger('sends')->default(0);
            });
        }

        if (!Schema::hasColumn('afina_deliveries', 'answer')) {
            Schema::table('afina_deliveries', function (Blueprint $table) {
                $table->string('answer', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
