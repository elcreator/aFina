<?php

use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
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
        ->and(fn () => (new Erasures())->namesErased(['jana@example.com'], 'c1'))->toThrow(ErasurePepperException::class);
});

it('reads the pepper from the environment first and provisions a file only when none is set', function () {
    $file = AFINA_TEST_ROOT . '/core/custom/qa14.pepper';
    @unlink($file);

    expect(fn () => ErasurePepper::fromEnvironment($file))->toThrow(ErasurePepperException::class)
        ->and(ErasurePepper::provision($file))->toBeTrue();
    $first = file_get_contents($file);

    expect(ErasurePepper::provision($file))->toBeFalse()
        ->and(file_get_contents($file))->toBe($first);

    $key = Crypt::generateKey();
    putenv(ErasurePepper::ENV . '=' . $key);
    @unlink($file);

    expect(ErasurePepper::provision($file))->toBeFalse()
        ->and(is_file($file))->toBeFalse()
        ->and(ErasurePepper::fromEnvironment($file)->mark('d'))->toBe(ErasurePepper::fromKey($key)->mark('d'))
        ->and(fn () => ErasurePepper::fromKey('short'))->toThrow(ErasurePepperException::class);
});
