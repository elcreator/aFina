<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The address where the buyer may open a legal document without a login. Whoever has it can read the document, so it is
 * kept like a secret (DocumentRegistry::setBuyerLink()). Earlier documents have none until their package reports it.
 */
return new class extends Migration {
    private const TABLE = 'afina_documents';
    private const COLUMN = 'buyer_url';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && !Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->text(self::COLUMN)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn(self::COLUMN));
        }
    }
};
