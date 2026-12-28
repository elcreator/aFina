<?php

namespace Elcreator\aFina\Privacy;

use Carbon\Carbon;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Identifiers of erased subjects, kept as keyed hashes (HMAC under the erasure pepper of the sha256 digest) so an
 * import or replay cannot bring them back and a guessed identifier cannot be confirmed without the pepper. Without
 * a pepper writing marks fails closed, and so does reading them unless no mark exists at all.
 */
final class Erasures
{
    private const MIN_LENGTH = 6;

    /** From UTC-12 to UTC+14: how wrong a local time can be read when nobody knows its zone. */
    private const ZONES_APART_SECONDS = 26 * 3600;

    /** Prefixes of the marks of an id within one connection: the entity is not known, or has its entity() mark too. */
    private const SCOPED = 'connection';
    private const KNOWN = 'known';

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
        return $this->hash(self::SCOPED . "\0{$connectionId}\0{$identifier}");
    }

    /**
     * One entity of a connection as an identifier for remember() and isErased(). Unlike a scoped mark it holds for ids
     * of any form, also short ones and digits only: the same number of another entity type is another identifier.
     *
     * @param string|null $environment `live` or `test`; null when it is not known, which stands for both
     * @param string|null $organization '' when the service has none; null when it is not known, which stands for all
     */
    public static function entity(string $provider, string $connectionId, string $entityType, string $externalId, ?string $environment = null, ?string $organization = null): string
    {
        $scope = implode("\0", array_map(static fn (?string $part) => $part === null ? '*' : "={$part}", [$environment, $organization]));

        return "entity\0{$provider}\0{$connectionId}\0{$scope}\0{$entityType}\0{$externalId}";
    }

    /**
     * A local identity as an identifier for remember(). Its bare id is marked too, but does not say what it is the id
     * of: order 42 is not customer 42.
     *
     * @param string $source '' when it is not known, which stands for all
     */
    public static function local(string $type, string $id, string $source = ''): string
    {
        return "local\0{$type}\0" . ($source === '' ? '*' : "={$source}") . "\0{$id}";
    }

    /** Whether a local identity was erased: by its own mark, or by one that does not know its source. */
    public function isLocalErased(string $type, string $id, string $source): bool
    {
        if (!$this->canMatch()) {
            return false;
        }

        return $this->exists(self::localMarks($type, $id, $source));
    }

    /** @return list<string> */
    private static function localMarks(string $type, string $id, string $source): array
    {
        $marks = [self::local($type, $id, $source), self::local($type, $id)];

        return [...$marks, ...array_map(self::normalize(...), $marks)];
    }

    /**
     * Whether an identifier such as an email was erased at $since or later: of an order placed then, whether its buyer
     * was erased after it. Only for what may start anew; an import or replay asks isErased().
     */
    public function isErasedSince(string $identifier, \DateTimeInterface $since): bool
    {
        return $this->canMatch() && $this->since([$identifier, self::normalize($identifier)], $since);
    }

    /** isLocalErased() at $since or later, for an account that can place new orders. */
    public function isLocalErasedSince(string $type, string $id, string $source, \DateTimeInterface $since): bool
    {
        return $this->canMatch() && $this->since(self::localMarks($type, $id, $source), $since);
    }

    /**
     * Whether any of the entities was erased: by its own mark, by one that does not know its organization or
     * environment, or by an id of its connection of which nobody knows the entity, as before entities had marks (any
     * entity with that id in the connection, since such a mark has no type).
     */
    public function isEntityErased(EntityIdentity ...$entities): bool
    {
        if ($entities === [] || !$this->canMatch()) {
            return false;
        }

        $identifiers = [];

        foreach ($entities as $one) {
            foreach ([[$one->environment, $one->organization], [$one->environment, null], [null, null]] as [$environment, $organization]) {
                $mark = self::entity($one->provider, $one->connectionId, $one->entityType, $one->stableId, $environment, $organization);
                array_push($identifiers, $mark, self::normalize($mark));
            }

            // A stable id is no string guessed in a body, so it matches a mark of its connection also when short or digits only.
            $identifiers[] = self::SCOPED . "\0{$one->connectionId}\0{$one->stableId}";
        }

        return $this->exists($identifiers);
    }

    public function isErased(string $identifier): bool
    {
        if (!$this->canMatch()) {
            return false;
        }

        return $this->exists([$identifier, self::normalize($identifier)]);
    }

    /** Whether hash() of an identifier, kept instead of it, is among the marks. */
    public function isHashErased(string $hash): bool
    {
        return DB::table('afina_erasure_marks')->where('keyed', true)->where('identifier_hash', $hash)->exists();
    }

    /** isHashErased() at $since or later. */
    public function isHashErasedSince(string $hash, \DateTimeInterface $since): bool
    {
        return self::anySince(DB::table('afina_erasure_marks')->where('keyed', true)->where('identifier_hash', $hash)->get(), $since);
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
        return $this->canMatch() && $this->exists(self::naming($strings, $connectionId, [self::SCOPED, self::KNOWN]));
    }

    /**
     * @param list<string> $strings
     * @param list<string> $scopes
     * @return list<string> the identifiers that $strings may stand for
     */
    private static function naming(array $strings, string $connectionId, array $scopes): array
    {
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
                foreach ($scopes as $scope) {
                    $identifiers[] = "{$scope}\0{$connectionId}\0{$string}";
                }
            }
        }

        return $identifiers;
    }

    /**
     * @param list<string> $identifiers
     * @param list<array{0: string, 1: string}> $scoped [connection id, external id or dedup key]
     * @param list<array{0: string, 1: string}> $known the same for ids whose entity() is among the identifiers: they
     *        name the subject in a webhook, and say nothing about another entity with the id
     */
    public function remember(string $erasureId, array $identifiers, array $scoped = [], array $known = []): void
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

        foreach ($known as [$connectionId, $id]) {
            if ($connectionId !== '' && $id !== '') {
                $hashes[] = $this->hash(self::KNOWN . "\0{$connectionId}\0{$id}");
            }
        }

        $hashes = array_values(array_unique($hashes));
        sort($hashes); // Two erasures that share marks lock them in the same order.
        $timed = DB::getSchemaBuilder()->hasColumn('afina_erasure_marks', 'erased_ts');
        $at = EventTime::seconds($now, EventTime::LATER);

        DB::table('afina_erasure_marks')->insertOrIgnore(array_map(static fn (string $hash) => [
            'identifier_hash' => $hash, 'erasure_id' => $erasureId, 'keyed' => true, 'created_at' => $now,
        ] + ($timed ? ['erased_ts' => $at] : []), $hashes));

        // A mark stays the one of the first erasure, but says when the last one was: orders placed between them are erased too.
        foreach ($timed ? array_chunk($hashes, 250) : [] as $chunk) {
            DB::table('afina_erasure_marks')->whereIn('identifier_hash', $chunk)
                ->where(static fn ($q) => $q->whereNull('erased_ts')->orWhere('erased_ts', '<', $at))->update(['erased_ts' => $at]);
        }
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
            if ($this->marks($chunk)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $identifiers at most 250 */
    private function marks(array $identifiers): Builder
    {
        $digests = array_map(static fn (string $id) => hash('sha256', $id), $identifiers);
        $keyed = array_map(fn (string $digest) => $this->pepper->mark($digest), $digests);

        return DB::table('afina_erasure_marks')
            ->where(fn ($q) => $q->where('keyed', true)->whereIn('identifier_hash', $keyed))
            ->orWhere(fn ($q) => $q->where('keyed', false)->whereIn('identifier_hash', $digests));
    }

    /** @param list<string> $identifiers at most 250 */
    private function since(array $identifiers, \DateTimeInterface $since): bool
    {
        return self::anySince($this->marks(array_values(array_unique($identifiers)))->get(), $since);
    }

    /** @param iterable<object> $marks */
    private static function anySince(iterable $marks, \DateTimeInterface $since): bool
    {
        foreach ($marks as $mark) {
            // A mark from before `erased_ts` has the local time of a zone that may have changed since: the latest it can mean
            // counts. One without any time counts as erased.
            $local = isset($mark->erased_ts) ? null : EventTime::read($mark, 'created_at', EventTime::LATER);
            $at = $local === null ? $mark->erased_ts ?? null : $local->getTimestamp() + self::ZONES_APART_SECONDS;

            if ($at === null || (int) $at >= $since->getTimestamp()) {
                return true;
            }
        }

        return false;
    }
}
