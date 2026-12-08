<?php

namespace Elcreator\aFina\Connections\OAuth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionSource;

/**
 * A {@see ConnectionSource} whose connections are authorized with OAuth: the manager shows Connect on their card,
 * aFina runs the authorization code flow through its one callback, keeps the tokens in the connection's credentials
 * and hands out a valid access token ({@see OAuthTokens}). Optional: a source that only implements ConnectionSource
 * is never asked.
 */
interface OAuthConnectionSource extends ConnectionSource
{
    /**
     * The OAuth profile of this connection, or null when it is not authorized with OAuth (another provider of the
     * source, or a connection set to an API key). Local only: never call the service here.
     */
    public function oauthProfile(Connection $connection): ?OAuthProfile;
}
