<?php

namespace Elcreator\aFina\Privacy;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Identifiers of erased subjects, kept as hashes so an import or replay cannot bring them back. */
final class Erasures
{
    public static function hash(string $identifier): string
    {
        return hash('sha256', $identifier);
    }

    public function isErased(string $identifier): bool
    {
        return DB::table('afina_erasure_marks')->where('identifier_hash', self::hash($identifier))->exists();
    }

    /** @param list<string> $identifiers */
    public function anyErased(array $identifiers): bool
    {
        foreach (array_chunk(array_values(array_unique($identifiers)), 500) as $chunk) {
            if (DB::table('afina_erasure_marks')->whereIn('identifier_hash', array_map(self::hash(...), $chunk))->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $identifiers */
    public function remember(string $erasureId, array $identifiers): void
    {
        $now = Carbon::now();

        DB::table('afina_erasure_marks')->insertOrIgnore(array_map(static fn (string $id) => [
            'identifier_hash' => self::hash($id), 'erasure_id' => $erasureId, 'created_at' => $now,
        ], array_values(array_unique($identifiers))));
    }
}
