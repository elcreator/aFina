<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Jcs;

/**
 * One entity of an external service. The same id in another organization, connection or environment is another
 * entity; scopes never fall back to each other.
 */
final readonly class EntityIdentity
{
    /**
     * @param string $provider the service, such as `zoho`
     * @param string $environment `live` or `test`
     * @param string $organization the tenant as the service names it, such as its organization id; '' when it has none
     * @param string $entityType such as `invoice`
     * @param string $stableId an id the service never gives to another entity; not a number a person can edit
     */
    public function __construct(
        public string $provider,
        public string $environment,
        public string $entityType,
        public string $stableId,
        public string $connectionId = '',
        public string $organization = '',
    ) {
        if (preg_match(DocumentChange::PROVIDER, $provider) !== 1 || !in_array($environment, ['live', 'test'], true) || preg_match(DocumentChange::CODE, $entityType) !== 1
            || !EventValidator::boundedString($stableId, 1, 191) || strlen($connectionId) > 36 || !EventValidator::boundedString($organization, 0, 64)) {
            throw new \InvalidArgumentException('An entity has a lowercase provider, the environment live or test, a lowercase entity type, a stable id of 1 to 191 characters, '
                . 'a connection id of at most 36 and an organization of at most 64.');
        }
    }

    /** The key of the entity; ids differ also by letter case alone. */
    public function hash(): string
    {
        return hash('sha256', Jcs::encode([$this->provider, $this->connectionId, $this->environment, $this->organization, $this->entityType, $this->stableId]));
    }

    /** @return array{provider: string, connection_id: string, environment: string, organization: string, entity_type: string, stable_id: string} */
    public function toArray(): array
    {
        return ['provider' => $this->provider, 'connection_id' => $this->connectionId, 'environment' => $this->environment, 'organization' => $this->organization,
            'entity_type' => $this->entityType, 'stable_id' => $this->stableId];
    }
}
