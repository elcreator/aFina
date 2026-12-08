<?php

namespace Elcreator\aFina\Connections\OAuth\Hybrid;

use Elcreator\aFina\Connections\OAuth\OAuthClient;
use Elcreator\aFina\Connections\OAuth\OAuthException;
use Elcreator\aFina\Connections\OAuth\OAuthGrant;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Hybridauth\Exception\ExceptionInterface;
use Hybridauth\Exception\InvalidApplicationCredentialsException;
use Hybridauth\Exception\InvalidArgumentException;
use Illuminate\Http\Client\Factory;

/**
 * {@see OAuthClient} on `elcreator/hybridauth`: its OAuth 2 adapter builds the authorize URL (state, PKCE S256),
 * exchanges the code and refreshes, through {@see ConnectionAdapter}. Registration and revocation, which hybridauth
 * does not have, are plain calls through the same HTTP client.
 *
 * A failure is classified from the HTTP status and the OAuth `error` of the answer, never from hybridauth's
 * exception text, which carries the raw answer.
 */
final class HybridOAuthClient implements OAuthClient
{
    public function __construct(private readonly Factory $http, private readonly int $timeout = 20)
    {
    }

    public function authorizationRequest(OAuthProfile $profile, string $clientId, string $clientSecret, string $redirectUri, string $state): array
    {
        $http = $this->transport();

        return $this->attempt($http, fn () => ConnectionAdapter::for($profile, $clientId, $clientSecret, $redirectUri, $http)->authorizationRequest($state));
    }

    public function exchangeCode(OAuthProfile $profile, string $clientId, string $clientSecret, string $redirectUri, string $code, ?string $verifier): OAuthGrant
    {
        $http = $this->transport();
        $answer = $this->attempt($http, fn () => ConnectionAdapter::for($profile, $clientId, $clientSecret, $redirectUri, $http)->exchange($code, $verifier));

        return self::grant($profile, $answer);
    }

    public function refresh(OAuthProfile $profile, string $clientId, string $clientSecret, string $refreshToken): OAuthGrant
    {
        $http = $this->transport();
        // No redirect URI is sent with a refresh; hybridauth only wants a valid one.
        $answer = $this->attempt($http, fn () => ConnectionAdapter::for($profile, $clientId, $clientSecret, $profile->tokenUrl, $http)->refreshWith($refreshToken));

        return self::grant($profile, $answer);
    }

    public function register(OAuthProfile $profile, string $redirectUri): array
    {
        $registration = $profile->registration ?? throw new OAuthException(OAuthException::CONFIGURATION);
        $http = $this->transport();
        $http->request($registration->endpoint, 'POST', $registration->body($redirectUri, $profile->clientAuth), $profile->headers + ['Content-Type' => 'application/json']);
        $status = (int) $http->getResponseHttpCode();

        if ($http->getResponseClientError() !== null || $status < 200 || $status > 299) {
            throw self::failure($http);
        }

        $data = json_decode((string) $http->getResponseBody(), true);
        $id = is_array($data) && is_string($data['client_id'] ?? null) ? trim($data['client_id']) : '';
        $secret = is_array($data) && is_string($data['client_secret'] ?? null) ? $data['client_secret'] : '';

        if ($id === '' || $secret === '' || strlen($id) > 512 || strlen($secret) > 2048) {
            throw new OAuthException(OAuthException::INVALID_RESPONSE, null, $status);
        }

        return [$id, $secret];
    }

    public function revoke(OAuthProfile $profile, string $clientId, string $clientSecret, string $token, string $hint): void
    {
        if ($profile->revokeUrl === null) {
            return;
        }

        $http = $this->transport();
        $body = ['token' => $token, 'token_type_hint' => $hint];
        $headers = $profile->headers;

        if ($profile->clientAuth === OAuthProfile::CLIENT_POST) {
            $body += ['client_id' => $clientId, 'client_secret' => $clientSecret];
        } else {
            $headers['Authorization'] = 'Basic ' . base64_encode(urlencode($clientId) . ':' . urlencode($clientSecret));
        }

        $http->request($profile->revokeUrl, 'POST', $body, $headers);
        $status = (int) $http->getResponseHttpCode();

        if ($http->getResponseClientError() !== null || $status < 200 || $status > 299) {
            throw self::failure($http);
        }
    }

    private function transport(): IlluminateHttpClient
    {
        return new IlluminateHttpClient($this->http, $this->timeout);
    }

    /**
     * @template T
     * @param \Closure(): T $step
     * @return T
     */
    private function attempt(IlluminateHttpClient $http, \Closure $step): mixed
    {
        try {
            return $step();
        } catch (InvalidApplicationCredentialsException|InvalidArgumentException $e) {
            // Thrown before anything is sent: no client, a callback that is no URL, or no PKCE verifier.
            if ($http->getResponseHttpCode() === 0 && $http->getResponseClientError() === null) {
                throw new OAuthException($e instanceof InvalidApplicationCredentialsException ? OAuthException::CONFIGURATION : OAuthException::REJECTED);
            }

            throw self::failure($http);
        } catch (ExceptionInterface) {
            throw self::failure($http);
        }
    }

    /** What the last answer means, from its status and OAuth error only. */
    private static function failure(IlluminateHttpClient $http): OAuthException
    {
        if ($http->getResponseClientError() !== null) {
            return new OAuthException(OAuthException::UNREACHABLE);
        }

        $status = (int) $http->getResponseHttpCode();

        if ($status >= 200 && $status < 300) {
            return new OAuthException(OAuthException::INVALID_RESPONSE, null, $status);
        }

        $body = (string) $http->getResponseBody();
        $data = json_decode($body, true);

        if (!is_array($data)) {
            parse_str($body, $data);
        }

        $error = OAuthException::code($data['error'] ?? null);
        $description = OAuthException::code($data['error_description'] ?? null);

        if ($description === 'connection_revoked') {
            return new OAuthException(OAuthException::REFUSED, $description, $status);
        }

        if (in_array($error, OAuthException::REFUSALS, true) || $status === 401) {
            return new OAuthException(OAuthException::REFUSED, $error ?? 'unauthorized', $status);
        }

        if ($status === 429 || $status >= 500 || $status === 0) {
            return new OAuthException(OAuthException::UNREACHABLE, $error, $status);
        }

        return new OAuthException(OAuthException::REJECTED, $error, $status);
    }

    /** @param array<string, mixed> $answer */
    private static function grant(OAuthProfile $profile, array $answer): OAuthGrant
    {
        $access = is_string($answer['access_token'] ?? null) ? $answer['access_token'] : '';
        $refresh = is_string($answer['refresh_token'] ?? null) && $answer['refresh_token'] !== '' ? $answer['refresh_token'] : null;
        $expires = $answer['expires_in'] ?? null;
        $scope = $answer['scope'] ?? '';
        $claims = [];

        foreach ($profile->claims as $name) {
            foreach (['access_token', 'id_token'] as $token) {
                $value = self::jwtClaims(is_string($answer[$token] ?? null) ? $answer[$token] : '')[$name] ?? null;

                if ($value !== null && !isset($claims[$name])) {
                    $claims[$name] = self::text($value);
                }
            }
        }

        foreach ($profile->fields as $name) {
            if (isset($answer[$name]) && !isset($claims[$name])) {
                $claims[$name] = self::text($answer[$name]);
            }
        }

        return new OAuthGrant(
            $access,
            $refresh,
            is_numeric($expires) && (int) $expires > 0 ? (int) $expires : null,
            is_array($scope) ? implode(' ', array_filter($scope, 'is_string')) : (is_string($scope) ? $scope : ''),
            array_filter($claims, static fn (string $v) => $v !== ''),
        );
    }

    /**
     * The payload of a JWT, unverified: only a hint (such as the organization the user chose).
     *
     * @return array<string, mixed>
     */
    public static function jwtClaims(string $token): array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3 || strlen($parts[1]) > 16384) {
            return [];
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/') . str_repeat('=', (4 - strlen($parts[1]) % 4) % 4), true);
        $claims = $payload === false ? null : json_decode($payload, true);

        return is_array($claims) ? $claims : [];
    }

    private static function text(mixed $value): string
    {
        $text = is_scalar($value) ? (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value) : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return mb_substr($text, 0, 512);
    }
}
