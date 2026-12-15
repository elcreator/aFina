<?php

require_once __DIR__ . '/../oauth.php';

use AfinaTests\OAuth\FakeOAuthServer;
use Carbon\Carbon;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Manager\OAuthBounceController;
use Elcreator\aFina\Manager\OAuthCallback;
use EvolutionCMS\Support\ManagerReferer;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public OAuth redirect back: a page that sends the browser on to the module's callback route without the
 * provider's Referer, so the manager's referer check lets it through; old connects still finish on the module route.
 */

const AFINA_BOUNCE_SITE = 'https://shop.127.0.0.1.nip.io/';
const AFINA_BOUNCE_MANAGER = 'https://shop.127.0.0.1.nip.io/manager/';
const AFINA_BOUNCE_PUBLIC = 'https://shop.127.0.0.1.nip.io/afina/oauth/callback';

/** Dispatches a GET through `routes/public.php` with the given server variables. */
function afinaBounce(string $uri, array $server = []): Response
{
    $app = Container::getInstance();
    $router = new Router(new Dispatcher($app), $app);
    $router->middlewareGroup('web', []);
    $app->instance('router', $router);
    Facade::clearResolvedInstance('router');
    $app->instance(OAuthBounceController::class, new OAuthBounceController(AFINA_BOUNCE_MANAGER));

    $router->group([], afinaPath('routes/public.php'));
    $request = Request::create($uri, 'GET', [], [], [], $server);
    $app->instance('request', $request);
    $app->instance(Request::class, $request);

    return $router->dispatch($request);
}

/** The address the bounce page's script sends the browser to. */
function afinaBounceTarget(Response $response): string
{
    preg_match('/location\.replace\(("[^"]*")\)/', (string) $response->getContent(), $m);

    return (string) json_decode($m[1] ?? '""');
}

beforeEach(function () {
    $this->server = afinaOAuthBoot();
    $this->books = afinaBooksConnection();
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('answers the provider\'s redirect back with a page to the module route, whatever Referer it brings', function () {
    $response = afinaBounce('/afina/oauth/callback?state=s-1&code=c-2&Extra=x&x%5B%5D=v', [
        'HTTP_REFERER' => 'https://accounts.zoho.eu/',
        'HTTP_SEC_FETCH_SITE' => 'cross-site',
    ]);
    $page = (string) $response->getContent();
    $target = 'https://shop.127.0.0.1.nip.io/manager/modules/' . md5('aFina') . '/oauth/callback?state=s-1&code=c-2';

    expect($response->getStatusCode())->toBe(200)
        ->and(afinaBounceTarget($response))->toBe($target)
        ->and($page)->toContain('<meta name="referrer" content="no-referrer">')
        ->and($page)->toContain('<meta http-equiv="refresh" content="0;url=' . htmlspecialchars($target) . '">')
        ->and($page)->toContain('<a href="' . htmlspecialchars($target) . '" rel="noreferrer">Continue</a>')
        ->and($page)->not->toContain('Extra')
        ->and($page)->not->toContain('x%5B')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
});

it('answers the form with a trailing slash the same, and refuses a query no provider sends', function () {
    $slashed = afinaBounce('/afina/oauth/callback/?state=s-1&code=c-2');
    $long = afinaBounce('/afina/oauth/callback?state=s&code=' . str_repeat('a', OAuthCallback::MAX_QUERY));

    expect($slashed->getStatusCode())->toBe(200)
        ->and(afinaBounceTarget($slashed))->toEndWith('/oauth/callback?state=s-1&code=c-2')
        ->and($long->getStatusCode())->toBe(400)
        ->and($long->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $long->getContent())->not->toContain('aaaa');
});

it('passes on an authorization code longer than 4 KiB', function () {
    $code = str_repeat('c', 8000);
    $response = afinaBounce('/afina/oauth/callback?state=s-1&code=' . $code);

    expect($response->getStatusCode())->toBe(200)
        ->and(afinaBounceTarget($response))->toEndWith('/oauth/callback?state=s-1&code=' . $code);
});

it('escapes the passed parameters in the attribute, the link and the script', function () {
    $hostile = '"></a></script><script>alert(1)</script>&x=\'';
    $response = afinaBounce('/afina/oauth/callback?' . http_build_query(['state' => $hostile, 'error' => 'access_denied', 'error_description' => 'a&b', 'code' => ['x']]));
    $page = (string) $response->getContent();
    parse_str((string) parse_url(afinaBounceTarget($response), PHP_URL_QUERY), $query);

    expect($query)->toBe(['state' => $hostile, 'error' => 'access_denied', 'error_description' => 'a&b'])
        ->and(substr_count($page, '<script>'))->toBe(1)
        ->and(substr_count($page, '</script>'))->toBe(1)
        ->and($page)->not->toContain('alert(1)</script>')
        ->and($page)->not->toContain('"></a>');
});

it('passes the OAuth parameters first, then the declared ones with string values, and nothing else', function () {
    $query = ['location' => 'eu', 'state' => 's', 'code' => 'c', 'accounts-server' => 'https://accounts.zoho.eu', 'error' => ['x'],
        'iss' => 'https://accounts.zoho.eu', 'Upper' => 'u', 'list' => ['a'], '1st' => 'd'];

    expect(OAuthCallback::forward($query))->toBe(['state' => 's', 'code' => 'c', 'iss' => 'https://accounts.zoho.eu'])
        ->and(OAuthCallback::forward($query, ['accounts-server', 'list']))->toBe(['state' => 's', 'code' => 'c', 'iss' => 'https://accounts.zoho.eu', 'accounts-server' => 'https://accounts.zoho.eu']);
});

it('does not pass on a parameter no registered source declares', function () {
    $bounce = afinaBounce('/afina/oauth/callback?' . http_build_query(['state' => 's', 'code' => 'c', 'accounts-server' => 'https://accounts.zoho.eu']));
    parse_str((string) parse_url(afinaBounceTarget($bounce), PHP_URL_QUERY), $forwarded);

    expect($forwarded)->toBe(['state' => 's', 'code' => 'c']);
});

it('builds the public redirect URI from the site URL and keeps the module route among the candidates', function () {
    Container::getInstance()['config']->set('cms.settings.aFina.oauth.callback_url', '');

    expect(OAuthCallback::publicUrl(AFINA_BOUNCE_SITE))->toBe(AFINA_BOUNCE_PUBLIC)
        ->and(OAuthCallback::publicUrl('/'))->toBe('')
        ->and(OAuthCallback::managerUrl(AFINA_BOUNCE_MANAGER))->toBe('https://shop.127.0.0.1.nip.io/manager/modules/' . md5('aFina') . '/oauth/callback')
        ->and(OAuthCallback::candidates(AFINA_BOUNCE_SITE, AFINA_BOUNCE_MANAGER))->toBe([AFINA_BOUNCE_PUBLIC, OAuthCallback::managerUrl(AFINA_BOUNCE_MANAGER)]);

    Container::getInstance()['config']->set('cms.settings.aFina.oauth.callback_url', 'https://other.test/cb');

    expect(OAuthCallback::candidates(AFINA_BOUNCE_SITE, AFINA_BOUNCE_MANAGER))->toBe(['https://other.test/cb', AFINA_BOUNCE_PUBLIC, OAuthCallback::managerUrl(AFINA_BOUNCE_MANAGER)]);
});

it('connects through the bounce: the module route gets no Referer, so the manager\'s referer check lets it through', function () {
    Container::getInstance()['config']->set('cms.settings.aFina.oauth.callback_url', AFINA_BOUNCE_PUBLIC);
    $start = afinaManagerPost('oauthConnect', ['connection' => $this->books->id()]);
    $location = (string) $start->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $authorize);
    $back = $this->server->authorize($location);

    $bounce = afinaBounce('/afina/oauth/callback?' . http_build_query($back), ['HTTP_REFERER' => 'https://accounts.zoho.eu/', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);
    parse_str((string) parse_url(afinaBounceTarget($bounce), PHP_URL_QUERY), $forwarded);
    $done = afinaManagerRoute('GET', '/oauth/callback', $forwarded);

    expect($authorize['redirect_uri'])->toBe(AFINA_BOUNCE_PUBLIC)
        ->and($forwarded)->toBe(['state' => $back['state'], 'code' => $back['code']])
        ->and((string) $done->headers->get('Location'))->toEndWith('oauth=connected')
        ->and($this->server->calls('/oauth/token')[0]['body']['redirect_uri'] ?? null)->toBe(AFINA_BOUNCE_PUBLIC);

    if (class_exists(ManagerReferer::class)) {
        // The browser follows the page without a Referer; the provider's own Referer is what the check refuses.
        expect(ManagerReferer::allows(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_SITE' => 'cross-site'], AFINA_BOUNCE_SITE))->toBeTrue()
            ->and(ManagerReferer::allows(['REQUEST_METHOD' => 'GET', 'HTTP_REFERER' => 'https://accounts.zoho.eu/'], AFINA_BOUNCE_SITE))->toBeFalse();
    }
});

it('finishes a connect started with the module route after the default moved to the public bounce', function () {
    $started = afinaOAuthConnect()->start($this->books->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK);
    $back = $this->server->authorize((string) $started->url);

    $done = afinaOAuthConnect()->complete($back, AFINA_MCP_MANAGER, [AFINA_BOUNCE_PUBLIC, AFINA_OAUTH_CALLBACK]);

    expect($done->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and($this->server->calls('/oauth/token')[0]['body']['redirect_uri'] ?? null)->toBe(AFINA_OAUTH_CALLBACK);
});

it('still refuses a state whose redirect URI is none of the candidates', function () {
    $started = afinaOAuthConnect()->start($this->books->id(), AFINA_MCP_MANAGER, 'https://elsewhere.test/cb');
    $back = $this->server->authorize((string) $started->url);

    expect(afinaOAuthConnect()->complete($back, AFINA_MCP_MANAGER, [AFINA_BOUNCE_PUBLIC, AFINA_OAUTH_CALLBACK])->outcome)->toBe(OAuthConnect::REDIRECT_CHANGED)
        ->and($this->server->calls('/oauth/token'))->toBe([]);
});

it('asks to add the new redirect URI at the provider when an app registered by hand was connected with another', function () {
    $app = Container::getInstance();
    $card = fn () => (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->books->id()])->getContent();
    $hint = 'add this one there too';

    afinaOAuthConnected($this->books);
    $same = $card();
    $app['config']->set('cms.settings.aFina.oauth.callback_url', AFINA_BOUNCE_PUBLIC);
    $moved = $card();
    afinaOAuthRepo()->replaceOAuthCredentials($this->books->id(), [OAuthCredentials::CLIENT_REDIRECT => null]);
    // Connected before aFina kept the redirect URI, with a callback_url set: that one is still shown.
    $unknownConfigured = $card();

    expect(afinaOAuthStored($this->books)[OAuthCredentials::CLIENT_REDIRECT] ?? null)->toBeNull()
        ->and($same)->not->toContain($hint)
        ->and($moved)->toContain($hint)->toContain('value="' . AFINA_BOUNCE_PUBLIC . '"')
        ->and($unknownConfigured)->not->toContain($hint);
});

it('keeps the redirect URI of a connect with a client registered by hand', function () {
    afinaOAuthConnected($this->books);

    expect(afinaOAuthStored($this->books)[OAuthCredentials::CLIENT_REDIRECT] ?? null)->toBe(OAuthCredentials::redirectHash(AFINA_OAUTH_CALLBACK));
});

it('sends the browser back to the manager host the connect started from when the callback comes in on another host', function () {
    $started = 'https://admin.example.test/manager/modules/' . md5('aFina') . '/oauth/callback';
    $start = afinaOAuthConnect()->start($this->books->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK, $started);
    parse_str((string) parse_url((string) $start->url, PHP_URL_QUERY), $authorize);

    $bounce = afinaBounce('/afina/oauth/callback?state=' . $authorize['state'] . '&code=c-2');
    $unknown = afinaBounce('/afina/oauth/callback?state=' . str_repeat('a', 43) . '&code=c-2');

    expect(afinaBounceTarget($bounce))->toBe($started . '?state=' . $authorize['state'] . '&code=c-2')
        ->and(afinaBounceTarget($unknown))->toStartWith(OAuthCallback::managerUrl(AFINA_BOUNCE_MANAGER) . '?');
});

it('reads the stored return URL without using the state up, and drops it once the state is used up or expired', function () {
    $started = 'https://admin.example.test/manager/modules/' . md5('aFina') . '/oauth/callback';
    $start = afinaOAuthConnect()->start($this->books->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK, $started);
    parse_str((string) parse_url((string) $start->url, PHP_URL_QUERY), $authorize);
    $states = Container::getInstance()->make(OAuthStates::class);

    expect($states->returnUrl($authorize['state']))->toBe($started)
        ->and($states->returnUrl($authorize['state']))->toBe($started);

    Carbon::setTestNow(Carbon::now()->addSeconds(OAuthStates::TTL + 1));
    expect($states->returnUrl($authorize['state']))->toBeNull();
    Carbon::setTestNow();

    $states->consume($authorize['state']);
    expect($states->returnUrl($authorize['state']))->toBeNull();
});

it('follows a stored return URL only when it is an http(s) address of the module callback route', function (string $stored) {
    $start = afinaOAuthConnect()->start($this->books->id(), AFINA_MCP_MANAGER, AFINA_OAUTH_CALLBACK, $stored);
    parse_str((string) parse_url((string) $start->url, PHP_URL_QUERY), $authorize);

    expect(afinaBounceTarget(afinaBounce('/afina/oauth/callback?state=' . $authorize['state'])))
        ->toBe(OAuthCallback::managerUrl(AFINA_BOUNCE_MANAGER) . '?state=' . $authorize['state']);
})->with([
    'javascript' => ['javascript:alert(1)//modules/' . md5('aFina') . '/oauth/callback'],
    'other path' => ['https://evil.test/phish'],
    'query' => ['https://evil.test/modules/' . md5('aFina') . '/oauth/callback?x=1'],
    'credentials' => ['https://u:p@evil.test/modules/' . md5('aFina') . '/oauth/callback'],
    'protocol-relative' => ['//evil.test/modules/' . md5('aFina') . '/oauth/callback'],
]);
