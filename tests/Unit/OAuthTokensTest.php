<?php

require_once __DIR__ . '/../oauth.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\ConnectionAdmin;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\OAuth\Hybrid\HybridOAuthClient;
use Elcreator\aFina\Connections\OAuth\OAuthClient;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\OAuthException;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;
use Elcreator\aFina\Mcp\Tools\ConnectionsTool;
use Elcreator\aFina\Mcp\Tools\ConnectionTestTool;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;

/**
 * OAuthTokens: one grant per connection for every process, renewed before it expires under the row lock, a refused
 * grant moving the connection to needs_reauth, nothing for paused or disabled connections, and token writes that
 * never make the manager's form conflict.
 */

beforeEach(function () {
    $this->server = afinaOAuthBoot();
    $this->books = afinaBooksConnection();
    afinaOAuthConnected($this->books);
    $this->grants = fn () => count(array_filter($this->server->calls('/oauth/token'), static fn (array $c) => ($c['body']['grant_type'] ?? '') === 'refresh_token'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('hands out the stored access token and renews it 5 minutes before it expires, not earlier, keeping a refresh token not sent again', function () {
    $tokens = OAuthTokens::for($this->books);
    $first = $tokens->accessToken();
    $refresh = afinaOAuthStored($this->books)[OAuthCredentials::REFRESH_TOKEN];

    afinaAdvance(3600 - 301);
    $still = OAuthTokens::for($this->books)->accessToken();
    afinaAdvance(2);
    $renewed = $tokens->accessToken();
    $call = array_values(array_filter($this->server->calls('/oauth/token'), static fn (array $c) => $c['body']['grant_type'] === 'refresh_token'))[0];

    expect($still)->toBe($first)
        ->and($renewed)->not->toBe($first)
        ->and(($this->grants)())->toBe(1)
        ->and($call['auth'])->toBe('basic')
        ->and($call['body'])->toMatchArray(['grant_type' => 'refresh_token', 'refresh_token' => $refresh])
        ->and(afinaOAuthStored($this->books))->toMatchArray([
            OAuthCredentials::ACCESS_TOKEN => $renewed,
            OAuthCredentials::REFRESH_TOKEN => $refresh,
            OAuthCredentials::EXPIRES_AT => (string) (Carbon::now()->getTimestamp() + 3600),
        ]);
});

it('stores a rotated refresh token and refreshes with it next time', function () {
    $this->server->rotate = true;
    $invoice = afinaInvoiceConnection();
    afinaOAuthConnected($invoice);
    $old = afinaOAuthStored($invoice)[OAuthCredentials::REFRESH_TOKEN];

    afinaAdvance(3600);
    OAuthTokens::for($invoice)->accessToken();
    $rotated = afinaOAuthStored($invoice)[OAuthCredentials::REFRESH_TOKEN];
    afinaAdvance(3600);
    OAuthTokens::for($invoice)->accessToken();
    $bodies = array_column(array_filter($this->server->calls('/oauth/token'), static fn (array $c) => $c['body']['grant_type'] === 'refresh_token'), 'body');

    expect($rotated)->not->toBe($old)
        ->and(array_column($bodies, 'refresh_token'))->toBe([$old, $rotated])
        ->and(array_column($bodies, 'resource'))->toBe(['https://api.provider.test/v1/agent', 'https://api.provider.test/v1/agent'])
        ->and(afinaOAuthRepo()->get($invoice->id())->status())->toBe('active');
});

it('lets two processes share one grant: one refresh between them', function () {
    $a = OAuthTokens::for($this->books);
    $b = OAuthTokens::for($this->books);
    $old = $a->accessToken();
    expect($b->accessToken())->toBe($old);

    afinaAdvance(3600);
    $fromA = $a->accessToken();
    $fromB = $b->accessToken();
    $fromC = OAuthTokens::for($this->books->id())->accessToken();

    expect($fromA)->not->toBe($old)
        ->and($fromB)->toBe($fromA)
        ->and($fromC)->toBe($fromA)
        ->and(($this->grants)())->toBe(1);
});

it('renews on demand and clears a stored token on invalidate only while it is still the one handed out', function () {
    $a = OAuthTokens::for($this->books);
    $b = OAuthTokens::for($this->books);
    $old = $a->accessToken();
    $b->accessToken();

    $renewed = $a->renew();
    $b->invalidate();

    expect($renewed)->not->toBe($old)
        ->and(afinaOAuthStored($this->books)[OAuthCredentials::ACCESS_TOKEN])->toBe($renewed);

    $a->invalidate();
    $fresh = $b->accessToken();

    expect(afinaOAuthStored($this->books)[OAuthCredentials::ACCESS_TOKEN])->toBe($fresh)
        ->and($fresh)->not->toBe($renewed)
        ->and(($this->grants)())->toBe(2);
});

it('moves an active connection to needs_reauth when the grant is refused, and sends nothing after that', function (string $how, string $reason) {
    match ($how) {
        'revoked' => $this->server->revokeAll(),
        'connection_revoked' => $this->server->inject('/oauth/token', 401, ['error' => 'invalid_token', 'error_description' => 'connection_revoked']),
        'client' => $this->server->inject('/oauth/token', 401, ['error' => 'invalid_client']),
    };
    afinaAdvance(3600);
    $refresh = afinaOAuthStored($this->books)[OAuthCredentials::REFRESH_TOKEN];

    $e = afinaOAuthCatch(fn () => OAuthTokens::for($this->books)->accessToken());
    $connection = afinaOAuthRepo()->get($this->books->id());
    $calls = count($this->server->calls('/oauth/token'));
    $after = afinaOAuthCatch(fn () => OAuthTokens::for($this->books)->accessToken());

    expect($e)->toBeInstanceOf(OAuthException::class)
        ->and([$e->reason, $e->oauthError])->toBe([OAuthException::REFUSED, $reason])
        ->and([$connection->status(), $connection->statusReason()])->toBe(['needs_reauth', $reason])
        ->and(afinaOAuthStored($this->books))->not->toHaveKey(OAuthCredentials::ACCESS_TOKEN)
        ->and(afinaOAuthStored($this->books)[OAuthCredentials::REFRESH_TOKEN])->toBe($refresh)
        ->and($after->reason)->toBe(OAuthException::INACTIVE)
        ->and(count($this->server->calls('/oauth/token')))->toBe($calls);
})->with([
    'owner revoked access' => ['revoked', 'invalid_grant'],
    'connection_revoked' => ['connection_revoked', 'connection_revoked'],
    'client refused' => ['client', 'invalid_client'],
]);

it('takes a revoked authorization reported by the package from an API call', function () {
    OAuthTokens::for($this->books)->reportRevoked('connection_revoked');

    expect(afinaOAuthRepo()->get($this->books->id())->status())->toBe('needs_reauth')
        ->and(afinaOAuthRepo()->get($this->books->id())->statusReason())->toBe('connection_revoked')
        ->and(afinaOAuthStored($this->books))->not->toHaveKey(OAuthCredentials::ACCESS_TOKEN);
});

it('changes nothing when the token endpoint is down', function (string|int $fault) {
    $before = afinaOAuthStored($this->books);
    $this->server->inject('/oauth/token', $fault, ['error' => 'temporarily_unavailable']);
    afinaAdvance(3600);

    $e = afinaOAuthCatch(fn () => OAuthTokens::for($this->books)->accessToken());

    expect($e->reason)->toBe(OAuthException::UNREACHABLE)
        ->and(afinaOAuthRepo()->get($this->books->id())->status())->toBe('active')
        ->and(afinaOAuthStored($this->books))->toBe($before);
})->with(['network' => 'network', '503' => 503, '429' => 429]);

it('hands out nothing for a paused or disabled connection, not even for the check, and never moves it', function (string $status) {
    afinaOAuthRepo()->transitionStatus($this->books->id(), $status, 'owner');
    afinaAdvance(3600);
    $this->server->revokeAll();
    $calls = count($this->server->journal);

    $e = afinaOAuthCatch(fn () => OAuthTokens::for($this->books)->accessToken());
    $check = afinaOAuthCatch(fn () => OAuthTokens::forCheck($this->books)->accessToken());

    expect([$e->reason, $check->reason])->toBe([OAuthException::INACTIVE, OAuthException::INACTIVE])
        ->and(count($this->server->journal))->toBe($calls)
        ->and(afinaOAuthRepo()->get($this->books->id())->status())->toBe($status);
})->with(['paused', 'disabled']);

it('hands out tokens of a pending or needs_reauth connection only for its check', function () {
    afinaOAuthRepo()->transitionStatus($this->books->id(), 'needs_reauth', 'invalid_grant');

    $e = afinaOAuthCatch(fn () => OAuthTokens::for($this->books)->accessToken());
    $forCheck = OAuthTokens::forCheck($this->books)->accessToken();
    $tested = afinaConnections()->test($this->books->id());

    expect($e->reason)->toBe(OAuthException::INACTIVE)
        ->and($forCheck)->toBe(afinaOAuthStored($this->books)[OAuthCredentials::ACCESS_TOKEN])
        ->and($tested->connection->status())->toBe('active');
});

it('says not connected, or needs a new connect, without a usable grant', function () {
    $fresh = afinaBooksConnection('fresh');
    $notConnected = afinaOAuthCatch(fn () => OAuthTokens::forCheck($fresh)->accessToken());

    $this->server->issueRefresh = false;
    $once = afinaBooksConnection('once');
    afinaOAuthConnected($once);
    afinaAdvance(3600);
    $expired = afinaOAuthCatch(fn () => OAuthTokens::for($once)->accessToken());

    expect($notConnected->reason)->toBe(OAuthException::NOT_CONNECTED)
        ->and([$expired->reason, $expired->oauthError])->toBe([OAuthException::REFUSED, 'token_expired'])
        ->and(afinaOAuthRepo()->get($once->id())->status())->toBe('needs_reauth')
        ->and(OAuthTokens::for($fresh)->connected())->toBeFalse()
        ->and(OAuthTokens::for($this->books)->connected())->toBeTrue();
});

it('counts a grant of another client as none', function () {
    $this->server->client('books-app-0002', 'books-secret-0002-zz');
    $saved = afinaConnections()->setCredentials($this->books->id(), ['client_id' => 'books-app-0002', 'client_secret' => 'books-secret-0002-zz']);

    expect($saved->connection->status())->toBe('pending_auth')
        ->and(OAuthTokens::for($this->books)->connected())->toBeFalse();
});

it('refuses to use a rotating refresh token inside an open transaction, whose rollback would lose it', function () {
    $invoice = afinaInvoiceConnection();
    afinaOAuthConnected($invoice);
    $cached = DB::transaction(fn () => OAuthTokens::for($invoice)->accessToken());
    afinaAdvance(3600);
    $calls = count($this->server->journal);

    $e = afinaOAuthCatch(fn () => DB::transaction(fn () => OAuthTokens::for($invoice)->accessToken()));
    $nonRotating = DB::transaction(fn () => OAuthTokens::for($this->books)->accessToken());

    expect($cached)->toBe(afinaOAuthStored($invoice)[OAuthCredentials::ACCESS_TOKEN])
        ->and($e->reason)->toBe(OAuthException::IN_TRANSACTION)
        ->and(count($this->server->journal))->toBe($calls + 1)
        ->and($nonRotating)->toBe(afinaOAuthStored($this->books)[OAuthCredentials::ACCESS_TOKEN])
        ->and(OAuthTokens::for($invoice)->accessToken())->not->toBe($cached);
});

it('writes tokens without raising credentials_revision: the owner\'s form saves after a refresh and keeps its secrets', function () {
    $seen = afinaOAuthRepo()->get($this->books->id());
    afinaAdvance(3600);
    OAuthTokens::for($this->books)->accessToken();
    $access = afinaOAuthStored($this->books)[OAuthCredentials::ACCESS_TOKEN];

    $this->server->clients[AFINA_OAUTH_CLIENT]['secret'] = 'books-secret-rotated-zz';
    $saved = (new ConnectionAdmin(Container::getInstance(), Access::current(Access::MANAGER)))->save([
        'action' => 'credentials', 'connection' => $this->books->id(), 'credentials_revision' => (string) $seen->credentialsRevision(),
        'credentials' => ['client_secret' => 'books-secret-rotated-zz'],
    ]);
    afinaAdvance(3600);
    $renewed = OAuthTokens::for($this->books)->accessToken();

    expect(afinaOAuthRepo()->get($this->books->id())->credentialsRevision())->toBe($seen->credentialsRevision() + 1)
        ->and($saved['connection']['status'])->toBe('active')
        ->and(afinaOAuthStored($this->books)['client_secret'])->toBe('books-secret-rotated-zz')
        ->and($renewed)->not->toBe($access);
});

it('lists only the declared secrets as stored and refuses OAuth keys from anyone but the kernel', function () {
    $keys = afinaConnections()->storedSecretKeys($this->books->id());
    $edit = (new ConnectionAdmin(Container::getInstance(), Access::current(Access::MANAGER)))->edit(['connection' => $this->books->id()]);

    expect($keys)->toBe(['client_id', 'client_secret'])
        ->and($edit['oauth'])->toBe(['connected' => true, 'redirect_hash' => OAuthCredentials::redirectHash(AFINA_OAUTH_CALLBACK)])
        ->and(json_encode($edit))->not->toContain(afinaOAuthStored($this->books)[OAuthCredentials::ACCESS_TOKEN])
        ->and(afinaOAuthCatch(fn () => afinaOAuthRepo()->replaceOAuthCredentials($this->books->id(), ['client_secret' => 'x'])))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(afinaOAuthCatch(fn () => afinaConnections()->setCredentials($this->books->id(), ['access_token' => 'forged'])))->not->toBeNull();
});

it('revokes at the provider and clears the grant on disconnect', function () {
    $refresh = afinaOAuthStored($this->books)[OAuthCredentials::REFRESH_TOKEN];

    OAuthTokens::for($this->books)->disconnect();
    $revoke = $this->server->calls('/oauth/revoke')[0];
    $connection = afinaOAuthRepo()->get($this->books->id());

    expect($revoke['auth'])->toBe('basic')
        ->and($revoke['body'])->toBe(['token' => $refresh, 'token_type_hint' => 'refresh_token'])
        ->and($this->server->refreshTokens[$refresh]['revoked'])->toBeTrue()
        ->and(array_intersect(array_keys(afinaOAuthStored($this->books)), OAuthCredentials::GRANT))->toBe([])
        ->and([$connection->status(), $connection->statusReason()])->toBe(['pending_auth', 'disconnected'])
        ->and(afinaOAuthCatch(fn () => OAuthTokens::for($this->books)->accessToken())->reason)->toBe(OAuthException::INACTIVE);
});

it('keeps tokens and secrets out of logs, checks, status reasons and exception messages', function () {
    afinaAdvance(3600);
    OAuthTokens::for($this->books)->accessToken();
    $stored = afinaOAuthStored($this->books);
    $this->server->revokeAll();
    afinaAdvance(3600);
    $e = afinaOAuthCatch(fn () => OAuthTokens::for($this->books)->accessToken());
    afinaConnections()->test($this->books->id());
    $row = DB::table('afina_connections')->where('id', $this->books->id())->first();
    $everything = json_encode([afinaMcpLog()->records, $row->health, $row->status_reason, $row->config, $e->getMessage()]);

    foreach ([$stored['access_token'], $stored['refresh_token'], AFINA_OAUTH_SECRET, base64_encode(AFINA_OAUTH_CLIENT . ':' . AFINA_OAUTH_SECRET)] as $secret) {
        expect($everything)->not->toContain($secret);
    }

    expect($everything)->not->toContain('Bearer ')->and($row->status)->toBe('needs_reauth');
});

it('keeps tokens and the OAuth keys out of the agent tools', function () {
    $stored = afinaOAuthStored($this->books);
    $listed = afinaMcpCall(ConnectionsTool::class, ['provider' => 'fakebooks']);
    $tested = afinaMcpCall(ConnectionTestTool::class, ['connection' => $this->books->id()]);
    $json = $listed['json'] . $tested['json'];

    expect($listed['ok'])->toBeTrue()
        ->and($tested['ok'])->toBeTrue()
        ->and($json)->toContain($this->books->id());

    foreach ([$stored['access_token'], $stored['refresh_token'], AFINA_OAUTH_SECRET, 'oauth_client', 'grant_client', 'expires_at'] as $secret) {
        expect($json)->not->toContain($secret);
    }
});

it('connects and refreshes through the service provider\'s own wiring, whose HTTP factory a later fake reaches', function () {
    $app = Container::getInstance();
    // The provider's OAuth bindings, taken from a scratch container so the test's keys and sources stay.
    $scratch = new Container();
    $scratch->instance('config', new ConfigRepository());
    (new aFinaServiceProvider($scratch))->register();

    foreach ([OAuthStates::class, OAuthClient::class, OAuthConnect::class] as $abstract) {
        $binding = $scratch->getBindings()[$abstract];
        $app->forgetInstance($abstract);
        $app->bind($abstract, $binding['concrete'], $binding['shared']);
    }
    // Resolved before the fake, as a worker would; then what Http::fake() does: swap the container's factory.
    $app->make(OAuthClient::class);
    $app->instance(Factory::class, $this->server->attach(new Factory()));
    $connection = afinaBooksConnection('wired');

    $done = afinaOAuthConnected($connection);
    afinaAdvance(3600);
    $token = OAuthTokens::for($connection)->accessToken();

    expect($app->make(OAuthClient::class))->toBeInstanceOf(HybridOAuthClient::class)
        ->and([$done->outcome, $done->status])->toBe(['connected', 'active'])
        ->and($token)->toBe(afinaOAuthStored($connection)[OAuthCredentials::ACCESS_TOKEN])
        ->and(($this->grants)())->toBe(1);
});

it('reads the connection again on every call: a pause, a disconnect or a refused grant elsewhere stops a cached token', function (string $change, string $reason) {
    $tokens = OAuthTokens::for($this->books);
    $tokens->accessToken();

    match ($change) {
        'paused' => afinaOAuthRepo()->transitionStatus($this->books->id(), 'paused', 'owner'),
        'disabled' => afinaConnections()->disable($this->books->id()),
        'needs_reauth' => OAuthTokens::for($this->books)->reportRevoked(),
        'disconnected' => OAuthTokens::for($this->books)->disconnect(),
    };

    expect(afinaOAuthCatch(fn () => $tokens->accessToken())?->reason)->toBe($reason);
})->with([
    'paused' => ['paused', OAuthException::INACTIVE],
    'disabled' => ['disabled', OAuthException::INACTIVE],
    'needs_reauth' => ['needs_reauth', OAuthException::INACTIVE],
    'disconnected' => ['disconnected', OAuthException::INACTIVE],
]);

it('ignores a revocation reported for a token of an older grant', function () {
    $old = OAuthTokens::for($this->books);
    $old->accessToken();
    afinaOAuthConnected($this->books);
    $current = afinaOAuthStored($this->books)[OAuthCredentials::ACCESS_TOKEN];

    $old->reportRevoked();
    $connection = afinaOAuthRepo()->get($this->books->id());

    expect($connection->status())->toBe('active')
        ->and(afinaOAuthStored($this->books)[OAuthCredentials::ACCESS_TOKEN])->toBe($current)
        ->and(OAuthTokens::for($this->books)->accessToken())->toBe($current);
});

it('uses a token without a refresh token until it really expires, not up to the refresh margin', function () {
    $this->server->issueRefresh = false;
    $this->server->ttl = 600;
    $short = afinaBooksConnection('short');
    afinaOAuthConnected($short);
    $token = afinaOAuthStored($short)[OAuthCredentials::ACCESS_TOKEN];

    afinaAdvance(500);
    $within = OAuthTokens::for($short)->accessToken();
    $status = afinaOAuthRepo()->get($short->id())->status();
    afinaAdvance(100);
    $expired = afinaOAuthCatch(fn () => OAuthTokens::for($short)->accessToken());

    expect($within)->toBe($token)
        ->and($status)->toBe('active')
        ->and([$expired->reason, $expired->oauthError])->toBe([OAuthException::REFUSED, 'token_expired']);
});

it('refreshes a token that lives shorter than the margin once, at half its lifetime, not on every call', function () {
    $this->server->ttl = 60;
    $short = afinaBooksConnection('short-lived');
    afinaOAuthConnected($short);
    $first = afinaOAuthStored($short)[OAuthCredentials::ACCESS_TOKEN];

    $calls = [OAuthTokens::for($short)->accessToken(), OAuthTokens::for($short)->accessToken()];
    afinaAdvance(31);
    $renewed = OAuthTokens::for($short)->accessToken();
    $again = [OAuthTokens::for($short)->accessToken(), OAuthTokens::for($short)->accessToken()];

    expect($calls)->toBe([$first, $first])
        ->and($renewed)->not->toBe($first)
        ->and($again)->toBe([$renewed, $renewed])
        ->and(($this->grants)())->toBe(1);
});

it('keeps no expiry of the token handed out, which nothing read', function () {
    expect(property_exists(OAuthTokens::class, 'expiresAt'))->toBeFalse();
});

it('keeps the access token when only the refresh of an automatic test is refused', function (string $how) {
    $manager = afinaConnections();
    $old = OAuthTokens::for($this->books)->accessToken();
    $stored = afinaOAuthStored($this->books);
    $seen = [];
    afinaOAuthServer()->revokeAll();

    [$answer, $refused] = afinaOAuthRepo()->observing($manager->get($this->books->id()), function () use ($how, &$seen) {
        $tokens = OAuthTokens::forCheck($this->books);

        if ($how === 'renewal') {
            $seen[] = afinaOAuthCatch(fn () => $tokens->renew())?->reason;
        } else {
            $tokens->accessToken();
            $how === 'invalidated' ? $tokens->invalidate() : $tokens->reportRevoked();
        }

        // A retry within the test does not get the token it just gave up on.
        $seen[] = afinaOAuthCatch(fn () => $tokens->accessToken())?->reason;

        return 'done';
    });
    $calls = count($this->server->calls('/oauth/token'));

    expect(end($seen))->toBe(OAuthException::REFUSED)
        ->and($refused)->toBeTrue()
        ->and(afinaOAuthStored($this->books))->toBe($stored)
        ->and(afinaOAuthRepo()->get($this->books->id())->status())->toBe('active')
        ->and(OAuthTokens::for($this->books)->accessToken())->toBe($old)
        ->and(count($this->server->calls('/oauth/token')))->toBe($calls);
})->with(['renewal', 'invalidated', 'reported']);

it('stores a rotated grant of a refresh made during an automatic test', function () {
    $this->server->rotate = true;
    $invoice = afinaInvoiceConnection();
    afinaOAuthConnected($invoice);
    $before = afinaOAuthStored($invoice);

    [$token] = afinaOAuthRepo()->observing(afinaOAuthRepo()->get($invoice->id()), function () use ($invoice) {
        $tokens = OAuthTokens::forCheck($invoice);
        $tokens->accessToken();
        $tokens->invalidate();

        return $tokens->accessToken();
    });

    expect(afinaOAuthStored($invoice))->toMatchArray([OAuthCredentials::ACCESS_TOKEN => $token])
        ->and($token)->not->toBe($before[OAuthCredentials::ACCESS_TOKEN])
        ->and(afinaOAuthStored($invoice)[OAuthCredentials::REFRESH_TOKEN])->not->toBe($before[OAuthCredentials::REFRESH_TOKEN]);
});
