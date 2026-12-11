<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hash of the body a webhook receipt stores, which differs from `body_hash` (the raw bytes, used for dedup) when the
 * verifier hands back a sanitised copy. Null on older rows: the queued job then checks against `body_hash`.
 * Idempotent and a no-op down(), as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_webhook_receipts', 'stored_body_hash')) {
            return;
        }

        Schema::table('afina_webhook_receipts', function (Blueprint $table) {
            $table->string('stored_body_hash', 80)->nullable();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
