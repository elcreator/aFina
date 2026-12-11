<?php

namespace Elcreator\aFina\Privacy;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Identifiers of erased subjects, kept as keyed hashes (HMAC under the erasure pepper of the sha256 digest) so an
 * import or replay cannot bring them back and a guessed identifier cannot be confirmed without the pepper. Without
 * a pepper both reading and writing marks fail closed.
 */
final class Erasures
{
    private const MIN_LENGTH = 6;

    public function __construct(private ?ErasurePepper $pepper = null)
    {
    }

    public function hash(string $identifier): string
    {
        $this->pepper ??= ErasurePepper::fromEnvironment();

        return $this->pepper->mark(hash('sha256', $identifier));
    }

    /**
     * An email trimmed and lowercased, so it is matched whatever its case; anything else as given. Marks keep the raw
     * hash too, so marks written before emails were normalized stay readable.
     */
    public static function normalize(string $identifier): string
    {
        $trimmed = trim($identifier);

        return self::isEmail($trimmed) ? mb_strtolower($trimmed) : $identifier;
    }

    /** The mark of an external id or dedup key known within one connection. */
    public function scopedHash(string $connectionId, string $identifier): string
    {
        return $this->hash("connection\0{$connectionId}\0{$identifier}");
    }

    public function isErased(string $identifier): bool
    {
        return self::exists(array_values(array_unique([$this->hash($identifier), $this->hash(self::normalize($identifier))])));
    }

    /**
     * Whether any of $strings names an erased subject of connection $connectionId. Only identifiers that name a person
     * count: emails, and external ids or dedup keys of that connection. A string under 6 characters or of digits only,
     * such as a local id "42", never matches.
     *
     * @param list<string> $strings
     */
    public function namesErased(array $strings, string $connectionId): bool
    {
        $hashes = [];

        foreach (array_unique($strings) as $string) {
            $trimmed = trim($string);

            if (mb_strlen($trimmed) < self::MIN_LENGTH || ctype_digit($trimmed)) {
                continue;
            }

            if (self::isEmail($trimmed)) {
                $hashes[] = $this->hash($string);
                $hashes[] = $this->hash(self::normalize($string));
            } else {
                $hashes[] = $this->scopedHash($connectionId, $string);
            }
        }

        return self::exists(array_values(array_unique($hashes)));
    }

    /**
     * @param list<string> $identifiers
     * @param list<array{0: string, 1: string}> $scoped [connection id, external id or dedup key]
     */
    public function remember(string $erasureId, array $identifiers, array $scoped = []): void
    {
        $this->pepper ??= ErasurePepper::fromEnvironment();
        $now = Carbon::now();
        $hashes = [];

        foreach ($identifiers as $id) {
            $hashes[] = $this->hash($id);
            $hashes[] = $this->hash(self::normalize($id));
        }

        foreach ($scoped as [$connectionId, $id]) {
            if ($connectionId !== '' && $id !== '') {
                $hashes[] = $this->scopedHash($connectionId, $id);
            }
        }

        DB::table('afina_erasure_marks')->insertOrIgnore(array_map(static fn (string $hash) => [
            'identifier_hash' => $hash, 'erasure_id' => $erasureId, 'keyed' => true, 'created_at' => $now,
        ], array_values(array_unique($hashes))));
    }

    private static function isEmail(string $value): bool
    {
        return preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/u', $value) === 1;
    }

    /** @param list<string> $hashes */
    private static function exists(array $hashes): bool
    {
        foreach (array_chunk($hashes, 500) as $chunk) {
            if (DB::table('afina_erasure_marks')->whereIn('identifier_hash', $chunk)->exists()) {
                return true;
            }
        }

        return false;
    }
}
