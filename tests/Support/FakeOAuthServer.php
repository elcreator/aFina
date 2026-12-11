<?php

namespace AfinaTests\OAuth;

use Carbon\Carbon;
use Elcreator\aFina\Connections\OAuth\Hybrid\HybridOAuthClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/**
 * An OAuth 2 authorization server in the test process, behind the Illuminate HTTP client fake: the authorize page
 * (authorize() plays the owner approving), the token endpoint (authorization code with or without PKCE, refresh with
 * or without rotation), dynamic client registration and revocation. Codes live 5 minutes on the Carbon clock.
 * Every call is journaled with the client authentication used; faults are injected per endpoint.
 */
final class FakeOAuthServer
{
    public const BASE = 'https://auth.provider.test';
    public const AUTHORIZE = self::BASE . '/oauth/authorize';
    public const TOKEN = self::BASE . '/oauth/token';
    public const REGISTER = self::BASE . '/oauth/register';
    public const REVOKE = self::BASE . '/oauth/revoke';

    /** @var array<string, array{secret: string, redirects: list<string>, refused: bool}> */
    public array $clients = [];

    /** @var array<string, array<string, mixed>> */
    public array $codes = [];

    /** @var array<string, array{client: string, revoked: bool}> */
    public array $refreshTokens = [];

    /** @var list<array{path: string, body: array<string, mixed>, auth: ?string, headers: array<string, mixed>, status: int}> */
    public array $journal = [];

    /** @var ?callable Called when a revoke request arrives. */
    public $onRevoke = null;

    public bool $requirePkce = false;

    public bool $rotate = false;

    /** Whether a code exchange answers a refresh token at all. */
    public bool $issueRefresh = true;

    public ?string $resource = null;

    /** Claims of a JWT access token; null issues opaque tokens. */
    public ?array $jwtClaims = null;

    public int $ttl = 3600;

    /** Runs once at the next code exchange, before it is answered: a concurrent change while the exchange is in flight. */
    public ?\Closure $duringExchange = null;

    /** @var array<string, list<array{0: int, 1: array<string, mixed>}|string>> */
    private array $faults = [];

    private int $seq = 0;

    public function attach(Factory $http): Factory
    {
        $http->fake(fn (Request $request) => $this->handle($request));

        return $http;
    }

    public function client(string $id, string $secret, array $redirects = []): self
    {
        $this->clients[$id] = ['secret' => $secret, 'redirects' => $redirects, 'refused' => false];

        return $this;
    }

    /** The answer to the next call of the endpoint: [status, body], or 'network' for a failed connection. */
    public function inject(string $path, int|string $status, array $body = []): self
    {
        $this->faults[$path][] = $status === 'network' ? 'network' : [(int) $status, $body];

        return $this;
    }

    /** The owner revoked access: every refresh token is refused from now on. */
    public function revokeAll(): self
    {
        foreach ($this->refreshTokens as $token => $grant) {
            $this->refreshTokens[$token]['revoked'] = true;
        }

        return $this;
    }

    /**
     * The owner approves on the authorize page: the query the provider sends the browser back with.
     *
     * @return array<string, string>
     */
    public function authorize(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $client = $this->clients[$q['client_id'] ?? ''] ?? null;

        if (!str_starts_with($url, self::AUTHORIZE . '?') || ($q['response_type'] ?? '') !== 'code' || $client === null) {
            return ['error' => 'invalid_request', 'state' => (string) ($q['state'] ?? '')];
        }

        if ($client['redirects'] !== [] && !in_array($q['redirect_uri'] ?? '', $client['redirects'], true)) {
            return ['error' => 'invalid_request', 'state' => (string) ($q['state'] ?? '')];
        }

        if ($this->requirePkce && (($q['code_challenge_method'] ?? '') !== 'S256' || ($q['code_challenge'] ?? '') === '')) {
            return ['error' => 'invalid_request', 'error_description' => 'pkce required', 'state' => (string) ($q['state'] ?? '')];
        }

        $code = 'fake-code-' . (++$this->seq) . '-' . bin2hex(random_bytes(6));
        $this->codes[$code] = [
            'client' => $q['client_id'], 'redirect' => $q['redirect_uri'] ?? '', 'challenge' => $q['code_challenge'] ?? null,
            'resource' => $q['resource'] ?? null, 'scope' => $q['scope'] ?? '', 'issued' => Carbon::now()->getTimestamp(), 'used' => false,
        ];

        return ['code' => $code, 'state' => (string) ($q['state'] ?? '')];
    }

    /** @return list<array<string, mixed>> */
    public function calls(string $path = ''): array
    {
        return array_values(array_filter($this->journal, static fn (array $c) => $path === '' || $c['path'] === $path));
    }

    /** Claims of a token this server issued. */
    public static function claimsOf(string $token): array
    {
        return HybridOAuthClient::jwtClaims($token);
    }

    private function handle(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $body = $request->data();
        $auth = null;
        [$clientId, $secret] = [null, null];
        $header = $request->header('Authorization')[0] ?? '';

        if (str_starts_with($header, 'Basic ')) {
            $auth = 'basic';
            [$clientId, $secret] = array_map('urldecode', explode(':', (string) base64_decode(substr($header, 6)), 2) + [1 => '']);
        } elseif (isset($body['client_secret'])) {
            $auth = 'post';
            [$clientId, $secret] = [(string) ($body['client_id'] ?? ''), (string) $body['client_secret']];
        }

        if ($path === '/oauth/token' && ($body['grant_type'] ?? '') === 'authorization_code' && $this->duringExchange !== null) {
            [$during, $this->duringExchange] = [$this->duringExchange, null];
            $during();
        }

        $fault = isset($this->faults[$path]) && $this->faults[$path] !== [] ? array_shift($this->faults[$path]) : null;

        if ($fault === 'network') {
            $this->journal[] = ['path' => $path, 'body' => $body, 'auth' => $auth, 'headers' => $request->headers(), 'status' => 0];

            return Factory::failedConnection();
        }

        [$status, $answer] = $fault ?? match ($path) {
            '/oauth/token' => $this->token($body, $clientId, $secret),
            '/oauth/register' => $this->register($body),
            '/oauth/revoke' => $this->revoke($body, $clientId, $secret),
            default => [404, ['error' => 'not_found']],
        };

        $this->journal[] = ['path' => $path, 'body' => $body, 'auth' => $auth, 'headers' => $request->headers(), 'status' => $status];

        return Factory::response(json_encode($answer), $status, ['Content-Type' => 'application/json']);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function token(array $body, ?string $clientId, ?string $secret): array
    {
        $client = $this->clients[(string) $clientId] ?? null;

        if ($client === null || !hash_equals($client['secret'], (string) $secret) || $client['refused']) {
            return [401, ['error' => 'invalid_client']];
        }

        if ($this->resource !== null && ($body['resource'] ?? null) !== $this->resource) {
            return [400, ['error' => 'invalid_target']];
        }

        if (($body['grant_type'] ?? '') === 'authorization_code') {
            $code = $this->codes[(string) ($body['code'] ?? '')] ?? null;

            if ($code === null || $code['used'] || $code['client'] !== $clientId || $code['redirect'] !== ($body['redirect_uri'] ?? null)
                || Carbon::now()->getTimestamp() - $code['issued'] > 300) {
                return [400, ['error' => 'invalid_grant']];
            }

            $verifier = (string) ($body['code_verifier'] ?? '');
            $expected = $code['challenge'] === null ? null : $code['challenge'];
            $actual = $verifier === '' ? null : rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            if ($expected !== $actual || ($this->requirePkce && $expected === null)) {
                return [400, ['error' => 'invalid_grant', 'error_description' => 'pkce mismatch']];
            }

            $this->codes[(string) $body['code']]['used'] = true;

            return [200, $this->issue($clientId, $this->issueRefresh)];
        }

        if (($body['grant_type'] ?? '') === 'refresh_token') {
            $grant = $this->refreshTokens[(string) ($body['refresh_token'] ?? '')] ?? null;

            if ($grant === null || $grant['revoked'] || $grant['client'] !== $clientId) {
                return [400, ['error' => 'invalid_grant']];
            }

            if ($this->rotate) {
                $this->refreshTokens[(string) $body['refresh_token']]['revoked'] = true;
            }

            return [200, $this->issue($clientId, $this->rotate)];
        }

        return [400, ['error' => 'unsupported_grant_type']];
    }

    /** @return array<string, mixed> */
    private function issue(string $clientId, bool $withRefresh): array
    {
        $n = ++$this->seq;
        $access = $this->jwtClaims === null
            ? 'fake-access-' . $n . '-' . bin2hex(random_bytes(8))
            : self::b64(json_encode(['alg' => 'none'])) . '.' . self::b64(json_encode($this->jwtClaims + ['jti' => 'j' . $n])) . '.sig' . $n;
        $answer = ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $this->ttl, 'scope' => 'openid offline_access'];

        if ($withRefresh) {
            $refresh = 'fake-refresh-' . $n . '-' . bin2hex(random_bytes(8));
            $this->refreshTokens[$refresh] = ['client' => $clientId, 'revoked' => false];
            $answer['refresh_token'] = $refresh;
        }

        return $answer;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function register(array $body): array
    {
        if (!is_array($body['redirect_uris'] ?? null) || $body['redirect_uris'] === []) {
            return [400, ['error' => 'invalid_redirect_uri']];
        }

        $n = ++$this->seq;
        $id = 'dcr-client-' . $n;
        $secret = 'dcr-secret-' . $n . '-' . bin2hex(random_bytes(8));
        $this->client($id, $secret, $body['redirect_uris']);

        return [201, ['client_id' => $id, 'client_secret' => $secret, 'redirect_uris' => $body['redirect_uris']]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function revoke(array $body, ?string $clientId, ?string $secret): array
    {
        if ($this->onRevoke !== null) {
            ($this->onRevoke)();
        }

        $client = $this->clients[(string) $clientId] ?? null;

        if ($client === null || !hash_equals($client['secret'], (string) $secret)) {
            return [401, ['error' => 'invalid_client']];
        }

        if (isset($this->refreshTokens[(string) ($body['token'] ?? '')])) {
            $this->refreshTokens[(string) $body['token']]['revoked'] = true;
        }

        return [200, []];
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
