<?php

use Carbon\Carbon;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers afina_advice_answer on sites that ran the permissions migration before it existed. No role gets it: it
 * is for the account of an accountant who answers questions, and is granted explicitly. Touches no other key.
 * Re-runnable; does nothing where the core permission tables or the aFina group are absent.
 */
return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasTable('permissions_groups') || !Schema::hasTable('permissions')) {
            return;
        }

        $group = DB::table('permissions_groups')->where('name', Permissions::GROUP)->first();

        if ($group === null) {
            return; // The permissions migration, which runs first on a fresh install, registers every key.
        }

        if (!DB::table('permissions')->where('key', Permissions::ADVICE_ANSWER)->exists()) {
            try {
                DB::table('permissions')->insert(Permissions::ALL[Permissions::ADVICE_ANSWER] + [
                    'key' => Permissions::ADVICE_ANSWER, 'group_id' => $group->id, 'disabled' => 0, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
                ]);
            } catch (QueryException) {
                // A concurrent run inserted it first.
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission', Permissions::ADVICE_ANSWER)->delete();
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('key', Permissions::ADVICE_ANSWER)->delete();
        }
    }
};
