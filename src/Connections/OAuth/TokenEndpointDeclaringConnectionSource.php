<?php

namespace Elcreator\aFina\Connections\OAuth;

/**
 * An {@see OAuthConnectionSource} whose profiles let the redirect back pick the token endpoint
 * ({@see OAuthProfile::$tokenEndpoint}). The public callback bounce knows no connection, so it asks every registered
 * source for these choices and passes on their parameters, besides the standard OAuth ones; nothing else is passed
 * on. A profile's `tokenEndpoint` whose parameter its source does not declare here is a configuration error: the
 * connect refuses to start (outcome `configuration`, logged).
 */
interface TokenEndpointDeclaringConnectionSource extends OAuthConnectionSource
{
    /**
     * Every endpoint choice this source's profiles may use, the same for every connection. Local only. When it throws,
     * the bounce refuses every redirect back, of any provider, that has a parameter besides the standard OAuth ones.
     *
     * @return list<OAuthEndpointChoice>
     */
    public function tokenEndpointChoices(): array;
}
