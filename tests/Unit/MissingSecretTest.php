<?php

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Console\SecretCreateCommand;
use Elcreator\aFina\Finance\Console\ProcessReceiptsCommand;
use Elcreator\aFina\Finance\Console\RecoverCommand;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\EncryptedColumns;
use Elcreator\aFina\Security\MissingSecretException;
use Elcreator\aFina\Security\SecretProvisioner;
use Elcreator\aFina\Security\UnreadableSecretException;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

const AFINA_SECRET_MIGRATION = 'database/migrations/2026_12_26_000001_provision_afina_secret.php';

beforeEach(function () {
    afinaBoot();
    $this->file = AFINA_TEST_ROOT . '/core/custom/missing-secret-' . bin2hex(random_bytes(4)) . '.secret';
});

afterEach(function () {
    putenv('AFINA_SECRET');
    putenv('AFINA_SECRET_PREVIOUS');
    is_file($this->file) && unlink($this->file);
});

/** Both providers as on a site, with the key read from $file. */
function afinaSecretApp(string $file): Illuminate\Container\Container
{
    $app = afinaBoot();
    (new aFinaServiceProvider($app))->register();
    (new FinanceServiceProvider($app))->register();
    $app->singleton(Crypt::class, static fn () => Crypt::fromEnvironment($file));

    return $app;
}

/**
 * Runs a command as artisan does from execute() on, so the container resolves handle()'s parameters.
 *
 * @return array{0: int, 1: string}
 */
function afinaSecretRun(Illuminate\Container\Container $app, Command $command): array
{
    $command->setLaravel($app);
    $output = new BufferedOutput();
    $input = new ArrayInput([], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));
    $code = (new ReflectionMethod($command, 'execute'))->invoke($command, $input, $output);

    return [$code, trim($output->fetch())];
}

function afinaSecretMigrate(string $file): string
{
    $migration = require afinaPath(AFINA_SECRET_MIGRATION);
    $migration->secretFile = $file;
    $log = tempnam(sys_get_temp_dir(), 'afs');
    $previous = ini_set('error_log', $log);
    ob_start();

    try {
        $migration->up();
    } finally {
        $printed = (string) ob_get_clean();
        ini_set('error_log', (string) $previous);
    }

    $written = (string) file_get_contents($log);
    unlink($log);

    return $printed . $written;
}

it('tells a missing key from one that is set, unreadable or malformed, and never names the key', function () {
    expect(Crypt::source($this->file))->toBe(Crypt::SOURCE_MISSING)
        ->and(Crypt::isConfigured($this->file))->toBeFalse()
        ->and(fn () => Crypt::fromEnvironment($this->file))->toThrow(MissingSecretException::class, 'No encryption key is configured.');

    file_put_contents($this->file, "  \n");
    expect(Crypt::source($this->file))->toBe(Crypt::SOURCE_MISSING);

    file_put_contents($this->file, 'short');
    expect(Crypt::source($this->file))->toBe(Crypt::SOURCE_INVALID)
        ->and(Crypt::isConfigured($this->file))->toBeTrue();

    $key = Crypt::generateKey();
    file_put_contents($this->file, $key . "\n");
    expect(Crypt::source($this->file))->toBe(Crypt::SOURCE_FILE);

    putenv('AFINA_SECRET_PREVIOUS=short');
    expect(Crypt::source($this->file))->toBe(Crypt::SOURCE_INVALID);
    putenv('AFINA_SECRET_PREVIOUS');

    putenv('AFINA_SECRET=' . Crypt::generateKey());
    expect(Crypt::source($this->file))->toBe(Crypt::SOURCE_ENV)
        ->and(Crypt::source(AFINA_TEST_ROOT . '/core/custom/absent.secret'))->toBe(Crypt::SOURCE_ENV);
});

it('reports a key file it cannot read as unreadable, not as missing', function () {
    file_put_contents($this->file, Crypt::generateKey() . "\n");
    chmod($this->file, 0000);

    try {
        expect(Crypt::source($this->file))->toBe(Crypt::SOURCE_UNREADABLE)
            ->and(Crypt::isConfigured($this->file))->toBeTrue()
            ->and(Crypt::provision($this->file))->toBeFalse()
            ->and(fn () => Crypt::fromEnvironment($this->file))->toThrow(UnreadableSecretException::class);

        $app = afinaSecretApp($this->file);
        expect(afinaSecretRun($app, $app->make(RecoverCommand::class)))
            ->toBe([0, '[afina:finance:recover] skipped: this user cannot read core/custom/afina.secret.']);
    } finally {
        chmod($this->file, 0600);
    }
})->skip(PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0), 'needs file modes and a non-root user');

it('provisions the key file only while no key is configured', function () {
    putenv('AFINA_SECRET=' . Crypt::generateKey());
    expect(Crypt::provision($this->file))->toBeFalse()
        ->and(is_file($this->file))->toBeFalse();

    putenv('AFINA_SECRET');
    expect(Crypt::provision($this->file))->toBeTrue();
    $first = file_get_contents($this->file);

    expect(Crypt::provision($this->file))->toBeFalse()
        ->and(file_get_contents($this->file))->toBe($first)
        ->and(Crypt::source($this->file))->toBe(Crypt::SOURCE_FILE);
});

it('creates the key file on migrate without printing or logging the key, and keeps it on a second run', function () {
    $said = afinaSecretMigrate($this->file);
    $key = trim((string) file_get_contents($this->file));

    expect(Crypt::source($this->file))->toBe(Crypt::SOURCE_FILE)
        ->and(strlen(Crypt::decodeKey($key)))->toBe(32)
        ->and($said)->not->toContain($key);

    expect(afinaSecretMigrate($this->file))->toBe('')
        ->and(trim((string) file_get_contents($this->file)))->toBe($key);

    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($this->file) & 0777)->toBe(0600);
    }
});

it('leaves a configured key alone on migrate', function () {
    putenv('AFINA_SECRET=' . Crypt::generateKey());

    expect(afinaSecretMigrate($this->file))->toBe('')
        ->and(is_file($this->file))->toBeFalse();

    putenv('AFINA_SECRET');
    file_put_contents($this->file, 'short');

    expect(afinaSecretMigrate($this->file))->toBe('')
        ->and(file_get_contents($this->file))->toBe('short');
});

it('creates no key on migrate while values encrypted with another one are stored', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $connection = $repo->upsert(new ConnectionChange('demo', 'erp', 'test', 'acct', 'active'));
    $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'k']);

    expect(afinaSecretMigrate($this->file))->toContain('Restore the original AFINA_SECRET')
        ->and(is_file($this->file))->toBeFalse();
});

it('counts the encrypted payloads of Finance receipts once Finance registers', function () {
    afinaSecretApp($this->file);

    expect(EncryptedColumns::all())->toMatchArray([
        'afina_connections' => ['credentials'],
        'afina_documents' => ['buyer_url'],
        'afina_oauth_states' => ['verifier', 'pending_client'],
        'afina_finance_webhook_receipts' => ['payload'],
    ])->and(EncryptedColumns::anyStored(Illuminate\Support\Facades\DB::connection()))->toBeFalse();
});

it('finishes migrate with a warning where the key file cannot be created', function () {
    $this->file = AFINA_TEST_ROOT . '/core/custom/missing-dir/afina.secret';

    expect(afinaSecretMigrate($this->file))->toContain('No encryption key could be created')->toContain('afina:secret:create')
        ->and(is_file($this->file))->toBeFalse();
});

it('skips the scheduled Finance runs with one line while no key is configured', function (string $class) {
    $app = afinaSecretApp($this->file);

    [$code, $output] = afinaSecretRun($app, $app->make($class));

    expect($code)->toBe(Command::SUCCESS)
        ->and($output)->toContain('skipped: no encryption key is configured')->toContain('php artisan afina:secret:create');
})->with(['receipts' => [ProcessReceiptsCommand::class], 'recover' => [RecoverCommand::class]]);

it('applies planned settings and delivers without a key, and compares no connections', function () {
    Illuminate\Support\Carbon::setTestNow('2026-12-31 10:00:00');
    $app = afinaSecretApp($this->file);
    $changes = $app->make(Elcreator\aFina\Settings\SettingChanges::class);
    $plan = [new Elcreator\aFina\Settings\SettingProposal(Elcreator\aFina\Settings\Kinds\MappingSettingKind::key('tax', 'SK-23'), 'S23')];
    $day = Elcreator\aFina\Settings\EffectiveDate::on('2027-01-01', 'Europe/Bratislava');
    $changes->apply($plan, $changes->preview($plan, $day)->token, 'manager:5', null, $day);
    Illuminate\Support\Carbon::setTestNow('2027-01-01 10:00:00');
    [$code] = afinaSecretRun($app, new Elcreator\aFina\Console\DeliverCommand());
    $run = afinaSecretRun($app, new Elcreator\aFina\Console\SettingsActivateCommand());
    Illuminate\Support\Carbon::setTestNow();

    expect($code)->toBe(0)
        ->and(Illuminate\Support\Facades\DB::table('afina_mappings')->value('target_value'))->toBe('"S23"')
        ->and($run)->toBe([0, '[afina:settings:activate] applied 0, waiting for review 0.']);
});

it('runs the scheduled Finance runs once a key is there', function () {
    file_put_contents($this->file, Crypt::generateKey() . "\n");
    $app = afinaSecretApp($this->file);

    expect(afinaSecretRun($app, $app->make(ProcessReceiptsCommand::class)))->toBe([0, '[afina:finance-receipts] processed 0.'])
        ->and(afinaSecretRun($app, $app->make(RecoverCommand::class)))->toBe([0, '[afina:finance:recover] resolved 0.']);
});

it('still fails the scheduled Finance runs loudly on a malformed key', function () {
    file_put_contents($this->file, 'short');
    $app = afinaSecretApp($this->file);

    expect(fn () => afinaSecretRun($app, $app->make(ProcessReceiptsCommand::class)))
        ->toThrow(CryptException::class, 'The encryption key must be 32 random bytes');
});

it('creates the key file with afina:secret:create where the migration could not, and only then', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $connection = $repo->upsert(new ConnectionChange('demo', 'erp', 'test', 'acct', 'active'));
    $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'k']);

    expect(SecretProvisioner::provision(Illuminate\Support\Facades\DB::connection(), $this->file))->toBe(SecretProvisioner::STORED_VALUES)
        ->and(is_file($this->file))->toBeFalse();

    Illuminate\Support\Facades\DB::table('afina_connections')->update(['credentials' => null]);

    expect(SecretProvisioner::provision(Illuminate\Support\Facades\DB::connection(), $this->file))->toBe(SecretProvisioner::CREATED)
        ->and(SecretProvisioner::provision(Illuminate\Support\Facades\DB::connection(), $this->file))->toBe(SecretProvisioner::CONFIGURED)
        ->and(Crypt::source($this->file))->toBe(Crypt::SOURCE_FILE);
});

it('reports what afina:secret:create did without printing the key', function () {
    $default = Crypt::defaultFile();
    $key = trim((string) file_get_contents($default));
    $app = afinaSecretApp($this->file);

    [$code, $output] = afinaRunCommand(new SecretCreateCommand(), []);
    expect($code)->toBe(0)->and($output)->toBe('[afina:secret:create] a key is already configured (file); nothing changed.')
        ->and($output)->not->toContain($key);

    rename($default, $default . '.aside');

    try {
        [$code, $output] = afinaRunCommand(new SecretCreateCommand(), []);
        $created = trim((string) file_get_contents($default));
    } finally {
        unlink($default);
        rename($default . '.aside', $default);
    }

    expect($code)->toBe(0)->and($output)->toContain('created core/custom/afina.secret')
        ->and(strlen(Crypt::decodeKey($created)))->toBe(32)
        ->and($output)->not->toContain($created);
});
