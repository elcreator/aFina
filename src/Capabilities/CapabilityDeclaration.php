<?php

namespace Elcreator\aFina\Capabilities;

/**
 * What one package says about its accounting capabilities. Pure, validated data; building one calls nothing.
 * Optional: a package without one shows as unverified.
 */
final readonly class CapabilityDeclaration
{
    /** Version of this format. */
    public const SCHEMA_VERSION = 1;

    /**
     * @param string $provider provider id of its connections (Connection::provider())
     * @param string $package composer name
     * @param int $revision raised by the package whenever a line changes, so a stored answer can be traced to its text
     * @param list<Capability> $capabilities
     * @param list<StatutoryRequirement> $requirements
     */
    public function __construct(
        public string $provider,
        public string $package,
        public int $revision,
        public array $capabilities,
        public array $requirements = [],
        public int $schemaVersion = self::SCHEMA_VERSION,
    ) {
        if ($schemaVersion !== self::SCHEMA_VERSION) {
            throw new InvalidCapabilityException("{$provider}: unsupported capability schema version {$schemaVersion}.");
        }

        if (trim($provider) === '' || preg_match('#^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$#D', $package) !== 1 || $revision < 1) {
            throw new InvalidCapabilityException('A capability declaration has a provider id, a composer package and a revision from 1.');
        }

        if ($capabilities === [] || !array_is_list($capabilities)) {
            throw new InvalidCapabilityException("{$provider}: the declaration lists at least one capability.");
        }

        $cells = [];

        foreach ($capabilities as $c) {
            if (!$c instanceof Capability) {
                throw new InvalidCapabilityException("{$provider}: capabilities are a list of " . Capability::class . '.');
            }

            $cell = implode('|', [$c->area->value, $c->transaction->value, $c->jurisdiction, $c->entity, $c->edition]);

            foreach ($cells[$cell] ?? [] as $other) {
                if (($c->effectiveFrom ?? '') <= ($other->effectiveUntil ?? '9999-12-31') && ($other->effectiveFrom ?? '') <= ($c->effectiveUntil ?? '9999-12-31')) {
                    throw new InvalidCapabilityException("{$provider}: {$cell} is declared twice for the same days.");
                }
            }

            $cells[$cell][] = $c;
        }

        if (array_filter($requirements, static fn ($r) => !$r instanceof StatutoryRequirement) !== []) {
            throw new InvalidCapabilityException("{$provider}: requirements are a list of " . StatutoryRequirement::class . '.');
        }
    }
}
