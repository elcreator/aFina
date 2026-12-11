<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The token of the claim that holds a `processing` webhook receipt, so only that claim can settle it after a takeover.
 * Idempotent and a no-op down(), as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_webhook_receipts', 'claim_token')) {
            return;
        }

        Schema::table('afina_webhook_receipts', function (Blueprint $table) {
            $table->string('claim_token', 40)->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
