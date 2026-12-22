<?php

namespace Elcreator\aFina\Guidance;

use Carbon\Carbon;
use Elcreator\aFina\Capabilities\CapabilityQuery;

/**
 * The guidance of all installed packages. It is packaged with them: reading calls no service, stores nothing and
 * changes no setting. A package adds its own from its service provider:
 *
 *     $this->callAfterResolving(GuidanceLibrary::class, fn (GuidanceLibrary $library) => $library->register('aexample', ExampleGuidance::records(...)));
 */
final class GuidanceLibrary
{
    /** @var array<string, \Closure> */
    private array $registered = [];

    /** @var array<string, GuidanceRecord>|null by ref */
    private ?array $records = null;

    /** @var array<string, string> */
    private array $errors = [];

    /**
     * Built when first read. Guidance that is refused leaves the package without any, with the reason in errors(), and
     * never breaks the site.
     *
     * @param string $package the first part of the ids of its records
     * @param \Closure(): list<GuidanceRecord> $records every version ever released
     */
    public function register(string $package, \Closure $records): void
    {
        // Which one is right is not known, so neither answers.
        $this->registered[$package] = isset($this->registered[$package])
            ? static fn () => throw new GuidanceException("More than one package registered guidance as {$package}.") : $records;
        $this->records = null;
    }

    /**
     * What covers the query's day. A record for the transaction type `any` covers every transaction type of its area. The
     * jurisdiction and the registration match exactly: `CA` does not answer for `CA-QC`.
     *
     * @param CapabilityQuery $query its `entity` is the registration. The owner states both it and the jurisdiction: they
     *        are never taken from a language, a currency or an address. The day is that of the event the rule looks at
     */
    public function ask(CapabilityQuery $query): GuidanceAnswer
    {
        $broken = $this->errors() === [] ? [] : [GuidanceGap::UNREADABLE];

        if ($query->jurisdiction === '' || ($query->entity ?? '') === '') {
            return new GuidanceAnswer($query, [], [], [GuidanceGap::CONTEXT_MISSING, ...$broken]);
        }

        $topic = new GuidanceTopic($query->area, $query->transaction);
        $versions = [];

        foreach ($this->all() as $r) {
            if ($r->jurisdiction === $query->jurisdiction && $r->registration === $query->entity && $r->answers($topic)) {
                $versions[$r->id][] = $r;
            }
        }

        $found = $others = [];

        foreach ($versions as $ofId) {
            $covering = array_filter($ofId, static fn (GuidanceRecord $r) => $r->covers($query->day));
            $current = $covering === [] ? null : end($covering);

            foreach ($ofId as $r) {
                $r === $current ? $found[] = $r : $others[] = $r;
            }
        }

        $today = Carbon::now()->format('Y-m-d');
        $freshness = [];

        foreach ($found as $r) {
            $freshness[$r->ref()] = $this->freshness($r, $today, $query->day);
        }

        return new GuidanceAnswer($query, $found, $others, [...self::gaps($found, $versions !== [], $freshness), ...$broken], $freshness);
    }

    /**
     * What speaks against relying on a version today, for events of a day (today by default), from packaged data only.
     * Empty: nothing does. Withdrawal, and a later version that covers the day as well, are explicit facts. A missed review day only says that nobody
     * has read the sources again, not that the law changed. The availability of an address plays no part.
     *
     * @param string|null $today the date of the clock
     * @param string|null $day the day of the event the version is read for; a decision of the past asks with its own
     * @return list<GuidanceFreshness>
     */
    public function freshness(GuidanceRecord $r, ?string $today = null, ?string $day = null): array
    {
        $today ??= Carbon::now()->format('Y-m-d');
        $day ??= $today;
        $out = [];

        if ($r->withdrawn($today)) {
            $out[] = GuidanceFreshness::WITHDRAWN;
        }

        if ($this->superseded($r, $day)) {
            $out[] = GuidanceFreshness::SUPERSEDED;
        }

        if ($r->sourcesCheckedOn() === null) {
            $out[] = GuidanceFreshness::UNVERIFIED;
        }

        // A version that ended before today is read for past events only: nobody has to read its sources again.
        if ($r->reviewBy < $today && ($r->effectiveUntil === null || $r->effectiveUntil >= $today)) {
            $out[] = GuidanceFreshness::REVIEW_OVERDUE;
        }

        if ($r->effectiveFrom > $today) {
            $out[] = GuidanceFreshness::FUTURE;
        }

        return $out;
    }

    /** Whether a higher version of the same id takes over on a day that this one covers. */
    private function superseded(GuidanceRecord $r, string $day): bool
    {
        foreach ($this->all() as $other) {
            if ($other->id === $r->id && $other->version > $r->version && $r->covers($day) && $other->covers($day)) {
                return true;
            }
        }

        return false;
    }

    /** A version by the ref a decision kept, also one that no longer applies. Null when no installed package has it. */
    public function version(string $ref): ?GuidanceRecord
    {
        $this->all();

        return $this->records[$ref] ?? null;
    }

    /** @return list<GuidanceRecord> every version of every package, by id and version */
    public function all(): array
    {
        if ($this->records !== null) {
            return array_values($this->records);
        }

        $byPackage = $owners = [];
        $this->errors = [];

        foreach ($this->registered as $package => $make) {
            try {
                $byPackage[(string) $package] = self::checked((string) $package, $make());
            } catch (\Throwable $e) {
                // Another exception's text may hold anything; only its class is shown.
                $this->errors[(string) $package] = $e instanceof GuidanceException ? $e->getMessage() : (new \ReflectionClass($e))->getShortName();
            }
        }

        foreach ($byPackage as $package => $own) {
            foreach (array_keys($own) as $ref) {
                $owners[$ref][] = (string) $package;
            }
        }

        // `books` and `books.tax` may both give `books.tax.invoice@1`. Which one is right is not known, so neither answers.
        foreach (array_filter($owners, static fn (array $o) => count($o) > 1) as $ref => $several) {
            foreach ($several as $package) {
                $this->errors[$package] = "{$ref}: more than one package has this version: " . implode(', ', $several) . '.';
                unset($byPackage[$package]);
            }
        }

        $records = array_merge([], ...array_values($byPackage));
        uasort($records, static fn (GuidanceRecord $a, GuidanceRecord $b) => [$a->id, $a->version] <=> [$b->id, $b->version]);
        $this->records = $records;

        return array_values($records);
    }

    /** @return array<string, string> why the guidance of a package was refused, by package */
    public function errors(): array
    {
        $this->all();

        return $this->errors;
    }

    /** @return array<string, GuidanceRecord> */
    private static function checked(string $package, mixed $records): array
    {
        $out = $cases = [];

        foreach (is_array($records) ? $records : [null] as $r) {
            if (!$r instanceof GuidanceRecord || !str_starts_with($r->id, $package . '.')) {
                throw new GuidanceException("Guidance is a list of records whose ids start with {$package}.");
            }

            $case = "{$r->topic} {$r->jurisdiction} {$r->registration}";

            if (isset($out[$r->ref()]) || ($cases[$r->id] ??= $case) !== $case) {
                throw new GuidanceException("{$r->ref()}: a version is listed once, and all versions of an id are about the same case.");
            }

            $out[$r->ref()] = $r;
        }

        return $out;
    }

    /**
     * @param list<GuidanceRecord> $found
     * @param array<string, list<GuidanceFreshness>> $freshness
     * @return list<GuidanceGap>
     */
    private static function gaps(array $found, bool $otherDays, array $freshness): array
    {
        if ($found === []) {
            return [$otherDays ? GuidanceGap::NOT_EFFECTIVE : GuidanceGap::NOT_COVERED];
        }

        $gaps = count($found) > 1 ? [GuidanceGap::OVERLAPPING] : [];
        // Against today, whatever day was asked about: it is the reading of the sources that grows old.
        $has = static fn (GuidanceFreshness $f) => array_filter($freshness, static fn (array $of) => in_array($f, $of, true)) !== [];

        foreach ([
            [GuidanceGap::SOURCE_UNVERIFIED, $has(GuidanceFreshness::UNVERIFIED)],
            [GuidanceGap::UNREVIEWED, array_filter($found, static fn (GuidanceRecord $r) => $r->reviewer === '') !== []],
            [GuidanceGap::REVIEW_OVERDUE, $has(GuidanceFreshness::REVIEW_OVERDUE)],
            [GuidanceGap::FUTURE_TEXT, $has(GuidanceFreshness::FUTURE)],
            [GuidanceGap::SUPERSEDED, $has(GuidanceFreshness::SUPERSEDED)],
            [GuidanceGap::WITHDRAWN, $has(GuidanceFreshness::WITHDRAWN)],
        ] as [$gap, $applies]) {
            if ($applies) {
                $gaps[] = $gap;
            }
        }

        return $gaps;
    }
}
