<?php

namespace Elcreator\aFina\Connections\OAuth;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\StatusTransitionException;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * A valid access token of one OAuth connection, for its package: `OAuthTokens::for($connection)->accessToken()`.
 *
 * - One grant per connection, shared by every process. It is renewed `refresh_before_seconds` (5 minutes by default)
 *   before it expires, once for all processes: under the connection's row lock the credentials are read again, and
 *   a token another process stored meanwhile is taken instead of refreshing. A rotated refresh token is stored; one
 *   that is not sent again stays.
 * - A refused refresh (`invalid_grant`, `connection_revoked`, a refused client) clears the access token and moves an
 *   active, degraded or failing connection to `needs_reauth`, in the same locked write: a reconnect that came in
 *   meanwhile is never undone. An outage changes nothing. During an automatic connection test the stored access token
 *   and the status stay: the test alone gives the token up.
 * - Tokens are handed out for active and degraded connections; `forCheck()` (for the package's check) also for
 *   pending, failing and needs_reauth ones. Never for paused or disabled ones: nothing is sent for them.
 *
 * Every failure is an {@see OAuthException} that names no token. Get the token before any database transaction of
 * your own: with a rotating refresh token, a refresh inside one is refused.
 */
final class OAuthTokens
{
    public const DEFAULT_REFRESH_BEFORE = 300;

    private const USABLE = ['active', 'degraded'];

    /** Nothing is refreshed or handed out for these, not even for a check. */
    private const SILENT = ['paused', 'disabled'];

    /** A refused grant moves these to needs_reauth; pending ones stay pending. */
    private const REAUTH_FROM = ['active', 'degraded', 'error'];

    /** Seconds of clock skew allowed for a token that cannot be refreshed. */
    private const CLOCK_SKEW = 5;

    private ?string $token = null;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly ConnectionSources $sources,
        private readonly OAuthClient $client,
        private readonly string $connectionId,
        private readonly bool $forCheck = false,
        private readonly int $refreshBefore = self::DEFAULT_REFRESH_BEFORE,
    ) {
    }

    /** The tokens of a connection, with the services and the refresh margin of the container. */
    public static function for(Connection|string $connection): self
    {
        return self::make($connection, false);
    }

    /** As for(), and also for pending, failing and needs_reauth connections: for the package's check(). */
    public static function forCheck(Connection|string $connection): self
    {
        return self::make($connection, true);
    }

    /**
     * A valid access token, refreshed first when it expires within the margin. The connection is read on every call,
     * so a pause, a disconnect or a refused grant in another process stops it at once.
     */
    public function accessToken(): string
    {
        return $this->stored() ?? $this->obtain(false);
    }

    /** An access token refreshed now, whatever is cached: proof that the stored authorization still works. */
    public function renew(): string
    {
        return $this->obtain(true);
    }

    /** Forgets the access token handed out (after the provider refused it); clears it if it is still the stored one. */
    public function invalidate(): void
    {
        $held = $this->token;
        $this->token = null;

        if ($held === null) {
            return;
        }

        $this->connections->withLock($this->connectionId, function (Connection $connection) use ($held): void {
            $stored = (string) ($this->connections->credentials($connection->id())[OAuthCredentials::ACCESS_TOKEN] ?? '');

            if ($stored !== '' && hash_equals($stored, $held)) {
                $this->clearAccessToken($connection->id(), $stored);
            }
        });
    }

    /**
     * The provider said on an API call that the authorization is gone (`connection_revoked`, an `invalid_token` after
     * a refresh): the access token is cleared and the connection moved to needs_reauth. A report for a token other
     * than the stored one (`$token`, by default the one handed out last) is late, from before a reconnect or a
     * refresh, and is ignored: the next call tries the stored token.
     */
    public function reportRevoked(string $reason = 'connection_revoked', ?string $token = null): void
    {
        $held = $token ?? $this->token;
        $this->token = null;

        $this->connections->withLock($this->connectionId, function (Connection $connection) use ($reason, $held): void {
            $stored = (string) ($this->connections->credentials($connection->id())[OAuthCredentials::ACCESS_TOKEN] ?? '');

            if ($held !== null && $held !== '' && $stored !== '' && !hash_equals($stored, $held)) {
                return;
            }

            $this->refused($connection, OAuthException::code($reason) ?? 'connection_revoked');
        });
    }

    /**
     * The claims and token fields the profile asked for, from the last grant: unverified hints, such as the
     * organization the user chose.
     *
     * @return array<string, string>
     */
    public function claims(): array
    {
        $connection = $this->connections->get($this->connectionId);
        $stored = $connection->hasCredentials() ? (string) ($this->connections->credentials($connection->id())[OAuthCredentials::CLAIMS] ?? '') : '';
        $claims = $stored === '' ? null : json_decode($stored, true);

        return is_array($claims) ? array_map('strval', array_filter($claims, 'is_scalar')) : [];
    }

    /** Whether the connection holds a grant of its current client. */
    public function connected(): bool
    {
        $connection = $this->connections->get($this->connectionId);
        $profile = $this->sources->oauthProfile($connection);

        return $profile !== null && $connection->hasCredentials() && OAuthCredentials::connected($profile, $this->connections->credentials($connection->id()));
    }

    /**
     * Removes the grant: revoked at the provider first where the profile has a revocation endpoint (best effort: a
     * failure there still removes it here), then cleared, and the connection moved back to pending_auth.
     */
    public function disconnect(): void
    {
        $this->token = null;

        $this->connections->withLock($this->connectionId, function (Connection $connection): void {
            $profile = $this->sources->oauthProfile($connection) ?? throw new OAuthException(OAuthException::NOT_OAUTH);
            $credentials = $this->connections->credentials($connection->id());
            $profile = $profile->forGrant($credentials);
            [$clientId, $secret] = OAuthCredentials::client($profile, $credentials);

            foreach ([OAuthCredentials::REFRESH_TOKEN, OAuthCredentials::ACCESS_TOKEN] as $hint) {
                $token = (string) ($credentials[$hint] ?? '');

                if ($token !== '' && $profile->revokeUrl !== null && $clientId !== '' && $secret !== '') {
                    try {
                        $this->client->revoke($profile, $clientId, $secret, $token, $hint);

                        break;
                    } catch (OAuthException) {
                        // Best effort: the grant goes here anyway.
                    }
                }
            }

            $this->connections->replaceOAuthCredentials($connection->id(), OAuthCredentials::cleared());

            try {
                $this->connections->transitionStatus($connection->id(), 'pending_auth', 'disconnected', ['active', 'degraded', 'error', 'needs_reauth']);
            } catch (StatusTransitionException) {
                // Paused or disabled: that status stands.
            }
        });
    }

    private function obtain(bool $force): string
    {
        $outer = DB::connection()->transactionLevel();

        // Thrown only after the lock is released: an exception inside it would roll back what it wrote.
        [$token, $error] = $this->connections->withLock($this->connectionId, function (Connection $connection) use ($force, $outer): array {
            $profile = $this->sources->oauthProfile($connection);

            if ($profile === null) {
                return [null, new OAuthException(OAuthException::NOT_OAUTH)];
            }

            if (in_array($connection->status(), self::SILENT, true) || (!$this->forCheck && !in_array($connection->status(), self::USABLE, true))) {
                return [null, new OAuthException(OAuthException::INACTIVE)];
            }

            $credentials = $this->connections->credentials($connection->id());
            $profile = $profile->forGrant($credentials);
            [$clientId, $secret] = OAuthCredentials::client($profile, $credentials);

            if ($clientId === '' || $secret === '') {
                return [null, new OAuthException(OAuthException::CONFIGURATION)];
            }

            if (!OAuthCredentials::connected($profile, $credentials)) {
                return [null, new OAuthException(OAuthException::NOT_CONNECTED)];
            }

            $stored = (string) ($credentials[OAuthCredentials::ACCESS_TOKEN] ?? '');
            $refresh = (string) ($credentials[OAuthCredentials::REFRESH_TOKEN] ?? '');

            if ($stored !== '' && !$this->connections->droppedInTest($connection->id(), $stored) && $this->fresh($credentials, $refresh !== '') && (!$force || $refresh === '')) {
                return [$stored, null];
            }

            if ($refresh === '') {
                // Expired, and nothing to renew it with: only a new connect helps.
                return [null, $this->refused($connection, 'token_expired')];
            }

            if ($outer > 0 && $profile->rotatesRefreshToken) {
                return [null, new OAuthException(OAuthException::IN_TRANSACTION)];
            }

            try {
                $grant = $this->client->refresh($profile, $clientId, $secret, $refresh);
            } catch (OAuthException $e) {
                return [null, $e->reason === OAuthException::REFUSED ? $this->refused($connection, $e->oauthError ?? 'invalid_grant', $e) : $e];
            }

            if ($grant->accessToken === '') {
                return [null, new OAuthException(OAuthException::INVALID_RESPONSE)];
            }

            $expiresAt = $grant->expiresIn === null ? null : Carbon::now()->getTimestamp() + $grant->expiresIn;
            $update = OAuthCredentials::grantUpdate($grant, $clientId, $expiresAt, true);

            // A refresh answer without them says nothing new about the scope or the claims.
            foreach ([OAuthCredentials::SCOPE, OAuthCredentials::CLAIMS] as $key) {
                if ($update[$key] === null) {
                    unset($update[$key]);
                }
            }

            $this->connections->replaceOAuthCredentials($connection->id(), $update);

            return [$grant->accessToken, null];
        });

        if ($error !== null) {
            throw $error;
        }

        $this->token = $token;

        return $token;
    }

    /** Clears the access token and moves a usable connection to needs_reauth; the caller holds the row lock. */
    private function refused(Connection $connection, string $reason, ?OAuthException $error = null): OAuthException
    {
        $this->clearAccessToken($connection->id(), (string) ($this->connections->credentials($connection->id())[OAuthCredentials::ACCESS_TOKEN] ?? ''));

        try {
            $this->connections->transitionStatus($connection->id(), 'needs_reauth', $reason, self::REAUTH_FROM);
        } catch (StatusTransitionException) {
            // Pending, paused or disabled: that status stands.
        }

        return $error ?? new OAuthException(OAuthException::REFUSED, $reason);
    }

    /** Forgets the stored access token; during an automatic test only for that test, as a failed one stops nothing. */
    private function clearAccessToken(string $id, #[\SensitiveParameter] string $stored): void
    {
        if (!$this->connections->dropInTest($id, $stored)) {
            $this->connections->replaceOAuthCredentials($id, [OAuthCredentials::ACCESS_TOKEN => null, OAuthCredentials::EXPIRES_AT => null]);
        }
    }

    /**
     * The stored token when it can be handed out as it is, read without the lock; null sends the caller to the
     * locked path, which also says why not.
     */
    private function stored(): ?string
    {
        $connection = $this->connections->get($this->connectionId);

        if (in_array($connection->status(), self::SILENT, true) || (!$this->forCheck && !in_array($connection->status(), self::USABLE, true))
            || !$connection->hasCredentials()) {
            return null;
        }

        $profile = $this->sources->oauthProfile($connection);
        $credentials = $this->connections->credentials($connection->id());

        if ($profile === null || !OAuthCredentials::connected($profile, $credentials)) {
            return null;
        }

        $stored = (string) ($credentials[OAuthCredentials::ACCESS_TOKEN] ?? '');

        if ($stored === '' || $this->connections->droppedInTest($connection->id(), $stored) || !$this->fresh($credentials, (string) ($credentials[OAuthCredentials::REFRESH_TOKEN] ?? '') !== '')) {
            return null;
        }

        $this->token = $stored;

        return $stored;
    }

    /**
     * Whether the stored access token serves as it is. The refresh margin applies only when the token can be
     * refreshed, and at most half its lifetime, so a short-lived token is not stale on issue; otherwise it serves
     * until it expires.
     */
    private function fresh(array $credentials, bool $refreshable): bool
    {
        $expiresAt = ($credentials[OAuthCredentials::EXPIRES_AT] ?? '') === '' ? null : (int) $credentials[OAuthCredentials::EXPIRES_AT];

        // No lifetime said: valid until the provider refuses it.
        if ($expiresAt === null) {
            return true;
        }

        $margin = self::CLOCK_SKEW;

        if ($refreshable) {
            $issuedAt = ($credentials[OAuthCredentials::ISSUED_AT] ?? '') === '' ? null : (int) $credentials[OAuthCredentials::ISSUED_AT];
            $margin = $issuedAt === null ? $this->refreshBefore : min($this->refreshBefore, intdiv(max(0, $expiresAt - $issuedAt), 2));
        }

        return $expiresAt - $margin > Carbon::now()->getTimestamp();
    }

    private static function make(Connection|string $connection, bool $forCheck): self
    {
        $app = Container::getInstance();
        $before = $app->bound('config') ? $app['config']->get('cms.settings.aFina.oauth.refresh_before_seconds', self::DEFAULT_REFRESH_BEFORE) : self::DEFAULT_REFRESH_BEFORE;

        return new self(
            $app->make(ConnectionRepository::class),
            $app->make(ConnectionSources::class),
            $app->make(OAuthClient::class),
            $connection instanceof Connection ? $connection->id() : $connection,
            $forCheck,
            max(0, (int) $before),
        );
    }
}
