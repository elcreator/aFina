<?php

require_once __DIR__ . '/mcp.php';

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Manager\ModuleController;
use EvolutionCMS\Middleware\VerifyCsrfToken;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Symfony\Component\HttpFoundation\Response;

/**
 * Manager module test wiring: the MCP fixtures (marker in every place a secret or personal data
 * could hide), the real Blade compiler over the package views and a real translator over
 * lang/en, plus a connector's remedy string in a second namespace.
 */

const AFINA_MANAGER_TOKEN = 'csrf-session-token-1';

function afinaManagerBoot(string $locale = 'en'): Container
{
    return afinaManagerViews(afinaMcpBoot(), $locale);
}

/** Blade over the package views and a translator over lang/en (plus a connector's strings) in $app. */
function afinaManagerViews(Container $app, string $locale = 'en'): Container
{
    $files = new Filesystem();

    $connector = AFINA_TEST_ROOT . '/lang-adolibarr';
    is_dir($connector . '/en') || mkdir($connector . '/en', 0775, true);
    file_put_contents($connector . '/en/global.php', "<?php return ['error_order_source_missing' => 'Install sCommerce or fix the order source, then redeliver.'];");

    $loader = new FileLoader($files, afinaPath('lang'));
    $loader->addNamespace(aFinaServiceProvider::NAME, afinaPath('lang'));
    $loader->addNamespace('aDolibarr', $connector);
    $translator = new Translator($loader, $locale);
    $app->instance('translator', $translator);

    $cache = AFINA_TEST_ROOT . '/views-cache';
    is_dir($cache) || mkdir($cache, 0775, true);
    $blade = new BladeCompiler($files, $cache);
    $resolver = new EngineResolver();
    $resolver->register('blade', static fn () => new CompilerEngine($blade, $files));
    $finder = new FileViewFinder($files, []);
    $finder->addNamespace(aFinaServiceProvider::NAME, afinaPath('views'));
    $factory = new Factory($resolver, $finder, new Dispatcher($app));
    $factory->setContainer($app);
    $app->instance('view', $factory);

    $app->bound(IssuerRuleStore::class) || $app->instance(IssuerRuleStore::class, new IssuerRuleStore($app->make(IssuerRegistry::class), static fn () => []));

    $_SESSION['_token'] = AFINA_MANAGER_TOKEN;
    $_SESSION['mgrValidated'] = 1;

    return $app;
}

/** The module page of a tab, as the signed-in manager. */
function afinaManagerGet(array $query = []): Response
{
    return (new ModuleController())->index(Request::create('/modules/' . md5('aFina'), 'GET', $query));
}

/** A change, posted straight to the controller (the `mgr` middleware is exercised by afinaManagerRoute()). */
function afinaManagerPost(string $method, array $fields): Response
{
    return (new ModuleController())->{$method}(Request::create('/modules/' . md5('aFina') . '/x', 'POST', $fields + ['_token' => AFINA_MANAGER_TOKEN]));
}

/**
 * The module routes behind the core's own VerifyCsrfToken, as registerRoutingModule() groups them.
 */
function afinaManagerRoute(string $method, string $path, array $fields = []): Response
{
    $app = Container::getInstance();
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);
    Facade::clearResolvedInstance('router');

    foreach (['manager', 'receipts'] as $routes) {
        $router->middleware([VerifyCsrfToken::class])->prefix('modules/' . md5('aFina'))->group(afinaPath("routes/{$routes}.php"));
    }

    $request = Request::create('/modules/' . md5('aFina') . $path, $method, $fields);
    $app->instance('request', $request);
    $app->instance(Request::class, $request);
    $app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, new ResponseFactory($app->make('view'), new Redirector(new UrlGenerator($router->getRoutes(), $request))));
    Facade::clearResolvedInstance(\Illuminate\Contracts\Routing\ResponseFactory::class);

    return $router->dispatch($request);
}
