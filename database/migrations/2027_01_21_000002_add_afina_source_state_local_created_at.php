<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The creation time of an order as the shop stores it, in local time without a zone. It tells an order whose creation time was
 * edited in the shop from one that only reads differently since the website's zone changed. Rows get it at their next ingest.
 */
return new class extends Migration {
    private const TABLE = 'afina_source_state';
    private const COLUMN = 'local_created_at';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && !Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->string(self::COLUMN, 32)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn(self::COLUMN));
        }
    }
};
