<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a connection's account key became final. Null while it is provisional: a connection of a provider whose
 * account id is known only after its grant (ConnectionSchema::$deferredAccount) until its package binds the real key
 * (ConnectionManager::bindAccountKey()). Existing connections count as bound. Idempotent and a no-op down(), as the
 * kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_connections', 'account_key_bound_at')) {
            return;
        }

        Schema::table('afina_connections', function (Blueprint $table) {
            $table->dateTime('account_key_bound_at', 3)->nullable(); // UTC
        });

        DB::table('afina_connections')->whereNull('account_key_bound_at')
            ->update(['account_key_bound_at' => gmdate('Y-m-d H:i:s.v')]);
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
