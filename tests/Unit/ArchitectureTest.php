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

it('keeps sCommerce and Finance classes out of the MCP layer', function () {
    $count = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src/Mcp'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $count++;
        $source = (string) file_get_contents($file->getPathname());

        expect($source)->not->toContain('Seiger')
            ->and(preg_match('/aFina\\\\{1,2}Finance\b/', $source))->toBe(0, $file->getPathname());
    }

    expect($count)->toBeGreaterThan(20);
});
