<?php

require_once __DIR__ . '/../oauth.php';

use AfinaTests\OAuth\FakeOAuthServer;
use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\ConnectionAdmin;
use Elcreator\aFina\Manager\OAuthCallback;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;

/**
 * Connect in the manager: the button and the redirect URI on the connection card, the start and the callback routes
 * behind the module's session, CSRF and afina_manage, and the outcome shown afterwards.
 */

beforeEach(function () {
    $this->server = afinaOAuthBoot();
    $this->books = afinaBooksConnection();
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('shows Connect and the redirect URI to copy on the card of an OAuth connection, Connect again once connected', function () {
    $page = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->books->id()])->getContent();

    expect($page)->toContain('action="/modules/' . md5('aFina') . '/connections/oauth/connect"')
        ->toContain('name="connection" value="' . $this->books->id() . '"')
        ->toContain('>Connect</button>')
        ->toContain('value="' . AFINA_OAUTH_CALLBACK . '"')
        ->toContain('>Copy</button>')
        ->toContain('navigator.clipboard.writeText')
        ->and($page)->not->toContain('nip.io, or set');

    afinaOAuthConnected($this->books);
    $connected = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->books->id()])->getContent();
    $plain = (string) afinaManagerGet(['tab' => 'connections', 'edit' => afinaMcpConnection()->id()])->getContent();

    expect($connected)->toContain('>Connect again</button>')->toContain('Connected: aFina holds an authorization')
        ->and($plain)->not->toContain('connections/oauth/connect');
});

it('opens the provider in a new tab, since the module sits in the manager frame and providers refuse framing', function () {
    $form = '~<form[^>]*target="_blank"[^>]*action="[^"]*/connections/oauth/connect"~';
    $page = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->books->id()])->getContent();
    afinaOAuthConnected($this->books);
    $connected = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->books->id()])->getContent();

    expect($page)->toMatch($form)->toContain('opens in a new browser tab')
        ->and($connected)->toMatch($form)->toContain('opens in a new browser tab')
        ->and(substr_count($connected, 'target="_blank"'))->toBe(1);
});

it('suggests a nip.io host while the redirect URI is on localhost, and names the setting without one', function () {
    $this->app = Container::getInstance();
    $this->app['config']->set('cms.settings.aFina.oauth.callback_url', 'http://localhost:8080/manager/modules/x/oauth/callback');
    $local = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->books->id()])->getContent();
    $this->app['config']->set('cms.settings.aFina.oauth.callback_url', '');
    $none = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->books->id()])->getContent();

    expect($local)->toContain('shop.127.0.0.1.nip.io')
        ->and($none)->toContain('Set cms.settings.aFina.oauth.callback_url')
        ->and(OAuthCallback::local('http://127.0.0.1/x'))->toBeTrue()
        ->and(OAuthCallback::local('http://[::1]:8000/x'))->toBeTrue()
        ->and(OAuthCallback::local('http://shop.localhost/x'))->toBeTrue()
        ->and(OAuthCallback::local('https://shop.127.0.0.1.nip.io/x'))->toBeFalse()
        ->and(OAuthCallback::url())->toBe('');
});

it('connects through the module routes: start behind CSRF, the provider, the callback, the outcome on the card', function () {
    $missing = afinaManagerRoute('POST', '/connections/oauth/connect', ['connection' => $this->books->id()]);
    $start = afinaManagerRoute('POST', '/connections/oauth/connect', ['connection' => $this->books->id(), '_token' => AFINA_MANAGER_TOKEN]);
    $location = (string) $start->headers->get('Location');

    expect($missing->getStatusCode())->toBe(403)
        ->and($start->getStatusCode())->toBe(303)
        ->and($location)->toStartWith(FakeOAuthServer::AUTHORIZE . '?')
        ->and($start->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and((string) $start->headers->get('Cache-Control'))->toContain('no-store');

    $back = afinaManagerRoute('GET', '/oauth/callback', $this->server->authorize($location));
    $target = (string) $back->headers->get('Location');
    parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
    $page = (string) afinaManagerGet($query)->getContent();

    expect($back->getStatusCode())->toBe(303)
        ->and($back->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($target)->toStartWith('/modules/' . md5('aFina') . '?')
        ->and($query)->toBe(['tab' => 'connections', 'edit' => $this->books->id(), 'oauth' => 'connected'])
        ->and($page)->toContain('Connected. The connection was checked')
        ->and(afinaOAuthRepo()->get($this->books->id())->status())->toBe('active');
});

it('goes back to the card with the reason when the start is refused', function () {
    $noClient = afinaConnections()->create('fakebooks', '', 'live', 'no-client', ['label' => 'x'])->connection;

    $response = afinaManagerPost('oauthConnect', ['connection' => $noClient->id()]);
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($response->getStatusCode())->toBe(303)
        ->and($query)->toBe(['tab' => 'connections', 'edit' => $noClient->id(), 'oauth' => 'missing_client'])
        ->and((string) afinaManagerGet($query)->getContent())->toContain('Enter the client id and the client secret');
});

it('lets only a manager with afina_manage start or finish a connect; a refused callback leaves the state for the right one', function () {
    $query = afinaOAuthApprove($this->books);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $viewerPage = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $this->books->id()])->getContent();
    $viewerStart = afinaManagerPost('oauthConnect', ['connection' => $this->books->id()]);
    $viewerBack = afinaManagerRoute('GET', '/oauth/callback', $query);

    afinaMcpAs(0);
    $anonymous = afinaManagerRoute('GET', '/oauth/callback', $query);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $manager = afinaManagerRoute('GET', '/oauth/callback', $query);

    expect($viewerPage)->not->toContain('connections/oauth/connect')
        ->and($viewerStart->getStatusCode())->toBe(403)
        ->and((string) $viewerBack->headers->get('Location'))->toEndWith('oauth=forbidden')
        ->and((string) $anonymous->headers->get('Location'))->toEndWith('oauth=forbidden')
        ->and((string) $manager->headers->get('Location'))->toEndWith('oauth=connected');
});

it('never connects through the agent tools: the authorize URL carries the state', function () {
    $admin = new ConnectionAdmin(Container::getInstance(), new Access(AFINA_MCP_MANAGER, Access::MCP));

    $start = afinaOAuthCatch(fn () => $admin->oauthStart(['connection' => $this->books->id()], AFINA_OAUTH_CALLBACK));
    $callback = afinaOAuthCatch(fn () => $admin->oauthCallback([], AFINA_OAUTH_CALLBACK));

    expect($start)->toBeInstanceOf(AdminFailure::class)
        ->and($start->error)->toBe('refused')
        ->and($callback)->toBeInstanceOf(AdminFailure::class)
        ->and(afinaOAuthServer()->journal)->toBe([]);
});

it('audits the start and the callback with their outcome, never the state, the code or the URL', function () {
    $start = afinaManagerPost('oauthConnect', ['connection' => $this->books->id()]);
    $query = $this->server->authorize((string) $start->headers->get('Location'));
    afinaManagerRoute('GET', '/oauth/callback', $query);
    $audit = array_values(array_filter(afinaMcpLog()->records, static fn (array $r) => $r['message'] === 'aFina connection change'));
    $json = json_encode(afinaMcpLog()->records);

    expect(array_map(static fn (array $r) => [$r['context']['action'], $r['context']['outcome'], $r['context']['actor_id']], $audit))->toBe([
        ['oauth_connect', 'redirect', 'manager:' . AFINA_MCP_MANAGER],
        ['oauth_callback', 'connected', 'manager:' . AFINA_MCP_MANAGER],
    ])->and($json)->not->toContain($query['state'])
        ->and($json)->not->toContain($query['code'])
        ->and($json)->not->toContain('auth.provider.test');
});

it('shows only known outcomes and has an English string for each', function () {
    $lang = require afinaPath('lang/en/global.php');
    $page = (string) afinaManagerGet(['tab' => 'connections', 'oauth' => '<b>x</b>'])->getContent();

    expect(array_values(array_diff(array_map(static fn (string $o) => 'oauth_outcome_' . $o, ConnectionAdmin::OAUTH_OUTCOMES), array_keys($lang))))->toBe([])
        ->and($page)->not->toContain('oauth_outcome_')
        ->and($page)->not->toContain('<b>x</b>');
});
