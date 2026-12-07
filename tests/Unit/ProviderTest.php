<?php

use Elcreator\aFina\aFinaServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

beforeEach(function () {
    $this->app = afinaBoot();
});

it('merges its defaults under cms.settings.aFina', function () {
    (new aFinaServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aFina.enabled'))->toBeTrue();
});

it('keeps what the site overrode', function () {
    $this->app['config']->set('cms.settings.aFina', ['enabled' => false]);

    (new aFinaServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aFina.enabled'))->toBeFalse();
});

it('registers and boots without sCommerce or a Finance provider', function () {
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $optional = array_filter(
        get_declared_classes(),
        static fn (string $class) => str_starts_with($class, 'Elcreator\\aFina\\Finance\\')
            || stripos($class, 'scommerce') !== false
    );

    expect($optional)->toBe([]);
});

it('exposes its English messages under the aFina namespace', function () {
    $translator = new Translator(new FileLoader(new Filesystem(), afinaPath('lang')), 'en');
    $this->app->instance('translator', $translator);

    (new aFinaServiceProvider($this->app))->boot();

    expect($translator->get('aFina::global.module_name'))->toBe('aFina');
});
