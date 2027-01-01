<?php

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Console\DeliverCommand;
use Elcreator\aFina\Console\JobsDrainCommand;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Internal\InternalPayments;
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

    expect($artisan->commands)->toHaveCount(31)->and(array_slice($artisan->commands, 0, 2))->toBe([DeliverCommand::class, JobsDrainCommand::class])
        ->and($artisan->commands)->toContain(Elcreator\aFina\Console\ConnectionsCheckCommand::class)
        ->and($artisan->commands)->toContain('Elcreator'.chr(92).'aFina'.chr(92).'Console'.chr(92).'SubjectEraseCommand')
        ->and($artisan->commands)->toContain(Elcreator\aFina\Console\WebhookBodiesPurgeCommand::class)
        ->and($artisan->commands)->toContain(Elcreator\aFina\Console\SecretCreateCommand::class)
        ->and($artisan->commands)->toContain('Elcreator'.chr(92).'aFina'.chr(92).'Console'.chr(92).'DeliveriesCommand')
        ->and($backoff->maxAttempts)->toBe(3)
        ->and($backoff->baseSeconds)->toBe(30);
});

it('records versions of settings written through the bound repositories and knows its kinds', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->make(\Elcreator\aFina\Mappings\MappingRepository::class)->put(new \Elcreator\aFina\Mappings\MappingChange('tax', 'SK-23', 'S23'));
    $this->app->instance(\Elcreator\aFina\Security\Crypt::class, new \Elcreator\aFina\Security\Crypt(\Elcreator\aFina\Security\Crypt::generateKey()));
    $connection = $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class)->upsert(new \Elcreator\aFina\Connections\ConnectionChange('erp', 'erp', 'live', 'acme', config: ['a' => 1]));
    $history = $this->app->make(\Elcreator\aFina\Settings\SettingHistory::class);

    expect($history->latest(\Elcreator\aFina\Settings\Kinds\MappingSettingKind::key('tax', 'SK-23'))->value)->toBe('S23')
        ->and($history->latest(\Elcreator\aFina\Settings\Kinds\ConnectionSettingKind::key($connection))->value)->toBe(['a' => 1])
        ->and(array_map(static fn ($kind) => $kind->kind(), $this->app->make(\Elcreator\aFina\Settings\SettingKinds::class)->all()))->toBe(['connection', 'mapping', 'document_issuers', 'agent_notice', 'business_zone', 'buyer_mail', 'buyer_mail_template'])
        ->and($this->app->make(\Elcreator\aFina\Settings\SettingUses::class))->toBeInstanceOf(\Elcreator\aFina\Settings\SettingUses::class)
        ->and($this->app->make(\Elcreator\aFina\Review\ReviewSources::class)->get('settings'))->not->toBeNull();
});

it('binds the operation runner with the configured lease', function () {
    $this->app['config']->set('cms.settings.aFina.operations', ['lease_seconds' => 90]);
    (new aFinaServiceProvider($this->app))->register();

    $runner = $this->app->make(OperationRunner::class);

    expect($runner)->toBeInstanceOf(DatabaseOperationRunner::class)
        ->and($this->app->make(OperationRunner::class))->toBe($runner)
        ->and((new ReflectionProperty(DatabaseOperationRunner::class, 'leaseSeconds'))->getValue($runner))->toBe(90);
});

it('names only classes that exist, in every provider the package declares', function () {
    $bs = chr(92);
    $q = preg_quote($bs, '/');
    $own = 'Elcreator' . $bs . 'aFina' . $bs;
    // aFina's own classes by their file: loading one could need an optional package (eMCP, sCommerce).
    $exists = static fn (string $name) => str_starts_with($name, $own)
        ? is_file(afinaPath('src/' . str_replace($bs, '/', substr($name, strlen($own))) . '.php'))
        : class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name);
    $providers = json_decode((string) file_get_contents(afinaPath('composer.json')), true)['extra']['laravel']['providers'];
    $seen = [];

    expect($providers)->toBe([aFinaServiceProvider::class, FinanceServiceProvider::class]);

    foreach ($providers as $provider) {
        $source = (string) file_get_contents((string) (new ReflectionClass($provider))->getFileName());
        preg_match('/^namespace ([\w' . $q . ']+);/m', $source, $namespace);
        preg_match_all('/^use ([\w' . $q . ']+)(?: as (\w+))?;/m', $source, $uses, PREG_SET_ORDER);
        $imports = [];

        foreach ($uses as $use) {
            $imports[($use[2] ?? '') !== '' ? $use[2] : substr(strrchr($bs . $use[1], $bs), 1)] = $use[1];
            expect($exists($use[1]))->toBeTrue("{$provider} imports {$use[1]}, which does not exist");
        }

        // As PHP resolves a name that is not fully qualified: its first segment's import, else the file's own namespace.
        preg_match_all('/(?<![\w' . $q . '$>])([A-Z]\w*(?:' . $q . '\w+)*)::(?:class\b|\w+\()/', $source, $refs);
        preg_match_all('/\b(?:new|instanceof)\s+([A-Z]\w*(?:' . $q . '\w+)*)/', $source, $built);

        foreach (array_unique([...$refs[1], ...$built[1]]) as $name) {
            [$first, $rest] = array_pad(explode($bs, $name, 2), 2, null);
            $resolved = isset($imports[$first]) ? $imports[$first] . ($rest === null ? '' : $bs . $rest) : $namespace[1] . $bs . $name;
            $seen[] = $name;

            expect($exists($resolved))->toBeTrue("{$provider} names {$name}, resolved to {$resolved}, which does not exist");
        }
    }

    expect($seen)->toContain('SCommerceBootstrap')->toContain('InternalPayments')->toContain('PaymentInitiator');
});

it('binds the internal payments recorder that internal payment sources look up', function () {
    (new aFinaServiceProvider($this->app))->register();
    (new FinanceServiceProvider($this->app))->register();

    expect($this->app->bound(InternalPayments::class))->toBeTrue()
        ->and($this->app->bound('Elcreator' . chr(92) . 'aFina' . chr(92) . 'Finance' . chr(92) . 'InternalPayments'))->toBeFalse();
});
