<?php

namespace Elcreator\aFina\Connections\OAuth;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\SecretMask;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Connecting a connection with the OAuth 2 authorization code flow, for every package that declares an
 * {@see OAuthProfile}, through aFina's one callback.
 *
 * - `start()`: registers the client first where the profile asks for it (once per connection and redirect URI,
 *   single-flight under the row lock), then the authorize URL with a one-time state bound to the connection, the
 *   manager, the redirect URI and the client ({@see OAuthStates}), and the PKCE challenge.
 * - `complete()`: consumes the state, requires the manager of the session to be the one who started and the redirect
 *   URI and the client to be the same, picks the token endpoint where the profile lets the redirect back choose one
 *   among listed hosts ({@see OAuthEndpointChoice}; a value off the list refuses the callback before the code goes
 *   anywhere), exchanges the code, lets the source check the new grant against the service outside the lock
 *   ({@see GrantVerifyingConnectionSource}; a refused grant is revoked and dropped, and so is one whose connection's
 *   binding or settings changed meanwhile), and stores the grant under the
 *   row lock only while that state is still the connection's latest and the connection is not disabled. A refusal or a failure stores nothing,
 *   so a late or denied callback never takes a working connection back. After the write is committed, the
 *   connection is checked through ConnectionManager::test(), which moves it out of `pending_auth` or `needs_reauth`.
 *
 * Neither throws: every outcome is a code. Nothing from the callback's query is echoed or logged.
 */
final class OAuthConnect
{
    public const REDIRECT = 'redirect';
    public const CONNECTED = 'connected';
    public const NOT_FOUND = 'not_found';
    public const DISABLED = 'disabled';
    public const NOT_OAUTH = 'not_oauth';
    public const NO_SITE_URL = 'no_site_url';
    public const MISSING_CLIENT = 'missing_client';
    public const REGISTRATION_FAILED = 'registration_failed';
    public const UNREACHABLE = 'unreachable';
    public const CONFIGURATION = 'configuration';
    public const NO_SESSION = 'no_session';
    public const USER_MISMATCH = 'user_mismatch';
    public const REDIRECT_CHANGED = 'redirect_changed';
    public const ACCESS_DENIED = 'access_denied';
    public const AUTHORIZATION_FAILED = 'authorization_failed';
    public const CODE_REFUSED = 'code_refused';
    public const CLIENT_REFUSED = 'client_refused';
    public const CLIENT_CHANGED = 'client_changed';
    public const GRANT_REFUSED = 'grant_refused';
    public const TOKEN_ENDPOINT_REFUSED = 'token_endpoint_refused';
    public const CONNECTION_CHANGED = 'connection_changed';
    public const FAILED = 'failed';

    /** Every outcome but the redirect, for pages that explain them. */
    public const OUTCOMES = [
        self::CONNECTED, self::NOT_FOUND, self::DISABLED, self::NOT_OAUTH, self::NO_SITE_URL, self::MISSING_CLIENT, self::REGISTRATION_FAILED,
        self::UNREACHABLE, self::CONFIGURATION, self::NO_SESSION, self::USER_MISMATCH, self::REDIRECT_CHANGED, self::ACCESS_DENIED,
        self::AUTHORIZATION_FAILED, self::CODE_REFUSED, self::CLIENT_REFUSED, self::CLIENT_CHANGED, self::GRANT_REFUSED, self::TOKEN_ENDPOINT_REFUSED, self::CONNECTION_CHANGED, self::FAILED,
        OAuthStates::INVALID, OAuthStates::USED, OAuthStates::EXPIRED,
    ];

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly ConnectionManager $manager,
        private readonly OAuthStates $states,
        private readonly OAuthClient $client,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * The authorize URL to send the manager's browser to (outcome `redirect`), or why not.
     *
     * @param ?string $returnUrl the module callback URL on the manager host the connect starts from, for the bounce
     */
    public function start(string $connectionId, int $userId, string $redirectUri, ?string $returnUrl = null): OAuthOutcome
    {
        return $this->guard($connectionId, function () use ($connectionId, $userId, $redirectUri, $returnUrl): OAuthOutcome {
            if ($userId <= 0) {
                return new OAuthOutcome(self::NO_SESSION, $connectionId);
            }

            $connection = $this->connection($connectionId);

            if ($connection === null) {
                return new OAuthOutcome(self::NOT_FOUND);
            }

            $fail = static fn (string $outcome) => new OAuthOutcome($outcome, $connection->id(), $connection->status());

            if ($connection->status() === 'disabled') {
                return $fail(self::DISABLED);
            }

            $profile = $this->manager->oauthProfile($connection);

            if ($profile === null) {
                return $fail(self::NOT_OAUTH);
            }

            // The public bounce would drop an undeclared parameter, so the choice would silently never apply.
            if ($profile->tokenEndpoint !== null && !$this->manager->declaresTokenEndpoint($connection, $profile->tokenEndpoint->param)) {
                throw new ConnectionException("OAuth profile of {$connection->provider()}: the token endpoint parameter "
                    . "'{$profile->tokenEndpoint->param}' is not declared through TokenEndpointDeclaringConnectionSource.");
            }

            if (!OAuthProfile::isUrl($redirectUri)) {
                return $fail(self::NO_SITE_URL);
            }

            $pending = null;

            if ($profile->registration !== null) {
                $pending = $this->register($connection, $profile, $redirectUri);

                if ($pending instanceof OAuthException) {
                    return $fail($pending->reason === OAuthException::UNREACHABLE ? self::UNREACHABLE : self::REGISTRATION_FAILED);
                }
            }

            [$clientId, $secret] = $pending ?? OAuthCredentials::client($profile, $this->connections->credentials($connection->id()));

            if ($clientId === '' || $secret === '') {
                return $fail(self::MISSING_CLIENT);
            }

            $state = OAuthStates::generate();
            $request = $this->client->authorizationRequest($profile, $clientId, $secret, $redirectUri, $state);
            // Under the row lock the callback writes under: a start is ordered before or after a callback's check and write.
            $this->connections->withLock($connection->id(), fn () => $this->states->issue(
                $state, $connection->id(), $userId, $redirectUri, OAuthCredentials::clientHash($clientId), $request['verifier'], $pending, $returnUrl,
            ));

            return new OAuthOutcome(self::REDIRECT, $connection->id(), $connection->status(), $request['url']);
        });
    }

    /**
     * Finishes the connect from the provider's redirect back.
     *
     * @param array<string, mixed> $query the callback's query parameters
     * @param int $sessionUser the signed-in manager of the browser session, 0 for none
     * @param string|list<string> $redirectUri the redirect URI, or each one the connect may have been started with: the
     *        state's hash picks the one the provider was sent with, so a connect started before the default changed ends
     */
    public function complete(array $query, int $sessionUser, string|array $redirectUri, ?string $actorId = null): OAuthOutcome
    {
        return $this->guard(null, fn () => $this->finish($query, $sessionUser, (array) $redirectUri, $actorId ?? 'manager:' . $sessionUser));
    }

    /** @param list<string> $candidates */
    private function finish(array $query, int $sessionUser, array $candidates, string $actorId): OAuthOutcome
    {
        $bound = $this->states->consume(self::param($query, 'state'));

        if (is_string($bound)) {
            return new OAuthOutcome($bound);
        }

        $id = $bound['connection_id'];
        $fail = static fn (string $outcome) => new OAuthOutcome($outcome, $id);

        if ($sessionUser <= 0) {
            return $fail(self::NO_SESSION);
        }

        if ($sessionUser !== $bound['user_id']) {
            return $fail(self::USER_MISMATCH);
        }

        $redirectUri = null;

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && hash_equals($bound['redirect_hash'], OAuthCredentials::redirectHash($candidate))) {
                $redirectUri = $candidate;
                break;
            }
        }

        if ($redirectUri === null) {
            return $fail(self::REDIRECT_CHANGED);
        }

        if (self::param($query, 'error') !== '') {
            return $fail(self::param($query, 'error') === 'access_denied' ? self::ACCESS_DENIED : self::AUTHORIZATION_FAILED);
        }

        $connection = $this->connection($id);

        if ($connection === null) {
            return $fail(self::NOT_FOUND);
        }

        if ($connection->status() === 'disabled') {
            return $fail(self::DISABLED);
        }

        $code = self::param($query, 'code');
        $profile = $this->manager->oauthProfile($connection);

        if ($code === '') {
            return $fail(self::CODE_REFUSED);
        }

        if ($profile === null) {
            return $fail(self::NOT_OAUTH);
        }

        $pending = $bound['pending_client'];
        [$clientId, $secret] = $pending ?? OAuthCredentials::client($profile, $this->connections->credentials($id));

        if ($clientId === '' || $secret === '') {
            return $fail(self::MISSING_CLIENT);
        }

        if (!hash_equals($bound['client_hash'], OAuthCredentials::clientHash($clientId))) {
            return $fail(self::CLIENT_CHANGED);
        }

        // Absent: the profile's own token URL. Present: a listed host or nothing at all, before the code is sent.
        $tokenUrl = null;
        $choice = $profile->tokenEndpoint;

        if ($choice !== null && array_key_exists($choice->param, $query)) {
            $host = is_string($query[$choice->param]) ? $choice->host($query[$choice->param]) : null;

            if ($host === null) {
                return $fail(self::TOKEN_ENDPOINT_REFUSED);
            }

            $profile = $profile->withTokenHost($host);
            $tokenUrl = $profile->tokenUrl;
        }

        try {
            $grant = $this->client->exchangeCode($profile, $clientId, $secret, $redirectUri, $code, $bound['verifier']);
        } catch (OAuthException $e) {
            return $fail(match (true) {
                $e->reason === OAuthException::UNREACHABLE => self::UNREACHABLE,
                $e->reason === OAuthException::REFUSED && in_array($e->oauthError, ['invalid_client', 'unauthorized_client'], true) => self::CLIENT_REFUSED,
                $e->reason === OAuthException::INVALID_RESPONSE, $e->reason === OAuthException::CONFIGURATION => self::FAILED,
                default => self::CODE_REFUSED,
            });
        }

        // expires_in counts from the provider's answer, not from the end of a verification that may take a while.
        $exchangedAt = Carbon::now()->getTimestamp();

        // Outside the lock, since the source may call the service with the new grant; a refusal keeps the stored one.
        // Read again, so a change during the exchange is part of what is verified and later compared.
        $connection = $this->connection($id) ?? $connection;
        $verdict = $this->verify($connection, $grant, $tokenUrl);

        if ($verdict !== null) {
            $this->revokeNew($profile, $clientId, $secret, $grant);

            return new OAuthOutcome(self::GRANT_REFUSED, $id, $connection->status(), detail: $verdict);
        }

        $expiresAt = $grant->expiresIn === null ? null : $exchangedAt + $grant->expiresIn;

        // Every check runs again on the connection under the lock the grant is stored under: a newer connect, a disable,
        // another client or a changed binding while the code was exchanged wins over this callback.
        $refused = $this->connections->withLock($id, function (Connection $current) use ($bound, $connection, $profile, $grant, $expiresAt, $exchangedAt, $pending, $redirectUri, $id, $tokenUrl): ?OAuthOutcome {
            if (!$this->states->latest($bound['id'], $current->id())) {
                return new OAuthOutcome(OAuthStates::USED, $id);
            }

            if ($current->status() === 'disabled') {
                return new OAuthOutcome(self::DISABLED, $id);
            }

            [$clientId] = $pending ?? OAuthCredentials::client($profile, $this->connections->credentials($current->id()));

            if (!hash_equals($bound['client_hash'], OAuthCredentials::clientHash($clientId))) {
                return new OAuthOutcome(self::CLIENT_CHANGED, $id);
            }

            // The grant was verified against $connection; a binding or config changed since then was not checked.
            if (self::verified($connection) !== self::verified($current)) {
                return new OAuthOutcome(self::CONNECTION_CHANGED, $id, $current->status());
            }

            // Before anything is written: a refused grant leaves the stored one working.
            $veto = $this->manager->acceptGrant($current, $grant->claims, $tokenUrl);

            if ($veto !== null) {
                $this->logger->warning('aFina OAuth grant refused', ['connection_id' => $id, 'reason' => \Elcreator\aFina\Security\SecretMask::redact($veto, 200)]);

                return new OAuthOutcome(self::GRANT_REFUSED, $id, $current->status(), detail: $veto);
            }

            // A client registered for this connect replaces the stored one together with the grant, never before. A
            // client of the package's own fields keeps only the redirect URI, to tell when the default moves away from it.
            $client = $pending === null ? [OAuthCredentials::CLIENT_REDIRECT => OAuthCredentials::redirectHash($redirectUri)] : [
                OAuthCredentials::CLIENT_ID => $pending[0],
                OAuthCredentials::CLIENT_SECRET => $pending[1],
                OAuthCredentials::CLIENT_REDIRECT => OAuthCredentials::redirectHash($redirectUri),
            ];
            // A reconnect without a choice drops an earlier one; profiles without the choice keep their keys as they were.
            $endpoint = $profile->tokenEndpoint === null ? [] : [OAuthCredentials::TOKEN_URL => $tokenUrl];
            $this->connections->replaceOAuthCredentials($current->id(), $client + $endpoint + OAuthCredentials::grantUpdate($grant, $clientId, $expiresAt, false, $exchangedAt));

            return null;
        });

        if ($refused !== null) {
            if ($refused->outcome === self::CONNECTION_CHANGED) {
                $this->revokeNew($profile, $clientId, $secret, $grant);
            }

            return $refused;
        }

        $tested = $this->manager->test($id, $actorId);
        $this->manager->wakeParked($tested->connection, 'connection_authorized');

        return new OAuthOutcome(self::CONNECTED, $id, $tested->connection->status());
    }

    /** The source's refusal of a new grant (redacted), an exception counting as one; null when it accepts. */
    private function verify(Connection $connection, OAuthGrant $grant, ?string $tokenUrl): ?string
    {
        try {
            $reason = $this->manager->verifyGrant($connection, $grant, $tokenUrl);
        } catch (\Throwable $e) {
            $this->logger->warning('aFina OAuth grant verification failed', ['connection_id' => $connection->id(),
                'exception' => (new \ReflectionClass($e))->getShortName(), 'message' => SecretMask::redact($e->getMessage(), 200)]);

            return 'verification_failed';
        }

        if ($reason === null) {
            return null;
        }

        $reason = SecretMask::redact($reason, 200);
        $this->logger->warning('aFina OAuth grant refused', ['connection_id' => $connection->id(), 'reason' => $reason]);

        return $reason;
    }

    /** What verifyGrant() judged a grant against, comparable as a string: not the status and not the credentials. */
    private static function verified(Connection $connection): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (!is_array($value)) {
                return $value;
            }

            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return json_encode([$connection->provider(), $connection->environment(), $connection->accountKey(), $sort($connection->config())], JSON_THROW_ON_ERROR);
    }

    /** Revokes a grant that is not stored at the endpoint it came from, best effort: the refresh token, else the access token. */
    private function revokeNew(OAuthProfile $profile, string $clientId, string $secret, OAuthGrant $grant): void
    {
        if ($profile->revokeUrl === null) {
            return;
        }

        foreach ([OAuthCredentials::REFRESH_TOKEN => $grant->refreshToken, OAuthCredentials::ACCESS_TOKEN => $grant->accessToken] as $hint => $token) {
            if (is_string($token) && $token !== '') {
                try {
                    $this->client->revoke($profile, $clientId, $secret, $token, $hint);

                    return;
                } catch (\Throwable) {
                    // Best effort: the grant is dropped anyway.
                }
            }
        }
    }

    /**
     * The client for a connect under client registration: null for the stored one when it was registered for this
     * redirect URI, otherwise one registered for this connect (or the one an unfinished connect registered), which
     * stays pending on the state until its callback succeeds, so the working client and grant are kept meanwhile.
     *
     * @return array{0: string, 1: string}|OAuthException|null
     */
    private function register(Connection $connection, OAuthProfile $profile, string $redirectUri): array|OAuthException|null
    {
        return $this->connections->withLock($connection->id(), function (Connection $current) use ($profile, $redirectUri): array|OAuthException|null {
            $credentials = $this->connections->credentials($current->id());

            if (($credentials[OAuthCredentials::CLIENT_ID] ?? '') !== ''
                && hash_equals((string) ($credentials[OAuthCredentials::CLIENT_REDIRECT] ?? ''), OAuthCredentials::redirectHash($redirectUri))) {
                return null;
            }

            try {
                return $this->states->pendingClient($current->id(), $redirectUri) ?? $this->client->register($profile, $redirectUri);
            } catch (OAuthException $e) {
                return $e;
            }
        });
    }

    /** @param \Closure(): OAuthOutcome $step */
    private function guard(?string $connectionId, \Closure $step): OAuthOutcome
    {
        try {
            return $step();
        } catch (CryptException) {
            return new OAuthOutcome(self::CONFIGURATION, $connectionId);
        } catch (OAuthException $e) {
            return new OAuthOutcome($e->reason === OAuthException::UNREACHABLE ? self::UNREACHABLE : self::CONFIGURATION, $connectionId);
        } catch (\Throwable $e) {
            // A ConnectionException is a configuration error with a message for the developer; others may carry secrets.
            $this->logger->warning('aFina OAuth connect failed', ['connection_id' => $connectionId, 'exception' => (new \ReflectionClass($e))->getShortName()]
                + ($e instanceof ConnectionException ? ['message' => SecretMask::redact($e->getMessage(), 300)] : []));

            return new OAuthOutcome($e instanceof ConnectionException ? self::CONFIGURATION : self::FAILED, $connectionId);
        }
    }

    private function connection(string $id): ?Connection
    {
        try {
            return $this->connections->get($id);
        } catch (ConnectionException) {
            return null;
        }
    }

    private static function param(array $query, string $key): string
    {
        return is_string($query[$key] ?? null) ? trim($query[$key]) : '';
    }
}
