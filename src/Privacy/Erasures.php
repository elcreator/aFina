<?php

namespace Elcreator\aFina\Privacy;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Identifiers of erased subjects, kept as keyed hashes (HMAC under the erasure pepper of the sha256 digest) so an
 * import or replay cannot bring them back and a guessed identifier cannot be confirmed without the pepper. Without
 * a pepper writing marks fails closed, and so does reading them unless no mark exists at all.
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

    /**
     * One entity of a connection as an identifier for remember() and isErased(). Unlike a scoped mark it holds for ids
     * of any form, also short ones and digits only: the same number of another entity type is another identifier.
     */
    public static function entity(string $provider, string $connectionId, string $entityType, string $externalId): string
    {
        return "entity\0{$provider}\0{$connectionId}\0{$entityType}\0{$externalId}";
    }

    public function isErased(string $identifier): bool
    {
        if (!$this->canMatch()) {
            return false;
        }

        return $this->exists([$identifier, self::normalize($identifier)]);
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
        if (!$this->canMatch()) {
            return false;
        }

        $identifiers = [];

        foreach (array_unique($strings) as $string) {
            $trimmed = trim($string);

            if (mb_strlen($trimmed) < self::MIN_LENGTH || ctype_digit($trimmed)) {
                continue;
            }

            if (self::isEmail($trimmed)) {
                $identifiers[] = $string;
                $identifiers[] = self::normalize($string);
            } else {
                $identifiers[] = "connection\0{$connectionId}\0{$string}";
            }
        }

        return $this->exists($identifiers);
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

    public static function isEmail(string $value): bool
    {
        return preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/u', $value) === 1;
    }

    /**
     * Resolves the pepper. With none configured at all, false while no mark exists (nobody was erased, so nothing can
     * match); a configured but unusable pepper, or any mark, fails closed. Not memoized, so a mark written later in the process is never hidden.
     */
    private function canMatch(): bool
    {
        if ($this->pepper !== null) {
            return true;
        }

        try {
            $this->pepper = ErasurePepper::fromEnvironment();
        } catch (ErasurePepperException $e) {
            if (!ErasurePepper::isConfigured() && !DB::table('afina_erasure_marks')->exists()) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Matches keyed rows by their keyed hash and rows not yet converted by the keys migration (keyed = false) by
     * their plain sha256 digest, so a subject stays erased while that migration is interrupted or running.
     *
     * @param list<string> $identifiers
     */
    private function exists(array $identifiers): bool
    {
        foreach (array_chunk(array_values(array_unique($identifiers)), 250) as $chunk) {
            $digests = array_map(static fn (string $id) => hash('sha256', $id), $chunk);
            $keyed = array_map(fn (string $digest) => $this->pepper->mark($digest), $digests);

            $found = DB::table('afina_erasure_marks')
                ->where(fn ($q) => $q->where('keyed', true)->whereIn('identifier_hash', $keyed))
                ->orWhere(fn ($q) => $q->where('keyed', false)->whereIn('identifier_hash', $digests))
                ->exists();

            if ($found) {
                return true;
            }
        }

        return false;
    }
}
