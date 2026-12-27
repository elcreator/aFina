<?php

/**
 * The kernel installs and runs without Finance, so nothing outside src/Finance may reference it,
 * except the sCommerce payment bridge, which loads only behind the sCommerce guard.
 */
it('keeps the kernel free of Finance imports', function () {
    $finance = str_replace('\\', '/', afinaPath('src/Finance')) . '/';
    $bridge = str_replace('\\', '/', afinaPath('src/SCommerce/Payments')) . '/';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS));
    $offenders = [];
    $checked = 0;

    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());

        if ($file->getExtension() !== 'php' || str_starts_with($path, $finance) || str_starts_with($path, $bridge)) {
            continue;
        }

        $checked++;

        // Matches `use`, fully qualified names and class-name strings with single or double backslashes.
        if (preg_match('/aFina\\\\{1,2}Finance\b/', file_get_contents($path))) {
            $offenders[] = substr($path, strlen(str_replace('\\', '/', afinaPath())) + 1);
        }
    }

    expect($checked)->toBeGreaterThan(50)
        ->and($offenders)->toBe([]);
});

it('keeps Finance tables out of the kernel migrations', function () {
    foreach (glob(afinaPath('database/migrations/*.php')) as $file) {
        $source = file_get_contents($file);
        // 2026_12_14_000342 is a Finance migration too, though its name says only "refund".
        $finance = preg_match('/finance|afina_refund/', basename($file)) === 1;

        expect(preg_match('/afina_(payments|refunds|transactions|finance_webhook_receipts|refund_requests)\b/', $source) === 1)->toBe($finance);
    }
});
