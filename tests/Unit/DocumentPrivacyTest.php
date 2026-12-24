<?php

require_once __DIR__ . '/../documents.php';

use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\RecipientCheck;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    afinaDocumentsBoot();
    $files = afinaDocFiles();
    $this->ubl = $files->put(AFINA_DOC_UBL, DocumentFile::ORIGINAL, 'application/xml');
    $this->pdf = $files->put(AFINA_DOC_PDF, DocumentFile::VISUAL, 'application/pdf');
    $this->id = afinaDocRegistry()->record(afinaDocInvoice(files: [$this->ubl, $this->pdf],
        checks: [RecipientCheck::vatValidation('valid', 'vies', '2027-01-15T09:00:00.000Z', 'SK2021234567', 'SK')]))->document->id;
    afinaDocRegistry()->transition($this->id, new StatusReport(DocumentStatus::RESPONSE, DocumentStatus::REJECTED, reason: 'Odberateľ s.r.o. disagrees', actor: 'Jana Nováková'));
});

it('finds and exports the documents of an order and of a recipient', function () {
    $data = new SubjectData();
    $byOrder = $data->find(new SubjectSelector([['type' => 'order', 'id' => '42']]));
    $byTaxId = $data->export(new SubjectSelector([], ['SK2021234567']));

    expect(array_column($byOrder['rows']['documents'], 'uuid'))->toBe([$this->id])
        ->and($byTaxId['locations']['documents'][0]['recipient'])->toContain('Odberateľ')
        ->and($data->find(new SubjectSelector([['type' => 'customer', 'id' => '42']]))['rows']['documents'])->toBe([]);
});

it('restricts a document on erasure, keeps the original and the hash, and removes the rendering', function () {
    $disk = Container::getInstance()->make('filesystem')->disk('storage');
    $before = DB::table('afina_documents')->first();

    $result = (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    $document = afinaDocQueries()->find($this->id);

    expect($result['summary']['documents'])->toBe(1)
        ->and($document->restrictedAt)->not->toBeNull()
        ->and($document->recipient)->toBeNull()
        ->and($document->checks)->toBe([])
        ->and($document->number)->toBe('FA-2027-0001')
        ->and(DB::table('afina_documents')->value('content_hash'))->toBe($before->content_hash)
        ->and(afinaDocQueries()->history($this->id, DocumentStatus::RESPONSE)[0]->reason)->toBeNull()
        ->and(afinaDocQueries()->history($this->id, DocumentStatus::RESPONSE)[0]->actor)->toBeNull()
        ->and($disk->exists($this->ubl->path))->toBeTrue()
        ->and(stream_get_contents(afinaDocFiles()->read($document->original())))->toBe(AFINA_DOC_UBL)
        ->and($disk->exists($this->pdf->path))->toBeFalse()
        ->and($document->filesOf(DocumentFile::VISUAL)[0]->available())->toBeFalse();

    // A replay of the issued report neither conflicts nor brings the recipient or the rendering back.
    $replay = afinaDocRegistry()->record(afinaDocInvoice(files: [$this->ubl, $this->pdf]));

    expect($replay->changed)->toBeFalse()
        ->and($replay->document->recipient)->toBeNull()
        ->and($replay->document->filesOf(DocumentFile::VISUAL))->toHaveCount(1);
});

it('keeps rendering bytes another document still uses', function () {
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-2', number: 'FA-2', links: [], recipient: null, files: [$this->pdf]))->document;

    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');

    expect(stream_get_contents(afinaDocFiles()->read(afinaDocQueries()->find($other->id)->filesOf(DocumentFile::VISUAL)[0])))->toBe(AFINA_DOC_PDF);
});

it('keeps the rendering bytes when the transaction around an erasure rolls back', function () {
    DB::connection()->setTransactionManager(new Illuminate\Database\DatabaseTransactionsManager());
    $disk = Container::getInstance()->make('filesystem')->disk('storage');

    DB::beginTransaction();
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    $during = $disk->exists($this->pdf->path);
    DB::rollBack();

    expect($during)->toBeTrue();

    expect($disk->exists($this->pdf->path))->toBeTrue()
        ->and(afinaDocQueries()->find($this->id)->restrictedAt)->toBeNull();

    DB::transaction(fn () => (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request'));

    expect($disk->exists($this->pdf->path))->toBeFalse();
});

it('records no actor for a status reported after the erasure', function () {
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    afinaDocRegistry()->transition($this->id, new StatusReport(DocumentStatus::RESPONSE, DocumentStatus::ACCEPTED, reason: 'ok', actor: 'Jana Nováková'));

    expect(afinaDocQueries()->history($this->id, DocumentStatus::RESPONSE)[1]->actor)->toBeNull()
        ->and(afinaDocQueries()->history($this->id, DocumentStatus::RESPONSE)[1]->reason)->toBeNull();
});

it('leaves the documents of an order alone when an external id of the subject equals the order id', function () {
    $result = (new SubjectData())->erase(new SubjectSelector([], ['42']), 'admin', 'GDPR request');

    expect($result['summary']['documents'])->toBe(0)
        ->and(afinaDocQueries()->find($this->id)->restrictedAt)->toBeNull()
        ->and(Container::getInstance()->make('filesystem')->disk('storage')->exists($this->pdf->path))->toBeTrue();
});

it('keeps rendering bytes that another document attached before the erased ones were deleted', function () {
    DB::connection()->setTransactionManager(new Illuminate\Database\DatabaseTransactionsManager());

    DB::transaction(function () {
        (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
        // Before the deferred delete runs: another document takes the same content-addressed bytes.
        afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-late', number: 'FA-9', links: [], recipient: null, files: [$this->pdf]));
    });

    expect(Container::getInstance()->make('filesystem')->disk('storage')->exists($this->pdf->path))->toBeTrue();
});

it('refuses to attach a file whose bytes are gone from the disk until it is stored again', function () {
    $disk = Container::getInstance()->make('filesystem')->disk('storage');
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-late', number: 'FA-9', links: [], recipient: null))->document->id;

    expect($disk->exists($this->pdf->path))->toBeFalse()
        ->and(fn () => afinaDocRegistry()->attach($other, $this->pdf))->toThrow(Elcreator\aFina\Documents\DocumentFileException::class, 'store it again')
        ->and(afinaDocQueries()->find($other)->files)->toBe([]);

    $again = afinaDocFiles()->put(AFINA_DOC_PDF, DocumentFile::VISUAL, 'application/pdf');

    expect(afinaDocRegistry()->attach($other, $again)->files)->toHaveCount(1)
        ->and($disk->exists($this->pdf->path))->toBeTrue();
});

it('erases only the documents of the order in the subject source when two shops share an order id', function () {
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-shop2', number: 'FA-2', links: [Elcreator\aFina\Documents\DocumentLink::order('othershop', '42')]))->document->id;

    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42', 'source' => 'scommerce']]), 'admin', 'GDPR request');

    expect(afinaDocQueries()->find($this->id)->restrictedAt)->not->toBeNull()
        ->and(afinaDocQueries()->find($other)->restrictedAt)->toBeNull();
});

it('takes the order source from the external reference that binds the subject', function () {
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-shop2', number: 'FA-2', links: [Elcreator\aFina\Documents\DocumentLink::order('othershop', '42')]))->document->id;
    DB::table('afina_external_refs')->insert(['id' => (string) Illuminate\Support\Str::uuid(), 'provider' => 'dolibarr', 'connection_id' => 'c1', 'environment' => 'live',
        'source' => 'scommerce', 'entity_type' => 'order', 'local_type' => 'order', 'local_id' => '42', 'external_id' => 'SO-4711', 'role' => '',
        'created_at' => '2027-01-15 09:00:00', 'updated_at' => '2027-01-15 09:00:00']);

    (new SubjectData())->erase(new SubjectSelector([], ['SO-4711']), 'admin', 'GDPR request');

    expect(afinaDocQueries()->find($this->id)->restrictedAt)->not->toBeNull()
        ->and(afinaDocQueries()->find($other)->restrictedAt)->toBeNull();
});

it('erases only the document status rows the review version covered: a status recorded after the check survives', function () {
    $data = new SubjectData();
    $erasure = $data->erase(new SubjectSelector([['type' => 'customer', 'id' => 'SK2021234567']]), 'dpo', 'subject request')['erasure_id'];
    $version = $data->reviewRow($erasure, 'documents', (string) DB::table('afina_documents')->value('id'))['version'];
    $reviewed = DB::table('afina_document_statuses')->value('id');
    $late = null;
    $inserted = false;
    // Stands in for a concurrent status insert that lands after the version check, before the erase.
    DB::listen(function ($query) use (&$late, &$inserted, $reviewed) {
        if (!$inserted && str_contains($query->sql, 'afina_document_statuses') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $inserted = true;
            $row = (array) DB::table('afina_document_statuses')->where('id', $reviewed)->first();
            unset($row['id']);
            $late = DB::table('afina_document_statuses')->insertGetId(['reason' => 'Late Reason', 'actor' => 'Late Actor'] + $row);
        }
    });

    $data->decide($erasure, 'documents', (string) DB::table('afina_documents')->value('id'), 'erase', 'dpo', 'the subject', $version);

    expect($late)->not->toBeNull()
        ->and(DB::table('afina_document_statuses')->where('id', $reviewed)->value('actor'))->toBeNull()
        ->and(DB::table('afina_document_statuses')->where('id', $late)->value('actor'))->toBe('Late Actor')
        ->and(DB::table('afina_documents')->value('recipient'))->toBeNull();
});

it('blanks the note of a decision about a correction, keeps none later, and leaves the evidence', function () {
    $ledger = new Elcreator\aFina\Documents\Corrections\CorrectionLedger();
    $decisions = new Elcreator\aFina\Documents\Corrections\CorrectionDecisions();
    $credit = $ledger->record(new Elcreator\aFina\Documents\Corrections\Correction($this->id, 'efaktura', 'cn-1', 'EUR',
        [new Elcreator\aFina\Documents\Corrections\CorrectionLine('23', -4000, -920, 'S')]));
    $settle = fn (string $evidence) => $decisions->settleOutside($credit->id, 100, '2027-01-14', $evidence, $decisions->options($this->id)[$credit->id]['seen'], 'manager:7', 'Asked by Jana Nováková');
    $settle('Statement 1');
    $before = $decisions->history([$credit->id])[$credit->id][0]['note'];
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    $settle('Statement 2');
    $after = $decisions->history([$credit->id])[$credit->id];

    expect($before)->toBe('Asked by Jana Nováková')
        ->and(array_column($after, 'note'))->toBe([null, null])
        ->and(array_column($after, 'evidence'))->toBe(['Statement 1', 'Statement 2'])
        ->and(array_column($after, 'actor'))->toBe(['manager:7', 'manager:7']);
});

it('erases only the decision notes a review covered: one left after the check survives', function () {
    $ledger = new Elcreator\aFina\Documents\Corrections\CorrectionLedger();
    $decisions = new Elcreator\aFina\Documents\Corrections\CorrectionDecisions();
    $credit = $ledger->record(new Elcreator\aFina\Documents\Corrections\Correction($this->id, 'efaktura', 'cn-1', 'EUR',
        [new Elcreator\aFina\Documents\Corrections\CorrectionLine('23', -4000, -920, 'S')]));
    $data = new SubjectData();
    $erasure = $data->erase(new SubjectSelector([['type' => 'customer', 'id' => 'SK2021234567']]), 'dpo', 'subject request')['erasure_id'];
    $document = (string) DB::table('afina_documents')->where('uuid', $this->id)->value('id');
    $without = $data->reviewRow($erasure, 'documents', $document)['version'];
    $decisions->settleOutside($credit->id, 100, '2027-01-14', 'Statement 1', $decisions->options($this->id)[$credit->id]['seen'], 'manager:7', 'Asked by Jana Nováková');
    $version = $data->reviewRow($erasure, 'documents', $document)['version'];
    $reviewed = DB::table('afina_document_correction_decisions')->value('id');
    $late = null;
    $inserted = false;
    // Stands in for a decision stored after the version check, before the erase; not at the check that the table exists.
    DB::listen(function ($query) use (&$late, &$inserted, $reviewed) {
        if (!$inserted && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select * from afina_document_correction_decisions')) {
            $inserted = true;
            $row = (array) DB::table('afina_document_correction_decisions')->where('id', $reviewed)->first();
            unset($row['id']);
            $late = DB::table('afina_document_correction_decisions')->insertGetId(['uuid' => (string) Illuminate\Support\Str::uuid(), 'note' => 'Late Note'] + $row);
        }
    });

    $data->decide($erasure, 'documents', $document, 'erase', 'dpo', 'the subject', $version);
    $note = static fn (?int $id): ?string => DB::table('afina_document_correction_decisions')->where('id', $id)->value('note');

    // A decision changes what an erase would remove, so a review from before it is out of date.
    expect($version)->not->toBe($without)
        ->and($late)->not->toBeNull()
        ->and($note($reviewed))->toBeNull()
        ->and($note($late))->toBe('Late Note');
});
