<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Delivery\Subject;

/**
 * How a connector lets aFina compare what it exported with what its service has now. Optional: a connector registers
 * one in {@see ReconciliationSources}; without it everything works as before.
 *
 * Every method only reads. Nothing here may create, change, send or void anything, here or in the service.
 *
 * Both sides are told in the fields of schema(), normalized by the connector. What could not be read is
 * Observation::unavailable() or an Unavailable field; only DeletionEvidence makes an entity deleted.
 */
interface ReconciliationSource
{
    /** The provider of its connections and identities, such as `zoho`. */
    public function provider(): string;

    /** The fields an entity type is compared by. @throws \InvalidArgumentException for a type it does not know */
    public function schema(string $entityType): EntitySchema;

    /**
     * The next page of the entities the service changed, from the cursor of the page before; see ScanPage. An entity
     * a page does not name is not deleted.
     */
    public function scan(ScanRequest $request): ScanPage;

    /**
     * The local entities linked to external ones, by stable id; one without a link is left out.
     *
     * @param list<EntityIdentity> $identities all of one scope
     * @return array<string, Subject>
     */
    public function links(array $identities): array;

    /** Reads one entity by its id, with everything the service shows. */
    public function readExternal(EntityIdentity $identity): Observation;

    /** The local entity as it would be exported now. */
    public function readLocal(Subject $local, EntityIdentity $identity): Observation;
}
