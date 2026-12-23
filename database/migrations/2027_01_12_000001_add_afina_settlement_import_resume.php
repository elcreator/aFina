<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settlement readings that can be resumed (SettlementImporter::import(resume: true)) and tell why they are partial.
 * Existing readings keep null in every new column, which is what a source that passes none of it writes.
 *
 * Every column is checked on its own, so a run that stopped halfway continues.
 */
return new class extends Migration {
    private const TABLE = 'afina_settlement_imports';
    private const SIGHTINGS = 'afina_settlement_sightings';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasTable(self::SIGHTINGS)) {
            return;
        }

        if (!Schema::hasColumn(self::SIGHTINGS, 'page')) {
            // the page of the reading that listed it first; a resumed reading takes over those of complete pages only
            Schema::table(self::SIGHTINGS, static fn (Blueprint $t) => $t->unsignedInteger('page')->nullable());
        }

        foreach ([
            // JSON: the cursor to read on from, null once nothing is left
            'resume_cursor' => static fn (Blueprint $t) => $t->text('resume_cursor')->nullable(),
            // the stopped reading this one carries on
            'resumed_from' => static fn (Blueprint $t) => $t->unsignedBigInteger('resumed_from')->nullable(),
            // SettlementPage::REASONS
            'reason' => static fn (Blueprint $t) => $t->string('reason', 32)->nullable(),
            // at most SettlementPage::NOTE_LIMIT bytes
            'reason_note' => static fn (Blueprint $t) => $t->string('reason_note', 255)->nullable(),
            // JSON: what the reading had after its last complete page, which a resumed one takes over; added last, as SettlementLedger checks it
            'resume_state' => static fn (Blueprint $t) => $t->longText('resume_state')->nullable(),
        ] as $column => $add) {
            if (!Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, $add);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (['resume_state', 'reason_note', 'reason', 'resumed_from', 'resume_cursor'] as $column) {
            if (Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }

        if (Schema::hasTable(self::SIGHTINGS) && Schema::hasColumn(self::SIGHTINGS, 'page')) {
            Schema::table(self::SIGHTINGS, static fn (Blueprint $t) => $t->dropColumn('page'));
        }
    }
};
