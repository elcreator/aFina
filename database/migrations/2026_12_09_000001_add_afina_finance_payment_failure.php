<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why and when a payment failed: the reason code of a refused create() or of a failure fact the
 * provider proved, and that fact's id, which also keeps a late pending notice from reviving it.
 * Idempotent, no foreign keys and a no-op down(), for the same reasons as the Finance tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_payments', 'failure_code')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        Schema::table('afina_payments', function (Blueprint $table) use ($driver) {
            $table->string('failure_code', 64)->nullable();
            IdentityCollation::apply($table->string('failure_fact_id', 191)->nullable(), $driver);
            $table->dateTime('failed_at', 3)->nullable(); // UTC
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
