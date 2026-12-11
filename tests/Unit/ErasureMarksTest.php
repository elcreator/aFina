<?php

use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaBoot();
});

afterEach(function () {
    putenv(ErasurePepper::ENV);
    $aside = ErasurePepper::defaultFile() . '.aside';

    if (is_file($aside)) {
        rename($aside, ErasurePepper::defaultFile());
    }
});

function afinaQa14WithoutPepper(): void
{
    rename(ErasurePepper::defaultFile(), ErasurePepper::defaultFile() . '.aside');
}

it('keeps no plain sha256 of an erased identifier in the marks', function () {
    (new SubjectData())->erase(new SubjectSelector([], ['jana@example.com', 'cus_AbC123']), 'dpo', 'request');
    $marks = DB::table('afina_erasure_marks')->pluck('identifier_hash')->all();

    expect($marks)->not->toBeEmpty()
        ->and($marks)->not->toContain(hash('sha256', 'jana@example.com'))
        ->and($marks)->not->toContain(hash('sha256', 'cus_AbC123'))
        ->and((new Erasures())->isErased('jana@example.com'))->toBeTrue();
});

it('marks an identifier with the HMAC of its sha256 digest under the pepper', function () {
    $key = Crypt::generateKey();
    $erasures = new Erasures(ErasurePepper::fromKey($key));

    expect($erasures->hash('jana@example.com'))
        ->toBe(hash_hmac('sha256', hash('sha256', 'jana@example.com'), base64_decode($key)))
        ->not->toBe((new Erasures(ErasurePepper::fromKey(Crypt::generateKey())))->hash('jana@example.com'))
        ->and($erasures->scopedHash('c1', 'cus_AbC123'))->toBe($erasures->hash("connection\0c1\0cus_AbC123"));
});

it('refuses to erase without a pepper and changes nothing', function () {
    afinaQa14WithoutPepper();

    expect(fn () => (new SubjectData())->erase(new SubjectSelector([], ['jana@example.com']), 'dpo', 'request'))
        ->toThrow(ErasurePepperException::class)
        ->and(DB::table('afina_erasures')->count())->toBe(0)
        ->and(DB::table('afina_erasure_marks')->count())->toBe(0);
});

it('refuses to read marks without a pepper instead of answering not erased', function () {
    (new SubjectData())->erase(new SubjectSelector([], ['jana@example.com']), 'dpo', 'request');
    afinaQa14WithoutPepper();

    expect(fn () => (new Erasures())->isErased('jana@example.com'))->toThrow(ErasurePepperException::class)
        ->and(fn () => (new Erasures())->namesErased(['jana@example.com'], 'c1'))->toThrow(ErasurePepperException::class)
        ->and(fn () => (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'customer', '42'), 'cus_PETR')))
        ->toThrow(ErasurePepperException::class);
});

it('answers not erased without a pepper while no subject was ever erased', function () {
    afinaQa14WithoutPepper();
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'customer', '42'), 'cus_PETR'));

    expect((new Erasures())->isErased('jana@example.com'))->toBeFalse()
        ->and((new Erasures())->namesErased(['jana@example.com'], 'c1'))->toBeFalse()
        ->and((new ExternalReferenceRepository())->find(new ReferenceQuery('stripe', 'customer', 'customer', '42'))?->externalId)->toBe('cus_PETR');
});

it('fails closed with a configured but unusable pepper even while no subject was ever erased', function () {
    afinaQa14WithoutPepper();
    $file = ErasurePepper::defaultFile();
    $attach = fn () => (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'customer', '42'), 'cus_PETR'));

    putenv(ErasurePepper::ENV . '=short');
    expect(fn () => (new Erasures())->isErased('jana@example.com'))->toThrow(ErasurePepperException::class)
        ->and(fn () => (new Erasures())->namesErased(['jana@example.com'], 'c1'))->toThrow(ErasurePepperException::class)
        ->and($attach)->toThrow(ErasurePepperException::class);
    putenv(ErasurePepper::ENV);

    foreach (['not a key', ''] as $content) {
        file_put_contents($file, $content);
        expect(fn () => (new Erasures())->isErased('jana@example.com'))->toThrow(ErasurePepperException::class)
            ->and($attach)->toThrow(ErasurePepperException::class);
        unlink($file);
    }

    // A pepper path that cannot be read as a file.
    mkdir($file);
    expect(fn () => (new Erasures())->isErased('jana@example.com'))->toThrow(ErasurePepperException::class, 'cannot be read');
    rmdir($file);

    expect(DB::table('afina_erasure_marks')->count())->toBe(0)
        ->and((new Erasures())->isErased('jana@example.com'))->toBeFalse();
});

it('fails closed without a pepper once a mark is written later in the same process', function () {
    $erasures = new Erasures();
    afinaQa14WithoutPepper();
    expect($erasures->isErased('jana@example.com'))->toBeFalse();

    DB::table('afina_erasure_marks')->insert(['identifier_hash' => str_repeat('a', 64), 'erasure_id' => 'e1', 'keyed' => true, 'created_at' => now()]);

    expect(fn () => $erasures->isErased('jana@example.com'))->toThrow(ErasurePepperException::class)
        ->and(fn () => $erasures->remember('e2', ['jana@example.com']))->toThrow(ErasurePepperException::class);
});

it('reads the pepper from the environment first and provisions a file only when none is set', function () {
    $file = AFINA_TEST_ROOT . '/core/custom/qa14.pepper';
    is_file($file) && unlink($file);

    expect(fn () => ErasurePepper::fromEnvironment($file))->toThrow(ErasurePepperException::class)
        ->and(ErasurePepper::provision($file))->toBeTrue();
    $first = file_get_contents($file);

    expect(ErasurePepper::provision($file))->toBeFalse()
        ->and(file_get_contents($file))->toBe($first);

    $key = Crypt::generateKey();
    putenv(ErasurePepper::ENV . '=' . $key);
    is_file($file) && unlink($file);

    expect(ErasurePepper::provision($file))->toBeFalse()
        ->and(is_file($file))->toBeFalse()
        ->and(ErasurePepper::fromEnvironment($file)->mark('d'))->toBe(ErasurePepper::fromKey($key)->mark('d'))
        ->and(fn () => ErasurePepper::fromKey('short'))->toThrow(ErasurePepperException::class);
});

function afinaQa14KeyMarks(): void
{
    (require afinaPath('database/migrations/2026_12_24_000001_key_afina_erasure_marks.php'))->up();
}

it('converts marks written as plain sha256 in place, once', function () {
    DB::table('afina_erasure_marks')->insert([
        ['identifier_hash' => hash('sha256', 'jana@example.com'), 'erasure_id' => 'e-old', 'keyed' => false],
        ['identifier_hash' => hash('sha256', "connection\0c1\0cus_AbC123"), 'erasure_id' => 'e-old', 'keyed' => false],
    ]);
    (new Erasures())->remember(afinaRowId('e-new'), ['petr@example.com']);
    $erasures = new Erasures();

    expect($erasures->isErased('jana@example.com'))->toBeTrue();

    afinaQa14KeyMarks();
    $after = DB::table('afina_erasure_marks')->orderBy('identifier_hash')->get()->map(fn ($r) => (array) $r)->all();

    expect($erasures->isErased('jana@example.com'))->toBeTrue()
        ->and($erasures->namesErased(['cus_AbC123'], 'c1'))->toBeTrue()
        ->and($erasures->isErased('petr@example.com'))->toBeTrue()
        ->and(DB::table('afina_erasure_marks')->where('keyed', false)->count())->toBe(0);

    afinaQa14KeyMarks();

    expect(DB::table('afina_erasure_marks')->orderBy('identifier_hash')->get()->map(fn ($r) => (array) $r)->all())->toBe($after);
});

it('still recognises a mark the keys migration has not converted yet, and one it has', function () {
    DB::table('afina_erasure_marks')->insert([
        ['identifier_hash' => hash('sha256', 'jana@example.com'), 'erasure_id' => 'e-old', 'keyed' => false],
        ['identifier_hash' => hash('sha256', "connection\0c1\0cus_AbC123"), 'erasure_id' => 'e-old', 'keyed' => false],
    ]);
    $erasures = new Erasures();

    expect($erasures->isErased('Jana@Example.com'))->toBeTrue()
        ->and($erasures->namesErased(['cus_AbC123'], 'c1'))->toBeTrue()
        ->and($erasures->namesErased(['cus_AbC123'], 'c2'))->toBeFalse()
        ->and($erasures->isErased('petr@example.com'))->toBeFalse()
        ->and(fn () => (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'customer', '42'), 'jana@example.com')))
        ->toThrow(ReferenceException::class);

    // Interrupted after converting only the first mark.
    DB::table('afina_erasure_marks')->where('identifier_hash', hash('sha256', 'jana@example.com'))
        ->update(['identifier_hash' => $erasures->hash('jana@example.com'), 'keyed' => true]);

    expect($erasures->isErased('jana@example.com'))->toBeTrue()
        ->and($erasures->namesErased(['cus_AbC123'], 'c1'))->toBeTrue();
});

it('never matches a plain digest against a keyed mark or a keyed hash against a plain mark', function () {
    $erasures = new Erasures();
    DB::table('afina_erasure_marks')->insert([
        ['identifier_hash' => hash('sha256', 'jana@example.com'), 'erasure_id' => 'e1', 'keyed' => true],
        ['identifier_hash' => $erasures->hash('petr@example.com'), 'erasure_id' => 'e2', 'keyed' => false],
    ]);

    expect($erasures->isErased('jana@example.com'))->toBeFalse()
        ->and($erasures->isErased('petr@example.com'))->toBeFalse();
});

it('drops a plain mark whose keyed twin already exists', function () {
    (new Erasures())->remember(afinaRowId('e-new'), ['jana@example.com']);
    DB::table('afina_erasure_marks')->insert(['identifier_hash' => hash('sha256', 'jana@example.com'), 'erasure_id' => 'e-old', 'keyed' => false]);

    afinaQa14KeyMarks();

    expect(DB::table('afina_erasure_marks')->count())->toBe(1)
        ->and(DB::table('afina_erasure_marks')->value('erasure_id'))->toBe(afinaRowId('e-new'));
});

it('refuses to convert plain marks without a pepper and leaves them as they are', function () {
    DB::table('afina_erasure_marks')->insert(['identifier_hash' => hash('sha256', 'jana@example.com'), 'erasure_id' => 'e-old', 'keyed' => false]);
    afinaQa14WithoutPepper();
    // Provisioning is skipped while the environment names a pepper, even an unusable one.
    putenv(ErasurePepper::ENV . '=short');

    expect(fn () => afinaQa14KeyMarks())->toThrow(ErasurePepperException::class)
        ->and(DB::table('afina_erasure_marks')->value('identifier_hash'))->toBe(hash('sha256', 'jana@example.com'));
});

it('refuses to provision a new pepper while keyed marks exist and leaves them as they are', function () {
    (new Erasures())->remember('e1', ['jana@example.com']);
    $mark = DB::table('afina_erasure_marks')->value('identifier_hash');
    afinaQa14WithoutPepper();

    expect(fn () => afinaQa14KeyMarks())->toThrow(ErasurePepperException::class, 'restore the original')
        ->and(is_file(ErasurePepper::defaultFile()))->toBeFalse()
        ->and(DB::table('afina_erasure_marks')->pluck('identifier_hash')->all())->toBe([$mark]);
});

it('fails the migration without a usable pepper even when there are no marks', function () {
    afinaQa14WithoutPepper();
    putenv(ErasurePepper::ENV . '=short');

    expect(fn () => afinaQa14KeyMarks())->toThrow(ErasurePepperException::class, 'No usable erasure pepper')
        ->and(is_file(ErasurePepper::defaultFile()))->toBeFalse();
});

function afinaQa14KeyMarksUnwritable(): void
{
    // A pepper path in a missing directory cannot be created, as with a core/custom that is not writable.
    $migration = require afinaPath('database/migrations/2026_12_24_000001_key_afina_erasure_marks.php');
    $migration->pepperFile = AFINA_TEST_ROOT . '/core/custom/qa14-missing/afina-erasure.pepper';
    $migration->up();
}

function afinaQa14CaptureErrorLog(callable $run): string
{
    $log = tempnam(sys_get_temp_dir(), 'qa14');
    $previous = ini_set('error_log', $log);

    try {
        $run();
    } finally {
        ini_set('error_log', (string) $previous);
    }

    $written = (string) file_get_contents($log);
    unlink($log);

    return $written;
}

it('finishes the migration with a warning on a fresh install where no pepper can be created', function () {
    afinaQa14WithoutPepper();

    $log = afinaQa14CaptureErrorLog(fn () => afinaQa14KeyMarksUnwritable());

    expect($log)->toContain('AFINA_ERASURE_PEPPER')->toContain('core/custom')
        ->and(is_file(ErasurePepper::defaultFile()))->toBeFalse()
        ->and(fn () => (new SubjectData())->erase(new SubjectSelector([], ['jana@example.com']), 'dpo', 'request'))
        ->toThrow(ErasurePepperException::class, 'set AFINA_ERASURE_PEPPER')
        ->and(DB::table('afina_erasure_marks')->count())->toBe(0);
});

it('fails the migration on a fresh install where no pepper can be created and the configured one is malformed', function () {
    afinaQa14WithoutPepper();
    putenv(ErasurePepper::ENV . '=short');

    expect(fn () => afinaQa14KeyMarksUnwritable())->toThrow(ErasurePepperException::class, 'No usable erasure pepper');
});

it('fails the migration where no pepper can be created while marks exist', function () {
    DB::table('afina_erasure_marks')->insert(['identifier_hash' => hash('sha256', 'jana@example.com'), 'erasure_id' => 'e-old', 'keyed' => false]);
    afinaQa14WithoutPepper();

    expect(fn () => afinaQa14KeyMarksUnwritable())->toThrow(ErasurePepperException::class, 'No usable erasure pepper')
        ->and(DB::table('afina_erasure_marks')->value('identifier_hash'))->toBe(hash('sha256', 'jana@example.com'));
});

it('keeps email normalization and connection scoping with keyed marks', function () {
    $erasures = new Erasures();
    $erasures->remember('e1', [' Jana@Example.com '], [['c1', 'cus_AbC123']]);

    expect($erasures->isErased('JANA@EXAMPLE.COM'))->toBeTrue()
        ->and($erasures->namesErased(['jana@example.COM'], 'c2'))->toBeTrue()
        ->and($erasures->namesErased(['cus_AbC123'], 'c1'))->toBeTrue()
        ->and($erasures->namesErased(['cus_AbC123'], 'c2'))->toBeFalse()
        ->and($erasures->hash('jana@example.com'))->not->toBe(hash('sha256', 'jana@example.com'))
        ->and($erasures->scopedHash('c1', 'cus_AbC123'))->not->toBe(hash('sha256', "connection\0c1\0cus_AbC123"));
});
