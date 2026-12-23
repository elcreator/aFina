<?php

namespace Elcreator\aFina\Capabilities;

use Elcreator\aFina\Connections\ConnectionInterface;

/**
 * The accounting capabilities packages declare, by the provider id of their connections. These are not the
 * feature lists of `ConnectorInterface::capabilities()` and the payment providers' manifests.
 *
 * Reading never calls a service. A question that no line answers exactly is `unverified`; nothing is
 * concluded from a country, another kind of legal entity, another edition or another transaction type.
 */
final class CapabilityRegistry
{
    /** Shown where the package names no manual route itself. */
    public const DEFAULT_ROUTE = 'aFina::global.capability_manual_route';

    /** @var array<string, array{make: \Closure, live: ?\Closure}> */
    private array $registered = [];

    /** @var array<string, ?CapabilityDeclaration> */
    private array $built = [];

    /** @var array<string, string> */
    private array $errors = [];

    /** @var array<string, list<CapabilityArea>> packages without a connection, with the areas they answer for the site */
    private array $packages = [];

    /** @var list<string> the kernel's own declarations, which answer for the site where no package does */
    private array $kernel = [];

    /**
     * Registers a package's declaration. It is built when first read: one that is refused leaves the provider
     * unverified, with the reason in error(), and never breaks the site.
     *
     * @param \Closure(): CapabilityDeclaration $declaration
     * @param (\Closure(ConnectionInterface): LiveCapabilities)|null $live answers for the needs of the lines, the
     *        API edition and the legal entity from stored data, without calling the service; a throw counts as unknown
     */
    public function register(string $provider, \Closure $declaration, ?\Closure $live = null): void
    {
        if (isset($this->registered[$provider])) {
            // Which one is right is not known, so neither answers.
            $this->built[$provider] = null;
            $this->errors[$provider] = 'More than one declaration is registered.';

            return;
        }

        $this->registered[$provider] = ['make' => $declaration, 'live' => $live];
    }

    /**
     * Registers the declaration of a package that has no connection, such as a voucher package, for the areas it
     * answers on the site: siteOverview() shows its lines there in place of the kernel's. A line of another area
     * refuses the declaration, so a package never answers for what it did not register.
     *
     * @param list<CapabilityArea> $areas at least one
     * @param \Closure(): CapabilityDeclaration $declaration
     */
    public function registerPackage(string $provider, array $areas, \Closure $declaration): void
    {
        $this->register($provider, $declaration);
        $areas = array_values(array_filter($areas, static fn ($a) => $a instanceof CapabilityArea));

        if ($areas === []) {
            $this->built[$provider] = null;
            $this->errors[$provider] ??= 'A package without a connection names the areas it declares.';
        }

        $this->packages[$provider] = array_values(array_unique([...$this->packages[$provider] ?? [], ...$areas], SORT_REGULAR));
    }

    /** @internal The kernel's and Finance's own declarations, the site's answer where no package registered for an area. */
    public function registerKernel(string $provider, \Closure $declaration): void
    {
        $this->register($provider, $declaration);
        $this->kernel[] = $provider;
    }

    public function declaration(string $provider): ?CapabilityDeclaration
    {
        if (!isset($this->registered[$provider]) || array_key_exists($provider, $this->built)) {
            return $this->built[$provider] ?? null;
        }

        try {
            $made = ($this->registered[$provider]['make'])();

            if (!$made instanceof CapabilityDeclaration || $made->provider !== $provider) {
                throw new InvalidCapabilityException('The declaration is of another provider.');
            }

            foreach (isset($this->packages[$provider]) ? $made->capabilities : [] as $line) {
                if (!in_array($line->area, $this->packages[$provider], true)) {
                    throw new InvalidCapabilityException("The declaration names the area {$line->area->value}, which the package did not register.");
                }
            }
        } catch (\Throwable $e) {
            // Another exception's text may hold anything; only its class is shown.
            $this->errors[$provider] = $e instanceof InvalidCapabilityException ? $e->getMessage() : (new \ReflectionClass($e))->getShortName();
            $made = null;
        }

        return $this->built[$provider] = $made;
    }

    /** Why the registered declaration of the provider was refused, or null. */
    public function error(string $provider): ?string
    {
        $this->declaration($provider);

        return $this->errors[$provider] ?? null;
    }

    /** @return list<CapabilityDeclaration> the valid ones, sorted by provider id */
    public function all(): array
    {
        $providers = array_map('strval', array_keys($this->registered));
        sort($providers, SORT_STRING);

        return array_values(array_filter(array_map($this->declaration(...), $providers)));
    }

    /**
     * What the package declares, whatever any connection is set up to do: for documentation and for choosing a
     * package. Ask forConnection() about a connection.
     */
    public function declared(string $provider, CapabilityQuery $query): CapabilityAnswer
    {
        return $this->find($provider, $query, $query->entity ?? '', $query->edition ?? '');
    }

    /** What this connection does now: the declared line, lowered by its status, settings and permissions, never raised. */
    public function forConnection(ConnectionInterface $connection, CapabilityQuery $query): CapabilityAnswer
    {
        return $this->answer($connection, $query, $this->live($connection));
    }

    /**
     * The whole picture of a connection: one answer per declared area and transaction type, also those declared
     * for other jurisdictions only, and one for every area the package does not mention.
     *
     * @return list<CapabilityAnswer>
     */
    public function overview(ConnectionInterface $connection, string $jurisdiction = '', ?string $entity = null, ?string $day = null): array
    {
        $live = $this->live($connection);
        $declaration = $this->declaration($connection->provider());
        $types = [];
        $out = [];

        foreach ($declaration === null ? [] : $declaration->capabilities as $c) {
            $types[$c->area->value][$c->transaction->value] = $c->transaction;
        }

        foreach (CapabilityArea::cases() as $area) {
            foreach ($types[$area->value] ?? [TransactionType::ANY] as $type) {
                $out[] = $this->answer($connection, new CapabilityQuery($area, $type, $jurisdiction, $entity, day: $day), $live);
            }
        }

        return $out;
    }

    /**
     * What the site does without asking a connection: for each area the lines of the packages registered for it with
     * registerPackage(), else the kernel's own. A package whose declaration is refused, or that has no line for the
     * area, leaves the kernel's line in place (error() says why). Levels are the declared ones, as declared() gives them.
     *
     * @return list<CapabilityAnswer>
     */
    public function siteOverview(string $jurisdiction = '', ?string $entity = null, ?string $day = null): array
    {
        $out = [];
        $packages = array_map('strval', array_keys($this->packages));
        sort($packages, SORT_STRING);

        foreach (CapabilityArea::cases() as $area) {
            $providers = array_values(array_filter($packages, fn (string $p) => in_array($area, $this->packages[$p], true) && $this->types($p, $area) !== []));

            if ($providers === []) {
                $providers = array_values(array_filter($this->kernel, fn (string $p) => $this->types($p, $area) !== [])) ?: [$this->kernel[0] ?? KernelCapabilities::PROVIDER];
            }

            foreach ($providers as $provider) {
                foreach ($this->types($provider, $area) ?: [TransactionType::ANY] as $type) {
                    $out[] = $this->find($provider, new CapabilityQuery($area, $type, $jurisdiction, $entity, day: $day), $entity ?? '', '');
                }
            }
        }

        return $out;
    }

    /** @return list<TransactionType> the types the provider's valid declaration names for the area, in its order */
    private function types(string $provider, CapabilityArea $area): array
    {
        $types = [];

        foreach ($this->declaration($provider)->capabilities ?? [] as $c) {
            if ($c->area === $area) {
                $types[$c->transaction->value] = $c->transaction;
            }
        }

        return array_values($types);
    }

    /**
     * What the law asks for, from every declaration. Deliberately apart from the answers: a requirement says
     * nothing about a package, and no level says that a requirement is met. An empty list means that none is
     * recorded, not that there is none.
     *
     * @return list<StatutoryRequirement>
     */
    public function requirements(CapabilityQuery $query): array
    {
        $out = [];

        foreach ($this->all() as $declaration) {
            foreach ($declaration->requirements as $r) {
                if (
                    $r->area === $query->area && $r->jurisdiction === $query->jurisdiction
                    && ($r->entity === '' || $query->entity === null || $r->entity === $query->entity)
                    && in_array($r->transaction, [TransactionType::ANY, $query->transaction], true)
                    && ($r->effectiveFrom === null || $r->effectiveFrom <= $query->day)
                    && ($r->effectiveUntil === null || $query->day <= $r->effectiveUntil)
                ) {
                    $out[] = $r;
                }
            }
        }

        return $out;
    }

    private function answer(ConnectionInterface $connection, CapabilityQuery $query, ?LiveCapabilities $live): CapabilityAnswer
    {
        $provider = $connection->provider();
        $edition = $live === null ? '' : $live->edition;
        $known = $live === null ? '' : $live->entity;
        // What the owner stated counts where the package does not know; where both do, they must agree.
        $entity = $known === '' ? $query->entity ?? '' : $known;
        // A question about another edition or entity than the connection's is not answered with the connection's line.
        $found = match (true) {
            $query->entity !== null && $query->entity !== $entity => self::unverified($provider, $query, CapabilityReason::ENTITY_UNTESTED),
            $query->edition !== null && $query->edition !== $edition => self::unverified($provider, $query, CapabilityReason::EDITION_UNTESTED),
            default => $this->find($provider, $query, $entity, $edition),
        };

        $level = $found->level;
        $reason = $live === null && in_array($found->reason, [CapabilityReason::ENTITY_UNTESTED, CapabilityReason::EDITION_UNTESTED], true)
            ? CapabilityReason::LIVE_STATE_UNKNOWN : $found->reason;
        $unmet = [];
        $unknown = [];

        foreach ($found->capability === null ? [] : $found->capability->needs as $need) {
            $met = $live?->meets($need);

            if ($met === false) {
                $unmet[] = $need;
            } elseif ($met === null) {
                $unknown[] = $need;
            }
        }

        if (in_array($level, [CapabilityLevel::AUTOMATED, CapabilityLevel::ASSISTED], true)) {
            [$level, $reason] = match (true) {
                !in_array($connection->status(), ['active', 'degraded'], true) => [CapabilityLevel::UNSUPPORTED, CapabilityReason::CONNECTION_INACTIVE],
                in_array(CapabilityNeed::SETTING, array_column($unmet, 'kind'), true) => [CapabilityLevel::UNSUPPORTED, CapabilityReason::SETTING_OFF],
                $unmet !== [] => [CapabilityLevel::UNSUPPORTED, CapabilityReason::PERMISSION_MISSING],
                $unknown !== [] || $live === null => [CapabilityLevel::UNVERIFIED, CapabilityReason::LIVE_STATE_UNKNOWN],
                default => [$level, $reason],
            };
        }

        return new CapabilityAnswer($provider, $query, $level, $reason, $found->capability, self::route($level, $found->capability),
            $unmet, $unknown, $connection->id(), $found->revision, $live?->permissionsCheckedAt);
    }

    /** Null when the package failed to say; a package that registered no closure says nothing about any need. */
    private function live(ConnectionInterface $connection): ?LiveCapabilities
    {
        $live = $this->registered[$connection->provider()]['live'] ?? null;

        if ($live === null) {
            return new LiveCapabilities();
        }

        try {
            $state = $live($connection);
        } catch (\Throwable) {
            return null;
        }

        return $state instanceof LiveCapabilities ? $state : null;
    }

    private function find(string $provider, CapabilityQuery $query, string $entity, string $edition): CapabilityAnswer
    {
        $declaration = $this->declaration($provider);

        if ($declaration === null) {
            return self::unverified($provider, $query, $this->error($provider) === null ? CapabilityReason::NOT_DECLARED : CapabilityReason::DECLARATION_INVALID);
        }

        // What a package does nowhere it does not do here either: the one conclusion that cannot overstate it.
        $nowhere = static fn (Capability $c, string $dimension): bool => $dimension === '' && $c->level === CapabilityLevel::UNSUPPORTED;
        $steps = [
            [CapabilityReason::AREA_UNTESTED, static fn (Capability $c) => $c->area === $query->area, null],
            [CapabilityReason::TRANSACTION_UNTESTED, static fn (Capability $c) => $c->transaction === $query->transaction, null],
            [CapabilityReason::JURISDICTION_UNTESTED, static fn (Capability $c) => $c->jurisdiction === $query->jurisdiction, static fn (Capability $c) => $c->jurisdiction === ''],
            [CapabilityReason::ENTITY_UNTESTED, static fn (Capability $c) => $c->entity === $entity, static fn (Capability $c) => $nowhere($c, $c->entity)],
            [CapabilityReason::EDITION_UNTESTED, static fn (Capability $c) => $c->edition === $edition, static fn (Capability $c) => $nowhere($c, $c->edition)],
            [CapabilityReason::NOT_EFFECTIVE, static fn (Capability $c) => $c->holdsOn($query->day), null],
        ];
        $lines = $declaration->capabilities;
        $general = false;

        foreach ($steps as [$reason, $exact, $fallback]) {
            $left = array_filter($lines, $exact);

            if ($left === [] && $fallback !== null) {
                $left = array_filter($lines, $fallback);
                $general = $general || $reason === CapabilityReason::JURISDICTION_UNTESTED;
            }

            if ($left === []) {
                return self::unverified($provider, $query, $general ? CapabilityReason::JURISDICTION_UNTESTED : $reason, $declaration->revision);
            }

            $lines = $left;
        }

        $line = array_values($lines)[0];

        // Its level says nothing about the country; its needs and manual route still help the owner.
        [$level, $reason] = $general && $line->level !== CapabilityLevel::UNSUPPORTED
            ? [CapabilityLevel::UNVERIFIED, CapabilityReason::JURISDICTION_UNTESTED]
            : [$line->level, null];

        return new CapabilityAnswer($provider, $query, $level, $reason, $line, self::route($level, $line), revision: $declaration->revision);
    }

    private static function unverified(string $provider, CapabilityQuery $query, CapabilityReason $reason, ?int $revision = null): CapabilityAnswer
    {
        return new CapabilityAnswer($provider, $query, CapabilityLevel::UNVERIFIED, $reason, null, self::DEFAULT_ROUTE, revision: $revision);
    }

    private static function route(CapabilityLevel $level, ?Capability $line): string
    {
        $own = $line === null ? '' : $line->manualRoute;

        return $own === '' && $level !== CapabilityLevel::AUTOMATED ? self::DEFAULT_ROUTE : $own;
    }
}
