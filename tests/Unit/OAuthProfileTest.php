<?php

require_once __DIR__ . '/../oauth.php';

use AfinaTests\OAuth\FakeOAuthServer;
use Carbon\Carbon;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\OAuth\Hybrid\HybridOAuthClient;
use Elcreator\aFina\Connections\OAuth\OAuthConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthException;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\OAuthRegistration;
use Illuminate\Http\Client\Factory;

/**
 * The OAuth profile a package declares and the protocol client on hybridauth: what the profile accepts, how the
 * client authenticates, what it reads from a token answer and how it classifies failures without the provider's text.
 */

beforeEach(function () {
    $this->server = afinaOAuthBoot();
    $this->client = new HybridOAuthClient($this->server->attach(new Factory()));
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaOAuthProfile(array $overrides = []): OAuthProfile
{
    return new OAuthProfile(...$overrides + ['authorizeUrl' => FakeOAuthServer::AUTHORIZE, 'tokenUrl' => FakeOAuthServer::TOKEN]);
}

it('accepts only http(s) endpoints, known PKCE and client authentication modes and plain extra headers', function (array $bad) {
    expect(afinaOAuthCatch(fn () => afinaOAuthProfile($bad)))->toBeInstanceOf(InvalidArgumentException::class);
})->with([
    'authorize URL' => [['authorizeUrl' => 'javascript:alert(1)']],
    'token URL' => [['tokenUrl' => 'ftp://x']],
    'resource' => [['resource' => 'not a url']],
    'pkce' => [['pkce' => 'plain']],
    'client auth' => [['clientAuth' => 'private_key_jwt']],
    'scope with a space' => [['scopes' => ['a b']]],
    'Authorization header' => [['headers' => ['Authorization' => 'Basic x']]],
    'header with a newline' => [['headers' => ['X-A' => "a\nb"]]],
]);

it('builds the registration body around aFina\'s callback and never takes redirect_uris from the package', function () {
    $post = new OAuthRegistration(FakeOAuthServer::REGISTER, ['client_name' => 'Shop', 'grant_types' => ['authorization_code']]);

    expect($post->body('https://shop.test/cb', OAuthProfile::CLIENT_POST))->toBe([
        'redirect_uris' => ['https://shop.test/cb'], 'client_name' => 'Shop', 'grant_types' => ['authorization_code'],
        'response_types' => ['code'], 'token_endpoint_auth_method' => 'client_secret_post',
    ])->and(afinaOAuthCatch(fn () => new OAuthRegistration(FakeOAuthServer::REGISTER, ['redirect_uris' => ['https://evil.test']])))->toBeInstanceOf(InvalidArgumentException::class);
});

it('authenticates the client in the form body when the profile says post', function () {
    $profile = afinaOAuthProfile(['clientAuth' => OAuthProfile::CLIENT_POST, 'pkce' => OAuthProfile::PKCE_SUPPORTED]);
    $request = $this->client->authorizationRequest($profile, AFINA_OAUTH_CLIENT, AFINA_OAUTH_SECRET, AFINA_OAUTH_CALLBACK, str_repeat('s', 43));
    $query = $this->server->authorize($request['url']);

    $grant = $this->client->exchangeCode($profile, AFINA_OAUTH_CLIENT, AFINA_OAUTH_SECRET, AFINA_OAUTH_CALLBACK, $query['code'], $request['verifier']);
    $call = $this->server->calls('/oauth/token')[0];

    expect($request['verifier'])->toMatch('/^[a-f0-9]{64}$/')
        ->and($call['auth'])->toBe('post')
        ->and($call['headers'])->not->toHaveKey('Authorization')
        ->and($call['body'])->toMatchArray(['client_id' => AFINA_OAUTH_CLIENT, 'client_secret' => AFINA_OAUTH_SECRET, 'code_verifier' => $request['verifier']])
        ->and([$grant->expiresIn, $grant->scope])->toBe([3600, 'openid offline_access'])
        ->and($grant->refreshToken)->toStartWith('fake-refresh-');
});

it('reads the claims of a JWT access token and extra answer fields without verifying anything, and nothing from opaque tokens', function () {
    $this->server->jwtClaims = ['org_id' => 77, 'aud' => ['a', 'b']];
    $profile = afinaOAuthProfile(['pkce' => OAuthProfile::PKCE_NONE, 'claims' => ['org_id', 'aud', 'missing'], 'fields' => ['token_type']]);
    $request = $this->client->authorizationRequest($profile, AFINA_OAUTH_CLIENT, AFINA_OAUTH_SECRET, AFINA_OAUTH_CALLBACK, str_repeat('s', 43));
    $grant = $this->client->exchangeCode($profile, AFINA_OAUTH_CLIENT, AFINA_OAUTH_SECRET, AFINA_OAUTH_CALLBACK, $this->server->authorize($request['url'])['code'], null);

    expect($grant->claims)->toBe(['org_id' => '77', 'aud' => '["a","b"]', 'token_type' => 'Bearer'])
        ->and(HybridOAuthClient::jwtClaims('opaque-token'))->toBe([])
        ->and(HybridOAuthClient::jwtClaims('a.!!!.c'))->toBe([]);
});

it('classifies a failed token request by status and OAuth error only, never keeping the provider\'s text', function (int $status, array $body, string $reason, ?string $code) {
    $this->server->inject('/oauth/token', $status, $body);

    $e = afinaOAuthCatch(fn () => $this->client->refresh(afinaOAuthProfile(), AFINA_OAUTH_CLIENT, AFINA_OAUTH_SECRET, 'fake-refresh-x'));

    expect($e)->toBeInstanceOf(OAuthException::class)
        ->and([$e->reason, $e->oauthError, $e->httpStatus])->toBe([$reason, $code, $status])
        ->and($e->getMessage())->not->toContain('zzleak');
})->with([
    'invalid_grant' => [400, ['error' => 'invalid_grant', 'error_description' => 'zzleak token fake-refresh-x'], OAuthException::REFUSED, 'invalid_grant'],
    'unauthorized' => [401, ['message' => 'zzleak'], OAuthException::REFUSED, 'unauthorized'],
    'invalid_request' => [400, ['error' => 'invalid_request', 'error_description' => 'zzleak'], OAuthException::REJECTED, 'invalid_request'],
    'unusable code' => [400, ['error' => 'Zz Leak <b>'], OAuthException::REJECTED, null],
    'server error' => [502, ['error' => 'zzleak'], OAuthException::UNREACHABLE, 'zzleak'],
    'no access token' => [200, ['token_type' => 'Bearer', 'note' => 'zzleak'], OAuthException::INVALID_RESPONSE, null],
]);

it('refuses a profile whose provider declares a key aFina keeps for OAuth', function () {
    $sources = new ConnectionSources();
    $sources->add(new class extends AbstractConnectionSource implements OAuthConnectionSource {
        public function schemas(): array
        {
            return [new ConnectionSchema('clash', 'x', ['live'], [new ConnectionField('access_token', 'string', false, true)])];
        }

        public function oauthProfile(Connection $connection): ?OAuthProfile
        {
            return afinaOAuthProfile();
        }
    });
    $connection = new Connection('00000000-0000-0000-0000-000000000001', 'clash', 'x', 'live', 'a', 'pending_auth', [], 0, 0, null, false);

    expect(afinaOAuthCatch(fn () => $sources->oauthProfile($connection)))->toBeInstanceOf(ConnectionException::class);
});

it('keeps hybridauth behind the one gateway namespace', function () {
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', $file->getPathname());

        if ($file->getExtension() === 'php' && !str_contains($path, '/src/Connections/OAuth/Hybrid/') && str_contains((string) file_get_contents($path), 'Hybridauth\\')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});
