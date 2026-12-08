<?php

namespace Elcreator\aFina\Connections\OAuth\Hybrid;

use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Hybridauth\Adapter\OAuth2;
use Hybridauth\HttpClient\HttpClientInterface;

/**
 * hybridauth's generic OAuth 2 adapter, cut down to the protocol steps: `authenticate()` (which redirects, reads the
 * request and keeps its data in the PHP session) is never called. Each instance lives for one step with its own
 * {@see MemoryStorage}; aFina keeps the state, the PKCE verifier and the tokens itself. Adds the profile's
 * `resource` (RFC 8707) to the authorize, exchange and refresh requests and its extra headers to the token calls.
 */
final class ConnectionAdapter extends OAuth2
{
    /** @var array<string, mixed> the last token answer, as decoded */
    private array $answer = [];

    public static function for(OAuthProfile $profile, string $clientId, string $clientSecret, string $callback, HttpClientInterface $http): self
    {
        return new self([
            'callback' => $callback,
            'keys' => ['id' => $clientId, 'secret' => $clientSecret],
            'endpoints' => ['authorize_url' => $profile->authorizeUrl, 'access_token_url' => $profile->tokenUrl],
            'scope' => implode(' ', $profile->scopes),
            'pkce' => $profile->usesPkce() ? 'S256' : false,
            'token_endpoint_auth_method' => $profile->clientAuth === OAuthProfile::CLIENT_POST ? 'client_secret_post' : 'client_secret_basic',
            'afina_resource' => $profile->resource,
            'afina_headers' => $profile->headers,
        ], $http, new MemoryStorage(), new SilentLogger());
    }

    protected function initialize()
    {
        parent::initialize();

        $resource = $this->config->get('afina_resource');

        if (is_string($resource) && $resource !== '') {
            $this->AuthorizeUrlParameters['resource'] = $resource;
            $this->tokenExchangeParameters['resource'] = $resource;

            if (is_array($this->tokenRefreshParameters)) {
                $this->tokenRefreshParameters['resource'] = $resource;
            }
        }

        $headers = (array) $this->config->get('afina_headers');
        $this->tokenExchangeHeaders = $headers;
        $this->tokenRefreshHeaders = $headers;
    }

    /**
     * The authorize URL with aFina's state, and the PKCE verifier hybridauth made for it.
     *
     * @return array{url: string, verifier: ?string}
     */
    public function authorizationRequest(string $state): array
    {
        $parameters = array_replace($this->AuthorizeUrlParameters, ['state' => $state]);

        if (($parameters['scope'] ?? '') === '') {
            unset($parameters['scope']);
        }

        $url = $this->getAuthorizeUrl($parameters);
        $verifier = $this->getStoredData('pkce_code_verifier');

        return ['url' => $url, 'verifier' => is_string($verifier) && $verifier !== '' ? $verifier : null];
    }

    /** @return array<string, mixed> the token answer */
    public function exchange(string $code, ?string $verifier): array
    {
        if ($verifier !== null) {
            $this->storeData('pkce_code_verifier', $verifier);
        }

        $this->validateAccessTokenExchange($this->exchangeCodeForAccessToken($code));

        return $this->answer;
    }

    /** @return array<string, mixed> the token answer; it holds a refresh token only when the provider sent one */
    public function refreshWith(string $refreshToken): array
    {
        $this->storeData('refresh_token', $refreshToken);
        $this->initialize();
        $this->refreshAccessToken();

        return $this->answer;
    }

    protected function validateAccessTokenExchange($response)
    {
        $collection = parent::validateAccessTokenExchange($response);
        $this->answer = (array) json_decode((string) json_encode($collection->toArray()), true);

        return $collection;
    }
}
