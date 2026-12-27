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
})->skip(afinaOnServer(), 'AFINA_TEST_DB selects a server database');

it('runs on the server database AFINA_TEST_DB selects, with a peer session on the same database', function () {
    afinaBoot(AFINA_TEST_ROOT . '/unused.sqlite');

    expect(Capsule::connection()->getDriverName())->toBe(getenv('AFINA_TEST_DB'))
        ->and(Capsule::connection('peer')->getDriverName())->toBe(getenv('AFINA_TEST_DB'))
        ->and(Capsule::connection('peer')->getDatabaseName())->toBe(Capsule::connection()->getDatabaseName())
        ->and(Capsule::schema()->hasTable('afina_events'))->toBeTrue();
})->skip(!afinaOnServer(), 'runs only with AFINA_TEST_DB=pgsql|mysql');

function afinaOAuthStateRow(): array
{
    return ['state_hash' => str_repeat('a', 64), 'connection_id' => 'c', 'user_id' => 1, 'redirect_hash' => str_repeat('b', 64),
        'client_hash' => str_repeat('c', 16), 'expires_at' => '2030-01-01 00:00:00', 'created_at' => '2030-01-01 00:00:00'];
}

it('leaves an auto-increment table emptied by a test with a moved-on counter', function () {
    afinaBoot(AFINA_TEST_ROOT . '/unused.sqlite');

    Capsule::table('afina_oauth_states')->insert(afinaOAuthStateRow());
    Capsule::table('afina_oauth_states')->delete();

    expect(Capsule::table('afina_oauth_states')->count())->toBe(0);
})->skip(!afinaOnServer(), 'runs only with AFINA_TEST_DB=pgsql|mysql');

it('resets the identity of a table the previous test emptied', function () {
    afinaBoot(AFINA_TEST_ROOT . '/unused.sqlite');

    expect((int) Capsule::table('afina_oauth_states')->insertGetId(afinaOAuthStateRow()))->toBe(1);
})->skip(!afinaOnServer(), 'runs only with AFINA_TEST_DB=pgsql|mysql');

it('keeps the migrated tables between boots, restoring their rows and dropping what a test added', function () {
    afinaBoot();
    $seeds = Capsule::table('afina_sequences')->orderBy('name')->get()->all();
    Capsule::schema()->create('afina_probe', static fn (Blueprint $table) => $table->increments('id'));
    Capsule::table('afina_sequences')->delete();
    // A column no migration makes: it survives only if the table is not built anew.
    Capsule::schema()->create('afina_probe_child', static fn (Blueprint $table) => $table->integer('probe_id'));

    afinaBoot();

    expect(Capsule::schema()->hasTable('afina_probe'))->toBeFalse()
        ->and(Capsule::schema()->hasTable('afina_probe_child'))->toBeFalse()
        ->and(Capsule::table('afina_sequences')->orderBy('name')->get()->all())->toEqual($seeds);
})->skip(!afinaOnServer(), 'runs only with AFINA_TEST_DB=pgsql|mysql');

it('builds the schema anew after a test changed a migrated table or an index of one', function () {
    afinaBoot();
    Capsule::schema()->table('afina_sequences', static fn (Blueprint $table) => $table->integer('probe')->nullable());

    afinaBoot();
    expect(Capsule::schema()->hasColumn('afina_sequences', 'probe'))->toBeFalse();

    Capsule::schema()->table('afina_sequences', static fn (Blueprint $table) => $table->index('value', 'afina_probe_index'));
    afinaBoot();

    expect(array_column(Capsule::schema()->getIndexes('afina_sequences'), 'name'))->not->toContain('afina_probe_index')
        ->and(Capsule::table('afina_sequences')->count())->toBeGreaterThan(0);
})->skip(!afinaOnServer(), 'runs only with AFINA_TEST_DB=pgsql|mysql');

it('rejects an unknown AFINA_TEST_DB driver', function () {
    $original = getenv('AFINA_TEST_DB');
    putenv('AFINA_TEST_DB=oracle');

    try {
        expect(fn () => afinaServerConnection())->toThrow(InvalidArgumentException::class, 'oracle');
    } finally {
        $original === false ? putenv('AFINA_TEST_DB') : putenv('AFINA_TEST_DB=' . $original);
    }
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
