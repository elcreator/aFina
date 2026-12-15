<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The module callback URL on the manager host a connect started from (Connections\OAuth\OAuthStates), so the public
 * bounce on another host sends the browser back where the manager's session is. Idempotent; down() drops the column,
 * as the rows live ten minutes.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_oauth_states') || Schema::hasColumn('afina_oauth_states', 'return_url')) {
            return;
        }

        Schema::table('afina_oauth_states', function (Blueprint $table) {
            $table->string('return_url', 2048)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('afina_oauth_states') && Schema::hasColumn('afina_oauth_states', 'return_url')) {
            Schema::table('afina_oauth_states', function (Blueprint $table) {
                $table->dropColumn('return_url');
            });
        }
    }
};
