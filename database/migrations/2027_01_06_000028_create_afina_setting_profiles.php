<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reviewed settings saved under a name (Profiles\SettingProfiles): a profile of one connection, its versions with the
 * values a professional approved, the setting versions an approval is bound to, what changed since, and what happened.
 * Versions keep their values once approved; a later state is a column or an event, never an edit of the values.
 *
 * Re-runnable, no foreign keys, and a no-op down(): an approval is evidence, like the advice notes.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_setting_profiles')) {
            Schema::create('afina_setting_profiles', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('public_id', 24)->unique();
                $table->string('name', 191);
                $table->string('connection_id', 36);
                $table->string('provider', 64);
                $table->string('environment', 32); // of the connection when the profile was made
                $table->string('account_key', 191)->default(''); // '' while the connection's account was provisional
                $table->string('created_by', 64);
                $table->dateTime('created_at', 3);

                $table->index(['connection_id', 'id'], 'afina_setting_profiles_connection');
            });
        }

        if (!Schema::hasTable('afina_setting_profile_versions')) {
            Schema::create('afina_setting_profile_versions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('profile_id');
                $table->unsignedInteger('version');
                $table->string('state', 16); // draft, approved, superseded or withdrawn; expiry is read from effective_until
                $table->longText('items'); // JSON: settings, reviewed places and their values, secrets masked
                $table->longText('guidance'); // JSON list of id@version
                $table->longText('connectors'); // JSON list of {connector, versions}
                $table->longText('exclusions'); // JSON list of what the approval does not cover
                $table->char('effective_from', 10)->nullable();
                $table->char('effective_until', 10)->nullable();
                $table->string('time_zone', 64)->nullable(); // of both dates
                $table->unsignedInteger('reviewer_user_id')->nullable(); // the manager account that may approve it
                $table->char('content_hash', 64); // of what a reviewer sees; approval names it
                $table->unsignedBigInteger('cloned_from')->nullable(); // version id of another profile
                $table->string('approver_source', 16)->nullable(); // accountant (approved in aFina) or owner (recorded)
                $table->unsignedInteger('approver_user_id')->nullable();
                $table->string('approver_name', 191)->nullable(); // personal data: manager pages only
                $table->char('approved_on', 10)->nullable();
                $table->string('evidence', 500)->nullable();
                $table->string('approved_by', 64)->nullable();
                $table->dateTime('approved_at', 3)->nullable();
                $table->unsignedBigInteger('superseded_by')->nullable();
                $table->string('closed_by', 64)->nullable();
                $table->string('closed_reason', 500)->nullable();
                $table->dateTime('closed_at', 3)->nullable();
                $table->string('created_by', 64);
                $table->dateTime('created_at', 3);
                $table->dateTime('updated_at', 3);

                $table->unique(['profile_id', 'version'], 'afina_setting_profile_versions_number');
                $table->index(['state', 'id'], 'afina_setting_profile_versions_state');
            });
        }

        if (!Schema::hasTable('afina_setting_profile_bindings')) {
            Schema::create('afina_setting_profile_bindings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('version_id');
                $table->string('target', 64); // afina_setting_revisions.target
                $table->unsignedBigInteger('revision');
                $table->string('origin', 16); // approval or activation
                $table->unsignedBigInteger('change_id')->nullable(); // of an activation
                $table->dateTime('created_at', 3);

                $table->index(['version_id', 'target', 'id'], 'afina_setting_profile_bindings_version');
                $table->index(['target', 'revision'], 'afina_setting_profile_bindings_target');
            });
        }

        if (!Schema::hasTable('afina_setting_profile_flags')) {
            Schema::create('afina_setting_profile_flags', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('version_id');
                $table->string('reason', 32);
                $table->string('subject', 191); // setting target, guidance ref, connector id or `connection`
                $table->text('detail')->nullable(); // JSON, no setting value
                $table->dateTime('found_at', 3);

                $table->unique(['version_id', 'reason', 'subject'], 'afina_setting_profile_flags_once');
            });
        }

        if (!Schema::hasTable('afina_setting_profile_events')) {
            Schema::create('afina_setting_profile_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('version_id');
                $table->string('event', 24);
                $table->string('actor', 64);
                $table->string('reason', 500)->nullable();
                $table->text('data')->nullable(); // JSON, no personal data and no setting value
                $table->dateTime('created_at', 3);

                $table->index(['version_id', 'id'], 'afina_setting_profile_events_version');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: evidence is never dropped by a rollback.
    }
};
