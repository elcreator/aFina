<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * For OrderStatusHistoryInterface: the index finds the recorded change of an event without reading the whole journal;
 * recorded_at is the time of the change in UTC, as created_at is in the site's time zone and ambiguous when the clocks
 * go back. Null for entries from before. Idempotent.
 */
return new class extends Migration {
    private const TABLE = 'afina_source_journal';
    private const INDEX = 'afina_source_journal_event';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && !Schema::hasColumn(self::TABLE, 'recorded_at')) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dateTime('recorded_at', 3)->nullable()); // UTC
        }

        if (Schema::hasTable(self::TABLE) && !Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->index('event_id', self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }

        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, 'recorded_at')) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dropColumn('recorded_at'));
        }
    }
};
