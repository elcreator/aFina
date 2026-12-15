<?php

namespace Elcreator\aFina\Manager;

use Elcreator\aFina\aFinaServiceProvider;
use Illuminate\Container\Container;

/**
 * aFina's one OAuth redirect URI for every package. By default the public `afina/oauth/callback` under the site URL:
 * it only bounces the browser, without a Referer, to the module's `oauth/callback` route, which sits behind the
 * manager session, the module ACL and afina_manage like every other module page and finishes the connect. The
 * provider cannot be sent to the manager route directly, because the manager's referer check (`validate_referer`)
 * refuses a request that comes with the provider's Referer. Built from `oauth.callback_url` or the site's constants,
 * never from the request's Host header: a forged host must not become the redirect URI a client is registered for.
 */
final class OAuthCallback
{
    public const PATH = 'oauth/callback';
    public const PUBLIC_PATH = 'afina/oauth/callback';

    /** The parameters of an OAuth redirect back (RFC 6749 §4.1.2) the public bounce passes on; nothing else. */
    public const PARAMS = ['state', 'code', 'error', 'error_description'];

    /**
     * A longer query string is no OAuth redirect back: the bounce refuses it. OAuth sets no size for the code, and the
     * state and provider-added parameters count too, so this allows 16 KiB. The forwarded URL carries no more than
     * the request the same server already let in, so the server's own request-line limit stays the real bound.
     */
    public const MAX_QUERY = 16384;

    /** How many parameters besides PARAMS the bounce passes on. */
    public const MAX_EXTRA = 8;

    /** The absolute redirect URI, or '' when the site has no absolute URL to build it from. */
    public static function url(): string
    {
        return self::configured() ?: self::publicUrl();
    }

    /** `oauth.callback_url`, or '' when not set. */
    public static function configured(): string
    {
        $app = Container::getInstance();

        return $app->bound('config') ? trim((string) $app['config']->get('cms.settings.' . aFinaServiceProvider::NAME . '.oauth.callback_url', '')) : '';
    }

    /** The public bounce under the site's EVO_SITE_URL (never from a request), or ''. */
    public static function publicUrl(?string $siteUrl = null): string
    {
        $site = $siteUrl ?? self::constant(['EVO_SITE_URL', 'MODX_SITE_URL']);

        return preg_match('~^https?://~i', $site) === 1 ? rtrim($site, '/') . '/' . self::PUBLIC_PATH : '';
    }

    /** The module's callback route, where the bounce sends the browser and where redirect URIs of earlier versions point. */
    public static function managerUrl(?string $managerUrl = null): string
    {
        $base = self::moduleBase($managerUrl);

        return $base === '' ? '' : $base . '/' . self::PATH;
    }

    /**
     * Every redirect URI a callback on the module route may have been started with: the current one, the public
     * bounce and the module route itself (connects started before an upgrade). The state's hash picks one of them.
     *
     * @return list<string>
     */
    public static function candidates(?string $siteUrl = null, ?string $managerUrl = null): array
    {
        $urls = [self::configured() ?: self::publicUrl($siteUrl), self::publicUrl($siteUrl), self::managerUrl($managerUrl)];

        return array_values(array_unique(array_filter($urls, static fn (string $url) => $url !== '')));
    }

    /**
     * The query the bounce passes on: the known parameters with a string value, in a fixed order, then up to
     * MAX_EXTRA others with a short lowercase name and a string value, such as Zoho's `accounts-server`. The bounce
     * knows no connection before the state is checked, so it cannot ask a profile which ones it declared; the module
     * route reads only the parameters the connection's profile declares (OAuthProfile::$tokenEndpoint).
     *
     * @param array<string, mixed> $query
     * @param list<string> $extra parameters a provider is known to add to its redirect back
     * @return array<string, string>
     */
    public static function forward(array $query, array $extra = []): array
    {
        $out = [];

        foreach (array_unique([...self::PARAMS, ...$extra]) as $name) {
            if (isset($query[$name]) && is_string($query[$name])) {
                $out[$name] = $query[$name];
            }
        }

        $more = 0;

        foreach ($query as $name => $value) {
            if ($more < self::MAX_EXTRA && is_string($name) && !isset($out[$name]) && is_string($value)
                && preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $name) === 1) {
                $out[$name] = $value;
                $more++;
            }
        }

        return $out;
    }

    /** The module's absolute root URL from the site's EVO_MANAGER_URL (never from a request), or ''. */
    public static function moduleBase(?string $managerUrl = null): string
    {
        $manager = $managerUrl ?? self::constant(['EVO_MANAGER_URL', 'MODX_MANAGER_URL']);

        return preg_match('~^https?://~i', $manager) === 1 ? rtrim($manager, '/') . '/modules/' . md5(aFinaServiceProvider::NAME) : '';
    }

    /** Whether the URL points at this machine by a name many providers refuse (localhost, 127.x, ::1). */
    public static function local(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        return $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '::1' || $host === '0.0.0.0'
            || preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/D', $host) === 1;
    }

    /** @param list<string> $names */
    private static function constant(array $names): string
    {
        foreach ($names as $name) {
            $value = defined($name) ? constant($name) : null;

            if (is_string($value) && preg_match('~^https?://~i', $value) === 1) {
                return $value;
            }
        }

        return '';
    }
}
