<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What is proposed for a voucher treatment nobody decided yet, and where a decision handed over by a connector came from
 * (Finance\Internal\TreatmentDecisions). Idempotent and a no-op down(), for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_payment_treatments')) {
            return;
        }

        $columns = [
            'proposed_treatment' => static fn (Blueprint $table) => $table->string('proposed_treatment', 32)->nullable(),
            'proposed_by' => static fn (Blueprint $table) => $table->string('proposed_by', 191)->nullable(),
            'proposed_reason' => static fn (Blueprint $table) => $table->string('proposed_reason', 500)->nullable(),
            'proposed_at' => static fn (Blueprint $table) => $table->dateTime('proposed_at', 3)->nullable(),
            'handed_over_from' => static fn (Blueprint $table) => $table->string('handed_over_from', 500)->nullable(), // NULL: decided in aFina
        ];

        foreach ($columns as $name => $add) {
            Schema::hasColumn('afina_payment_treatments', $name) || Schema::table('afina_payment_treatments', $add);
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
