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
use Elcreator\aFina\Connections\OAuth\GrantVetoingConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Illuminate\Support\Facades\DB;

/** Accepts only grants of organization org-1, as an eFaktúra-like package bound to one company would. */
final class AfinaVetoSource extends AbstractConnectionSource implements GrantVetoingConnectionSource
{
    /** @var list<array<string, string>> claims it was asked about */
    public static array $asked = [];

    public function schemas(): array
    {
        return [new ConnectionSchema('fakeveto', 'invoicing', ['live'], [
            new ConnectionField('client_id', 'string', true, true, label: 'Client id'),
            new ConnectionField('client_secret', 'string', true, true, label: 'Client secret'),
            new ConnectionField('org', 'string', false, false, label: 'Organization'),
        ], 'Fake Veto')];
    }

    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        return new OAuthProfile(authorizeUrl: FakeOAuthServer::AUTHORIZE, tokenUrl: FakeOAuthServer::TOKEN, pkce: OAuthProfile::PKCE_NONE,
            claims: ['org_id']);
    }

    public function acceptGrant(Connection $connection, array $claims): ?string
    {
        self::$asked[] = $claims;

        return ($claims['org_id'] ?? '') === ($connection->config()['org'] ?? 'org-1') ? null : 'aFinaExample::global.org_changed';
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        return (new FakeOAuthSource())->check($connection, $actorId);
    }
}

beforeEach(function () {
    $this->server = afinaOAuthBoot();
    AfinaVetoSource::$asked = [];
    $sources = new ConnectionSources();
    $sources->add(new ConnectorConnectionSource(Illuminate\Container\Container::getInstance()->make(ConnectorRegistry::class)));
    $sources->add(new FakeOAuthSource());
    $sources->add(new AfinaVetoSource());
    Illuminate\Container\Container::getInstance()->instance(ConnectionSources::class, $sources);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lets the source refuse a reconnect grant before it is stored, keeping the old grant, and consumes the state', function () {
    $this->server->jwtClaims = ['org_id' => 'org-1'];
    $connection = afinaConnections()->create('fakeveto', '', 'live', 'veto-1', [], ['client_id' => AFINA_OAUTH_CLIENT, 'client_secret' => AFINA_OAUTH_SECRET])->connection;

    expect(afinaOAuthConnected($connection)->outcome)->toBe(OAuthConnect::CONNECTED);
    $first = afinaOAuthStored($connection)[OAuthCredentials::ACCESS_TOKEN];

    $this->server->jwtClaims = ['org_id' => 'org-2'];
    $refused = afinaOAuthConnected($connection);

    expect($refused->outcome)->toBe(OAuthConnect::GRANT_REFUSED)
        ->and($refused->detail)->toBe('aFinaExample::global.org_changed')
        ->and($refused->connectionId)->toBe($connection->id())
        ->and(AfinaVetoSource::$asked)->toBe([['org_id' => 'org-1'], ['org_id' => 'org-2']])
        ->and(afinaOAuthStored($connection)[OAuthCredentials::ACCESS_TOKEN])->toBe($first)
        ->and(json_decode(afinaOAuthStored($connection)[OAuthCredentials::CLAIMS], true))->toBe(['org_id' => 'org-1'])
        ->and(afinaOAuthRepo()->get($connection->id())->status())->toBe('active')
        ->and(DB::table(OAuthStates::TABLE)->whereNull('consumed_at')->count())->toBe(0)
        ->and(DB::table(OAuthStates::TABLE)->whereNotNull('consumed_at')->count())->toBe(2)
        ->and(OAuthConnect::OUTCOMES)->toContain(OAuthConnect::GRANT_REFUSED);
});

it('judges the grant against the connection as it is when the grant is stored, not as it was before the exchange', function () {
    $this->server->jwtClaims = ['org_id' => 'org-1'];
    $connection = afinaConnections()->create('fakeveto', '', 'live', 'veto-2', ['org' => 'org-1'], ['client_id' => AFINA_OAUTH_CLIENT, 'client_secret' => AFINA_OAUTH_SECRET])->connection;
    // The company binding moves to org-2 while the provider answers a grant of org-1.
    $this->server->duringExchange = static fn () => DB::table('afina_connections')->where('id', $connection->id())
        ->update(['config' => json_encode(['org' => 'org-2'])]);

    $refused = afinaOAuthConnected($connection);

    expect($refused->outcome)->toBe(OAuthConnect::GRANT_REFUSED)
        ->and(AfinaVetoSource::$asked)->toBe([['org_id' => 'org-1']])
        ->and(afinaOAuthStored($connection))->not->toHaveKey(OAuthCredentials::ACCESS_TOKEN)
        ->and(DB::table(OAuthStates::TABLE)->whereNull('consumed_at')->count())->toBe(0)
        ->and(DB::table(OAuthStates::TABLE)->whereNotNull('consumed_at')->count())->toBe(1);
});

it('never asks a plain OAuth source about a grant', function () {
    expect(Illuminate\Container\Container::getInstance()->make(ConnectionSources::class)->acceptGrant(afinaBooksConnection(), ['org_id' => 'x']))->toBeNull()
        ->and(Illuminate\Container\Container::getInstance()->make(ConnectionSources::class)->verifyGrant(afinaBooksConnection('shop-books-2'), new Elcreator\aFina\Connections\OAuth\OAuthGrant('t')))->toBeNull()
        ->and(AfinaVetoSource::$asked)->toBe([]);
});
