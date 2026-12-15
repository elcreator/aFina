<?php

it('keeps the kernel free of Finance and sCommerce imports', function () {
    $offenders = [];
    // Finance may import the kernel, never the reverse; everything else under src/ is kernel, except the
    // sCommerce payment bridge, which composes both and loads only behind the sCommerce guard.
    $finance = str_replace('\\', '/', afinaPath('src/Finance')) . '/';
    $bridge = str_replace('\\', '/', afinaPath('src/SCommerce/Payments')) . '/';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', $file->getPathname());

        if ($file->getExtension() !== 'php' || str_starts_with($path, $finance) || str_starts_with($path, $bridge)) {
            continue;
        }

        // Namespaces of the optional packages; Finance lives in its own package or under `Finance\`.
        if (preg_match('/(?:namespace|use)\s+(?:Elcreator\\\\(?:aFina\\\\)?Finance\\\\|Elcreator\\\\aFinaFinance|EvolutionCMS\\\\sCommerce|Commerce\\\\)/i', file_get_contents($file->getPathname()))) {
            $offenders[] = $file->getPathname();
        }
    }

    expect($offenders)->toBe([]);
});

it('keeps sCommerce names inside the sCommerce adapter and its capability guard', function () {
    $offenders = [];
    $adapter = str_replace('\\', '/', afinaPath('src/SCommerce')) . '/';
    $guard = str_replace('\\', '/', afinaPath('src/aFinaServiceProvider.php'));

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', $file->getPathname());

        if ($file->getExtension() === 'php' && !str_starts_with($path, $adapter) && $path !== $guard && str_contains(file_get_contents($path), 'Seiger')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('does not let the fact and webhook layers reach into optional adapters', function () {
    foreach (['Facts', 'Webhooks'] as $dir) {
        foreach (glob(afinaPath("src/{$dir}/*.php")) as $file) {
            expect(file_get_contents($file))->not->toMatch('/\\\\(Finance|Commerce|sCommerce)\\\\/');
        }
    }
});

it('never references the hosted sync package', function () {
    $offenders = [];
    $files = [afinaPath('composer.json')];

    foreach (['src', 'config', 'database', 'routes', 'lang'] as $dir) {
        if (!is_dir(afinaPath($dir))) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath($dir), FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }
    }

    foreach ($files as $file) {
        if (preg_match('/Elcreator\\+aSync|elcreator\/async/i', file_get_contents($file))) {
            $offenders[] = $file;
        }
    }

    expect($offenders)->toBe([]);
});

it('keeps the MCP layer behind the eMCP guard: only the service provider names it or eMCP', function () {
    $mcp = str_replace('\\', '/', afinaPath('src/Mcp')) . '/';
    $guard = str_replace('\\', '/', afinaPath('src/aFinaServiceProvider.php'));
    $offenders = [];
    $checked = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', $file->getPathname());

        if ($file->getExtension() !== 'php' || str_starts_with($path, $mcp)) {
            continue;
        }

        $checked++;
        $source = (string) file_get_contents($path);

        if (preg_match('/Laravel\\\\{1,2}Mcp|aFina\\\\{1,2}Mcp\b/', $source)
            || ($path !== $guard && preg_match('/eMCP\\\\{1,2}|\bMcp\\\\{1,2}/', $source))) {
            $offenders[] = substr($path, strlen(str_replace('\\', '/', afinaPath())) + 1);
        }
    }

    expect($checked)->toBeGreaterThan(50)
        ->and($offenders)->toBe([]);
});

it('keeps sCommerce and Finance classes out of the MCP, shared admin and manager layers', function () {
    $count = 0;

    foreach (['src/Mcp', 'src/Admin', 'src/Manager'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath($dir), FilesystemIterator::SKIP_DOTS)) as $file) {
            $count++;
            $source = (string) file_get_contents($file->getPathname());

            expect($source)->not->toContain('Seiger')
                ->and(preg_match('/aFina\\\\{1,2}Finance\b/', $source))->toBe(0, $file->getPathname());
        }
    }

    expect($count)->toBeGreaterThan(25);
});

/** @return array<string, string> source by path relative to the package root */
function afinaSources(string $dir = 'src'): array
{
    $root = str_replace('\\', '/', afinaPath()) . '/';
    $out = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath($dir), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $out[substr(str_replace('\\', '/', $file->getPathname()), strlen($root))] = (string) file_get_contents($file->getPathname());
        }
    }

    return $out;
}

it('keeps the kernel and Finance free of the shared admin layer and both UI layers', function () {
    $offenders = [];
    $checked = 0;

    foreach (afinaSources() as $path => $source) {
        if (preg_match('#^src/(Admin|Mcp|Manager)/#', $path) || $path === 'src/aFinaServiceProvider.php') {
            continue;
        }

        $checked++;

        if (preg_match('/aFina\\\\{1,2}(Admin|Manager|Mcp)\b/', $source)) {
            $offenders[] = $path;
        }
    }

    expect($checked)->toBeGreaterThan(50)->and($offenders)->toBe([]);
});

it('keeps the shared admin layer free of protocols, HTTP, views and optional packages', function () {
    $files = afinaSources('src/Admin');

    foreach ($files as $path => $source) {
        expect(preg_match('/aFina\\\\{1,2}(Mcp|Manager)\b|eMCP\\\\|Laravel\\\\{1,2}Mcp|Illuminate\\\\{1,2}(Http|View|Routing)\b|Seiger|aFina\\\\{1,2}Finance\b/', $source))->toBe(0, $path);
    }

    expect(count($files))->toBeGreaterThanOrEqual(4);
});

it('keeps the manager module a thin layer over the shared operations', function () {
    $files = afinaSources('src/Manager') + ['routes/manager.php' => (string) file_get_contents(afinaPath('routes/manager.php')),
        'routes/receipts.php' => (string) file_get_contents(afinaPath('routes/receipts.php'))];

    foreach ([...glob(afinaPath('views/manager/*.blade.php')), ...glob(afinaPath('views/manager/*/*.blade.php'))] as $view) {
        $files[$view] = (string) file_get_contents($view);
    }

    foreach ($files as $path => $source) {
        // No storage and no services of its own: every read and change is a call of Admin\Operations.
        expect(preg_match('/\bDB::|\bSchema::|->table\(|Repository\b|DeliveryOperations|PaymentMethodCatalog|aFina\\\\{1,2}(Mcp|Finance)\b|eMCP|Seiger|\$_POST|\$_GET|\$_REQUEST/', $source))->toBe(0, $path);
    }

    expect(count($files))->toBeGreaterThan(10);
});
