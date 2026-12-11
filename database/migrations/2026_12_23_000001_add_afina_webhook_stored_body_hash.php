<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hash of the body a webhook receipt stores, which differs from `body_hash` (the raw bytes, used for dedup) when the
 * verifier hands back a sanitised copy. Null on older rows: the queued job then checks against `body_hash`.
 * `body_stored_at`: when the current body was stored (a redelivery restores it), the start of its retention.
 * Idempotent and a no-op down(), as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['stored_body_hash' => fn (Blueprint $t) => $t->string('stored_body_hash', 80)->nullable(),
            'body_stored_at' => fn (Blueprint $t) => $t->timestamp('body_stored_at', 3)->nullable()] as $column => $add) {
            if (!Schema::hasColumn('afina_webhook_receipts', $column)) {
                Schema::table('afina_webhook_receipts', $add);
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
