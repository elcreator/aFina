<?php

require_once __DIR__ . '/../manager.php';

use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Manager\PackageTabs;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;

/** Tabs other packages add to the module: listed and rendered only with their permission, never over a built-in one. */

beforeEach(function () {
    $this->app = afinaManagerBoot();
    $this->tabs = new PackageTabs();
    $this->app->instance(PackageTabs::class, $this->tabs);
    $this->seen = [];
    $this->tabs->register('plans', 'Plans', 'asubs_view', function (array $filters, Ui $ui) {
        $this->seen[] = $filters;

        return '<section id="plans-tab">Plans of ' . htmlspecialchars($filters['plan'] ?? 'all') . ' <a href="' . htmlspecialchars($ui->url(['page' => '2'])) . '">next</a></section>';
    }, ['plan', 'page']);
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('lists and renders a package tab for a manager with its permission, with only its declared filters', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, 'asubs_view']);

    $overview = (string) afinaManagerGet()->getContent();
    $page = afinaManagerGet(['tab' => 'plans', 'plan' => 'gold', 'other' => 'x']);
    $html = (string) $page->getContent();

    expect($overview)->toContain('tab=plans')->and($overview)->toContain('>Plans</a>')
        ->and($page->getStatusCode())->toBe(200)
        ->and($html)->toContain('<section id="plans-tab">Plans of gold')
        ->and($html)->toContain('tab=plans&amp;plan=gold&amp;page=2')
        ->and($html)->toMatch('/aria-current="page"\s*>Plans<\/a>/')
        ->and($this->seen)->toBe([['plan' => 'gold']]);
});

it('neither lists nor renders a package tab without its permission', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);

    $html = (string) afinaManagerGet(['tab' => 'plans'])->getContent();

    expect($html)->not->toContain('tab=plans')->and($html)->not->toContain('plans-tab')->and($this->seen)->toBe([]);
});

it('shows a failing package tab as a failure without breaking the module', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, 'asubs_view']);
    $this->tabs->register('broken', 'aSubs::global.tab_broken', 'asubs_view', static fn () => throw new RuntimeException('secret detail'));
    $this->tabs->register('refusing', 'Refusing', 'asubs_view', static fn () => throw AdminFailure::refused('Not configured yet.'));

    $broken = afinaManagerGet(['tab' => 'broken']);
    $refusing = (string) afinaManagerGet(['tab' => 'refusing'])->getContent();

    expect($broken->getStatusCode())->toBe(500)
        ->and((string) $broken->getContent())->not->toContain('secret detail')
        ->and((string) $broken->getContent())->toContain('aSubs::global.tab_broken')
        ->and($refusing)->toContain('Not configured yet.');
});

it('refuses a bad, built-in or taken key, an empty permission and a reserved filter', function (string $key, string $permission, array $filters) {
    expect(fn () => $this->tabs->register($key, 'X', $permission, static fn () => '', $filters))->toThrow(InvalidArgumentException::class);
})->with([
    'built-in' => ['deliveries', 'p', []],
    'taken' => ['plans', 'p', []],
    'bad key' => ['Plans!', 'p', []],
    'no permission' => ['other', ' ', []],
    'reserved filter' => ['other', 'p', ['tab']],
]);

it('is a singleton the service provider binds, so packages share one registry', function () {
    expect((new ReflectionClass(Elcreator\aFina\aFinaServiceProvider::class))->getFileName())->toBeString()
        ->and(file_get_contents(afinaPath('src/aFinaServiceProvider.php')))->toContain('singleton(Manager\PackageTabs::class)')
        ->and(Container::getInstance()->make(PackageTabs::class))->toBe($this->tabs);
});
