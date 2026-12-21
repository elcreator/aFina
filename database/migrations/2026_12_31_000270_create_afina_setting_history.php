<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versions of accounting settings (Settings\SettingChanges): the decisions, the version each made of a setting, the
 * version a transaction used, and the values of settings without a table of their own. Values are stored without
 * secrets. Times are UTC. Nothing is filled here: the first version of an existing setting is recorded when aFina
 * first looks at it. Idempotent, no foreign keys and a no-op down(), for the same reasons as the kernel tables
 * migration.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if (!Schema::hasTable('afina_setting_changes')) {
            Schema::create('afina_setting_changes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('status', 16); // applied|scheduled|needs_review|cancelled
                $table->string('origin', 16); // decision|direct|file|remote|outside|baseline
                $table->string('actor_id', 64)->nullable(); // null: not known
                $table->string('reason', 500)->nullable(); // redacted; null: none given
                $table->string('token', 140)->nullable(); // of the preview it was applied from
                $table->string('effective_on', 10)->nullable(); // the business date as given
                $table->string('time_zone', 64)->nullable();
                $table->dateTime('effective_at', 3)->nullable(); // the first moment of that date
                $table->dateTime('decided_at', 3);
                $table->dateTime('applied_at', 3)->nullable();
                $table->longText('proposal')->nullable(); // of a change for later
                $table->longText('impact')->nullable(); // as previewed
                $table->dateTime('failing_since', 3)->nullable(); // first failed attempt to apply it on its date
                $table->string('code', 64)->nullable(); // why it needs review, or is not applied yet
                $table->string('message', 500)->nullable();
                $table->unsignedBigInteger('reverts_id')->nullable();
                $table->string('closed_by', 64)->nullable();
                $table->string('closed_reason', 500)->nullable();
                $table->dateTime('closed_at', 3)->nullable();

                $table->index(['status', 'effective_at'], 'afina_setting_changes_due');
                $table->index('token', 'afina_setting_changes_token');
            });
        }

        if (!Schema::hasTable('afina_setting_revisions')) {
            Schema::create('afina_setting_revisions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('target', 64); // sha256 of kind, environment, connection_id and target_id
                $table->string('kind', 64);
                $table->text('target_id'); // as the kind gave it; a mapping's names its whole scope
                $table->string('environment', 32)->default('');
                $table->string('connection_id', 36)->default('');
                $table->string('label', 191)->default('');
                $table->unsignedBigInteger('revision'); // 1, 2, ... per setting
                $table->unsignedBigInteger('change_id');
                $table->longText('value')->nullable(); // null: the setting does not exist in this version
                $table->longText('hidden')->nullable(); // paths whose value is masked
                $table->longText('marks')->nullable(); // by hidden path: HMAC under AFINA_SECRET, to see a change
                $table->longText('diff')->nullable(); // null for a first version that existed before the history
                $table->string('managed_by', 16);
                $table->unsignedBigInteger('version')->default(0); // the setting's own revision number
                $table->dateTime('in_force_at', 3);
                $table->boolean('time_known')->default(true); // false: in_force_at is when aFina found it

                $table->unique(['target', 'revision'], 'afina_setting_revisions_target');
                $table->index('change_id', 'afina_setting_revisions_change');
                $table->index('connection_id', 'afina_setting_revisions_connection');
            });
        }

        if (!Schema::hasTable('afina_setting_uses')) {
            Schema::create('afina_setting_uses', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->string('source', 64);
                $table->string('entity_type', 64);
                IdentityCollation::apply($table->string('entity_id', 191), $driver);
                $table->string('environment', 32)->default('');
                $table->string('purpose', 64)->default('');
                $table->string('target', 64);
                $table->unsignedBigInteger('revision');
                $table->string('basis', 16); // in_force|assumed
                $table->dateTime('business_at', 3)->nullable();
                $table->dateTime('created_at', 3);

                $table->unique(['source', 'entity_type', 'entity_id', 'environment', 'purpose', 'target'], 'afina_setting_uses_once');
                $table->index(['target', 'revision'], 'afina_setting_uses_revision');
            });
        }

        if (!Schema::hasTable('afina_settings')) {
            Schema::create('afina_settings', function (Blueprint $table) use ($driver) {
                $table->bigIncrements('id');
                $table->string('kind', 64);
                IdentityCollation::apply($table->string('setting_id', 191), $driver); // sha256:<hash> for a longer id
                $table->string('environment', 32)->default('');
                IdentityCollation::apply($table->string('connection_id', 36)->default(''), $driver);
                $table->longText('value')->nullable();
                $table->unsignedBigInteger('version')->default(0);
                $table->timestamps(3);

                $table->unique(['kind', 'setting_id', 'environment', 'connection_id'], 'afina_settings_unique');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
