<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ACC-37a: a person's standing answer that the periods of a ledger count as open while its system tells nothing
 * (Periods\StandingAnswers). One row per act, given or withdrawn, never changed. Until this has run, every such posting
 * asks as before. Idempotent, no foreign keys and a no-op down(), as for the period tables.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_period_answers')) {
            Schema::create('afina_period_answers', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ledger_id');
                $table->string('event', 16); // given, withdrawn
                $table->unsignedBigInteger('answer_id')->nullable(); // withdrawn: the row that gave it
                $table->string('actor', 191);
                $table->string('reason', 500);
                $table->dateTime('recorded_at', 3);
                $table->bigInteger('recorded_ts')->nullable();
                $table->string('day_zone', 64)->nullable();
                $table->string('day_zone_from', 8)->nullable();

                $table->index(['ledger_id', 'id'], 'afina_period_answers_ledger');
            });
        }

        // Last: the code takes this column as the sign that everything is there.
        if (Schema::hasTable('afina_period_ledgers') && !Schema::hasColumn('afina_period_ledgers', 'answer_id')) {
            Schema::table('afina_period_ledgers', function (Blueprint $table) {
                $table->unsignedBigInteger('answer_id')->nullable(); // the answer that stands
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: accounting evidence is never dropped by a rollback.
    }
};
