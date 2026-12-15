<?php

require_once __DIR__ . '/../oauth.php';

use AfinaTests\OAuth\FakeOAuthServer;
use AfinaTests\OAuth\FakeOAuthSource;
use Carbon\Carbon;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\GrantVerifyingConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthEndpointChoice;
use Elcreator\aFina\Connections\OAuth\OAuthGrant;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;
use Elcreator\aFina\Connections\OAuth\TokenEndpointDeclaringConnectionSource;
use Elcreator\aFina\Connections\OAuth\TokenEndpointVetoingConnectionSource;
use Elcreator\aFina\Manager\OAuthBounceController;
use Illuminate\Http\Request;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Illuminate\Support\Facades\DB;

/** A Zoho-like source: the redirect back names the accounts server of the owner's data centre. */
final class AfinaDataCentreSource extends AbstractConnectionSource implements TokenEndpointVetoingConnectionSource, TokenEndpointDeclaringConnectionSource, GrantVerifyingConnectionSource
{
    /** Answers verifyGrant() when set (a reason, null, or throws); unset accepts every grant. */
    public static ?\Closure $verify = null;

    /** @var list<array{grant: OAuthGrant, tokenUrl: ?string, level: int}> what verifyGrant() was asked, with the transaction level */
    public static array $verified = [];

    /** @var list<int> the transaction level acceptGrantFrom() ran at */
    public static array $acceptLevels = [];

    public const EU = 'auth.provider.eu';

    /** @var list<?string> token URLs it was asked about */
    public static array $asked = [];

    /** Refuses grants from any other token URL than this one, when set. */
    public static ?string $only = null;

    public function schemas(): array
    {
        return [new ConnectionSchema('fakedc', 'accounting', ['live'], [
            new ConnectionField('client_id', 'string', true, true, label: 'Client id'),
            new ConnectionField('client_secret', 'string', true, true, label: 'Client secret'),
        ], 'Fake DC')];
    }

    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        return new OAuthProfile(authorizeUrl: FakeOAuthServer::AUTHORIZE, tokenUrl: FakeOAuthServer::TOKEN, revokeUrl: FakeOAuthServer::REVOKE,
            pkce: OAuthProfile::PKCE_NONE,
            tokenEndpoint: self::choice());
    }

    public static function choice(): OAuthEndpointChoice
    {
        return new OAuthEndpointChoice('accounts-server', ['auth.provider.test', self::EU], '/oauth/token', '/oauth/revoke');
    }

    public function tokenEndpointChoices(): array
    {
        return [self::choice()];
    }

    public function acceptGrantFrom(Connection $connection, array $claims, ?string $tokenUrl): ?string
    {
        self::$asked[] = $tokenUrl;
        self::$acceptLevels[] = DB::transactionLevel();

        return self::$only === null || self::$only === $tokenUrl ? null : 'other_data_centre';
    }

    public function verifyGrant(Connection $connection, OAuthGrant $grant, ?string $tokenUrl): ?string
    {
        self::$verified[] = ['grant' => $grant, 'tokenUrl' => $tokenUrl, 'level' => DB::transactionLevel()];

        return self::$verify === null ? null : (self::$verify)($connection, $grant, $tokenUrl);
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        return (new FakeOAuthSource())->check($connection, $actorId);
    }
}

/** Names the token endpoint choice in its profile without declaring it: a configuration error. */
final class AfinaUndeclaredChoiceSource extends AbstractConnectionSource implements Elcreator\aFina\Connections\OAuth\OAuthConnectionSource
{
    public function schemas(): array
    {
        return [new ConnectionSchema('fakeundeclared', 'accounting', ['live'], [
            new ConnectionField('client_id', 'string', true, true, label: 'Client id'),
            new ConnectionField('client_secret', 'string', true, true, label: 'Client secret'),
        ], 'Fake undeclared')];
    }

    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        return new OAuthProfile(authorizeUrl: FakeOAuthServer::AUTHORIZE, tokenUrl: FakeOAuthServer::TOKEN, pkce: OAuthProfile::PKCE_NONE,
            tokenEndpoint: new OAuthEndpointChoice('data-centre', ['auth.provider.test'], '/oauth/token'));
    }
}

/** Fails to say which redirect-back parameters it declares, with a secret in the message. */
final class AfinaBrokenChoicesSource extends AbstractConnectionSource implements TokenEndpointDeclaringConnectionSource
{
    public function schemas(): array
    {
        return [];
    }

    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        return null;
    }

    public function tokenEndpointChoices(): array
    {
        throw new RuntimeException('No hosts, client_secret=' . AFINA_OAUTH_SECRET);
    }
}

beforeEach(function () {
    $this->server = afinaOAuthBoot();
    AfinaDataCentreSource::$asked = [];
    AfinaDataCentreSource::$only = null;
    AfinaDataCentreSource::$verify = null;
    AfinaDataCentreSource::$verified = [];
    AfinaDataCentreSource::$acceptLevels = [];
    $sources = new ConnectionSources();
    $sources->add(new ConnectorConnectionSource(Illuminate\Container\Container::getInstance()->make(ConnectorRegistry::class)));
    $sources->add(new FakeOAuthSource());
    $sources->add(new AfinaDataCentreSource());
    Illuminate\Container\Container::getInstance()->instance(ConnectionSources::class, $sources);
    $this->dc = afinaConnections()->create('fakedc', '', 'live', 'dc-1', [], ['client_id' => AFINA_OAUTH_CLIENT, 'client_secret' => AFINA_OAUTH_SECRET])->connection;
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Connects with the extra parameters added to the redirect back. */
function afinaDcConnect(Connection $connection, array $extra): Elcreator\aFina\Connections\OAuth\OAuthOutcome
{
    return afinaOAuthConnect()->complete(afinaOAuthApprove($connection) + $extra, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
}

const AFINA_DC_EU_TOKEN = 'https://' . AfinaDataCentreSource::EU . '/oauth/token';

it('picks a listed host for the token endpoint and keeps it with the grant for refresh and revoke', function () {
    $done = afinaDcConnect($this->dc, ['accounts-server' => 'https://Auth.Provider.EU/']);

    expect($done->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and($this->server->calls('/oauth/token')[0]['host'])->toBe(AfinaDataCentreSource::EU)
        ->and(afinaOAuthStored($this->dc)[OAuthCredentials::TOKEN_URL])->toBe(AFINA_DC_EU_TOKEN)
        ->and(AfinaDataCentreSource::$asked)->toBe([AFINA_DC_EU_TOKEN]);

    afinaAdvance(3600);
    OAuthTokens::for($this->dc)->accessToken();
    $refresh = afinaOAuthStored($this->dc)[OAuthCredentials::REFRESH_TOKEN];
    OAuthTokens::for($this->dc)->disconnect();

    expect(array_column($this->server->calls('/oauth/token'), 'host'))->toBe([AfinaDataCentreSource::EU, AfinaDataCentreSource::EU])
        ->and($this->server->calls('/oauth/token')[1]['body']['grant_type'])->toBe('refresh_token')
        ->and($this->server->calls('/oauth/revoke')[0]['host'])->toBe(AfinaDataCentreSource::EU)
        ->and($this->server->calls('/oauth/revoke')[0]['body']['token'])->toBe($refresh)
        ->and(afinaOAuthStored($this->dc))->not->toHaveKey(OAuthCredentials::TOKEN_URL);
});

it('refuses a redirect back naming a host off the list, before the code goes anywhere', function (mixed $value) {
    $done = afinaDcConnect($this->dc, ['accounts-server' => $value]);

    expect($done->outcome)->toBe(OAuthConnect::TOKEN_ENDPOINT_REFUSED)
        ->and($done->connectionId)->toBe($this->dc->id())
        ->and($this->server->calls('/oauth/token'))->toBe([])
        ->and(array_intersect(array_keys(afinaOAuthStored($this->dc)), OAuthCredentials::GRANT))->toBe([])
        ->and(DB::table(OAuthStates::TABLE)->whereNull('consumed_at')->count())->toBe(0)
        ->and(OAuthConnect::OUTCOMES)->toContain(OAuthConnect::TOKEN_ENDPOINT_REFUSED);
})->with([
    'suffix' => 'https://auth.provider.eu.evil.com',
    'http' => 'http://auth.provider.eu',
    'userinfo' => 'https://user@auth.provider.eu',
    'port' => 'https://auth.provider.eu:443',
    'path' => 'https://auth.provider.eu/oauth',
    'query' => 'https://auth.provider.eu?x=1',
    'trailing dot' => 'https://auth.provider.eu.',
    'backslash' => 'https://auth.provider.eu\\@evil.com',
    'no host' => 'https://',
    'empty' => '',
    'array' => [['https://auth.provider.eu']],
]);

it('keeps a working grant and its token URL when a reconnect names a host off the list', function () {
    expect(afinaDcConnect($this->dc, ['accounts-server' => 'https://' . AfinaDataCentreSource::EU])->outcome)->toBe(OAuthConnect::CONNECTED);
    $before = afinaOAuthStored($this->dc);

    expect(afinaDcConnect($this->dc, ['accounts-server' => 'https://auth.provider.eu.evil.com'])->outcome)->toBe(OAuthConnect::TOKEN_ENDPOINT_REFUSED)
        ->and(afinaOAuthStored($this->dc))->toBe($before)
        ->and($this->server->calls('/oauth/token'))->toHaveCount(1);
});

it('uses the profile\'s own token URL without the parameter, and a reconnect without it drops an earlier choice', function () {
    expect(afinaDcConnect($this->dc, ['accounts-server' => 'https://' . AfinaDataCentreSource::EU])->outcome)->toBe(OAuthConnect::CONNECTED);

    $done = afinaDcConnect($this->dc, []);
    afinaAdvance(3600);
    OAuthTokens::for($this->dc)->accessToken();

    expect($done->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and(array_column($this->server->calls('/oauth/token'), 'host'))->toBe([AfinaDataCentreSource::EU, 'auth.provider.test', 'auth.provider.test'])
        ->and(afinaOAuthStored($this->dc))->not->toHaveKey(OAuthCredentials::TOKEN_URL)
        ->and(AfinaDataCentreSource::$asked)->toBe([AFINA_DC_EU_TOKEN, null]);
});

it('lets the package refuse a grant of another token endpoint, keeping the old grant and its endpoint working', function () {
    expect(afinaDcConnect($this->dc, ['accounts-server' => 'https://' . AfinaDataCentreSource::EU])->outcome)->toBe(OAuthConnect::CONNECTED);
    $before = afinaOAuthStored($this->dc);
    AfinaDataCentreSource::$only = AFINA_DC_EU_TOKEN;

    $refused = afinaDcConnect($this->dc, ['accounts-server' => 'https://auth.provider.test']);
    afinaAdvance(3600);
    $token = OAuthTokens::for($this->dc)->accessToken();

    expect($refused->outcome)->toBe(OAuthConnect::GRANT_REFUSED)
        ->and($refused->detail)->toBe('other_data_centre')
        ->and(AfinaDataCentreSource::$asked)->toBe([AFINA_DC_EU_TOKEN, 'https://auth.provider.test/oauth/token'])
        ->and($token)->not->toBe($before[OAuthCredentials::ACCESS_TOKEN])
        ->and(end($this->server->journal)['host'])->toBe(AfinaDataCentreSource::EU)
        ->and(end($this->server->journal)['body']['refresh_token'])->toBe($before[OAuthCredentials::REFRESH_TOKEN])
        ->and(afinaOAuthStored($this->dc)[OAuthCredentials::TOKEN_URL])->toBe(AFINA_DC_EU_TOKEN);
});

it('keeps the working grant when the package finds that the new login cannot reach the connection, and revokes the new one', function () {
    expect(afinaDcConnect($this->dc, ['accounts-server' => 'https://' . AfinaDataCentreSource::EU])->outcome)->toBe(OAuthConnect::CONNECTED);
    $before = afinaOAuthStored($this->dc);
    $status = afinaOAuthRepo()->get($this->dc->id())->status();
    AfinaDataCentreSource::$verify = static fn () => 'org_unreachable token=sk_' . 'live_abcdefghijklmnopqrstuvwx';

    $refused = afinaDcConnect($this->dc, ['accounts-server' => 'https://auth.provider.test']);
    $new = AfinaDataCentreSource::$verified[1]['grant'];
    $revoke = $this->server->calls('/oauth/revoke');

    expect($refused->outcome)->toBe(OAuthConnect::GRANT_REFUSED)
        ->and($refused->detail)->toStartWith('org_unreachable')
        ->and($refused->detail)->not->toContain('sk_' . 'live_abcdefghijklmnopqrstuvwx')
        ->and($refused->status)->toBe($status)
        ->and(AfinaDataCentreSource::$verified[1]['tokenUrl'])->toBe('https://auth.provider.test/oauth/token')
        ->and(AfinaDataCentreSource::$asked)->toBe([AFINA_DC_EU_TOKEN])
        ->and($revoke)->toHaveCount(1)
        ->and($revoke[0]['host'])->toBe('auth.provider.test')
        ->and($revoke[0]['body']['token'])->toBe($new->refreshToken ?? $new->accessToken)
        ->and($revoke[0]['body']['token'])->not->toBe($before[OAuthCredentials::REFRESH_TOKEN])
        ->and(afinaOAuthStored($this->dc))->toBe($before)
        ->and(afinaOAuthRepo()->get($this->dc->id())->status())->toBe($status);
});

it('counts an exception from the verification as a refusal, without its message', function () {
    AfinaDataCentreSource::$verify = static fn () => throw new RuntimeException('secret sk_' . 'live_abcdefghijklmnopqrstuvwx');

    $refused = afinaDcConnect($this->dc, []);

    expect($refused->outcome)->toBe(OAuthConnect::GRANT_REFUSED)
        ->and($refused->detail)->toBe('verification_failed')
        ->and(array_intersect(array_keys(afinaOAuthStored($this->dc)), OAuthCredentials::GRANT))->toBe([])
        ->and($this->server->calls('/oauth/revoke'))->toHaveCount(1);
});

it('stores a grant the verification accepts, checked outside the lock the grant is stored under', function () {
    $done = afinaDcConnect($this->dc, ['accounts-server' => 'https://' . AfinaDataCentreSource::EU]);

    expect($done->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and(AfinaDataCentreSource::$verified)->toHaveCount(1)
        ->and(AfinaDataCentreSource::$verified[0]['tokenUrl'])->toBe(AFINA_DC_EU_TOKEN)
        ->and(afinaOAuthStored($this->dc)[OAuthCredentials::ACCESS_TOKEN])->toBe(AfinaDataCentreSource::$verified[0]['grant']->accessToken)
        ->and(AfinaDataCentreSource::$verified[0]['level'])->toBeLessThan(AfinaDataCentreSource::$acceptLevels[0])
        ->and($this->server->calls('/oauth/revoke'))->toBe([]);
});

it('ignores a stored token URL that is no longer one of the listed hosts', function () {
    expect(afinaDcConnect($this->dc, [])->outcome)->toBe(OAuthConnect::CONNECTED);
    afinaOAuthRepo()->replaceOAuthCredentials($this->dc->id(), [OAuthCredentials::TOKEN_URL => 'https://evil.test/oauth/token']);
    afinaAdvance(3600);
    OAuthTokens::for($this->dc)->accessToken();

    expect(end($this->server->journal)['host'])->toBe('auth.provider.test');
});

it('leaves profiles without the choice as they were: the parameter is ignored and no new key is stored', function () {
    $books = afinaBooksConnection();
    $done = afinaOAuthConnect()->complete(afinaOAuthApprove($books) + ['accounts-server' => 'https://evil.test'], AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);

    expect($done->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and($this->server->calls('/oauth/token')[0]['host'])->toBe('auth.provider.test')
        ->and(afinaOAuthStored($books))->not->toHaveKey(OAuthCredentials::TOKEN_URL);
});

it('has the public bounce pass on a declared parameter however many others come first, and no undeclared one', function () {
    $query = ['state' => 's', 'code' => 'c', 'iss' => 'https://auth.provider.test', 'error_uri' => 'https://e.test'];

    for ($i = 0; $i < 12; $i++) {
        $query['p' . $i] = 'v';
    }

    $query += ['location' => 'eu', 'accounts-server' => 'https://' . AfinaDataCentreSource::EU];
    $page = (string) (new OAuthBounceController('https://shop.test/manager/'))(Request::create('/afina/oauth/callback?' . http_build_query($query)))->getContent();
    preg_match('/location\.replace\(("[^"]*")\)/', $page, $m);
    parse_str((string) parse_url((string) json_decode($m[1] ?? '""'), PHP_URL_QUERY), $forwarded);

    expect(Illuminate\Container\Container::getInstance()->make(ConnectionSources::class)->redirectParams())->toBe(['accounts-server'])
        ->and($forwarded)->toBe(['state' => 's', 'code' => 'c', 'error_uri' => 'https://e.test', 'iss' => 'https://auth.provider.test',
            'accounts-server' => 'https://' . AfinaDataCentreSource::EU]);
});

it('validates the declaration and builds endpoints only from listed hosts', function () {
    $choice = new OAuthEndpointChoice('accounts-server', ['accounts.zoho.com', 'accounts.zoho.eu'], '/oauth/v2/token', '/oauth/v2/token/revoke');

    expect($choice->host('https://accounts.zoho.eu'))->toBe('accounts.zoho.eu')
        ->and($choice->host('https://accounts.zoho.eu/'))->toBe('accounts.zoho.eu')
        ->and($choice->host('https://zoho.eu'))->toBeNull()
        ->and($choice->host(' https://accounts.zoho.eu'))->toBeNull()
        ->and($choice->hostOfTokenUrl('https://accounts.zoho.eu/oauth/v2/token'))->toBe('accounts.zoho.eu')
        ->and($choice->hostOfTokenUrl('https://accounts.zoho.eu/oauth/v2/token?x'))->toBeNull()
        ->and($choice->revokeUrl('accounts.zoho.eu'))->toBe('https://accounts.zoho.eu/oauth/v2/token/revoke');

    foreach ([
        fn () => new OAuthEndpointChoice('state', ['a.test'], '/t'),
        fn () => new OAuthEndpointChoice('Accounts', ['a.test'], '/t'),
        fn () => new OAuthEndpointChoice('p', [], '/t'),
        fn () => new OAuthEndpointChoice('p', ['A.test'], '/t'),
        fn () => new OAuthEndpointChoice('p', ['a.test:8443'], '/t'),
        fn () => new OAuthEndpointChoice('p', ['a.test'], 't'),
        fn () => new OAuthEndpointChoice('p', ['a.test'], '/t?x=1'),
    ] as $bad) {
        expect(afinaOAuthCatch($bad))->toBeInstanceOf(InvalidArgumentException::class);
    }
});

it('refuses a grant when the connection\'s binding or config changes while the grant is verified, and revokes it', function (Closure $change) {
    expect(afinaDcConnect($this->dc, [])->outcome)->toBe(OAuthConnect::CONNECTED);
    $before = afinaOAuthStored($this->dc);
    AfinaDataCentreSource::$verify = function () use ($change) {
        $change($this->dc->id());

        return null;
    };

    $done = afinaDcConnect($this->dc, []);
    $new = AfinaDataCentreSource::$verified[1]['grant'];
    $revoke = $this->server->calls('/oauth/revoke');

    expect($done->outcome)->toBe(OAuthConnect::CONNECTION_CHANGED)
        ->and(OAuthConnect::OUTCOMES)->toContain(OAuthConnect::CONNECTION_CHANGED)
        ->and(afinaOAuthStored($this->dc))->toBe($before)
        ->and($revoke)->toHaveCount(1)
        ->and($revoke[0]['body']['token'])->toBe($new->refreshToken ?? $new->accessToken);
})->with([
    'account key' => [static fn (string $id) => DB::table('afina_connections')->where('id', $id)->update(['account_key' => 'dc-2'])],
    'environment' => [static fn (string $id) => DB::table('afina_connections')->where('id', $id)->update(['environment' => 'test'])],
    'config' => [static fn (string $id) => DB::table('afina_connections')->where('id', $id)->update(['config' => json_encode(['organization' => '42'])])],
]);

it('still stores a grant when only the status changed while it was verified', function () {
    AfinaDataCentreSource::$verify = function () {
        DB::table('afina_connections')->where('id', $this->dc->id())->update(['status' => 'needs_reauth']);

        return null;
    };

    expect(afinaDcConnect($this->dc, [])->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and($this->server->calls('/oauth/revoke'))->toBe([]);
});

it('counts the expiry from the code exchange, not from when a slow verification ends', function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    $exchanged = Carbon::now()->getTimestamp();
    AfinaDataCentreSource::$verify = static function () {
        afinaAdvance(600);

        return null;
    };

    expect(afinaDcConnect($this->dc, [])->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and((int) afinaOAuthStored($this->dc)[OAuthCredentials::EXPIRES_AT])->toBe($exchanged + $this->server->ttl);
});

it('stores the code exchange as the issue time of the grant, not the end of a slow verification', function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    $exchanged = Carbon::now()->getTimestamp();
    AfinaDataCentreSource::$verify = static function () {
        afinaAdvance(600);

        return null;
    };

    expect(afinaDcConnect($this->dc, [])->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and((int) afinaOAuthStored($this->dc)[OAuthCredentials::ISSUED_AT])->toBe($exchanged);
});

it('has the public bounce refuse a forwarded parameter that arrives as an array instead of dropping it', function (string $query) {
    $response = (new OAuthBounceController('https://shop.test/manager/'))(Request::create('/afina/oauth/callback?' . $query));

    expect($response->getStatusCode())->toBe(400)
        ->and($response->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and((string) $response->getContent())->not->toContain('location.replace')
        ->and((string) $response->getContent())->not->toContain('oauth/callback');
})->with([
    'declared' => ['state=s&code=c&accounts-server[]=https%3A%2F%2Fauth.provider.eu'],
    'code' => ['state=s&code[]=c'],
    'state' => ['state[]=s&code=c'],
]);

it('has the public bounce ignore an undeclared parameter that arrives as an array', function () {
    $response = (new OAuthBounceController('https://shop.test/manager/'))(Request::create('/afina/oauth/callback?state=s&code=c&other[]=x'));

    expect($response->getStatusCode())->toBe(200);
});

it('has the public bounce forward nothing when a source fails to declare its parameters and the redirect back has another one', function () {
    $app = Illuminate\Container\Container::getInstance();
    $app->make(ConnectionSources::class)->add(new AfinaBrokenChoicesSource());
    $log = new AfinaMcpLog();
    $app->instance(Psr\Log\LoggerInterface::class, $log);
    $bounce = static fn (array $query) => (new OAuthBounceController('https://shop.test/manager/'))(Request::create('/afina/oauth/callback?' . http_build_query($query)));

    $refused = $bounce(['state' => 's', 'code' => 'c-2', 'accounts-server' => 'https://' . AfinaDataCentreSource::EU]);
    $logged = json_encode($log->records);

    expect($refused->getStatusCode())->toBe(503)
        ->and($refused->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($refused->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $refused->getContent())->toBe((require afinaPath('lang/en/global.php'))['oauth_bounce_unavailable'])
        ->and($log->records)->toHaveCount(1)
        ->and($logged)->toContain('RuntimeException')->toContain('No hosts')
        ->and($logged)->not->toContain(AFINA_OAUTH_SECRET);
});

it('has the public bounce pass on a redirect back with standard parameters only while a source is broken', function () {
    Illuminate\Container\Container::getInstance()->make(ConnectionSources::class)->add(new AfinaBrokenChoicesSource());

    $response = (new OAuthBounceController('https://shop.test/manager/'))(Request::create('/afina/oauth/callback?state=s&code=c&iss=i'));

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('/oauth/callback?state=s\u0026code=c\u0026iss=i');
});

it('refuses to start a connect whose profile names a token endpoint parameter its source does not declare', function () {
    Illuminate\Container\Container::getInstance()->make(ConnectionSources::class)->add(new AfinaUndeclaredChoiceSource());
    $connection = afinaConnections()->create('fakeundeclared', '', 'live', 'u-1', [], ['client_id' => AFINA_OAUTH_CLIENT, 'client_secret' => AFINA_OAUTH_SECRET])->connection;
    $log = new class () extends Psr\Log\AbstractLogger {
        public array $records = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->records[] = [(string) $level, (string) $message, $context];
        }
    };
    Illuminate\Container\Container::getInstance()->instance(Psr\Log\LoggerInterface::class, $log);

    $done = afinaOAuthConnect()->start($connection->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);

    expect($done->outcome)->toBe(OAuthConnect::CONFIGURATION)
        ->and($done->url)->toBeNull()
        ->and(DB::table(OAuthStates::TABLE)->count())->toBe(0)
        ->and($log->records[0][0] ?? null)->toBe('warning')
        ->and(json_encode($log->records))->toContain('data-centre');
});
