<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who did what about a decision (Advice\DecisionEvidence): an acknowledgment of the notice, an owner decision, advice the
 * owner reported, an adviser's own answer, a scoped confirmation and an activation, each a row of its own. Rows are
 * never changed: an amendment, a withdrawal or a replacement is a new row that names the one before.
 *
 * Re-runnable, no foreign keys, and a no-op down(): this is evidence, like the advice notes.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_decision_evidence')) {
            return;
        }

        Schema::create('afina_decision_evidence', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('kind', 24); // acknowledgment, owner_decision, offline_advice, adviser_response, confirmation, activation
            $table->string('outcome', 24); // decided, pending, referred, declined, accepted, approved, recorded, withdrawn, applied, planned, bound, ...
            $table->string('role', 16); // owner, adviser, agent or unknown: how the actor signed in, never an argument
            $table->string('actor', 64); // manager:<id> or mcp:<id>; no names
            $table->string('connection_id', 36)->default(''); // '' for an acknowledgment of the whole site
            $table->string('environment', 32)->default('');
            $table->string('account_key', 191)->default(''); // the business the connection was bound to
            $table->string('subject', 320)->default(''); // a decision (setting id) or a profile version (ref)
            $table->char('setting_hash', 64)->nullable(); // SettingKey::$hash of the setting behind the subject
            $table->unsignedInteger('setting_revision')->nullable(); // its version when this was recorded
            $table->char('fingerprint', 64)->nullable(); // of the decided field's value, to see a later change
            $table->text('choice')->nullable(); // JSON {value}: the exact choice shown, secrets masked
            $table->string('referral', 24)->nullable(); // accountant, tax_adviser or tax_lawyer
            $table->string('notice_version', 16)->nullable(); // AdviceNotice::VERSION that was shown
            $table->text('guidance')->nullable(); // JSON list of id@version relied on
            $table->string('reason', 500)->nullable(); // masked; no correspondence
            $table->string('source_type', 24)->nullable(); // questionnaire_answer, profile_version
            $table->string('source_id', 64)->nullable();
            $table->unsignedBigInteger('change_id')->nullable(); // the settings change an activation made
            $table->unsignedBigInteger('basis_id')->nullable(); // the evidence this one relies on
            $table->unsignedBigInteger('prior_id')->nullable(); // the evidence this one amends, withdraws or replaces
            $table->string('relation', 16)->nullable(); // amends, withdraws, replaces
            $table->char('shown_hash', 64)->nullable(); // of the preview the person confirmed
            $table->char('submission_key', 64)->unique();
            $table->dateTime('created_at', 3);

            $table->index(['connection_id', 'id'], 'afina_decision_evidence_connection');
            $table->index(['source_type', 'source_id'], 'afina_decision_evidence_source');
            $table->index(['prior_id'], 'afina_decision_evidence_prior');
            $table->index(['basis_id'], 'afina_decision_evidence_basis');
        });
    }

    public function down(): void
    {
        // Evidence is kept.
    }
};
