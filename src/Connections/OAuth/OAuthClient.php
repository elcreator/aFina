<?php

namespace Elcreator\aFina\Connections\OAuth;

/**
 * The OAuth 2 protocol steps aFina needs, without redirects, sessions or storage of their own: the authorization
 * request URL, the code exchange, the refresh, dynamic client registration and token revocation. The bound
 * implementation is {@see Hybrid\HybridOAuthClient} on the `elcreator/hybridauth` library.
 *
 * Every failure is an {@see OAuthException} (refused, unreachable, invalid_response, rejected or configuration),
 * never the provider's text.
 */
interface OAuthClient
{
    /**
     * The authorize URL for the state, and the PKCE verifier to keep with the state (null without PKCE).
     *
     * @return array{url: string, verifier: ?string}
     */
    public function authorizationRequest(OAuthProfile $profile, string $clientId, string $clientSecret, string $redirectUri, string $state): array;

    public function exchangeCode(OAuthProfile $profile, string $clientId, string $clientSecret, string $redirectUri, string $code, ?string $verifier): OAuthGrant;

    /** A new access token; the grant's refresh token is null when the provider sent none. */
    public function refresh(OAuthProfile $profile, string $clientId, string $clientSecret, string $refreshToken): OAuthGrant;

    /**
     * Registers a client for the redirect URI (the profile's registration).
     *
     * @return array{0: string, 1: string} client id and secret
     */
    public function register(OAuthProfile $profile, string $redirectUri): array;

    /** Revokes a token at the profile's revocation endpoint (RFC 7009); $hint is `refresh_token` or `access_token`. */
    public function revoke(OAuthProfile $profile, string $clientId, string $clientSecret, string $token, string $hint): void;
}
