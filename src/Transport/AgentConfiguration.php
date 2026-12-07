<?php

namespace Elcreator\aFina\Transport;

/** The service's answer to hello. Granted scopes never widen local grants or policy. */
final readonly class AgentConfiguration
{
    /**
     * @param list<string> $features
     * @param list<string> $grantedScopes
     * @param list<mixed> $deprecations
     */
    public function __construct(
        public string $status,
        public string $negotiatedProtocol,
        public array $features,
        public array $grantedScopes,
        public int $configVersionAvailable,
        public array $deprecations,
        public int $keyAgeDays,
        public bool $keyAgeWarning,
    ) {
    }
}
