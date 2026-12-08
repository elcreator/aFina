<?php

namespace AfinaTests\OAuth {
    use Elcreator\aFina\Connections\AbstractConnectionSource;
    use Elcreator\aFina\Connections\Connection;
    use Elcreator\aFina\Connections\ConnectionCheck;
    use Elcreator\aFina\Connections\ConnectionField;
    use Elcreator\aFina\Connections\ConnectionSchema;
    use Elcreator\aFina\Connections\OAuth\OAuthConnectionSource;
    use Elcreator\aFina\Connections\OAuth\OAuthException;
    use Elcreator\aFina\Connections\OAuth\OAuthProfile;
    use Elcreator\aFina\Connections\OAuth\OAuthRegistration;
    use Elcreator\aFina\Connections\OAuth\OAuthTokens;

    /**
     * Two OAuth kinds over the fake server, as packages would declare them:
     * - `fakebooks` like Fakturoid: the shop's own OAuth app (client id and secret entered as secrets), no PKCE, no
     *   scopes, HTTP Basic, a refresh that sends no new refresh token, a revocation endpoint;
     * - `fakeinvoice` like eFaktúra: dynamic client registration, PKCE required, a `resource`, scopes, the `org_id`
     *   claim of the JWT access token, rotating refresh tokens.
     * Its check gets an access token for the check, as a package's would, and binds the organization from the claim.
     */
    final class FakeOAuthSource extends AbstractConnectionSource implements OAuthConnectionSource
    {
        public const BOOKS = 'fakebooks';
        public const INVOICE = 'fakeinvoice';

        /** @var list<string> access tokens the check was given */
        public static array $checked = [];

        public function schemas(): array
        {
            return [
                new ConnectionSchema(self::BOOKS, 'invoicing', ['live'], [
                    new ConnectionField('label', 'string', label: 'Label'),
                    new ConnectionField('client_id', 'string', true, true, label: 'Client id'),
                    new ConnectionField('client_secret', 'string', true, true, label: 'Client secret'),
                ], 'Fake Books'),
                new ConnectionSchema(self::INVOICE, 'invoicing', ['live', 'test'], [
                    new ConnectionField('organization_id', 'string', label: 'Organization', boundAfterConnect: true),
                ], 'Fake Invoice'),
            ];
        }

        public function oauthProfile(Connection $connection): ?OAuthProfile
        {
            return match ($connection->provider()) {
                self::BOOKS => new OAuthProfile(
                    authorizeUrl: FakeOAuthServer::AUTHORIZE,
                    tokenUrl: FakeOAuthServer::TOKEN,
                    revokeUrl: FakeOAuthServer::REVOKE,
                    pkce: OAuthProfile::PKCE_NONE,
                    headers: ['User-Agent' => 'FakeBooks/1.0'],
                ),
                self::INVOICE => new OAuthProfile(
                    authorizeUrl: FakeOAuthServer::AUTHORIZE,
                    tokenUrl: FakeOAuthServer::TOKEN,
                    scopes: ['openid', 'offline_access', 'invoice:read'],
                    resource: 'https://api.provider.test/v1/agent',
                    pkce: OAuthProfile::PKCE_REQUIRED,
                    rotatesRefreshToken: true,
                    registration: new OAuthRegistration(FakeOAuthServer::REGISTER, ['client_name' => 'aFina shop', 'resources' => ['https://api.provider.test/v1/agent']]),
                    claims: ['org_id'],
                ),
                default => null,
            };
        }

        public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
        {
            try {
                $tokens = OAuthTokens::forCheck($connection);
                self::$checked[] = $tokens->accessToken();
            } catch (OAuthException $e) {
                return match ($e->reason) {
                    OAuthException::NOT_CONNECTED, OAuthException::CONFIGURATION => new ConnectionCheck('pending_auth', 'Not connected yet.'),
                    OAuthException::REFUSED => new ConnectionCheck('needs_reauth', 'The authorization was refused.'),
                    default => new ConnectionCheck(in_array($connection->status(), ConnectionCheck::RESULTS, true) ? $connection->status() : 'error', 'Could not be verified now.'),
                };
            }

            return new ConnectionCheck('active', 'Connected' . (($tokens->claims()['org_id'] ?? '') !== '' ? ' to organization ' . $tokens->claims()['org_id'] : '') . '.');
        }
    }
}

namespace {
    require_once __DIR__ . '/connections.php';
    require_once __DIR__ . '/Support/FakeOAuthServer.php';

    use AfinaTests\OAuth\FakeOAuthServer;
    use AfinaTests\OAuth\FakeOAuthSource;
    use Elcreator\aFina\Connections\Connection;
    use Elcreator\aFina\Connections\ConnectionManager;
    use Elcreator\aFina\Connections\ConnectionRepository;
    use Elcreator\aFina\Connections\ConnectionSources;
    use Elcreator\aFina\Connections\ConnectorConnectionSource;
    use Elcreator\aFina\Connections\OAuth\Hybrid\HybridOAuthClient;
    use Elcreator\aFina\Connections\OAuth\OAuthClient;
    use Elcreator\aFina\Connections\OAuth\OAuthConnect;
    use Elcreator\aFina\Connections\OAuth\OAuthOutcome;
    use Elcreator\aFina\Connections\OAuth\OAuthStates;
    use Elcreator\aFina\Connectors\ConnectorRegistry;
    use Illuminate\Container\Container;
    use Illuminate\Http\Client\Factory;
    use Psr\Log\LoggerInterface;

    const AFINA_OAUTH_CALLBACK = 'https://shop.127.0.0.1.nip.io/manager/modules/c0a0b2b3e0d5d7e3f1a0b2c3d4e5f6a7/oauth/callback';
    const AFINA_OAUTH_CLIENT = 'books-app-0001';
    const AFINA_OAUTH_SECRET = 'books-secret-0001-zz';

    /**
     * OAuth test wiring over the manager fixtures: the fake source as a connection kind, the fake server behind the
     * HTTP client the kernel's OAuth client uses, and a fixed callback URL. Signed in as manager 5 with afina_manage.
     */
    function afinaOAuthBoot(): FakeOAuthServer
    {
        $app = afinaManagerBoot();
        FakeOAuthSource::$checked = [];
        $server = new FakeOAuthServer();
        $server->client(AFINA_OAUTH_CLIENT, AFINA_OAUTH_SECRET);

        $app['config']->set('cms.settings.aFina.oauth.callback_url', AFINA_OAUTH_CALLBACK);
        $app->singleton(ConnectionSources::class, static function ($app) {
            $sources = new ConnectionSources();
            $sources->add(new ConnectorConnectionSource($app->make(ConnectorRegistry::class)));
            $sources->add(new FakeOAuthSource());

            return $sources;
        });
        $app->instance(FakeOAuthServer::class, $server);
        $app->singleton(OAuthStates::class);
        $app->instance(OAuthClient::class, new HybridOAuthClient($server->attach(new Factory())));
        $app->bind(OAuthConnect::class, static fn ($app) => new OAuthConnect(
            $app->make(ConnectionRepository::class), $app->make(ConnectionManager::class), $app->make(OAuthStates::class), $app->make(OAuthClient::class), $app->make(LoggerInterface::class),
        ));

        return $server;
    }

    function afinaOAuthServer(): FakeOAuthServer
    {
        return Container::getInstance()->make(FakeOAuthServer::class);
    }

    function afinaOAuthConnect(): OAuthConnect
    {
        return Container::getInstance()->make(OAuthConnect::class);
    }

    function afinaOAuthRepo(): ConnectionRepository
    {
        return Container::getInstance()->make(ConnectionRepository::class);
    }

    /** A fakebooks connection with the shop's OAuth app entered, not connected yet (pending_auth). */
    function afinaBooksConnection(string $account = 'shop-books'): Connection
    {
        return afinaConnections()->create(FakeOAuthSource::BOOKS, '', 'live', $account, ['label' => 'Books'],
            ['client_id' => AFINA_OAUTH_CLIENT, 'client_secret' => AFINA_OAUTH_SECRET])->connection;
    }

    function afinaInvoiceConnection(string $account = 'shop-invoice'): Connection
    {
        return afinaConnections()->create(FakeOAuthSource::INVOICE, '', 'live', $account)->connection;
    }

    /** Starts as manager $user and lets the owner approve: the callback's query. */
    function afinaOAuthApprove(Connection $connection, int $user = AFINA_MCP_MANAGER): array
    {
        $started = afinaOAuthConnect()->start($connection->id(), $user, AFINA_OAUTH_CALLBACK);
        expect($started->outcome)->toBe(OAuthConnect::REDIRECT);

        return afinaOAuthServer()->authorize((string) $started->url);
    }

    /** The full connect: start, approve, callback, as manager $user. */
    function afinaOAuthConnected(Connection $connection, int $user = AFINA_MCP_MANAGER): OAuthOutcome
    {
        return afinaOAuthConnect()->complete(afinaOAuthApprove($connection, $user), $user, AFINA_OAUTH_CALLBACK);
    }

    function afinaOAuthStored(Connection $connection): array
    {
        return afinaOAuthRepo()->credentials($connection->id());
    }

    /** What the call threw, or null. */
    function afinaOAuthCatch(callable $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }
}
