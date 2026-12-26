<?php

namespace Elcreator\aFina\Connectors;

/**
 * Optional contract of a connector class (its manifest's `connectorClass`): names the mapping domains whose value is an
 * accounting decision, such as how a voucher is treated. Only a person saves or deletes such a mapping, in the manager; the
 * agent tools refuse it. Without it an agent may change every mapping of the connector.
 */
interface DeclaresDecisionDomains
{
    /** @return list<string> mapping domains, as they are stored */
    public static function decisionDomains(): array;
}
