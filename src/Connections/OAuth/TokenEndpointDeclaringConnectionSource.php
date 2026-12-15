<?php

namespace Elcreator\aFina\Connections\OAuth;

/**
 * An {@see OAuthConnectionSource} whose profiles let the redirect back pick the token endpoint
 * ({@see OAuthProfile::$tokenEndpoint}). The public callback bounce knows no connection, so it asks every registered
 * source for these choices and passes on their parameters, besides the standard OAuth ones; nothing else is passed
 * on. A profile's `tokenEndpoint` whose parameter is not declared here never reaches the module route through the
 * bounce, and the connect falls back to the profile's own token URL.
 */
interface TokenEndpointDeclaringConnectionSource extends OAuthConnectionSource
{
    /**
     * Every endpoint choice this source's profiles may use, the same for every connection. Local only.
     *
     * @return list<OAuthEndpointChoice>
     */
    public function tokenEndpointChoices(): array;
}
