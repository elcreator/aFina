<?php

namespace Elcreator\aFina\Connections\OAuth;

use Elcreator\aFina\Connections\Connection;

/**
 * An {@see OAuthConnectionSource} that checks a new grant against the service before aFina stores it, such as whether
 * the new login still reaches the organization the connection is bound to. Asked right after the code exchange,
 * outside the connection's lock, so it may call the service with the new grant. A refused grant is revoked (best
 * effort) and dropped; the stored grant and the connection's status stay as they were. Optional: other OAuth sources
 * are never asked. A local judgement under the lock belongs in {@see GrantVetoingConnectionSource}.
 */
interface GrantVerifyingConnectionSource extends OAuthConnectionSource
{
    /**
     * Null accepts the grant; a short reason refuses it (a translation key of the package or plain text, no secrets).
     * An exception refuses it too.
     *
     * @param ?string $tokenUrl the token URL the redirect back picked ({@see OAuthProfile::$tokenEndpoint}); null when
     *        the profile's own `tokenUrl` was used
     */
    public function verifyGrant(Connection $connection, OAuthGrant $grant, ?string $tokenUrl): ?string;
}
