<?php

use Carbon\Carbon;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers afina_documents_view on sites that ran the permissions migration before it existed and gives
 * it to the Administrator role (id 1). Touches no other key, so a permission an owner disabled stays
 * disabled. Re-runnable; does nothing where the core permission tables or the aFina group are absent.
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

        if (!DB::table('permissions')->where('key', Permissions::DOCUMENTS)->exists()) {
            try {
                DB::table('permissions')->insert(Permissions::ALL[Permissions::DOCUMENTS] + [
                    'key' => Permissions::DOCUMENTS, 'group_id' => $group->id, 'disabled' => 0, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
                ]);
            } catch (QueryException) {
                // A concurrent run inserted it first.
            }
        }

        if (Schema::hasTable('role_permissions')
            && !DB::table('role_permissions')->where('role_id', 1)->where('permission', Permissions::DOCUMENTS)->exists()) {
            try {
                DB::table('role_permissions')->insert(['role_id' => 1, 'permission' => Permissions::DOCUMENTS, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            } catch (QueryException) {
                // A concurrent run inserted it first.
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission', Permissions::DOCUMENTS)->delete();
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('key', Permissions::DOCUMENTS)->delete();
        }
    }
};
