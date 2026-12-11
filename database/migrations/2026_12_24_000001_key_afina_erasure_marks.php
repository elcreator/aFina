<?php

use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Erasure marks become keyed: creates the erasure pepper file when no pepper is configured, then rewrites each plain
 * sha256 mark as HMAC(pepper, mark) in chunks. `keyed` records per row what is done, so a re-run or a run resumed
 * after a failure never keys a mark twice. The migration fails without a usable pepper, even with no marks yet; keyed
 * marks without their pepper fail it too, as no replacement is created for them. No-op down().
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

        // A new pepper would silently stop every keyed mark from matching, so only a database without them gets one.
        if (DB::table('afina_erasure_marks')->where('keyed', true)->exists()) {
            try {
                $pepper = ErasurePepper::fromEnvironment();
            } catch (ErasurePepperException $e) {
                throw new ErasurePepperException('Keyed erasure marks exist but the erasure pepper cannot be read: restore '
                    . 'the original AFINA_ERASURE_PEPPER or core/custom/afina-erasure.pepper. A new pepper would stop '
                    . 'every existing mark from matching. ' . $e->getMessage(), 0, $e);
            }
        } else {
            ErasurePepper::provision();

            try {
                $pepper = ErasurePepper::fromEnvironment();
            } catch (ErasurePepperException $e) {
                throw new ErasurePepperException('No usable erasure pepper: set AFINA_ERASURE_PEPPER to 32 random bytes '
                    . 'encoded as base64 or hex, or make core/custom writable so core/custom/afina-erasure.pepper can be '
                    . 'created. ' . $e->getMessage(), 0, $e);
            }
        }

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
