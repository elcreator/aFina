<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a webhook receipt's current body was stored (a redelivery restores it): the start of its retention. Null on
 * older rows, which then count from `received_at`. Idempotent and a no-op down(), as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_webhook_receipts', 'body_stored_at')) {
            return;
        }

        Schema::table('afina_webhook_receipts', function (Blueprint $table) {
            $table->timestamp('body_stored_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
