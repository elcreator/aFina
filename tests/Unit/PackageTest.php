<?php

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Finance\FinanceServiceProvider;

function afinaManifest(): array
{
    return json_decode(file_get_contents(afinaPath('composer.json')), true, 512, JSON_THROW_ON_ERROR);
}

it('declares the package identity and runtime baseline', function () {
    $manifest = afinaManifest();

    expect($manifest['name'])->toBe('elcreator/afina')
        ->and($manifest['type'])->toBe('evolutioncms-plugin')
        ->and($manifest['license'])->toBe('GPL-3.0-or-later')
        ->and($manifest['require']['php'])->toBe('^8.3')
        ->and($manifest['require']['evolution-cms/evolution'])->toBe('^3.5.9')
        ->and($manifest['require-dev']['pestphp/pest'])->toBe('^4.0');
});

it('maps its namespace and announces the providers for package discovery', function () {
    $manifest = afinaManifest();

    // Finance is discovered on its own so the kernel provider never references it.
    expect($manifest['autoload']['psr-4'])->toBe(['Elcreator\\aFina\\' => 'src/'])
        ->and($manifest['extra']['laravel']['providers'])->toBe([aFinaServiceProvider::class, FinanceServiceProvider::class])
        ->and(class_exists(aFinaServiceProvider::class))->toBeTrue()
        ->and(class_exists(FinanceServiceProvider::class))->toBeTrue();
});

it('requires no commerce engine, payment provider or optional extension', function () {
    $required = array_keys(afinaManifest()['require']);

    foreach ($required as $package) {
        expect($package)->not->toContain('commerce')
            ->and($package)->not->toContain('stripe')
            ->and($package)->not->toBe('ext-sodium');
    }
});

it('supports only sCommerce ^1.4.2: suggested, and older releases conflict', function () {
    expect(afinaManifest()['conflict']['seiger/scommerce'])->toBe('<1.4.2')
        ->and(afinaManifest()['suggest'])->toHaveKey('seiger/scommerce')
        ->and(afinaManifest()['suggest']['seiger/scommerce'])->toStartWith('^1.4.2');
});

it('ships public defaults without secrets', function () {
    $config = require afinaPath('config/aFina.php');
    $keys = array_keys(iterator_to_array(new RecursiveIteratorIterator(new RecursiveArrayIterator($config))));

    expect($config)->toBeArray()
        // The owner switch for agent-entered secrets names them but holds none.
        ->and(array_values(array_diff(preg_grep('/secret|password|token|key$/i', $keys), ['connection_secrets'])))->toBe([]);
});

it('ships English source messages as flat strings', function () {
    $messages = require afinaPath('lang/en/global.php');

    expect($messages)->toBeArray()->not->toBeEmpty();

    foreach ($messages as $key => $text) {
        expect($key)->toBeString()->and($text)->toBeString()->not->toBe('');
    }
});
