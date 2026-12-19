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

    /**
     * The parameters of an OAuth redirect back (RFC 6749 Â§4.1.2, RFC 9207 `iss`) the public bounce passes on, besides
     * those the registered sources declare (OAuth\TokenEndpointDeclaringConnectionSource); nothing else.
     */
    public const PARAMS = ['state', 'code', 'error', 'error_description', 'error_uri', 'iss'];

    /**
     * A longer query string is no OAuth redirect back: the bounce refuses it. OAuth sets no size for the code, and the
     * state and provider-added parameters count too, so this allows 16 KiB. The forwarded URL carries no more than
     * the request the same server already let in, so the server's own request-line limit stays the real bound.
     */
    public const MAX_QUERY = 16384;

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
     * Whether a parameter the bounce would pass on came as something else than a string (`code[]=…`): dropping it
     * would let the module route finish without it, such as at the default token endpoint.
     *
     * @param array<string, mixed> $query
     * @param list<string> $declared
     */
    public static function malformed(array $query, array $declared = []): bool
    {
        foreach (array_unique([...self::PARAMS, ...$declared]) as $name) {
            if (array_key_exists($name, $query) && !is_string($query[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The query the bounce passes on: PARAMS and the declared parameters with a string value, in a fixed order, and
     * nothing else. The bounce knows no connection before the state is checked, so the declared ones are those of
     * every registered source; the module route reads only those the connection's profile declares.
     *
     * @param array<string, mixed> $query
     * @param list<string> $declared parameters registered sources declare (OAuthEndpointChoice::$param)
     * @return array<string, string>
     */
    public static function forward(array $query, array $declared = []): array
    {
        $out = [];

        foreach (array_unique([...self::PARAMS, ...$declared]) as $name) {
            if (isset($query[$name]) && is_string($query[$name])) {
                $out[$name] = $query[$name];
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

    /** Whether the URL is an http(s) address of this module's callback route, with no query, fragment or credentials. */
    public static function isModuleCallback(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && preg_match('~^https?$~i', (string) ($parts['scheme'] ?? '')) === 1 && ($parts['host'] ?? '') !== ''
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])
            && str_ends_with((string) ($parts['path'] ?? ''), '/modules/' . md5(aFinaServiceProvider::NAME) . '/' . self::PATH)
            && strpbrk($url, "\0\r\n\t \\") === false;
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
