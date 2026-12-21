<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Questions put to an accountant about open decisions (Advice\Questionnaires): the request with the snapshot the owner
 * previewed and shared, the answers, and what happened to each of them. Answers and events are never changed: a
 * revocation, an owner edit or a review is a new row. A request row holds its state and the current snapshot.
 *
 * Re-runnable, no foreign keys, and a no-op down(): it is evidence, like the advice notes.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_questionnaires')) {
            Schema::create('afina_questionnaires', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('public_id', 24)->unique();
                $table->string('connection_id', 36);
                $table->string('environment', 32); // of the connection when it was drafted; another one closes the request
                $table->string('account_key', 191)->default('');
                $table->unsignedInteger('recipient_user_id'); // the manager account that may answer, and nobody else
                $table->string('recipient_name', 191); // personal data: manager pages only
                $table->string('state', 16); // draft, shared or revoked; expiry is read from expires_at
                $table->unsignedInteger('revision')->default(1);
                $table->longText('items'); // JSON snapshot: what the recipient sees, nothing more
                $table->char('items_hash', 64);
                $table->char('effective_on', 10)->nullable(); // when the owner means the decision to apply
                $table->string('time_zone', 64)->nullable(); // of effective_on
                $table->dateTime('expires_at', 3)->nullable();
                $table->string('created_by', 64);
                $table->dateTime('created_at', 3);
                $table->dateTime('shared_at', 3)->nullable();
                $table->dateTime('updated_at', 3);

                $table->index(['connection_id', 'id'], 'afina_questionnaires_connection');
            });
        }

        if (!Schema::hasTable('afina_questionnaire_answers')) {
            Schema::create('afina_questionnaire_answers', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('questionnaire_id');
                $table->unsignedInteger('revision');
                $table->string('subject', 320);
                $table->char('item_hash', 64); // of the question as it was answered; another one makes the answer outdated
                $table->string('source', 16); // accountant (the recipient answered) or owner (offline advice entered by the owner)
                $table->unsignedInteger('respondent_user_id')->nullable();
                $table->string('respondent', 191); // personal data: manager pages only
                $table->char('answered_on', 10);
                $table->string('explanation', 2000);
                $table->text('proposed')->nullable(); // JSON {"value": ...}; null when no value is proposed
                $table->string('evidence', 500)->nullable();
                $table->string('actor', 64);
                $table->char('submission_key', 64)->unique(); // the same submission twice is stored once
                $table->dateTime('created_at', 3);

                $table->index(['questionnaire_id', 'subject', 'id'], 'afina_questionnaire_answers_subject');
            });
        }

        if (!Schema::hasTable('afina_questionnaire_events')) {
            Schema::create('afina_questionnaire_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('questionnaire_id');
                $table->unsignedBigInteger('answer_id')->nullable();
                $table->string('event', 24);
                $table->unsignedInteger('revision');
                $table->string('actor', 64);
                $table->string('reason', 500)->nullable();
                $table->text('data')->nullable(); // JSON, no personal data and no setting value
                $table->dateTime('created_at', 3);

                $table->index(['questionnaire_id', 'id'], 'afina_questionnaire_events_request');
                $table->index(['answer_id', 'id'], 'afina_questionnaire_events_answer');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: evidence is never dropped by a rollback.
    }
};
