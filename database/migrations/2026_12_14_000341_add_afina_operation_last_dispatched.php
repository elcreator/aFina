<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the OperationRunner last handed an operation to its effect, so a recovery can tell how long
 * a request sent then may still be in flight. Idempotent, no foreign keys and a no-op down(), as the
 * kernel tables migration.
 *
 * An unfinished operation may have been sent just before the upgrade, long after it was recorded, so it
 * gets the migration time as a conservative last dispatch: a recovery then waits a full window from the
 * upgrade instead of concluding from created_at that the request can no longer arrive.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_operations') || Schema::hasColumn('afina_operations', 'last_dispatched_at')) {
            return;
        }

        Schema::table('afina_operations', function (Blueprint $table) {
            $table->timestamp('last_dispatched_at', 3)->nullable();
        });

        DB::table('afina_operations')->whereIn('state', ['pending', 'running', 'unknown'])
            ->update(['last_dispatched_at' => Carbon::now()]);
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
