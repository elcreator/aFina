<?php

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Console\DeliverCommand;
use Elcreator\aFina\Console\JobsDrainCommand;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Illuminate\Console\Application as Artisan;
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
    $optional = static fn () => array_values(array_filter(
        get_declared_classes(),
        static fn (string $class) => str_starts_with($class, 'Elcreator\\aFina\\Finance\\')
            || (stripos($class, 'scommerce') !== false && !str_starts_with($class, 'Elcreator\\aFina\\SCommerce\\'))
    ));
    // Finance tests earlier in the same process may already have loaded Finance classes.
    $before = $optional();

    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect(array_values(array_diff($optional(), $before)))->toBe([]);
});

it('binds the fact registry and webhook handoff to real classes', function () {
    (new aFinaServiceProvider($this->app))->register();

    expect($this->app->make(\Elcreator\aFina\Facts\CanonicalFactRegistry::class))
        ->toBeInstanceOf(\Elcreator\aFina\Facts\DatabaseFactRegistry::class)
        ->and($this->app->make(\Elcreator\aFina\Webhooks\WebhookHandoff::class))
        ->toBeInstanceOf(\Elcreator\aFina\Webhooks\SynchronousWebhookHandoff::class);
});

it('exposes its English messages under the aFina namespace', function () {
    $translator = new Translator(new FileLoader(new Filesystem(), afinaPath('lang')), 'en');
    $this->app->instance('translator', $translator);

    (new aFinaServiceProvider($this->app))->boot();

    expect($translator->get('aFina::global.module_name'))->toBe('aFina');
});

it('registers afina:deliver with artisan and a configured delivery worker', function () {
    $this->app['config']->set('cms.settings.aFina.delivery', ['max_attempts' => 3]);
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();

    Artisan::forgetBootstrappers();
    $provider->boot();

    $artisan = new class {
        public array $commands = [];

        public function resolveCommands(array $commands): void
        {
            array_push($this->commands, ...$commands);
        }
    };

    foreach ((new ReflectionProperty(Artisan::class, 'bootstrappers'))->getValue() as $bootstrapper) {
        $bootstrapper($artisan);
    }

    Artisan::forgetBootstrappers();
    $backoff = (new ReflectionProperty(DeliveryWorker::class, 'backoff'))->getValue($this->app->make(DeliveryWorker::class));

    expect($artisan->commands)->toHaveCount(5)->and(array_slice($artisan->commands, 0, 2))->toBe([DeliverCommand::class, JobsDrainCommand::class])
        ->and($artisan->commands)->toContain('Elcreator'.chr(92).'aFina'.chr(92).'Console'.chr(92).'SubjectEraseCommand')
        ->and($backoff->maxAttempts)->toBe(3)
        ->and($backoff->baseSeconds)->toBe(30);
});

it('binds the operation runner with the configured lease', function () {
    $this->app['config']->set('cms.settings.aFina.operations', ['lease_seconds' => 90]);
    (new aFinaServiceProvider($this->app))->register();

    $runner = $this->app->make(OperationRunner::class);

    expect($runner)->toBeInstanceOf(DatabaseOperationRunner::class)
        ->and($this->app->make(OperationRunner::class))->toBe($runner)
        ->and((new ReflectionProperty(DatabaseOperationRunner::class, 'leaseSeconds'))->getValue($runner))->toBe(90);
});

it('imports every class the provider names', function () {
    $source = (string) file_get_contents(afinaPath('src/aFinaServiceProvider.php'));
    $bs = chr(92);
    preg_match_all('/^use ([\w' . preg_quote($bs, '/') . ']+);/m', $source, $uses);
    $imported = array_map(static fn (string $fqcn) => substr(strrchr($bs . $fqcn, $bs), 1), $uses[1]);
    // Unqualified names only: not preceded by a namespace separator, variable or arrow.
    preg_match_all('/(?<![\w' . preg_quote($bs, '/') . '$>])([A-Z]\w+)::(?:class|\w+\()/', $source, $refs);

    expect($refs[1])->toContain('SCommerceBootstrap');

    foreach (array_unique($refs[1]) as $name) {
        $local = 'Elcreator' . $bs . 'aFina' . $bs . $name;

        expect(in_array($name, $imported, true) || class_exists($local) || interface_exists($local))
            ->toBeTrue("{$name} is used without an import");
    }
});
