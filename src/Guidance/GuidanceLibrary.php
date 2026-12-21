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

        return new GuidanceAnswer($query, $found, $others, [...self::gaps($found, $versions !== []), ...$broken]);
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
     * @return list<GuidanceGap>
     */
    private static function gaps(array $found, bool $otherDays): array
    {
        if ($found === []) {
            return [$otherDays ? GuidanceGap::NOT_EFFECTIVE : GuidanceGap::NOT_COVERED];
        }

        $today = Carbon::now()->format('Y-m-d');
        $gaps = count($found) > 1 ? [GuidanceGap::OVERLAPPING] : [];

        foreach ([
            [GuidanceGap::SOURCE_UNVERIFIED, static fn (GuidanceRecord $r) => $r->sourcesCheckedOn() === null],
            [GuidanceGap::UNREVIEWED, static fn (GuidanceRecord $r) => $r->reviewer === ''],
            // Against today, whatever day was asked about: it is the reading of the sources that grows old.
            [GuidanceGap::REVIEW_OVERDUE, static fn (GuidanceRecord $r) => $r->reviewBy < $today],
        ] as [$gap, $is]) {
            if (array_filter($found, $is) !== []) {
                $gaps[] = $gap;
            }
        }

        return $gaps;
    }
}
