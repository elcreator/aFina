<?php

/**
 * Test bootstrap.
 *
 * Everything the CMS would define at boot is stubbed here rather than booting
 * the CMS: these are unit tests against a real (in-memory SQLite) database
 * built by the package's own migrations, not tests against a running site.
 */

require __DIR__ . '/autoload.php';
require __DIR__ . '/Support/hybridauth.php';

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/afina-tests-' . getmypid();
@mkdir($root . '/core/custom', 0775, true);
@mkdir($root . '/storage', 0775, true);
// Erasure marks need a pepper; tests that check a missing one move this file aside.
file_put_contents($root . '/core/custom/afina-erasure.pepper', base64_encode(random_bytes(32)) . "\n");

define('AFINA_TEST_ROOT', $root);
define('EVO_BASE_PATH', AFINA_TEST_ROOT . '/');
define('EVO_CORE_PATH', AFINA_TEST_ROOT . '/core/');
define('EVO_STORAGE_PATH', AFINA_TEST_ROOT . '/storage');

define('IN_MANAGER_MODE', false);
define('IN_INSTALL_MODE', false);
define('EVO_API_MODE', false);

/**
 * Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the
 * documented seam for this); container lookups go to the test container.
 */
final class AfinaTestCore
{
    public static ?AfinaTestCore $instance = null;

    /** Settings `evo()->getConfig()` answers with; tests may write to it. */
    public static array $config = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function getLocale(): string
    {
        return 'en';
    }

    public function getConfig(string $key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    /** The manager eMCP would run a tool call as; 0 is nobody. */
    public static int $loginUserId = 0;

    /** @var list<string> permissions of that manager's session */
    public static array $permissions = [];

    public function getLoginUserID(string $context = ''): int
    {
        return self::$loginUserId;
    }

    public function hasPermission($pm, $context = ''): int
    {
        return (int) in_array($pm, self::$permissions, true);
    }
}

define('EVO_CLASS', AfinaTestCore::class);

// The CMS translator needs a booted container; tests assert on keys, not text.
if (!function_exists('__')) {
    function __($key = null, $replace = [], $locale = null)
    {
        $text = (string) $key;

        foreach ((array) $replace as $search => $value) {
            $text = str_replace(':' . $search, (string) $value, $text);
        }

        return $text;
    }
}

// Loaded from here rather than a `Pest.php`: Pest's root is the borrowed core,
// which would never discover one living in this package.
require __DIR__ . '/helpers.php';

register_shutdown_function(static function () use ($root) {
    afinaRemoveTree($root);
});
