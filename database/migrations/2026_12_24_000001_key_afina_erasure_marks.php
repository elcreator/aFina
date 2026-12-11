<?php

use Elcreator\aFina\Privacy\ErasurePepper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Erasure marks become keyed: creates the erasure pepper file when no pepper is configured, then rewrites each plain
 * sha256 mark as HMAC(pepper, mark) in chunks. `keyed` records per row what is done, so a re-run or a run resumed
 * after a failure never keys a mark twice. Plain marks without a pepper fail the migration. No-op down().
 */
return new class extends Migration {
    private const CHUNK = 500;

    public function up(): void
    {
        if (!Schema::hasColumn('afina_erasure_marks', 'keyed')) {
            Schema::table('afina_erasure_marks', function (Blueprint $table) {
                $table->boolean('keyed')->default(false);
            });
        }

        ErasurePepper::provision();

        if (!DB::table('afina_erasure_marks')->where('keyed', false)->exists()) {
            return;
        }

        $pepper = ErasurePepper::fromEnvironment();

        do {
            $plain = DB::table('afina_erasure_marks')->where('keyed', false)->orderBy('identifier_hash')
                ->limit(self::CHUNK)->pluck('identifier_hash')->all();

            DB::transaction(function () use ($plain, $pepper) {
                foreach ($plain as $old) {
                    $new = $pepper->mark($old);
                    $row = DB::table('afina_erasure_marks')->where('identifier_hash', $old)->where('keyed', false);

                    if (DB::table('afina_erasure_marks')->where('identifier_hash', $new)->exists()) {
                        $row->delete();
                    } else {
                        $row->update(['identifier_hash' => $new, 'keyed' => true]);
                    }
                }
            });
        } while (count($plain) === self::CHUNK);
    }

    public function down(): void
    {
        // Intentionally empty: plain marks cannot be restored.
    }
};
