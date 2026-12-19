<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rules for who issues invoices, as set in the manager (Documents\Issuers\IssuerRuleStore), with every change of
 * them, append-only; and what a decision about one order replaced. Idempotent, no foreign keys and a no-op down(),
 * for the same reasons as the kernel tables migration.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_document_issuer_rules')) {
            Schema::create('afina_document_issuer_rules', function (Blueprint $table) {
                $table->string('environment', 32)->primary();
                $table->json('rules')->nullable(); // null: the rules of the config file are used; [] is a list of its own
                $table->unsignedInteger('revision')->default(0); // never starts again, also not after a return to the config
                $table->string('updated_by', 64)->nullable();
                $table->timestamps(3);
            });
        }

        if (!Schema::hasTable('afina_document_issuer_rule_changes')) {
            Schema::create('afina_document_issuer_rule_changes', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->string('environment', 32);
                $table->unsignedInteger('revision');
                $table->string('action', 16); // add|change|move|delete|copy|reset
                $table->json('rules_before')->nullable(); // null: the config file was used
                $table->json('rules_after')->nullable();
                $table->string('actor_id', 64);
                $table->string('reason', 500)->nullable(); // redacted
                $table->timestamp('created_at', 3)->nullable();

                $table->unique(['environment', 'revision'], 'afina_document_issuer_rule_changes_rev');
            });
        }

        foreach (['from_rule' => 64, 'from_reason' => 500] as $column => $length) {
            if (!Schema::hasColumn('afina_document_issuer_actions', $column)) {
                Schema::table('afina_document_issuer_actions', static fn (Blueprint $table) => $table->string($column, $length)->nullable());
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: see the class comment.
    }
};
