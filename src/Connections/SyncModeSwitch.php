<?php

namespace Elcreator\aFina\Connections;

/** A requested sync mode and polling owner for one connection, at the revision the caller saw. */
final readonly class SyncModeSwitch
{
    public function __construct(
        public string $connectionId,
        public int $expectedRevision,
        public string $syncMode,
        public string $pollingOwner,
    ) {
        self::validate($syncMode, $pollingOwner);
    }

    /** @throws SyncModeException */
    public static function validate(string $syncMode, string $pollingOwner): void
    {
        if (!in_array($syncMode, [Connection::SYNC_DIRECT, Connection::SYNC_HOSTED], true)) {
            throw new SyncModeException("Unknown sync mode {$syncMode}.");
        }

        if (!in_array($pollingOwner, [Connection::POLL_INSTANCE, Connection::POLL_SERVICE], true)) {
            throw new SyncModeException("Unknown polling owner {$pollingOwner}.");
        }

        // Without a hosted service nobody but the instance can poll.
        if ($syncMode === Connection::SYNC_DIRECT && $pollingOwner !== Connection::POLL_INSTANCE) {
            throw new SyncModeException('Direct mode is polled by the instance only.');
        }
    }
}
