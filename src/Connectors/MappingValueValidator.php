<?php

namespace Elcreator\aFina\Connectors;

use Elcreator\aFina\Connections\ConnectionInterface;

/**
 * Optional contract of a connector class (its manifest's `connectorClass`): checks a mapping value
 * before the manager or `afina.mapping.save` stores it. Without it every value is stored as typed.
 *
 * It may read the connected service, never write to it. A domain the connector does not check
 * answers {@see MappingCheck::valid()}. A service it cannot reach is an invalid answer (or an
 * exception): the value is then not saved.
 */
interface MappingValueValidator
{
    /** @param mixed $serviceValue the value as it would be stored (JSON already decoded) */
    public function validateMapping(ConnectionInterface $connection, string $domain, string $siteValue, mixed $serviceValue): MappingCheck;
}
