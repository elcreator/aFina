<?php

namespace Elcreator\aFina\Connectors;

use Elcreator\aFina\Connections\ConnectionInterface;

interface ConnectorInterface
{
    /** Account-specific features; may only narrow what the manifest declares. @return list<string> */
    public function capabilities(ConnectionInterface $connection): array;

    /** Read-only health probe. @return array<string, mixed> */
    public function health(ConnectionInterface $connection): array;
}
