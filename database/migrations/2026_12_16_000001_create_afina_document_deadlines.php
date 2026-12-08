<?php

use Carbon\Carbon;
use Elcreator\aFina\Documents\DeadlineStore;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\WatchedDeadline;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The watch state of document deadlines (Documents\DeadlineWatcher): one row per document and kind, with
 * the end of the last day in UTC, the state and the events published for it. Re-runnable, no foreign keys
 * and a no-op down(), as the documents tables.
 *
 * Deadlines recorded before this table existed are copied from `afina_documents.deadlines`. One whose
 * last day already ended starts as overdue (as of the migration) without an event: nobody reported it met, and announcing
 * every old deadline at once on the first run would flood the subscribers.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_document_deadlines')) {
            Schema::create('afina_document_deadlines', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('document_id');
                $table->string('kind', 32);
                $table->date('due'); // the last day, a calendar date in time_zone
                $table->string('time_zone', 64);
                $table->string('basis', 191)->nullable();
                $table->text('fulfilled_by')->nullable(); // JSON: dimension => statuses that meet it
                $table->dateTime('due_at', 3); // UTC: midnight at the end of the last day
                $table->string('state', 16);
                $table->dateTime('warned_at', 3)->nullable();
                $table->dateTime('overdue_at', 3)->nullable();
                $table->dateTime('fulfilled_at', 3)->nullable();
                $table->string('fulfilled_status', 40)->nullable();
                $table->string('evidence', 191)->nullable();
                $table->dateTime('waived_at', 3)->nullable();
                $table->string('waive_reason', 500)->nullable();
                $table->string('waived_by', 64)->nullable();
                $table->char('approaching_event_id', 36)->nullable();
                $table->char('missed_event_id', 36)->nullable();
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                $table->unique(['document_id', 'kind'], 'afina_document_deadlines_kind');
                $table->index(['state', 'due_at'], 'afina_document_deadlines_due');
            });
        }

        if (!Schema::hasTable('afina_documents')) {
            return;
        }

        $now = Carbon::now();

        DB::table('afina_documents')->whereNotNull('deadlines')->select(['id', 'deadlines'])->chunkById(200, function ($documents) use ($now) {
            foreach ($documents as $document) {
                foreach ((array) json_decode((string) $document->deadlines, true) as $data) {
                    try {
                        $deadline = DocumentDeadline::fromArray($data);
                    } catch (\Throwable) {
                        continue;
                    }

                    $past = $deadline->dueAt()->lessThanOrEqualTo($now);
                    DB::table('afina_document_deadlines')->insertOrIgnore([
                        'document_id' => $document->id,
                        'kind' => $deadline->kind,
                        'due' => $deadline->due,
                        'time_zone' => $deadline->timeZone,
                        'basis' => $deadline->basis,
                        'fulfilled_by' => $deadline->fulfilledBy === [] ? null : json_encode($deadline->fulfilledBy),
                        'due_at' => DeadlineStore::column($deadline->dueAt()),
                        'state' => $past ? WatchedDeadline::OVERDUE : WatchedDeadline::OPEN,
                        'overdue_at' => $past ? DeadlineStore::column($now) : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Intentionally empty: the watch state belongs to legal documents, which are never dropped by a rollback.
    }
};
