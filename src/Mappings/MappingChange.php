<?php

namespace Elcreator\aFina\Mappings;

use Elcreator\aFina\Settings\SettingDecision;

/**
 * Create or update. An existing row needs the expected revision; its managed_by
 * must match, so a local edit cannot silently overwrite config-managed values.
 * A remote-origin change with a remote version not newer than the stored one is ignored.
 */
final class MappingChange
{
    public const MANAGED_BY = ['local', 'config', 'hosted'];
    public const ORIGINS = ['local', 'remote'];

    /**
     * @param array<string, mixed>|null $metadata
     * @param ?SettingDecision $decision who changes it and why, for the settings history; without one they are read
     *        from `saved_by` and `reason` of the metadata. Listeners are not told of a write of a previewed decision.
     */
    public function __construct(
        public readonly string $domain,
        public readonly string $sourceKey,
        public readonly mixed $value,
        public readonly string $connectionId = '',
        public readonly string $environment = '',
        public readonly string $source = '',
        public readonly ?int $expectedRevision = null,
        public readonly string $managedBy = 'local',
        public readonly string $origin = 'local',
        public readonly ?int $remoteVersion = null,
        public readonly bool $tombstone = false,
        public readonly ?array $metadata = null,
        public readonly ?SettingDecision $decision = null,
    ) {
    }
}
