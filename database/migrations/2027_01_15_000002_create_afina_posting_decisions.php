<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ACC-13r: what agents decided about postings (Periods\AgentDecisions), until a person confirms or undoes it. Until this
 * has run, decisions work as before: not listed and not held. Idempotent, no foreign keys and a no-op down(), as for the
 * period tables.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_posting_decisions')) {
            Schema::create('afina_posting_decisions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('posting_id');
                $table->string('action', 32); // post_adjustment, link_external
                $table->string('code', 40); // of the review it closed
                $table->boolean('rejection_open')->default(false); // whether a refusal waited for the decision
                $table->text('route_date')->nullable(); // JSON: the day it chose or told
                $table->string('reference', 191)->nullable();
                $table->string('actor', 191);
                $table->string('reason', 500)->nullable();
                $table->string('evidence', 500)->nullable();
                $table->dateTime('decided_at', 3);
                $table->string('outcome', 16)->nullable(); // confirmed, undone
                $table->dateTime('closed_at', 3)->nullable();
                $table->string('closed_by', 191)->nullable();
                $table->string('closed_reason', 500)->nullable();

                $table->index(['closed_at', 'decided_at'], 'afina_posting_decisions_open');
                $table->index(['posting_id', 'id'], 'afina_posting_decisions_posting');
            });
        }

        // Last: the code takes this column as the sign that everything is there.
        foreach (['held_until', 'undecided', 'decision_id'] as $column) {
            if (Schema::hasTable('afina_postings') && !Schema::hasColumn('afina_postings', $column)) {
                Schema::table('afina_postings', function (Blueprint $table) use ($column) {
                    match ($column) {
                        'held_until' => $table->string($column, 24)->nullable(), // RFC 3339 UTC: not sent before
                        'undecided' => $table->boolean($column)->default(false), // a decision was undone, none followed yet
                        'decision_id' => $table->unsignedBigInteger($column)->nullable(), // the agent's decision in effect
                    };
                });
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: accounting evidence is never dropped by a rollback.
    }
};
