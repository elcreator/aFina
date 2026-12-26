<?php

use Carbon\Carbon;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ACC-13p: whether the e-mail about a held adjustment went out (Periods\AgentHoldNotices), and the permission
 * afina_release for sites that ran the permissions migration before it existed. No role gets it: it is granted
 * explicitly. Re-runnable; until it has run, no e-mail goes out and holds work as before.
 */
return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        // notice_state last: the code takes it as the sign that all three are there.
        foreach (['notice_tries', 'notice_at', 'notice_state'] as $column) {
            if (Schema::hasTable('afina_posting_decisions') && !Schema::hasColumn('afina_posting_decisions', $column)) {
                Schema::table('afina_posting_decisions', function (Blueprint $table) use ($column) {
                    match ($column) {
                        'notice_tries' => $table->unsignedSmallInteger($column)->default(0),
                        'notice_at' => $table->dateTime($column, 3)->nullable(), // the last try
                        'notice_state' => $table->string($column, 16)->nullable(), // sending, sent, failed, unknown; null: not tried
                    };
                });
            }
        }

        if (!Schema::hasTable('permissions_groups') || !Schema::hasTable('permissions')) {
            return;
        }

        $group = DB::table('permissions_groups')->where('name', Permissions::GROUP)->first();

        if ($group === null || DB::table('permissions')->where('key', Permissions::RELEASE)->exists()) {
            return; // The permissions migration, which runs first on a fresh install, registers every key.
        }

        try {
            DB::table('permissions')->insert(Permissions::ALL[Permissions::RELEASE] + [
                'key' => Permissions::RELEASE, 'group_id' => $group->id, 'disabled' => 0, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
        } catch (QueryException) {
            // A concurrent run inserted it first.
        }
    }

    public function down(): void
    {
        // The columns stay, as the decisions they belong to do.
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission', Permissions::RELEASE)->delete();
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('key', Permissions::RELEASE)->delete();
        }
    }
};
