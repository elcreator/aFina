<?php

namespace Elcreator\aFina\Manager;

use Elcreator\aFina\aFinaServiceProvider;
use Illuminate\Container\Container;

/**
 * aFina's one OAuth redirect URI for every package: the module's `oauth/callback` route, which sits behind the
 * manager session, the module ACL and afina_manage like every other module page. Built from `oauth.callback_url` or
 * the site's EVO_MANAGER_URL, never from the request's Host header: a forged host must not become the redirect URI
 * a client is registered for.
 */
final class OAuthCallback
{
    public const PATH = 'oauth/callback';

    /** The absolute redirect URI, or '' when the site has no absolute manager URL to build it from. */
    public static function url(): string
    {
        $app = Container::getInstance();
        $configured = $app->bound('config') ? trim((string) $app['config']->get('cms.settings.' . aFinaServiceProvider::NAME . '.oauth.callback_url', '')) : '';

        if ($configured !== '') {
            return $configured;
        }

        $base = self::moduleBase();

        return $base === '' ? '' : $base . '/' . self::PATH;
    }

    /** The module's absolute root URL from the site's EVO_MANAGER_URL (never from a request), or ''. */
    public static function moduleBase(): string
    {
        foreach (['EVO_MANAGER_URL', 'MODX_MANAGER_URL'] as $name) {
            $manager = defined($name) ? constant($name) : null;

            if (is_string($manager) && preg_match('~^https?://~i', $manager) === 1) {
                return rtrim($manager, '/') . '/modules/' . md5(aFinaServiceProvider::NAME);
            }
        }

        return '';
    }

    /** Whether the URL points at this machine by a name many providers refuse (localhost, 127.x, ::1). */
    public static function local(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        return $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '::1' || $host === '0.0.0.0'
            || preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/D', $host) === 1;
    }
}
