<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../reconciliation.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentException;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentObservation as Seen;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservedBy;
use Elcreator\aFina\Documents\RecordedObservation;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    afinaDocumentsBoot();
    $this->ubl = afinaDocFiles()->put(AFINA_DOC_UBL, DocumentFile::ORIGINAL, 'application/xml', 'FA-2027-0001.xml');
    $this->id = afinaDocRegistry()->record(afinaDocInvoice(files: [$this->ubl], identifiers: ['payment_reference' => '0020270001']))->document->id;
    $this->by = static fn (int $minute = 0, mixed ...$more): ObservedBy => new ObservedBy('efaktura.poll', sprintf('2027-01-20T10:%02d:00.000Z', $minute), ...$more);
    $this->observe = fn (Seen $seen): ?RecordedObservation => afinaDocRegistry()->observe($this->id, $seen);
    $this->kinds = fn (bool $standing = false): array => array_values(array_map(static fn (RecordedObservation $o) => $o->kind,
        array_filter(afinaDocQueries()->observations($this->id), static fn (RecordedObservation $o) => !$standing || $o->standing)));
    $this->frozen = static fn (): array => array_map(static fn (string $table) => DB::table($table)->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all(),
        ['afina_documents', 'afina_document_files', 'afina_document_links', 'afina_document_statuses']);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('keeps the issued invoice through an external edit, another file, a void and a deletion, each recorded beside it', function () {
    $before = ($this->frozen)();
    $events = DB::table('afina_events')->count();
    $wakes = DB::table('afina_wake_signals')->count();

    ($this->observe)(Seen::content(($this->by)(1, actor: 'user:12', evidence: 'log-77'), ['number' => 'FA-2027-0099', 'total' => new Money(12300, 'EUR')]));
    ($this->observe)(Seen::file(($this->by)(2), hash('sha256', 'other'), 5));
    ($this->observe)(Seen::voided(($this->by)(3, occurredAt: '2027-01-20T09:00:00.000Z')));
    ($this->observe)(Seen::followedBy(($this->by)(4), 'replaces', 'ef-9000', 'FA-2027-0100'));
    ($this->observe)(Seen::deleted(($this->by)(5), DeletionEvidence::notFoundById('GET /organizations/1')));

    $seen = afinaDocQueries()->observations($this->id);
    $document = afinaDocQueries()->find($this->id);

    expect(array_column($seen, 'kind'))->toBe(['edited', 'file_replaced', 'voided', 'followed', 'deleted'])
        ->and($seen[0])->toMatchObject(['source' => 'efaktura.poll', 'actor' => 'user:12', 'evidence' => 'log-77', 'seenAt' => '2027-01-20T10:01:00.000Z', 'occurredAt' => null])
        ->and($seen[0]->data)->toEqual(['number' => ['issued' => 'FA-2027-0001', 'observed' => 'FA-2027-0099', 'seen_at' => '2027-01-20T10:01:00.000Z']])
        ->and($seen[1]->data)->toEqual(['role' => 'original', 'issued_sha256' => $this->ubl->sha256, 'sha256' => hash('sha256', 'other'), 'size' => 5])
        ->and($seen[2]->occurredAt)->toBe('2027-01-20T09:00:00.000Z')
        ->and($seen[2]->standing)->toBeFalse() // deleted since
        ->and($seen[3]->data)->toEqual(['relation' => 'replaces', 'external_id' => 'ef-9000', 'number' => 'FA-2027-0100', 'document_id' => null])
        ->and($seen[4])->toMatchObject(['evidenceKind' => 'not_found_by_id', 'evidence' => 'GET /organizations/1', 'standing' => true]);

    // The issued record, its bytes, its retention and its place in the order are as issued; nothing was announced or woken.
    expect(($this->frozen)())->toBe($before)
        ->and($document->number)->toBe('FA-2027-0001')
        ->and($document->retainUntil)->toBe('2037-12-31')
        ->and(stream_get_contents(afinaDocFiles()->read($document->original())))->toBe(AFINA_DOC_UBL)
        ->and(DB::table('afina_documents')->count())->toBe(1)
        ->and(DB::table('afina_events')->count())->toBe($events)
        ->and(DB::table('afina_wake_signals')->count())->toBe($wakes);

    // A retry of the issue, such as after a lost answer, finds the document and starts nothing.
    $retry = afinaDocRegistry()->record(afinaDocInvoice(files: [$this->ubl]));
    expect($retry->created)->toBeFalse()->and($retry->changed)->toBeFalse()->and($retry->eventIds)->toBe([]);

    // Only the lifecycle, which the package reports itself, announces the void and wakes the order.
    afinaDocRegistry()->transition($this->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, source: 'efaktura'));
    expect(DB::table('afina_wake_signals')->count())->toBeGreaterThan($wakes)->and(DB::table('afina_events')->count())->toBe($events + 1);
});

it('records a repeated observation once more when it is the first to name an actor, a time or a proof', function () {
    $voided = fn (int $minute, mixed ...$more) => ($this->observe)(Seen::voided(($this->by)($minute, ...$more)));

    expect($voided(1, evidence: 'webhook-1')->standing)->toBeTrue()
        ->and($voided(2))->toBeNull()
        ->and($voided(3, evidence: 'webhook-2'))->toBeNull()
        ->and($voided(4, actor: 'user:12', occurredAt: '2027-01-20T09:00:00.000Z')->actor)->toBe('user:12')
        ->and($voided(5, evidence: 'webhook-3'))->toBeNull() // known from the first one
        ->and(($this->observe)(Seen::inForce(($this->by)(6)))->kind)->toBe('reopened')
        ->and($voided(7, actor: 'user:12')->kind)->toBe('voided')
        ->and(($this->kinds)(true))->toBe(['voided']);
});

it('links the comparison that showed it, and refuses one aFina does not have', function () {
    [$reconciliation] = afinaReconciliation();
    $record = $reconciliation->observe(new EntityIdentity('efaktura', 'test', 'invoice', 'ef-7781'), afinaInvoiceSchema(), null,
        Observation::present(afinaInvoice()), Observation::present(afinaInvoice(['total' => '130'])), $reconciliation->token())->record;

    expect(($this->observe)(Seen::content(($this->by)(1, reconciliationId: $record->id), ['total' => new Money(13000, 'EUR')]))->reconciliationId)->toBe($record->id)
        ->and(fn () => ($this->observe)(Seen::voided(($this->by)(2, reconciliationId: 'nope'))))->toThrow(DocumentException::class, 'reconciliation');
});

it('keeps the number of a deleted document taken, and names the one that got it', function () {
    ($this->observe)(Seen::deleted(($this->by)(1), DeletionEvidence::event('evt-1')));
    $reused = afinaDocInvoice(externalId: 'ef-9000');

    expect(fn () => afinaDocRegistry()->record($reused))->toThrow(DocumentConflictException::class)
        ->and(($this->observe)(Seen::followedBy(($this->by)(2), 'replaces', 'ef-9000', 'FA-2027-0001'))->standing)->toBeTrue()
        ->and(DB::table('afina_documents')->count())->toBe(1);
});

it('records a reading once however often it is repeated, and every step of a change back and forth', function () {
    $number = fn (int $minute, string $number) => ($this->observe)(Seen::content(($this->by)($minute), ['number' => $number]));

    expect($number(0, 'FA-2027-0001'))->toBeNull()
        ->and($number(1, 'X')->kind)->toBe('edited')
        ->and($number(2, 'X'))->toBeNull()
        ->and($number(3, 'FA-2027-0001')->kind)->toBe('restored')
        ->and($number(4, 'FA-2027-0001'))->toBeNull()
        ->and($number(5, 'X')->kind)->toBe('edited')
        ->and(($this->kinds)())->toBe(['edited', 'restored', 'edited'])
        ->and(($this->kinds)(true))->toBe(['edited']);
});

it('tells numbers that only look equal apart', function () {
    expect(($this->observe)(Seen::content(($this->by)(1), ['payment_reference' => '20270001']))->data['payment_reference'])
        ->toMatchArray(['issued' => '0020270001', 'observed' => '20270001'])
        ->and(($this->observe)(Seen::content(($this->by)(2), ['payment_reference' => '020270001']))->data['payment_reference']['observed'])->toBe('020270001');
});

it('takes a field nobody could read for unknown: not changed, not zero and not as issued', function () {
    expect(($this->observe)(Seen::content(($this->by)(1), ['total' => new Unavailable(Unavailable::TIMEOUT), 'number' => new Unavailable()])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(1), [])))->toBeNull();

    ($this->observe)(Seen::content(($this->by)(2), ['number' => 'X', 'recipient' => true]));
    // The next reading leaves the number out: it still differs as last read, and that says when.
    $next = ($this->observe)(Seen::content(($this->by)(3), ['recipient' => false, 'vat' => null]));

    expect($next->kind)->toBe('edited')
        ->and($next->data)->toEqual([
            'number' => ['issued' => 'FA-2027-0001', 'observed' => 'X', 'seen_at' => '2027-01-20T10:02:00.000Z'],
            'vat' => ['issued' => ['amount_minor' => 2300, 'currency' => 'EUR'], 'observed' => null, 'seen_at' => '2027-01-20T10:03:00.000Z'],
        ]);
});

it('says nothing about a field or a file aFina does not know as issued', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-thin', number: null, totals: new DocumentTotals(new Money(100, 'EUR')), dates: new DocumentDates('Europe/Bratislava')))->document->id;

    expect(afinaDocRegistry()->observe($id, Seen::content(($this->by)(1), ['number' => 'X', 'vat' => new Money(0, 'EUR'), 'issue' => '2027-01-01'])))->toBeNull()
        ->and(afinaDocRegistry()->observe($id, Seen::file(($this->by)(1), hash('sha256', 'x'), 1)))->toBeNull()
        ->and(afinaDocRegistry()->observe($id, Seen::content(($this->by)(1), ['total' => new Money(100, 'CZK')]))->data['total']['observed'])->toEqual(['amount_minor' => 100, 'currency' => 'CZK']);
});

it('keeps a reading older than the recorded one in the history only', function () {
    ($this->observe)(Seen::content(($this->by)(10), ['number' => 'B']));
    $late = ($this->observe)(Seen::content(($this->by)(5), ['number' => 'A']));

    expect($late)->toMatchObject(['applied' => false, 'standing' => false])
        ->and(($this->observe)(Seen::content(($this->by)(5), ['number' => 'A'])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(11), ['number' => 'B'])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(6), ['number' => 'FA-2027-0001'])))->toBeNull();

    ($this->observe)(Seen::voided(($this->by)(10)));

    expect(($this->observe)(Seen::inForce(($this->by)(9))))->toBeNull()
        ->and(($this->kinds)(true))->toBe(['edited', 'voided']);
});

it('keeps the time of a repeated reading, so an older one delivered afterwards does not undo it', function () {
    ($this->observe)(Seen::content(($this->by)(0), ['number' => 'B']));

    expect(($this->observe)(Seen::content(($this->by)(10), ['number' => 'B'])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(5), ['number' => 'FA-2027-0001'])))->toBeNull()
        ->and(($this->kinds)())->toBe(['edited'])
        ->and(($this->observe)(Seen::content(($this->by)(11), ['number' => 'FA-2027-0001'])))->toMatchObject(['kind' => 'restored', 'applied' => true]);
});

it('keeps the time of a first reading that matched what was issued, so an older change delivered afterwards is no current state', function () {
    expect(($this->observe)(Seen::content(($this->by)(10), ['number' => 'FA-2027-0001'])))->toBeNull();

    $late = ($this->observe)(Seen::content(($this->by)(5), ['number' => 'B']));

    expect($late)->toMatchObject(['kind' => 'edited', 'applied' => false, 'standing' => false])
        ->and(($this->observe)(Seen::content(($this->by)(5), ['number' => 'B'])))->toBeNull() // a retry
        ->and(($this->observe)(Seen::content(($this->by)(10), ['number' => 'FA-2027-0001'])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(12), ['number' => 'C']))->standing)->toBeTrue()
        ->and(($this->observe)(Seen::content(($this->by)(11), ['number' => 'FA-2027-0001'])))->toBeNull()
        ->and(($this->kinds)(true))->toBe(['edited']);
});

it('orders an unchanged first reading of a state and of a file too, and a later mark only moves forward', function () {
    expect(($this->observe)(Seen::inForce(($this->by)(10))))->toBeNull()
        ->and(($this->observe)(Seen::inForce(($this->by)(7))))->toBeNull() // older, moves nothing
        ->and(($this->observe)(Seen::voided(($this->by)(8))))->toMatchObject(['applied' => false, 'standing' => false])
        ->and(($this->observe)(Seen::voided(($this->by)(11)))->standing)->toBeTrue();

    $file = fn (int $minute, string $bytes) => ($this->observe)(Seen::file(($this->by)($minute), hash('sha256', $bytes), strlen($bytes)));

    expect($file(10, AFINA_DOC_UBL))->toBeNull()
        ->and($file(6, 'a'))->toMatchObject(['kind' => 'file_replaced', 'applied' => false, 'standing' => false])
        ->and($file(11, 'a'))->toMatchObject(['kind' => 'file_replaced', 'applied' => true, 'standing' => true]);
});

it('does not order by a reading that said nothing about what was issued', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-thin', number: null, totals: new DocumentTotals(new Money(100, 'EUR')), dates: new DocumentDates('Europe/Bratislava')))->document->id;
    $observe = fn (Seen $seen) => afinaDocRegistry()->observe($id, $seen);

    expect($observe(Seen::content(($this->by)(10), ['number' => 'X'])))->toBeNull()
        ->and($observe(Seen::file(($this->by)(10), hash('sha256', 'z'), 1, role: 'other')))->toBeNull()
        ->and($observe(Seen::content(($this->by)(5), ['total' => new Money(100, 'CZK')]))->applied)->toBeTrue();
});

it('orders content field by field, so a reading of one field never makes an older change of another late', function () {
    $total = new Money(99900, 'EUR');

    expect(($this->observe)(Seen::content(($this->by)(10), ['number' => 'FA-2027-0001'])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(9), ['total' => $total])))->toMatchObject(['kind' => 'edited', 'applied' => true, 'standing' => true])
        ->and(($this->observe)(Seen::content(($this->by)(8), ['number' => 'B'])))->toMatchObject(['applied' => false, 'standing' => false]) // the number itself was read later
        ->and(($this->kinds)(true))->toBe(['edited']);
});

it('lets neither a partial nor an empty reading move the time of the fields it did not read', function () {
    ($this->observe)(Seen::content(($this->by)(0), ['number' => 'X']));

    expect(($this->observe)(Seen::content(($this->by)(5), ['recipient' => false])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(6), [])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(7, actor: 'user:3'), ['total' => new Unavailable()])))->toBeNull() // names an actor of nothing read
        ->and(($this->observe)(Seen::content(($this->by)(3), ['number' => 'FA-2027-0001'])))->toMatchObject(['kind' => 'restored', 'applied' => true])
        ->and(($this->observe)(Seen::content(($this->by)(3), ['vat' => null]))->data['vat']['seen_at'])->toBe('2027-01-20T10:03:00.000Z')
        ->and(($this->observe)(Seen::content(($this->by)(4), ['recipient' => true])))->toMatchObject(['applied' => false, 'standing' => false]) // read as matching at :05
        ->and(($this->observe)(Seen::content(($this->by)(2), ['total' => new Money(1, 'EUR')]))->applied)->toBeTrue(); // the unreadable total set no time
});

it('splits a reading of several fields: what is newest stands, an older field goes to the history once', function () {
    ($this->observe)(Seen::content(($this->by)(10), ['number' => 'B']));
    $count = fn () => DB::table('afina_document_observations')->count();
    $total = new Money(99900, 'EUR');

    $fresh = ($this->observe)(Seen::content(($this->by)(5), ['number' => 'A', 'total' => $total]));
    $seen = afinaDocQueries()->observations($this->id);

    expect($fresh)->toMatchObject(['kind' => 'edited', 'applied' => true, 'standing' => true])
        ->and($fresh->data)->toEqual([
            'number' => ['issued' => 'FA-2027-0001', 'observed' => 'B', 'seen_at' => '2027-01-20T10:10:00.000Z'],
            'total' => ['issued' => ['amount_minor' => 12300, 'currency' => 'EUR'], 'observed' => ['amount_minor' => 99900, 'currency' => 'EUR'], 'seen_at' => '2027-01-20T10:05:00.000Z'],
        ])
        ->and($seen)->toHaveCount(3)
        ->and($seen[1])->toMatchObject(['kind' => 'edited', 'applied' => false, 'standing' => false, 'seenAt' => '2027-01-20T10:05:00.000Z'])
        ->and($seen[1]->data)->toEqual(['number' => ['issued' => 'FA-2027-0001', 'observed' => 'A', 'seen_at' => '2027-01-20T10:05:00.000Z']]);

    $before = $count();

    expect(($this->observe)(Seen::content(($this->by)(5), ['number' => 'A', 'total' => $total])))->toBeNull() // a retry
        ->and(($this->observe)(Seen::content(($this->by)(6), ['number' => 'B', 'vat' => null]))->data)->toHaveKeys(['number', 'total', 'vat']) // a late repeat of what stands goes nowhere
        ->and($count())->toBe($before + 1)
        ->and(($this->observe)(Seen::content(($this->by)(7), ['number' => 'FA-2027-0001', 'payment_reference' => '0020270001'])))->toBeNull()
        ->and($count())->toBe($before + 1)
        ->and(($this->kinds)(true))->toBe(['edited']);
});

it('orders content stored before fields had their own times by the latest reading of it', function () {
    $marks = fn () => DB::table('afina_document_observation_marks')->where(['document_id' => DB::table('afina_documents')->where('uuid', $this->id)->value('id'), 'aspect' => 'content']);
    ($this->observe)(Seen::content(($this->by)(10), ['number' => 'B', 'recipient' => false]));
    $fresh = $marks()->orderBy('subject')->pluck('subject')->all();
    // As an earlier build left it: no time per field, a first matching reading at :09, a repeated one confirmed at :12.
    $marks()->delete();
    $marks()->insert(['document_id' => DB::table('afina_documents')->where('uuid', $this->id)->value('id'), 'aspect' => 'content', 'subject' => '', 'seen_at' => '2027-01-20 10:09:00.000']);
    DB::table('afina_document_observations')->update(['confirmed_at' => '2027-01-20 10:12:00.000']);

    expect($fresh)->toBe(['number', 'recipient'])
        ->and(($this->observe)(Seen::content(($this->by)(11), ['recipient' => true])))->toMatchObject(['applied' => false, 'standing' => false])
        ->and(($this->observe)(Seen::content(($this->by)(11), ['number' => 'C'])))->toMatchObject(['applied' => false, 'standing' => false])
        ->and(($this->observe)(Seen::content(($this->by)(13), ['recipient' => true])))->toMatchObject(['kind' => 'edited', 'applied' => true, 'standing' => true])
        ->and($marks()->orderBy('subject')->pluck('seen_at', 'subject')->map(fn ($t) => substr((string) $t, 11, 5))->all())->toBe(['' => '10:12', 'recipient' => '10:13']);
});

it('keeps of an older reading in the history only the fields that differ from what stands for them', function () {
    ($this->observe)(Seen::content(($this->by)(10), ['number' => 'B', 'total' => new Money(99900, 'EUR')]));

    expect(($this->observe)(Seen::content(($this->by)(5), ['number' => 'B'])))->toBeNull()
        ->and(($this->observe)(Seen::content(($this->by)(5), ['number' => 'B', 'total' => new Money(1, 'EUR')]))->data)->toHaveKeys(['total'])->not->toHaveKey('number')
        ->and(($this->kinds)())->toBe(['edited', 'edited'])
        ->and(($this->kinds)(true))->toBe(['edited']);
});

it('records a document in force again only after something ended it, also when only its lifecycle says so', function () {
    expect(($this->observe)(Seen::inForce(($this->by)(1))))->toBeNull();

    afinaDocRegistry()->transition($this->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, source: 'efaktura'));

    expect(($this->observe)(Seen::inForce(($this->by)(2)))->kind)->toBe('reopened')
        ->and(($this->observe)(Seen::inForce(($this->by)(3))))->toBeNull()
        ->and(afinaDocQueries()->find($this->id)->status())->toBe(DocumentStatus::CANCELLED) // aFina keeps it cancelled
        ->and(($this->observe)(Seen::voided(($this->by)(4)))->standing)->toBeTrue();
});

it('records the file as issued again after another one', function () {
    $file = fn (int $minute, string $bytes) => ($this->observe)(Seen::file(($this->by)($minute), hash('sha256', $bytes), strlen($bytes)))?->kind;

    expect([$file(1, AFINA_DOC_UBL), $file(2, 'a'), $file(3, 'a'), $file(4, 'b'), $file(5, AFINA_DOC_UBL), $file(6, AFINA_DOC_UBL)])
        ->toBe([null, 'file_replaced', null, 'file_replaced', 'file_restored', null]);
});

it('names each following document once, adds what is learned of it, and refuses one aFina does not know', function () {
    $followed = fn (int $minute, string $external, mixed ...$more) => ($this->observe)(Seen::followedBy(($this->by)($minute), 'corrects', $external, ...$more));
    $credit = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'CN-1', kind: LegalDocument::CREDIT_NOTE, number: 'CN-1'))->document->id;

    expect($followed(1, 'CN-1')->standing)->toBeTrue()
        ->and($followed(2, 'CN-1'))->toBeNull()
        ->and($followed(3, 'cn-1'))->not->toBeNull()
        ->and($followed(4, 'CN-1', number: 'CN-1', documentId: $credit)->data['document_id'])->toBe($credit)
        ->and(fn () => $followed(5, 'CN-2', documentId: $this->id))->toThrow(DocumentException::class)
        ->and(fn () => $followed(5, 'CN-2', documentId: 'nope'))->toThrow(DocumentException::class)
        ->and(afinaDocQueries()->find($this->id)->links)->toHaveCount(1);
});

it('observes of a draft only that it ended', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-draft', number: 'D-1', lifecycle: DocumentStatus::DRAFT))->document->id;

    expect(afinaDocRegistry()->observe($id, Seen::content(($this->by)(1), ['number' => 'D-2'])))->toBeNull()
        ->and(afinaDocRegistry()->observe($id, Seen::deleted(($this->by)(2), DeletionEvidence::tombstone('deleted=1')))->kind)->toBe('deleted');
});

it('survives as a record after the refused report when it is made once that transaction ended', function () {
    $report = afinaDocInvoice(number: 'FA-2027-0099');

    try {
        DB::transaction(fn () => afinaDocRegistry()->record($report));
    } catch (DocumentConflictException $e) {
        ($this->observe)(Seen::content(($this->by)(1), ['number' => $report->number] + array_fill_keys(array_diff($e->fields, ['number']), true)));
    }

    expect(($this->kinds)())->toBe(['edited']);
});

it('refuses an observation without a source, a real time, a real type or evidence of a deletion', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'no source' => [fn () => new ObservedBy('')],
    'a time without a zone' => [fn () => new ObservedBy('zoho', '2027-01-20 10:00')],
    'an amount as text' => [fn () => Seen::content(new ObservedBy('zoho'), ['total' => '123.00'])],
    'a recipient in clear' => [fn () => Seen::content(new ObservedBy('zoho'), ['recipient' => 'Jana'])],
    'a date that is none' => [fn () => Seen::content(new ObservedBy('zoho'), ['issue' => '2027-02-30'])],
    'no evidence' => [fn () => Seen::deleted(new ObservedBy('zoho'), DeletionEvidence::event(''))],
    'another relation' => [fn () => Seen::followedBy(new ObservedBy('zoho'), 'advance', '1')],
    'a hash that is none' => [fn () => Seen::file(new ObservedBy('zoho'), 'abc', 1)],
]);

it('says that the migrations are missing instead of losing an observation', function () {
    Schema::drop('afina_document_observations');

    expect(fn () => ($this->observe)(Seen::voided(($this->by)(1))))->toThrow(DocumentException::class, 'migrations')
        ->and(afinaDocQueries()->observations($this->id))->toBe([]);
});

it('keeps the order with the service that issued after its invoice is void or deleted there and the rules change', function () {
    [$issuers] = afinaIssuers('efaktura', 'fakturoid');
    AfinaIssuerRules::test(['provider' => 'efaktura']);
    expect($issuers->claim(afinaIssuerOrder(), 'efaktura')->isMine())->toBeTrue();

    ($this->observe)(Seen::voided(($this->by)(1)));
    ($this->observe)(Seen::deleted(($this->by)(2), DeletionEvidence::event('evt-1')));
    afinaDocRegistry()->transition($this->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, source: 'efaktura'));
    AfinaIssuerRules::test(['provider' => 'fakturoid']);

    $asked = $issuers->claim(afinaIssuerOrder(), 'fakturoid');
    expect($asked->isMine())->toBeFalse()->and($asked->owner)->toBe('efaktura');
});

it('blanks the actor and the reason on an erasure, keeps the rest and takes no new ones', function () {
    ($this->observe)(Seen::voided(($this->by)(1, actor: 'user:12', reason: 'Jana asked for it', evidence: 'log-1')));
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    ($this->observe)(Seen::content(($this->by)(2, actor: 'user:12', reason: 'Jana again'), ['number' => 'X']));

    foreach (afinaDocQueries()->observations($this->id) as $seen) {
        expect($seen)->toMatchObject(['actor' => null, 'reason' => null, 'source' => 'efaktura.poll']);
    }

    expect(($this->kinds)())->toBe(['voided', 'edited']);
});

it('lets a reviewer erase only the observations that were read, and changes no version of a document without any', function () {
    $data = new SubjectData();
    $erasure = $data->erase(new SubjectSelector([['type' => 'customer', 'id' => 'SK2021234567']]), 'dpo', 'subject request')['erasure_id'];
    $row = (string) DB::table('afina_documents')->value('id');
    $plain = $data->reviewRow($erasure, 'documents', $row)['version'];
    Schema::rename('afina_document_observations', 'afina_document_observations_away');
    expect($data->reviewRow($erasure, 'documents', $row)['version'])->toBe($plain);
    Schema::rename('afina_document_observations_away', 'afina_document_observations');

    ($this->observe)(Seen::voided(($this->by)(1, actor: 'user:12')));
    expect(fn () => $data->decide($erasure, 'documents', $row, 'erase', 'dpo', 'the subject', $plain))->toThrow(InvalidArgumentException::class, 'changed since');

    $data->decide($erasure, 'documents', $row, 'erase', 'dpo', 'the subject', $data->reviewRow($erasure, 'documents', $row)['version']);
    expect(DB::table('afina_document_observations')->value('actor'))->toBeNull();
});

it('lists observations, following documents and files missing on the disk, persons only for documents holders', function () {
    $credit = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'cn', kind: LegalDocument::CREDIT_NOTE, number: 'CN-1',
        links: [\Elcreator\aFina\Documents\DocumentLink::document($this->id, 'corrects')]))->document->id;
    ($this->observe)(Seen::voided(($this->by)(1, actor: 'user:12', reason: 'Jana asked for it')));
    Container::getInstance()->make('filesystem')->disk('storage')->delete($this->ubl->path);
    $list = static function (array $permissions, string $channel, array $args = []): array {
        AfinaTestCore::$loginUserId = 7;
        AfinaTestCore::$permissions = $permissions;
        $_SESSION['mgrRole'] = 2;

        return (new Operations(Container::getInstance(), new Access(7, $channel)))->documents($args);
    };
    $changed = $list([Permissions::VIEW, Permissions::DOCUMENTS], Access::MANAGER, ['changed' => '1']);
    $viewer = $list([Permissions::VIEW], Access::MANAGER, ['changed' => '1'])['documents'][0];
    $agent = $list([Permissions::VIEW, Permissions::DOCUMENTS], Access::MCP, ['changed' => true])['documents'][0];

    expect($changed['total'])->toBe(1)
        ->and($list([Permissions::VIEW], Access::MANAGER)['total'])->toBe(2)
        ->and($changed['documents'][0]['observations'][0])->toMatchArray(['kind' => 'voided', 'standing' => true, 'actor' => 'user:12', 'reason' => 'Jana asked for it'])
        ->and($changed['documents'][0]['files'][0]['stored'])->toBe('missing')
        ->and($changed['documents'][0]['followed_by'])->toBe([['id' => $credit, 'relation' => 'corrects', 'kind' => 'credit_note', 'number' => 'CN-1', 'lifecycle' => 'issued']])
        ->and($viewer['observations'][0])->not->toHaveKeys(['actor', 'reason'])
        ->and($agent['observations'][0])->not->toHaveKeys(['actor', 'reason'])
        ->and($agent['files'][0])->not->toHaveKey('stored');
});
