<?php

namespace Elcreator\aFina\Connections\OAuth;

use Elcreator\aFina\Connections\Connection;

/**
 * An {@see OAuthConnectionSource} that may refuse a new grant before aFina stores it, such as one the owner approved
 * for another organization than the connection is bound to. A refused grant is dropped and the stored grant stays.
 * Optional: other OAuth sources are never asked.
 */
interface GrantVetoingConnectionSource extends OAuthConnectionSource
{
    /**
     * Null accepts the grant; a short reason refuses it (a translation key of the package or plain text, no secrets).
     * Local only: never call the service here.
     *
     * @param array<string, string> $claims the claims the profile asked for, unverified hints (OAuthGrant::$claims)
     */
    public function acceptGrant(Connection $connection, array $claims): ?string;
}
