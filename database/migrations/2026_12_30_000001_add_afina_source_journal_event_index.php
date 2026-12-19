<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Finds the recorded change of an event (OrderStatusHistoryInterface::change()) without reading the whole journal. */
return new class extends Migration {
    private const TABLE = 'afina_source_journal';
    private const INDEX = 'afina_source_journal_event';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && !Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->index('event_id', self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
