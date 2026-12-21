<?php

use Elcreator\aFina\Database\IdentityCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What was seen of an issued legal document later, where its service keeps it (Documents\ObservationStore). Rows are only
 * added; an erasure blanks the reason and the actor. The document itself never takes a value from here.
 */
return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (!Schema::hasTable('afina_document_observation_marks')) {
            // Content: the time of the latest reading of each field, its name as the subject, and under '' the latest time of
            // content stored before fields had their own. A state or a file: of the latest reading that matched what was issued,
            // where no observation row says so.
            Schema::create('afina_document_observation_marks', function (Blueprint $table) use ($driver) {
                $table->unsignedBigInteger('document_id');
                $table->string('aspect', 16);
                IdentityCollation::apply($table->string('subject', 191), $driver)->default('');
                $table->dateTime('seen_at', 3); // UTC

                $table->primary(['document_id', 'aspect', 'subject'], 'afina_document_observation_marks_key');
            });
        }

        if (Schema::hasTable('afina_document_observations')) {
            if (!Schema::hasColumn('afina_document_observations', 'confirmed_at')) {
                Schema::table('afina_document_observations', fn (Blueprint $table) => $table->dateTime('confirmed_at', 3)->nullable()->after('seen_at'));
            }

            return;
        }

        Schema::create('afina_document_observations', function (Blueprint $table) use ($driver) {
            $table->bigIncrements('id');
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('document_id');
            $table->string('aspect', 16); // content|state|file|follower
            IdentityCollation::apply($table->string('subject', 191), $driver)->default(''); // the file's role, the follower's external id
            $table->string('kind', 16);
            $table->json('data');
            $table->string('source', 64);
            $table->string('actor', 64)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('evidence_kind', 32)->nullable();
            $table->string('evidence', 191)->nullable();
            $table->char('reconciliation_id', 36)->nullable(); // uuid of an afina_reconciliations row
            $table->dateTime('seen_at', 3); // UTC, when the package read it
            $table->dateTime('confirmed_at', 3)->nullable(); // UTC, of a state or a file: the latest repeat of the same reading that added no row
            $table->dateTime('occurred_at', 3)->nullable(); // UTC, as the service says; NULL: not told
            $table->boolean('applied')->default(true); // false: read before a later one that is recorded already
            $table->dateTime('created_at', 3);

            $table->index(['document_id', 'aspect', 'id'], 'afina_document_observations_document');
        });
    }

    public function down(): void
    {
        // Intentionally empty: evidence of legal documents is never dropped by a rollback.
    }
};
