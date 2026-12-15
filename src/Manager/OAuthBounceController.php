<?php

namespace Elcreator\aFina\Manager;

use Elcreator\aFina\Connections\ConnectionSources;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET afina/oauth/callback`, public: the provider's redirect back lands here with the provider's Referer, which the
 * manager's referer check would refuse. It exchanges nothing and reads no session: it answers with a page that sends
 * the browser on to the module's callback route with the same OAuth parameters and no Referer (the meta tag, since a
 * server may override the Referrer-Policy header). The module route checks the state and the manager's session.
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
        $target = OAuthCallback::managerUrl($this->managerUrl);

        if ($target === '') {
            return self::plain($ui->t('oauth_bounce_no_manager'), 404);
        }

        if (strlen((string) $request->server('QUERY_STRING', '')) > OAuthCallback::MAX_QUERY) {
            return self::plain($ui->t('oauth_bounce_too_long'), 400);
        }

        $query = OAuthCallback::forward($request->query->all(), self::declared($app));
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
     * The parameters the registered sources declare; none when a source fails to say, so the standard ones still pass.
     *
     * @return list<string>
     */
    private static function declared(Container $app): array
    {
        try {
            return $app->bound(ConnectionSources::class) ? $app->make(ConnectionSources::class)->redirectParams() : [];
        } catch (\Throwable) {
            return [];
        }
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
