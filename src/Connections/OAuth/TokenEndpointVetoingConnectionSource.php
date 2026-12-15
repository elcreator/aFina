<?php

namespace Elcreator\aFina\Connections\OAuth;

use Elcreator\aFina\Connections\Connection;

/**
 * An {@see OAuthConnectionSource} that judges a new grant knowing which token endpoint it came from, for a profile
 * with {@see OAuthProfile::$tokenEndpoint}: such as refusing a grant of another data centre than the connection's
 * organization lives in. Asked under the same lock and at the same point as {@see GrantVetoingConnectionSource},
 * and instead of it when a source implements both. A refused grant is dropped and the stored grant stays.
 */
interface TokenEndpointVetoingConnectionSource extends OAuthConnectionSource
{
    /**
     * Null accepts the grant; a short reason refuses it (a translation key of the package or plain text, no secrets).
     * Local only: never call the service here.
     *
     * @param array<string, string> $claims the claims the profile asked for, unverified hints (OAuthGrant::$claims)
     * @param ?string $tokenUrl the token URL the redirect back picked from the listed hosts, which is stored with the
     *        grant; null when it picked none and the profile's own `tokenUrl` was used
     */
    public function acceptGrantFrom(Connection $connection, array $claims, ?string $tokenUrl): ?string;
}
