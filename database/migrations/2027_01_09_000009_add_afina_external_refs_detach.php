<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Detached external references (ExternalReferenceRepository::detach()). A detached row is kept for history and subject
 * exports; `detached_key` is '' on the live row and the row's own id once detached, so the unique index still allows one
 * live row per local binding next to any number of detached ones. Existing rows stay live.
 *
 * Every step is checked on its own, so a run that stopped halfway continues.
 */
return new class extends Migration {
    private const TABLE = 'afina_external_refs';
    private const BINDING = ['provider', 'connection_id', 'environment', 'source', 'entity_type', 'local_type', 'local_id', 'role'];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach ([
            'detached_key' => static fn (Blueprint $t) => $t->string('detached_key', 36)->default(''),
            'detached_at' => static fn (Blueprint $t) => $t->timestamp('detached_at', 3)->nullable(),
            'detach_reason' => static fn (Blueprint $t) => $t->string('detach_reason', 64)->nullable(),
        ] as $column => $add) {
            if (!Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, $add);
            }
        }

        // The new unique index first: the old one is stricter, so no row breaks it.
        if (!Schema::hasIndex(self::TABLE, 'afina_external_refs_binding_unique')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->unique([...self::BINDING, 'detached_key'], 'afina_external_refs_binding_unique'));
        }

        if (Schema::hasIndex(self::TABLE, 'afina_external_refs_local_unique')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropUnique('afina_external_refs_local_unique'));
        }

        // page(): the live references of one scope by id.
        if (!Schema::hasIndex(self::TABLE, 'afina_external_refs_page')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->index(['connection_id', 'environment', 'entity_type', 'provider', 'detached_key', 'id'], 'afina_external_refs_page'));
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        // Without the column a detached binding would be live again, or break the old unique index.
        if (Schema::hasColumn(self::TABLE, 'detached_key') && DB::table(self::TABLE)->where('detached_key', '<>', '')->exists()) {
            throw new RuntimeException('Detached external references exist; they cannot be rolled back without losing their history.');
        }

        if (Schema::hasIndex(self::TABLE, 'afina_external_refs_page')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropIndex('afina_external_refs_page'));
        }

        if (!Schema::hasIndex(self::TABLE, 'afina_external_refs_local_unique')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->unique(self::BINDING, 'afina_external_refs_local_unique'));
        }

        if (Schema::hasIndex(self::TABLE, 'afina_external_refs_binding_unique')) {
            Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropUnique('afina_external_refs_binding_unique'));
        }

        foreach (['detach_reason', 'detached_at', 'detached_key'] as $column) {
            if (Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
