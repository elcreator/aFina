<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last answers of the setup checks (Setup\SetupHealth), one per check and scope; made again at every run, so the
 * table may be emptied at any time. Idempotent, no foreign keys and a no-op down(), for the same reasons as the
 * kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_setup_results')) {
            Schema::create('afina_setup_results', function (Blueprint $table) {
                $table->char('id', 64)->primary(); // of check and scope
                $table->string('check_key', 32);
                $table->string('environment', 32)->default('');
                $table->string('connection_id', 36)->default('');
                $table->json('scope');
                $table->string('status', 16); // passed|attention|blocked|unknown|inapplicable
                $table->json('result'); // findings without customer data or secrets
                $table->string('state', 64)->default(''); // fingerprint of the settings the check saw
                $table->string('ran_by', 64)->default('');
                $table->timestamp('ran_at', 3)->nullable();
                $table->timestamp('since', 3)->nullable(); // the status is the same since
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
