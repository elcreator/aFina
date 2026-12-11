<?php

$root = dirname(__DIR__, 2);

it('commits a PHPStan config and baseline without absolute or user-specific paths', function () use ($root) {
    foreach (['phpstan.neon', 'tests/phpstan/baseline.neon', 'tests/phpstan/bootstrap.php', 'tests/phpstan/stubs.php'] as $file) {
        expect(is_file("{$root}/{$file}"))->toBeTrue($file);

        $text = file_get_contents("{$root}/{$file}");

        expect(preg_match('~[A-Za-z]:[\\\\/]|/Users/|/home/~', $text))->toBe(0, $file);
    }

    expect(file_get_contents("{$root}/phpstan.neon"))->toContain('level: 5');
});

it('declares PHPStan as a dev dependency with a composer script', function () use ($root) {
    $composer = json_decode(file_get_contents("{$root}/composer.json"), true);

    expect($composer['require-dev'])->toHaveKey('phpstan/phpstan')
        ->and($composer['scripts'])->toHaveKey('phpstan');
});

it('types database connections as the concrete Connection that has the schema builder', function () use ($root) {
    $source = file_get_contents("{$root}/src/Documents/DeadlineStore.php");

    expect($source)->toContain('Illuminate\\Database\\Connection as DbConnection');
});
