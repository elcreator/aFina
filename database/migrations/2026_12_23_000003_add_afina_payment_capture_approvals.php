<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `capture_approvals` counts the APPROVED facts that queued a payment's capture, so a capture try that answers not
 * approved can tell an approval arrived while it was in flight and keep it due at once. Idempotent, no-op down(), as
 * the approval capture migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payments') || Schema::hasColumn('afina_payments', 'capture_approvals')) {
            return;
        }

        Schema::table('afina_payments', function (Blueprint $table) {
            $table->unsignedInteger('capture_approvals')->default(0);
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
