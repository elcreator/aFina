<?php

namespace Elcreator\aFina\Manager;

/**
 * Tabs other packages add to the aFina module, after the built-in ones (ModuleController::TABS), which
 * they cannot replace. A tab is listed and rendered only for a manager with its permission. A package
 * registers in its service provider's boot():
 *
 *     $this->app->make(PackageTabs::class)->register('plans', 'aExample::global.tab_plans', 'aexample_view', $render);
 */
final class PackageTabs
{
    /** @var array<string, PackageTab> */
    private array $tabs = [];

    /**
     * @param \Closure(array<string, string>, Ui): string $render
     * @param list<string> $filters
     * @throws \InvalidArgumentException for a bad key, a built-in or taken one, an empty permission or a bad filter name
     */
    public function register(string $key, string $label, string $permission, \Closure $render, array $filters = []): PackageTab
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $key) !== 1) {
            throw new \InvalidArgumentException('A tab key is 2 to 32 lower-case letters, digits and underscores.');
        }

        if (in_array($key, ModuleController::TABS, true) || isset($this->tabs[$key])) {
            throw new \InvalidArgumentException("The tab {$key} is taken.");
        }

        if (trim($permission) === '' || trim($label) === '') {
            throw new \InvalidArgumentException('A tab needs a label and a permission.');
        }

        foreach ($filters as $filter) {
            if (!is_string($filter) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $filter) !== 1 || in_array($filter, ['tab', 'notice', 'n', 'oauth'], true)) {
                throw new \InvalidArgumentException('A tab filter is a lower-case query parameter other than tab, notice, n or oauth.');
            }
        }

        return $this->tabs[$key] = new PackageTab($key, trim($label), trim($permission), $render, array_values($filters));
    }

    public function get(string $key): ?PackageTab
    {
        return $this->tabs[$key] ?? null;
    }

    /** @return list<PackageTab> in registration order */
    public function all(): array
    {
        return array_values($this->tabs);
    }
}
