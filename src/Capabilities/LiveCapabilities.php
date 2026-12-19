<?php

namespace Elcreator\aFina\Capabilities;

/**
 * What a connection's settings and permissions allow now, as its package reads them from stored data. Keys are
 * those of the declared needs ({@see CapabilityNeed}). A key left out, or any value but true and false, is unknown.
 */
final readonly class LiveCapabilities
{
    /**
     * @param array<string, bool|null> $settings settings of the connection or the package: true when they allow it
     * @param array<string, bool|null> $permissions rights the service granted
     * @param string $edition API edition of this connection, as the declaration names it; '' when there is one only
     * @param string $entity kind of legal entity the account belongs to, as the declaration names it; '' when the
     *        package does not tell them apart or does not know
     * @param \DateTimeInterface|null $permissionsCheckedAt when the service last confirmed the permissions
     */
    public function __construct(
        public array $settings = [],
        public array $permissions = [],
        public string $edition = '',
        public string $entity = '',
        public ?\DateTimeInterface $permissionsCheckedAt = null,
    ) {
    }

    /** Null while unknown. */
    public function meets(CapabilityNeed $need): ?bool
    {
        $value = ($need->kind === CapabilityNeed::SETTING ? $this->settings : $this->permissions)[$need->key] ?? null;

        return is_bool($value) ? $value : null;
    }
}
