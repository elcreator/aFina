<?php

namespace Elcreator\aFina\Connections\OAuth;

/**
 * How a provider's connections are authorized with OAuth 2 (authorization code flow), as its package declares it
 * through {@see OAuthConnectionSource::oauthProfile()}. Facts about the provider, no secrets: the client comes from
 * the connection's credentials (`client_id` and `client_secret`, which the package declares as secret fields) or,
 * with `registration`, from dynamic client registration (RFC 7591) that aFina runs once per connection.
 *
 * - `pkce`: `required` or `supported` sends an S256 challenge (supported ones get it too), `none` sends none.
 * - `clientAuth`: `basic` (HTTP Basic) or `post` (client id and secret in the form body) at the token endpoint.
 * - `rotatesRefreshToken`: whether a refresh answers a new refresh token that replaces the old one. With rotation a
 *   refresh is refused inside an open database transaction, whose rollback would lose the new refresh token.
 * - `claims`: claim names read from the access token (and an `id_token`) when it is a JWT, without checking its
 *   signature; `fields`: extra members of the token answer to keep. Both are hints for the package
 *   ({@see OAuthTokens::claims()}), never proof of anything.
 * - `headers`: extra headers of the calls to the token, registration and revocation endpoints, such as a User-Agent.
 * - `tokenEndpoint`: a parameter of the redirect back that picks the token endpoint (and revocation endpoint) of the
 *   grant among listed hosts ({@see OAuthEndpointChoice}); `tokenUrl` and `revokeUrl` then serve grants without it.
 */
final readonly class OAuthProfile
{
    public const PKCE_REQUIRED = 'required';
    public const PKCE_SUPPORTED = 'supported';
    public const PKCE_NONE = 'none';

    public const CLIENT_BASIC = 'basic';
    public const CLIENT_POST = 'post';

    /**
     * @param list<string> $scopes
     * @param list<string> $claims
     * @param list<string> $fields
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $authorizeUrl,
        public string $tokenUrl,
        public ?string $revokeUrl = null,
        public array $scopes = [],
        public ?string $resource = null,
        public string $pkce = self::PKCE_SUPPORTED,
        public string $clientAuth = self::CLIENT_BASIC,
        public bool $rotatesRefreshToken = false,
        public ?OAuthRegistration $registration = null,
        public array $claims = [],
        public array $fields = [],
        public array $headers = [],
        public ?OAuthEndpointChoice $tokenEndpoint = null,
    ) {
        foreach (['authorizeUrl' => $authorizeUrl, 'tokenUrl' => $tokenUrl, 'revokeUrl' => $revokeUrl ?? 'https://x', 'resource' => $resource ?? 'https://x'] as $name => $url) {
            if (!self::isUrl($url)) {
                throw new \InvalidArgumentException("OAuthProfile: {$name} is not an http(s) URL.");
            }
        }

        if (!in_array($pkce, [self::PKCE_REQUIRED, self::PKCE_SUPPORTED, self::PKCE_NONE], true)) {
            throw new \InvalidArgumentException('OAuthProfile: pkce is required, supported or none.');
        }

        if (!in_array($clientAuth, [self::CLIENT_BASIC, self::CLIENT_POST], true)) {
            throw new \InvalidArgumentException('OAuthProfile: clientAuth is basic or post.');
        }

        foreach ([...$scopes, ...$claims, ...$fields] as $name) {
            if (!is_string($name) || preg_match('/^[\x21\x23-\x5B\x5D-\x7E]{1,128}$/D', $name) !== 1) {
                throw new \InvalidArgumentException('OAuthProfile: scopes, claims and fields are short names without spaces.');
            }
        }

        foreach ($headers as $name => $value) {
            if (!is_string($name) || preg_match('/^[A-Za-z0-9-]{1,64}$/D', $name) !== 1 || strcasecmp($name, 'Authorization') === 0
                || !is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new \InvalidArgumentException('OAuthProfile: headers are plain names and values, never Authorization.');
            }
        }
    }

    /** This profile with the token (and, if declared, revocation) endpoint of a listed host of `tokenEndpoint`. */
    public function withTokenHost(string $host): self
    {
        $choice = $this->tokenEndpoint;

        if ($choice === null || !in_array($host, $choice->hosts, true)) {
            throw new \InvalidArgumentException('OAuthProfile: the host is not one of the token endpoint choice.');
        }

        return new self($this->authorizeUrl, $choice->tokenUrl($host), $choice->revokeUrl($host) ?? $this->revokeUrl, $this->scopes, $this->resource,
            $this->pkce, $this->clientAuth, $this->rotatesRefreshToken, $this->registration, $this->claims, $this->fields, $this->headers, $choice);
    }

    /**
     * The profile a stored grant is refreshed and revoked with: the token URL stored with it when it is still one of
     * the listed hosts, otherwise this profile as declared.
     *
     * @param array<string, string> $credentials
     */
    public function forGrant(array $credentials): self
    {
        $host = $this->tokenEndpoint?->hostOfTokenUrl((string) ($credentials[OAuthCredentials::TOKEN_URL] ?? ''));

        return $host === null ? $this : $this->withTokenHost($host);
    }

    public function usesPkce(): bool
    {
        return $this->pkce !== self::PKCE_NONE;
    }

    public static function isUrl(string $url): bool
    {
        return preg_match('~^https?://[^\s/?#]+(?:[/?#]\S*)?$~iD', $url) === 1;
    }
}
