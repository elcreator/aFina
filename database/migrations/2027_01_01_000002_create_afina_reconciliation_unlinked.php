<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Listed entities that had no local link yet (Reconciliation\UnlinkedEntities). A row holds the identity only and is
 * deleted once the link came or after some days.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_reconciliation_unlinked')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        Schema::create('afina_reconciliation_unlinked', function (Blueprint $table) use ($driver) {
            $table->bigIncrements('id');
            $table->char('identity_hash', 64)->unique(); // of the six columns below
            $table->string('provider', 64);
            $table->string('connection_id', 36)->default('');
            $table->string('environment', 16);
            IdentityCollation::apply($table->string('organization', 64)->default(''), $driver);
            $table->string('entity_type', 32);
            IdentityCollation::apply($table->string('stable_id', 191), $driver);
            $table->string('seen_at', 24); // RFC 3339 UTC, last listed
            $table->string('ask_at', 24);

            $table->index(['provider', 'connection_id', 'ask_at'], 'afina_reconciliation_unlinked_ask');
            $table->index('seen_at', 'afina_reconciliation_unlinked_seen');
        });
    }

    public function down(): void
    {
        // Intentionally empty, like the other tables of the reconciliation.
    }
};
