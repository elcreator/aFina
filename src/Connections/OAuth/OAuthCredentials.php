<?php

namespace Elcreator\aFina\Connections\OAuth;

use Carbon\Carbon;

/**
 * The credential keys aFina writes for an OAuth connection, next to the secrets its package declares. They are
 * written by {@see \Elcreator\aFina\Connections\ConnectionRepository::replaceOAuthCredentials()}, which leaves
 * `credentials_revision` alone, so a manager's form opened before a token refresh still saves; and they are never
 * listed as stored secrets of the connection. A package's schema must not declare any of them.
 *
 * - the grant: `access_token`, `refresh_token`, `expires_at` (unix seconds, empty when the provider said nothing),
 *   `oauth_issued_at` (unix seconds the provider issued the access token, to know its lifetime),
 *   `grant_client` (a short hash of the client the grant was issued to: a grant of another client counts as none),
 *   `oauth_scope` and `oauth_claims` (JSON of the claims and fields the profile asks for), `oauth_token_url` (the
 *   token endpoint the redirect back picked, {@see OAuthProfile::$tokenEndpoint}; absent for the profile's own);
 * - the registered client (dynamic client registration only): `oauth_client_id`, `oauth_client_secret` and
 *   `oauth_client_redirect` (a hash of the redirect URI it was registered for; for a declared client, of the redirect
 *   URI its last connect used).
 */
final class OAuthCredentials
{
    public const ACCESS_TOKEN = 'access_token';
    public const REFRESH_TOKEN = 'refresh_token';
    public const EXPIRES_AT = 'expires_at';
    public const GRANT_CLIENT = 'grant_client';
    public const SCOPE = 'oauth_scope';
    public const CLAIMS = 'oauth_claims';
    public const ISSUED_AT = 'oauth_issued_at';
    public const TOKEN_URL = 'oauth_token_url';

    public const CLIENT_ID = 'oauth_client_id';
    public const CLIENT_SECRET = 'oauth_client_secret';
    public const CLIENT_REDIRECT = 'oauth_client_redirect';

    /** The client a package declares as secret fields, when the profile has no registration. */
    public const DECLARED_CLIENT_ID = 'client_id';
    public const DECLARED_CLIENT_SECRET = 'client_secret';

    public const GRANT = [self::ACCESS_TOKEN, self::REFRESH_TOKEN, self::EXPIRES_AT, self::GRANT_CLIENT, self::SCOPE, self::CLAIMS, self::ISSUED_AT, self::TOKEN_URL];

    public const KEYS = [...self::GRANT, self::CLIENT_ID, self::CLIENT_SECRET, self::CLIENT_REDIRECT];

    /** Which client a grant belongs to, without storing its id twice. */
    public static function clientHash(string $clientId): string
    {
        return substr(hash('sha256', 'afina-oauth-client:' . trim($clientId)), 0, 16);
    }

    public static function redirectHash(string $redirectUri): string
    {
        return hash('sha256', 'afina-oauth-redirect:' . $redirectUri);
    }

    /**
     * The client the connection authorizes with: the registered one with a registration, else the declared one.
     *
     * @param array<string, string> $credentials
     * @return array{0: string, 1: string} client id and secret, empty when not stored
     */
    public static function client(OAuthProfile $profile, array $credentials): array
    {
        [$id, $secret] = $profile->registration !== null
            ? [self::CLIENT_ID, self::CLIENT_SECRET]
            : [self::DECLARED_CLIENT_ID, self::DECLARED_CLIENT_SECRET];

        return [trim((string) ($credentials[$id] ?? '')), (string) ($credentials[$secret] ?? '')];
    }

    /**
     * Whether the credentials hold a grant of the connection's current client.
     *
     * @param array<string, string> $credentials
     */
    public static function connected(OAuthProfile $profile, array $credentials): bool
    {
        [$clientId] = self::client($profile, $credentials);
        $grant = (string) ($credentials[self::GRANT_CLIENT] ?? '');

        return $clientId !== '' && $grant !== '' && hash_equals(self::clientHash($clientId), $grant)
            && (($credentials[self::REFRESH_TOKEN] ?? '') !== '' || ($credentials[self::ACCESS_TOKEN] ?? '') !== '');
    }

    /**
     * The credentials update that stores a grant; a missing refresh token keeps the stored one when $keepRefresh.
     * $issuedAt is when the provider answered (unix seconds), now when null.
     *
     * @return array<string, ?string>
     */
    public static function grantUpdate(OAuthGrant $grant, string $clientId, ?int $expiresAt, bool $keepRefresh, ?int $issuedAt = null): array
    {
        $update = [
            self::ACCESS_TOKEN => $grant->accessToken,
            self::EXPIRES_AT => $expiresAt === null ? null : (string) $expiresAt,
            self::ISSUED_AT => $expiresAt === null ? null : (string) ($issuedAt ?? Carbon::now()->getTimestamp()),
            self::GRANT_CLIENT => self::clientHash($clientId),
            self::SCOPE => $grant->scope === '' ? null : $grant->scope,
            self::CLAIMS => $grant->claims === [] ? null : json_encode($grant->claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];

        if ($grant->refreshToken !== null) {
            $update[self::REFRESH_TOKEN] = $grant->refreshToken;
        } elseif (!$keepRefresh) {
            $update[self::REFRESH_TOKEN] = null;
        }

        return $update;
    }

    /** @return array<string, null> the update that removes the grant (the registered client stays) */
    public static function cleared(): array
    {
        return array_fill_keys(self::GRANT, null);
    }
}
