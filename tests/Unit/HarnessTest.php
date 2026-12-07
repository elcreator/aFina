<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

it('runs against an isolated in-memory SQLite database', function () {
    afinaBoot();

    Capsule::schema()->create('afina_probe', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name');
    });
    Capsule::table('afina_probe')->insert(['name' => 'probe']);

    expect(Capsule::connection()->getDriverName())->toBe('sqlite')
        ->and(Capsule::connection()->getDatabaseName())->toBe(':memory:')
        ->and(Capsule::table('afina_probe')->value('name'))->toBe('probe');
});

it('starts every boot from an empty database', function () {
    afinaBoot();

    expect(Capsule::schema()->hasTable('afina_probe'))->toBeFalse();
});

it('never negates toContain() over several needles, which passes as soon as one is missing', function () {
    $offenders = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('tests'), FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file->getPathname())), static fn (PhpToken $t) => !$t->isIgnorable()));

        foreach ($tokens as $i => $token) {
            if ($token->text !== 'not' || ($tokens[$i + 1]->text ?? '') !== '->' || ($tokens[$i + 2]->text ?? '') !== 'toContain' || ($tokens[$i + 3]->text ?? '') !== '(') {
                continue;
            }

            // Count the call's top-level arguments.
            for ($j = $i + 4, $depth = 0, $commas = 0; isset($tokens[$j]); $j++) {
                $text = $tokens[$j]->text;
                $depth += in_array($text, ['(', '[', '{'], true) ? 1 : (in_array($text, [')', ']', '}'], true) ? -1 : 0);

                if ($depth < 0) {
                    break;
                }

                $commas += $depth === 0 && $text === ',' ? 1 : 0;
            }

            if ($commas > 0) {
                $offenders[] = basename($file->getPathname()) . ':' . $token->line;
            }
        }
    }

    expect($offenders)->toBe([]);
});
