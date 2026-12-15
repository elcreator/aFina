<?php

namespace Elcreator\aFina\Manager;

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET afina/oauth/callback`, public: the provider's redirect back lands here with the provider's Referer, which the
 * manager's referer check would refuse. It exchanges nothing and reads no session: it answers with a page that sends
 * the browser on to the module's callback route with the same OAuth parameters and no Referer (the meta tag, since a
 * server may override the Referrer-Policy header). The module route checks the state and the manager's session.
 * The target is the module route on the manager host the connect started from, read (not used up) from the open
 * state, since the callback may come in on another host where the manager has no session; otherwise the site's own.
 */
final class OAuthBounceController
{
    /** @param string|null $managerUrl the site's absolute manager URL; null reads EVO_MANAGER_URL */
    public function __construct(private readonly ?string $managerUrl = null)
    {
    }

    public function __invoke(Request $request): Response
    {
        $app = Container::getInstance();
        $ui = new Ui($app->bound('translator') ? $app['translator'] : null, '', '', '', []);

        if (strlen((string) $request->server('QUERY_STRING', '')) > OAuthCallback::MAX_QUERY) {
            return self::plain($ui->t('oauth_bounce_too_long'), 400);
        }

        $declared = self::declared($app);

        if ($declared === null) {
            // A parameter of unknown meaning may pick the token endpoint: without it the code would go to the default one.
            if (array_diff(array_keys($request->query->all()), OAuthCallback::PARAMS) !== []) {
                return self::plain($ui->t('oauth_bounce_unavailable'), 503);
            }

            $declared = [];
        }

        if (OAuthCallback::malformed($request->query->all(), $declared)) {
            return self::plain($ui->t('oauth_bounce_malformed'), 400);
        }

        $target = self::started($app, $request->query->get('state')) ?? OAuthCallback::managerUrl($this->managerUrl);

        if ($target === '') {
            return self::plain($ui->t('oauth_bounce_no_manager'), 404);
        }

        $query = OAuthCallback::forward($request->query->all(), $declared);
        $url = $query === [] ? $target : $target . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $attr = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $json = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="referrer" content="no-referrer">'
            . '<meta name="robots" content="noindex"><meta http-equiv="refresh" content="0;url=' . $attr . '"><title>aFina</title></head>'
            . '<body><p><a href="' . $attr . '" rel="noreferrer">' . htmlspecialchars($ui->t('oauth_bounce_continue'), ENT_QUOTES, 'UTF-8') . '</a></p>'
            . '<script>location.replace(' . $json . ');</script></body></html>';

        return new Response($html, 200, self::headers() + ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * The parameters the registered sources declare, or null (logged) when a source fails to say: then only a redirect
     * back with nothing but the standard parameters may pass.
     *
     * @return list<string>|null
     */
    private static function declared(Container $app): ?array
    {
        try {
            return $app->bound(ConnectionSources::class) ? $app->make(ConnectionSources::class)->redirectParams() : [];
        } catch (\Throwable $e) {
            aFinaServiceProvider::logger($app)->warning('aFina OAuth callback: the declared redirect parameters could not be read', [
                'exception' => (new \ReflectionClass($e))->getShortName(), 'message' => SecretMask::redact($e->getMessage(), 200)]);

            return null;
        }
    }

    /** The module callback URL stored with the open state, when it is one. */
    private static function started(Container $app, mixed $state): ?string
    {
        if (!is_string($state) || $state === '') {
            return null;
        }

        try {
            $url = $app->make(OAuthStates::class)->returnUrl($state);
        } catch (\Throwable) {
            return null;
        }

        return $url !== null && OAuthCallback::isModuleCallback($url) ? $url : null;
    }

    private static function plain(string $text, int $status): Response
    {
        return new Response($text, $status, self::headers() + ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        return ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex'];
    }
}
