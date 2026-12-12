<?php

require_once __DIR__ . '/../oauth.php';

use AfinaTests\OAuth\FakeOAuthServer;
use Carbon\Carbon;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;

/**
 * The kernel's OAuth connect flow over the fake server: start (registration, state, PKCE), the callback with every
 * way it can go wrong, and the status a connect leads to. A refused or late callback stores nothing.
 */

beforeEach(function () {
    $this->server = afinaOAuthBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array<string, string> the query of an authorize URL */
function afinaOAuthQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

it('connects a provider without PKCE or scopes: authorize URL, code exchange with HTTP Basic, grant stored, connection active', function () {
    $connection = afinaBooksConnection();
    $started = afinaOAuthConnect()->start($connection->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $query = afinaOAuthQuery((string) $started->url);

    expect($connection->status())->toBe('pending_auth')
        ->and($started->outcome)->toBe(OAuthConnect::REDIRECT)
        ->and((string) $started->url)->toStartWith(FakeOAuthServer::AUTHORIZE . '?')
        ->and($query)->toMatchArray(['response_type' => 'code', 'client_id' => AFINA_OAUTH_CLIENT, 'redirect_uri' => AFINA_OAUTH_CALLBACK])
        ->and($query['state'])->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and($query)->not->toHaveKeys(['code_challenge', 'code_challenge_method', 'scope', 'resource'])
        ->and(DB::table(OAuthStates::TABLE)->value('state_hash'))->toBe(hash('sha256', $query['state']))
        ->and(DB::table(OAuthStates::TABLE)->value('verifier'))->toBeNull();

    $done = afinaOAuthConnect()->complete($this->server->authorize((string) $started->url), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $call = $this->server->calls('/oauth/token')[0];
    $stored = afinaOAuthStored($connection);

    expect([$done->outcome, $done->status, $done->connectionId])->toBe([OAuthConnect::CONNECTED, 'active', $connection->id()])
        ->and($call['auth'])->toBe('basic')
        ->and($call['headers']['User-Agent'][0] ?? null)->toBe('FakeBooks/1.0')
        ->and($call['body'])->toMatchArray(['grant_type' => 'authorization_code', 'redirect_uri' => AFINA_OAUTH_CALLBACK])
        ->and($call['body'])->not->toHaveKeys(['code_verifier', 'client_secret', 'resource'])
        ->and($stored[OAuthCredentials::ACCESS_TOKEN])->toStartWith('fake-access-')
        ->and($stored[OAuthCredentials::REFRESH_TOKEN])->toStartWith('fake-refresh-')
        ->and($stored[OAuthCredentials::EXPIRES_AT])->toBe((string) (Carbon::now()->getTimestamp() + 3600))
        ->and($stored[OAuthCredentials::GRANT_CLIENT])->toBe(OAuthCredentials::clientHash(AFINA_OAUTH_CLIENT))
        ->and(afinaOAuthRepo()->get($connection->id())->credentialsRevision())->toBe($connection->credentialsRevision());
});

it('registers a client once (DCR), sends PKCE S256, scopes and the resource, and keeps the org_id claim as a hint', function () {
    $this->server->requirePkce = true;
    $this->server->resource = 'https://api.provider.test/v1/agent';
    $this->server->jwtClaims = ['org_id' => 'org-42', 'sub' => 'user-7'];
    $connection = afinaInvoiceConnection();

    $started = afinaOAuthConnect()->start($connection->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $query = afinaOAuthQuery((string) $started->url);
    $registration = $this->server->calls('/oauth/register')[0];

    expect($registration['body'])->toMatchArray([
        'redirect_uris' => [AFINA_OAUTH_CALLBACK], 'client_name' => 'aFina shop', 'resources' => ['https://api.provider.test/v1/agent'],
        'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'client_secret_basic',
    ])->and($query)->toMatchArray([
        'client_id' => 'dcr-client-1', 'code_challenge_method' => 'S256', 'scope' => 'openid offline_access invoice:read',
        'resource' => 'https://api.provider.test/v1/agent',
    ])->and($query['code_challenge'])->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and(DB::table(OAuthStates::TABLE)->value('verifier'))->not->toBeNull();

    $done = afinaOAuthConnect()->complete($this->server->authorize((string) $started->url), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $exchange = $this->server->calls('/oauth/token')[0]['body'];

    expect([$done->outcome, $done->status])->toBe([OAuthConnect::CONNECTED, 'active'])
        ->and($exchange['code_verifier'])->toMatch('/^[a-f0-9]{64}$/')
        ->and($exchange['resource'])->toBe('https://api.provider.test/v1/agent')
        ->and(json_decode(afinaOAuthStored($connection)[OAuthCredentials::CLAIMS], true))->toBe(['org_id' => 'org-42'])
        ->and(afinaOAuthRepo()->lastCheck($connection->id())['message'])->toBe('Connected to organization org-42.');

    // A reconnect reuses the registered client.
    afinaOAuthConnected($connection);

    expect($this->server->calls('/oauth/register'))->toHaveCount(1);
});

it('registers again when the callback URL changed, but keeps the working client and grant until the new connect succeeds', function () {
    $connection = afinaInvoiceConnection();
    afinaOAuthConnected($connection);
    $before = afinaOAuthStored($connection);
    $moved = 'https://shop.example.test/manager/modules/x/oauth/callback';

    // The owner starts with the new URL, then denies: the old client and grant keep working.
    $denied = afinaOAuthConnect()->start($connection->id(), AFINA_MCP_MANAGER, $moved);
    $deniedQuery = $this->server->authorize((string) $denied->url);
    $deniedDone = afinaOAuthConnect()->complete(['error' => 'access_denied', 'state' => $deniedQuery['state']], AFINA_MCP_MANAGER, $moved);
    afinaAdvance(3600);
    $token = OAuthTokens::for($connection)->accessToken();

    expect($deniedDone->outcome)->toBe(OAuthConnect::ACCESS_DENIED)
        ->and(afinaOAuthQuery((string) $denied->url)['client_id'])->not->toBe($before[OAuthCredentials::CLIENT_ID])
        ->and(afinaOAuthStored($connection)[OAuthCredentials::CLIENT_ID])->toBe($before[OAuthCredentials::CLIENT_ID])
        ->and(afinaOAuthStored($connection)[OAuthCredentials::CLIENT_REDIRECT])->toBe($before[OAuthCredentials::CLIENT_REDIRECT])
        ->and(afinaConnections()->oauthConnected($connection->id()))->toBeTrue()
        ->and($token)->toBe(afinaOAuthStored($connection)[OAuthCredentials::ACCESS_TOKEN])
        ->and(json_encode(DB::table(OAuthStates::TABLE)->get()))->not->toContain('dcr-secret-');

    // The next start reuses the pending registration; approving swaps client and grant together.
    $started = afinaOAuthConnect()->start($connection->id(), AFINA_MCP_MANAGER, $moved);
    $pending = afinaOAuthQuery((string) $started->url)['client_id'];
    $done = afinaOAuthConnect()->complete($this->server->authorize((string) $started->url), AFINA_MCP_MANAGER, $moved);
    $after = afinaOAuthStored($connection);

    expect($this->server->calls('/oauth/register'))->toHaveCount(2)
        ->and($pending)->toBe(afinaOAuthQuery((string) $denied->url)['client_id'])
        ->and([$done->outcome, $done->status])->toBe([OAuthConnect::CONNECTED, 'active'])
        ->and($after[OAuthCredentials::CLIENT_ID])->toBe($pending)
        ->and($after[OAuthCredentials::CLIENT_REDIRECT])->toBe(OAuthCredentials::redirectHash($moved))
        ->and($after[OAuthCredentials::GRANT_CLIENT])->toBe(OAuthCredentials::clientHash($pending))
        ->and($after[OAuthCredentials::ACCESS_TOKEN])->not->toBe($token);
});

it('says why a registration failed and stores no client', function (string|int $fault, string $outcome) {
    $connection = afinaInvoiceConnection();
    $this->server->inject('/oauth/register', $fault, ['error' => 'invalid_client_metadata']);

    $started = afinaOAuthConnect()->start($connection->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);

    expect($started->outcome)->toBe($outcome)
        ->and($started->url)->toBeNull()
        ->and(afinaOAuthStored($connection))->toBe([])
        ->and(DB::table(OAuthStates::TABLE)->count())->toBe(0);
})->with([
    'refused' => [400, OAuthConnect::REGISTRATION_FAILED],
    'network' => ['network', OAuthConnect::UNREACHABLE],
]);

it('refuses to start without a client, a redirect URI, an OAuth profile or for a disabled connection', function () {
    $noClient = afinaConnections()->create('fakebooks', '', 'live', 'no-client', ['label' => 'x'])->connection;
    $disabled = afinaBooksConnection('disabled-one');
    afinaConnections()->disable($disabled->id());
    $plain = afinaMcpConnection();

    expect(afinaOAuthConnect()->start($noClient->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome)->toBe(OAuthConnect::MISSING_CLIENT)
        ->and(afinaOAuthConnect()->start($disabled->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome)->toBe(OAuthConnect::DISABLED)
        ->and(afinaOAuthConnect()->start($plain->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome)->toBe(OAuthConnect::NOT_OAUTH)
        ->and(afinaOAuthConnect()->start(afinaBooksConnection('x2')->id(), AFINA_MCP_MANAGER, '')->outcome)->toBe(OAuthConnect::NO_SITE_URL)
        ->and(afinaOAuthConnect()->start('00000000-0000-0000-0000-000000000000', AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome)->toBe(OAuthConnect::NOT_FOUND)
        ->and(afinaOAuthConnect()->start($noClient->id(), 0, AFINA_OAUTH_CALLBACK)->outcome)->toBe(OAuthConnect::NO_SESSION)
        ->and(DB::table(OAuthStates::TABLE)->count())->toBe(0);
});

it('refuses a wrong, unknown, expired, replayed or superseded state and stores nothing', function () {
    $connection = afinaBooksConnection();
    $connect = afinaOAuthConnect();
    $first = afinaOAuthApprove($connection);
    $second = afinaOAuthApprove($connection);

    $outcomes = [
        'garbage' => $connect->complete(['state' => 'x', 'code' => 'c'], AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome,
        'missing' => $connect->complete(['code' => 'c'], AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome,
        'unknown' => $connect->complete(['state' => OAuthStates::generate(), 'code' => 'c'], AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome,
        'superseded' => $connect->complete($first, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome,
    ];
    afinaAdvance(OAuthStates::TTL + 1);
    $outcomes['expired'] = $connect->complete($second, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome;
    $outcomes['replayed'] = $connect->complete($second, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK)->outcome;

    expect($outcomes)->toBe([
        'garbage' => OAuthStates::INVALID, 'missing' => OAuthStates::INVALID, 'unknown' => OAuthStates::INVALID,
        'superseded' => OAuthStates::USED, 'expired' => OAuthStates::EXPIRED, 'replayed' => OAuthStates::USED,
    ])->and($this->server->calls('/oauth/token'))->toBe([])
        ->and(afinaOAuthStored($connection))->not->toHaveKey(OAuthCredentials::ACCESS_TOKEN)
        ->and(afinaOAuthRepo()->get($connection->id())->status())->toBe('pending_auth');
});

it('accepts the callback only in the session of the manager who started, once', function () {
    $connection = afinaBooksConnection();
    $query = afinaOAuthApprove($connection);

    $other = afinaOAuthConnect()->complete($query, 9, AFINA_OAUTH_CALLBACK);
    $again = afinaOAuthConnect()->complete($query, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $noSession = afinaOAuthConnect()->complete(afinaOAuthApprove($connection), 0, AFINA_OAUTH_CALLBACK);

    expect([$other->outcome, $again->outcome, $noSession->outcome])->toBe([OAuthConnect::USER_MISMATCH, OAuthStates::USED, OAuthConnect::NO_SESSION])
        ->and($this->server->calls('/oauth/token'))->toBe([])
        ->and(afinaOAuthStored($connection))->not->toHaveKey(OAuthCredentials::ACCESS_TOKEN);
});

it('changes nothing on a denied access, an expired code or a provider error, even for a working connection', function () {
    $connection = afinaBooksConnection();
    afinaOAuthConnected($connection);
    $before = afinaOAuthStored($connection);

    $denied = afinaOAuthApprove($connection);
    $denied = afinaOAuthConnect()->complete(['error' => 'access_denied', 'state' => $denied['state']], AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $failed = afinaOAuthApprove($connection);
    $failed = afinaOAuthConnect()->complete(['error' => 'server_error', 'state' => $failed['state']], AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $late = afinaOAuthApprove($connection);
    afinaAdvance(301);
    $expired = afinaOAuthConnect()->complete($late, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);

    expect([$denied->outcome, $failed->outcome, $expired->outcome])->toBe([OAuthConnect::ACCESS_DENIED, OAuthConnect::AUTHORIZATION_FAILED, OAuthConnect::CODE_REFUSED])
        ->and(afinaOAuthStored($connection))->toBe($before)
        ->and(afinaOAuthRepo()->get($connection->id())->status())->toBe('active');
});

it('refuses a callback for a connection disabled meanwhile, or with another redirect URI or client', function () {
    $connection = afinaBooksConnection();
    $disabledQuery = afinaOAuthApprove($connection);
    afinaConnections()->disable($connection->id());
    $disabled = afinaOAuthConnect()->complete($disabledQuery, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    afinaConnections()->enable($connection->id());

    $redirect = afinaOAuthConnect()->complete(afinaOAuthApprove($connection), AFINA_MCP_MANAGER, 'https://elsewhere.test/cb');
    $clientQuery = afinaOAuthApprove($connection);
    $this->server->client('books-app-0002', 'books-secret-0002-zz');
    afinaConnections()->setCredentials($connection->id(), ['client_id' => 'books-app-0002', 'client_secret' => 'books-secret-0002-zz']);
    $client = afinaOAuthConnect()->complete($clientQuery, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);

    expect([$disabled->outcome, $redirect->outcome, $client->outcome])->toBe([OAuthConnect::DISABLED, OAuthConnect::REDIRECT_CHANGED, OAuthConnect::CLIENT_CHANGED])
        ->and($this->server->calls('/oauth/token'))->toBe([])
        ->and(afinaOAuthStored($connection))->not->toHaveKey(OAuthCredentials::ACCESS_TOKEN);
});

it('needs PKCE where the provider requires it: a profile without PKCE gets no code', function () {
    $this->server->requirePkce = true;
    $connection = afinaBooksConnection();

    $query = afinaOAuthApprove($connection);
    $done = afinaOAuthConnect()->complete($query, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);

    expect($query)->toHaveKey('error')
        ->and($done->outcome)->toBe(OAuthConnect::AUTHORIZATION_FAILED)
        ->and(afinaOAuthRepo()->get($connection->id())->status())->toBe('pending_auth');
});

it('says when the token endpoint cannot be reached or refuses the client, storing nothing', function () {
    $connection = afinaBooksConnection();
    $this->server->inject('/oauth/token', 'network');
    $unreachable = afinaOAuthConnect()->complete(afinaOAuthApprove($connection), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $this->server->inject('/oauth/token', 401, ['error' => 'invalid_client']);
    $refused = afinaOAuthConnect()->complete(afinaOAuthApprove($connection), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $this->server->inject('/oauth/token', 200, ['token_type' => 'Bearer']);
    $empty = afinaOAuthConnect()->complete(afinaOAuthApprove($connection), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);

    expect([$unreachable->outcome, $refused->outcome, $empty->outcome])->toBe([OAuthConnect::UNREACHABLE, OAuthConnect::CLIENT_REFUSED, OAuthConnect::FAILED])
        ->and(afinaOAuthStored($connection))->not->toHaveKey(OAuthCredentials::ACCESS_TOKEN);
});

it('connects again from needs_reauth and from a refused grant', function () {
    $connection = afinaBooksConnection();
    afinaOAuthConnected($connection);
    afinaOAuthRepo()->transitionStatus($connection->id(), 'needs_reauth', 'invalid_grant');

    $done = afinaOAuthConnected($connection);

    expect([$done->outcome, $done->status])->toBe([OAuthConnect::CONNECTED, 'active'])
        ->and(afinaOAuthRepo()->get($connection->id())->statusReason())->toBeNull();
});

it('keeps the state, the code, the verifier and the tokens out of the logs and the state table', function () {
    $connection = afinaInvoiceConnection();
    $query = afinaOAuthApprove($connection);
    afinaOAuthConnect()->complete($query, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    afinaOAuthConnect()->complete($query, AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $stored = afinaOAuthStored($connection);
    $verifier = $this->server->calls('/oauth/token')[0]['body']['code_verifier'];
    $everything = json_encode([afinaMcpLog()->records, DB::table(OAuthStates::TABLE)->get(), DB::table('afina_connections')->get(['config', 'health', 'status_reason'])]);

    foreach ([$query['state'], $query['code'], $verifier, $stored['access_token'], $stored['refresh_token'], $stored['oauth_client_secret']] as $secret) {
        expect($everything)->not->toContain($secret);
    }
});

it('issues a state under the connection row lock, so a start cannot slip between a callback\'s check and its write', function () {
    $connection = afinaBooksConnection();
    $log = [];
    $events = DB::connection()->getEventDispatcher();
    $events->listen(TransactionBeginning::class, static function () use (&$log) {
        $log[] = 'begin';
    });
    $events->listen(TransactionCommitted::class, static function () use (&$log) {
        $log[] = 'commit';
    });
    DB::listen(static function ($query) use (&$log) {
        $log[] = afinaPlainSql($query->sql);
    });

    afinaOAuthConnect()->start($connection->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);

    // The outermost transaction still open at the insert of the state must start by reading the connection row.
    $insert = array_key_last(array_filter($log, static fn (string $e) => str_starts_with($e, 'insert into ' . OAuthStates::TABLE)));
    $open = [];
    foreach (array_slice($log, 0, $insert, true) as $i => $entry) {
        match ($entry) {
            'begin' => $open[] = $i,
            'commit' => array_pop($open),
            default => null,
        };
    }
    $first = $open === [] ? null : $log[$open[0] + 1];

    expect($insert)->not->toBeNull()
        ->and($open)->not->toBe([])
        ->and($first)->toContain('from afina_connections where id = ?');
});
