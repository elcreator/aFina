<?php

namespace Elcreator\aFina\Connections\OAuth;

/**
 * Dynamic client registration (RFC 7591) of an {@see OAuthProfile}: the registration endpoint and the client metadata
 * the provider wants, such as `client_name` or a provider's own `resources`. aFina adds `redirect_uris` (always its
 * own callback), and `grant_types`, `response_types` and `token_endpoint_auth_method` unless the metadata sets them.
 * The client it gets is kept in the connection's credentials and registered again when the callback URL changes.
 */
final readonly class OAuthRegistration
{
    /** @param array<string, mixed> $metadata JSON-encodable, without secrets */
    public function __construct(public string $endpoint, public array $metadata = [])
    {
        if (!OAuthProfile::isUrl($endpoint)) {
            throw new \InvalidArgumentException('OAuthRegistration: endpoint is not an http(s) URL.');
        }

        if (array_key_exists('redirect_uris', $metadata)) {
            throw new \InvalidArgumentException('OAuthRegistration: redirect_uris is aFina\'s callback; leave it out.');
        }
    }

    /** @return array<string, mixed> the registration request body for the redirect URI */
    public function body(string $redirectUri, string $clientAuth): array
    {
        return ['redirect_uris' => [$redirectUri]] + $this->metadata + [
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $clientAuth === OAuthProfile::CLIENT_POST ? 'client_secret_post' : 'client_secret_basic',
        ];
    }
}
