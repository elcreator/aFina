<?php

require_once __DIR__ . '/../documents.php';

use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFileException;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentRecipient;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\RecipientCheck;
use Elcreator\aFina\Events\Money;
use Illuminate\Container\Container;

beforeEach(function () {
    afinaDocumentsBoot();
});

it('stores a file once under its SHA-256 with its size and reads it back checked', function () {
    $files = afinaDocFiles();
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, AFINA_DOC_UBL);
    rewind($stream);

    $file = $files->put($stream, DocumentFile::ORIGINAL, 'application/xml', "FA/2027\"0001.xml", AFINA_DOC_BIS3, 'https://user:pw@api.example.sk/doc/1?token=abc&page=2#x');
    $again = $files->put(AFINA_DOC_UBL, DocumentFile::ORIGINAL, 'application/xml');
    fclose($stream);
    $read = $files->read($file);

    expect($file->sha256)->toBe(hash('sha256', AFINA_DOC_UBL))
        ->and($file->size)->toBe(strlen(AFINA_DOC_UBL))
        ->and($file->path)->toBe('afina/documents/' . substr($file->sha256, 0, 2) . '/' . $file->sha256)
        ->and($again->path)->toBe($file->path)
        ->and($file->name)->toBe('FA20270001.xml')
        ->and($file->sourceUrl)->not->toContain('pw')
        ->and($file->sourceUrl)->not->toContain('abc')
        ->and($file->sourceUrl)->toStartWith('https://api.example.sk/doc/1?token=')
        ->and(stream_get_contents($read))->toBe(AFINA_DOC_UBL)
        ->and($file->toArray())->not->toHaveKeys(['disk', 'path', 'source_url']);
});

it('refuses a file that changed on the disk, a missing one and an erased rendering', function () {
    $files = afinaDocFiles();
    $file = $files->put(AFINA_DOC_PDF, DocumentFile::VISUAL, 'application/pdf');
    $disk = Container::getInstance()->make('filesystem')->disk('storage');
    $disk->put($file->path, AFINA_DOC_PDF . 'tampered');

    expect(fn () => $files->read($file))->toThrow(DocumentFileException::class, 'does not match its recorded hash');

    $disk->delete($file->path);

    expect(fn () => $files->read($file))->toThrow(DocumentFileException::class, 'missing')
        ->and(fn () => $files->read(new DocumentFile('visual', 'application/pdf', $file->sha256, 1, 'storage', $file->path, erasedAt: '2027-01-15T09:30:00.000Z')))
        ->toThrow(DocumentFileException::class, 'erased');
});

it('refuses a file over documents.max_bytes and a public disk, storing nothing', function () {
    $small = new DocumentFiles('storage', 'afina/documents', 16);
    $public = new DocumentFiles('public');

    expect(fn () => $small->put(str_repeat('x', 17), DocumentFile::ORIGINAL, 'application/xml'))->toThrow(DocumentFileException::class, 'larger than 16 bytes')
        ->and(fn () => $public->put('x', DocumentFile::ORIGINAL, 'application/xml'))->toThrow(DocumentFileException::class, 'public')
        ->and(Container::getInstance()->make('filesystem')->disk('storage')->allFiles())->toBe([]);
});

it('validates the value objects of a document', function (Closure $build, string $message) {
    expect($build)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'date without zone' => [fn () => new DocumentDates('Mars/Base', issue: '2027-01-15'), 'IANA'],
    'impossible date' => [fn () => new DocumentDates('Europe/Bratislava', issue: '2027-02-30'), 'calendar date'],
    'negative total' => [fn () => new DocumentTotals(new Money(-1, 'EUR')), 'not negative'],
    'tax base in another currency' => [fn () => new DocumentTotals(new Money(100, 'EUR'), new Money(100, 'CZK')), 'document currency'],
    'bad breakdown' => [fn () => new DocumentTotals(new Money(100, 'EUR'), vatBreakdown: [['rate' => 23, 'base_minor' => 1, 'vat_minor' => 1]]), 'VAT breakdown'],
    'bad exchange rate' => [fn () => new DocumentTotals(new Money(100, 'EUR'), exchangeRate: ['rate' => '25.2', 'source' => 'ECB', 'date' => '15.1.2027']), 'exchange rate'],
    'tax currency equal' => [fn () => new DocumentTotals(new Money(100, 'EUR'), vatInTaxCurrency: new Money(20, 'EUR')), 'another currency'],
    'peppol id without scheme' => [fn () => new DocumentRecipient(peppolId: '2021234567'), 'Peppol'],
    'lower-case country' => [fn () => new DocumentRecipient(country: 'sk'), 'alpha-2'],
    'unknown discovery' => [fn () => RecipientCheck::discovery('maybe', 'ap', '2027-01-15T09:30:00.000Z'), 'discovery outcome'],
    'vat check without time' => [fn () => RecipientCheck::vatValidation('valid', 'vies', 'yesterday'), 'check time'],
    'deadline date' => [fn () => new DocumentDeadline('report_by', '2027-13-01', 'Europe/Bratislava'), 'calendar date'],
    'payment link relation' => [fn () => DocumentLink::payment('p1', 'corrects'), 'payment link'],
    'order link without shop' => [fn () => DocumentLink::order('', '42'), 'order link'],
]);

it('keeps the tax currency, rate and breakdown the issuer supplied', function () {
    $totals = new DocumentTotals(new Money(10000, 'EUR'), new Money(8130, 'EUR'), new Money(1870, 'EUR'),
        [['rate' => '23', 'base_minor' => 8130, 'vat_minor' => 1870, 'category' => 'S']], new Money(47142, 'CZK'),
        ['rate' => '25.21', 'source' => 'CNB', 'date' => '2027-01-14', 'method' => 'daily_fixing']);

    expect(DocumentTotals::fromArray($totals->toArray()))->toEqual($totals);
});
