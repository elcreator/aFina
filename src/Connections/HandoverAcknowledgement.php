<?php

namespace Elcreator\aFina\Connections;

/**
 * The hosted side's confirmation of one switch: it has stopped (or is ready to
 * take over) polling and commands for exactly this connection, target state and
 * revision. Built by the transport adapter from a verified service answer; the
 * kernel checks that it matches, not how it was obtained.
 */
final readonly class HandoverAcknowledgement
{
    /** @param string $reference the service's receipt id, for the operator's audit trail */
    public function __construct(
        public string $connectionId,
        public int $revision,
        public string $syncMode,
        public string $pollingOwner,
        public string $reference = '',
    ) {
        SyncModeSwitch::validate($syncMode, $pollingOwner);
    }

    public function matches(SyncModeSwitch $switch): bool
    {
        return $this->connectionId === $switch->connectionId
            && $this->revision === $switch->expectedRevision
            && $this->syncMode === $switch->syncMode
            && $this->pollingOwner === $switch->pollingOwner;
    }
}
