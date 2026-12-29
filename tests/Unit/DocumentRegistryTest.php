<?php

require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentContract;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentException;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTransitionException;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\RecipientCheck;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    afinaDocumentsBoot();
});

it('walks an efaktura.sk invoice from issue through Peppol to delivery, rejection or a missing registration', function (string $ending) {
    $files = afinaDocFiles();
    $registry = afinaDocRegistry();
    $ubl = $files->put(AFINA_DOC_UBL, DocumentFile::ORIGINAL, 'application/xml', 'FA-2027-0001.xml', AFINA_DOC_BIS3);
    $pdf = $files->put(AFINA_DOC_PDF, DocumentFile::VISUAL, 'application/pdf', 'FA-2027-0001.pdf');

    // 1. Issued, with the UBL original and the PDF rendering.
    $issued = $registry->record(afinaDocInvoice(files: [$ubl, $pdf], statuses: [new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::PENDING, source: 'efaktura')]));
    $id = $issued->document->id;

    expect($issued->created)->toBeTrue()
        ->and($issued->document->status())->toBe(DocumentStatus::ISSUED)
        ->and($issued->document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::PENDING)
        ->and($issued->document->original()->profile)->toBe(AFINA_DOC_BIS3)
        ->and($issued->document->retainUntil)->toBe('2037-12-31')
        ->and($issued->eventIds)->toHaveCount(2);

    // 2. The Peppol access point accepted it, with its receipt.
    $receipt = $files->put('<ApplicationResponse>AB</ApplicationResponse>', DocumentFile::RECEIPT, 'application/xml');
    $registry->attach($id, $receipt);
    $registry->amend($id, identifiers: ['peppol_message_id' => 'msg-0001']);
    $registry->transition($id, new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::ACCEPTED, '2027-01-15T09:31:00.000Z', source: 'peppol', evidence: 'msg-0001'));

    // 3. Sent to the recipient's access point.
    $registry->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::SENT, '2027-01-15T09:32:00.000Z', source: 'peppol'));

    // 4. The endings.
    if ($ending === 'delivered') {
        $registry->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, '2027-01-15T09:33:00.000Z', source: 'peppol'));
    } elseif ($ending === 'rejected') {
        $registry->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, '2027-01-15T09:33:00.000Z', source: 'peppol'));
        $registry->transition($id, new StatusReport(DocumentStatus::RESPONSE, DocumentStatus::REJECTED, '2027-01-16T08:00:00.000Z',
            'Wrong order reference', source: 'peppol', actor: 'buyer'));
    } else {
        $evidence = $files->put('{"error":"participant not found"}', DocumentFile::DELIVERY_EVIDENCE, 'application/json');
        $registry->amend($id, files: [$evidence], checks: [RecipientCheck::discovery('not_registered', 'efaktura-ap', '2027-01-15T09:33:00.000Z', '0245:2021234567')]);
        $registry->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::FAILED, '2027-01-15T09:33:00.000Z',
            'recipient_not_registered', source: 'peppol', evidence: $evidence->sha256));
    }

    $document = afinaDocQueries()->find($id);
    $types = array_map(static fn (array $e) => $e['type'] . ':' . $e['payload']['dimension'] . '=' . $e['payload']['status'], afinaDocEvents());

    expect(DB::table('afina_documents')->count())->toBe(1)
        ->and($document->status())->toBe(DocumentStatus::ISSUED)
        ->and($document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and($document->identifiers)->toBe(['peppol_message_id' => 'msg-0001'])
        ->and(array_map(static fn (DocumentFile $f) => $f->role, $document->files))->toBe(array_values(array_filter(
            [DocumentFile::ORIGINAL, DocumentFile::VISUAL, DocumentFile::RECEIPT, $ending === 'not_registered' ? DocumentFile::DELIVERY_EVIDENCE : null])))
        ->and(array_slice($types, 0, 4))->toBe([
            'DocumentIssued:lifecycle=issued',
            'DocumentStatusChanged:submission=pending',
            'DocumentStatusChanged:submission=accepted',
            'DocumentStatusChanged:delivery=sent',
        ])
        ->and(array_unique(array_column(afinaDocEvents(), 'entity')))->toBe(["afina/legal_document/{$id}"]);

    match ($ending) {
        'delivered' => expect($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED)
            ->and($document->status(DocumentStatus::RESPONSE))->toBeNull(), // delivered is not accepted
        'rejected' => expect($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED)
            ->and($document->status(DocumentStatus::RESPONSE))->toBe(DocumentStatus::REJECTED)
            ->and($document->status())->toBe(DocumentStatus::ISSUED)
            ->and(afinaDocQueries()->history($id, DocumentStatus::RESPONSE)[0]->actor)->toBe('buyer'),
        'not_registered' => expect($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::FAILED)
            ->and($document->checks['discovery']->outcome)->toBe('not_registered')
            ->and(afinaDocQueries()->history($id, DocumentStatus::DELIVERY)[1]->reason)->toBe('recipient_not_registered')
            ->and(DB::table('afina_documents')->count())->toBe(1), // no second invoice, no PDF fallback
    };
})->with(['delivered', 'rejected', 'not_registered']);

it('records the same report twice as one document without a second event', function () {
    $first = afinaDocRegistry()->record(afinaDocInvoice());
    $again = afinaDocRegistry()->record(afinaDocInvoice());

    expect($again->created)->toBeFalse()
        ->and($again->changed)->toBeFalse()
        ->and($again->eventIds)->toBe([])
        ->and($again->document->id)->toBe($first->document->id)
        ->and(afinaDocEvents())->toHaveCount(1)
        ->and(DB::table('afina_document_links')->count())->toBe(1);
});

it('refuses other content for an issued document and changes nothing', function () {
    afinaDocRegistry()->record(afinaDocInvoice());
    $before = DB::table('afina_documents')->first();

    try {
        afinaDocRegistry()->record(afinaDocInvoice(number: 'FA-2027-0002', dates: new DocumentDates('Europe/Bratislava', issue: '2027-01-16')));
        $this->fail('expected a conflict');
    } catch (DocumentConflictException $e) {
        expect($e->fields)->toBe(['number', 'dates']);
    }

    expect(DB::table('afina_documents')->first())->toEqual($before)
        ->and(afinaDocEvents())->toHaveCount(1);
});

it('lets a draft change its content and announces it only when issued', function () {
    $draft = afinaDocRegistry()->record(afinaDocInvoice(lifecycle: DocumentStatus::DRAFT, number: null));
    $edited = afinaDocRegistry()->record(afinaDocInvoice(lifecycle: DocumentStatus::DRAFT, number: null, series: 'FB'));

    expect($draft->eventIds)->toBe([])
        ->and($edited->changed)->toBeTrue()
        ->and($edited->document->series)->toBe('FB')
        ->and($edited->document->retainUntil)->toBeNull()
        ->and(afinaDocEvents())->toBe([]);

    $issued = afinaDocRegistry()->record(afinaDocInvoice(series: 'FB', issuedAt: '2027-01-15T09:00:00.000Z'));

    expect($issued->document->status())->toBe(DocumentStatus::ISSUED)
        ->and($issued->document->issuedAt)->toBe('2027-01-15T09:00:00.000Z')
        ->and($issued->document->retentionBasis)->toContain('222/2004')
        ->and(afinaDocEvents())->toHaveCount(1)
        ->and(afinaDocEvents()[0]['type'])->toBe('DocumentIssued');
});

it('keeps an original once stored and refuses another one', function () {
    $files = afinaDocFiles();
    $ubl = $files->put(AFINA_DOC_UBL, DocumentFile::ORIGINAL, 'application/xml');
    $other = $files->put(str_replace('0001', '0009', AFINA_DOC_UBL), DocumentFile::ORIGINAL, 'application/xml');
    $id = afinaDocRegistry()->record(afinaDocInvoice(files: [$ubl]))->document->id;

    expect(fn () => afinaDocRegistry()->attach($id, $other))->toThrow(DocumentConflictException::class, 'never replaced')
        ->and(fn () => afinaDocRegistry()->record(afinaDocInvoice(files: [$other])))->toThrow(DocumentConflictException::class)
        ->and(afinaDocRegistry()->attach($id, $ubl)->files)->toHaveCount(1);
});

it('keeps a provider identifier once set and refuses another value', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(identifiers: ['peppol_message_id' => 'msg-1']))->document->id;

    expect(fn () => afinaDocRegistry()->amend($id, identifiers: ['peppol_message_id' => 'msg-2']))->toThrow(DocumentConflictException::class)
        ->and(afinaCanon(afinaDocRegistry()->amend($id, identifiers: ['peppol_message_id' => 'msg-1', 'payment_reference' => 'VS20270001'])->identifiers))
        ->toBe(afinaCanon(['peppol_message_id' => 'msg-1', 'payment_reference' => 'VS20270001']));
});

it('keeps the legal number unique per issuer and series, apart from the order number and the external id', function () {
    afinaDocRegistry()->record(afinaDocInvoice());

    expect(fn () => afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-9999')))->toThrow(DocumentConflictException::class, 'FA-2027-0001')
        ->and(afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-9998', series: 'FB'))->created)->toBeTrue()
        ->and(afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-9997', issuerId: '2029999999'))->created)->toBeTrue()
        ->and(afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-9996', environment: 'live'))->created)->toBeTrue()
        ->and(afinaDocQueries()->findByNumber('test', 'SK', '2020123456', 'FA-2027-0001', 'FA')->externalId)->toBe('ef-7781');
});

it('records a credit note as a new document linked to the invoice it corrects, and cancels the invoice only when told', function () {
    $invoice = afinaDocRegistry()->record(afinaDocInvoice())->document;
    $credit = afinaDocRegistry()->record(afinaDocInvoice(kind: LegalDocument::CREDIT_NOTE, externalId: 'ef-7782', number: 'DB-2027-0001', series: 'DB',
        links: [DocumentLink::order('scommerce', '42'), DocumentLink::document($invoice->id, 'corrects'), DocumentLink::payment('pay-1', 'refund')]))->document;

    expect($credit->linksOf(DocumentLink::DOCUMENT)[0]->id)->toBe($invoice->id)
        ->and(afinaDocQueries()->find($invoice->id)->status())->toBe(DocumentStatus::ISSUED)
        ->and(fn () => afinaDocRegistry()->record(afinaDocInvoice(externalId: 'x', number: 'X1', links: [DocumentLink::document('00000000-0000-4000-8000-000000000000', 'corrects')])))
        ->toThrow(DocumentException::class, 'names no recorded document');

    afinaDocRegistry()->transition($invoice->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, evidence: $credit->id));

    expect(afinaDocQueries()->find($invoice->id)->status())->toBe(DocumentStatus::CANCELLED)
        ->and(afinaDocQueries()->find($invoice->id)->original())->toBeNull()
        ->and(DB::table('afina_documents')->count())->toBe(2);
});

it('never moves a lifecycle backwards and keeps a late lifecycle report in the history only', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(lifecycle: DocumentStatus::DRAFT))->document->id;
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::ISSUED));
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED));

    $late = afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::ISSUED, '2027-01-15T10:00:00.000Z'));

    expect($late->late)->toHaveCount(1)
        ->and($late->document->status())->toBe(DocumentStatus::CANCELLED)
        ->and(fn () => afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::DRAFT, '2027-01-15T11:00:00.000Z')))
        ->not->toThrow(DocumentTransitionException::class);

    $fresh = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-2', number: 'FA-2027-0002'))->document->id;

    expect(fn () => afinaDocRegistry()->transition($fresh, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::DRAFT)))
        ->toThrow(DocumentTransitionException::class, 'from issued to draft');
});

it('lets any status follow any other outside the lifecycle and keeps older reports without an event', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
    $registry = afinaDocRegistry();
    $registry->transition($id, new StatusReport(DocumentStatus::REPORTING, DocumentStatus::FAILED, '2027-01-15T10:00:00.000Z', 'timeout'));
    $retry = $registry->transition($id, new StatusReport(DocumentStatus::REPORTING, DocumentStatus::REPORTED, '2027-01-15T11:00:00.000Z'));
    $old = $registry->transition($id, new StatusReport(DocumentStatus::REPORTING, DocumentStatus::PENDING, '2027-01-15T09:00:00.000Z'));
    $replay = $registry->transition($id, new StatusReport(DocumentStatus::REPORTING, DocumentStatus::FAILED, '2027-01-15T10:00:00.000Z', 'timeout'));
    $history = afinaDocQueries()->history($id, DocumentStatus::REPORTING);

    expect($retry->document->status(DocumentStatus::REPORTING))->toBe(DocumentStatus::REPORTED)
        ->and($old->late)->toHaveCount(1)
        ->and($old->eventIds)->toBe([])
        ->and($old->document->status(DocumentStatus::REPORTING))->toBe(DocumentStatus::REPORTED)
        ->and($replay->changed)->toBeFalse()
        ->and(array_map(static fn (StatusReport $r) => [$r->status, $r->applied, $r->previousStatus], $history))->toBe([
            [DocumentStatus::FAILED, true, null],
            [DocumentStatus::REPORTED, true, DocumentStatus::FAILED],
            [DocumentStatus::PENDING, false, DocumentStatus::REPORTED],
        ])
        ->and($history[1]->eventId)->toBe($retry->eventIds[0])
        ->and($history[2]->eventId)->toBeNull();
});

it('replaces a deadline and a check of the same kind and keeps the newest check', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [new DocumentDeadline(DocumentDeadline::REPORT_BY, '2027-01-20', 'Europe/Bratislava')]))->document->id;
    $newer = RecipientCheck::vatValidation('valid', 'vies', '2027-01-15T09:00:00.000Z', 'SK2021234567', 'SK', 'WAPIAAAAX1');
    $older = RecipientCheck::vatValidation('unavailable', 'vies', '2027-01-14T09:00:00.000Z', 'SK2021234567', 'SK');

    $document = afinaDocRegistry()->amend($id,
        deadlines: [new DocumentDeadline(DocumentDeadline::REPORT_BY, '2027-01-25', 'Europe/Bratislava'), new DocumentDeadline(DocumentDeadline::ISSUE_BY, '2027-01-29', 'Europe/Bratislava')],
        checks: [$newer, $older]);

    expect(array_map(static fn (DocumentDeadline $d) => [$d->kind, $d->due], $document->deadlines))->toBe([['report_by', '2027-01-25'], ['issue_by', '2027-01-29']])
        ->and($document->checks['vat_validation']->outcome)->toBe('valid')
        ->and($document->checks['vat_validation']->reference)->toBe('WAPIAAAAX1');
});

it('publishes thin events that keep the contract, wake parked deliveries of the order and leave out the recipient and number', function () {
    $parked = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e09';
    DB::table('afina_deliveries')->insert(['id' => $parked, 'event_id' => IntegrationEvent::newId(), 'consumer_id' => 'tests/invoices', 'status' => 'parked',
        'next_at' => '2027-01-16 00:00:00.000', 'created_at' => '2027-01-15 09:00:00.000', 'updated_at' => '2027-01-15 09:00:00.000']);
    DB::table('afina_delivery_wakes')->insert(['subject_key' => 'scommerce/order/42', 'delivery_id' => $parked]);
    $result = afinaDocRegistry()->record(afinaDocInvoice(links: [DocumentLink::order('scommerce', '42'), DocumentLink::payment('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02')]));
    $event = (new EventStore())->find($result->eventIds[0])->event;

    DocumentContract::assertValid($event);

    expect($event->event_type)->toBe(DocumentContract::ISSUED)
        ->and($event->source . '/' . $event->source_entity_type)->toBe('afina/legal_document')
        ->and(array_keys($event->payload))->toEqualCanonicalizing(DocumentContract::MEMBERS[DocumentContract::ISSUED])
        ->and(afinaCanon($event->payload['orders']))->toBe(afinaCanon([['commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '42']]))
        ->and($event->payload['issue_date'])->toBe('2027-01-15')
        ->and(json_encode($event->payload))->not->toContain('FA-2027-0001')
        ->and(json_encode($event->payload))->not->toContain('2021234567')
        ->and(substr((string) DB::table('afina_deliveries')->where('id', $parked)->value('next_at'), 0, 19))->toBe('2027-01-15 09:30:00');
});

it('refuses a document event that breaks the contract at the outbox', function () {
    $event = new IntegrationEvent(IntegrationEvent::newId(), DocumentContract::STATUS_CHANGED, 1, 'afina', 'legal_document', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        null, '2027-01-15T09:30:00.000Z', '2027-01-15T09:30:00.000Z', IntegrationEvent::newId(), null,
        ['document_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'provider' => 'efaktura', 'environment' => 'test', 'kind' => 'invoice', 'direction' => 'outbound',
            'format' => 'peppol_bis3', 'dimension' => 'delivery', 'status' => 'accepted', 'status_at' => '2027-01-15T09:30:00.000Z',
            'statuses' => ['lifecycle' => 'issued'], 'orders' => [], 'payments' => [], 'documents' => [], 'files' => [], 'recipient' => 'x']);

    expect(fn () => Illuminate\Container\Container::getInstance()->make(Elcreator\aFina\Events\EventPublisher::class)->publish($event))
        ->toThrow(Elcreator\aFina\Events\InvalidEventException::class, '/payload/status must be a delivery status');

    expect(DocumentContract::errors(DocumentContract::STATUS_CHANGED, $event->payload))->toHaveKeys(['/status', '/recipient']);
});

it('pins that a purely numeric legal number stays out of events, where the card-number scanner would refuse it', function () {
    $result = afinaDocRegistry()->record(afinaDocInvoice(number: '4111111111111111', externalId: '4111111111111111'));

    expect($result->document->number)->toBe('4111111111111111')
        ->and(afinaDocEvents())->toHaveCount(1);
});

it('reads the documents of an order by shop and type, newest first, a page at a time', function () {
    foreach (range(1, 3) as $n) {
        afinaDocRegistry()->record(afinaDocInvoice(externalId: "ef-{$n}", number: "FA-{$n}"));
    }

    afinaDocRegistry()->record(afinaDocInvoice(externalId: 'other-shop', number: 'FA-9', links: [DocumentLink::order('othershop', '42', 'booking')]));
    afinaDocRegistry()->record(afinaDocInvoice(externalId: 'live', number: 'FA-1', environment: 'live'));
    $queries = afinaDocQueries();

    expect(array_map(static fn (LegalDocument $d) => $d->externalId, $queries->forOrder('42', 'test', 'scommerce', 'order', 2)))->toBe(['ef-3', 'ef-2'])
        ->and(array_map(static fn (LegalDocument $d) => $d->externalId, $queries->forOrder('42', 'test', 'scommerce', 'order', 2, 2)))->toBe(['ef-1'])
        ->and($queries->forOrder('42', 'test'))->toHaveCount(4)
        ->and($queries->forOrder('42', 'test', 'othershop', 'booking')[0]->externalId)->toBe('other-shop')
        ->and($queries->forOrder('43', 'test'))->toBe([])
        ->and($queries->findByExternal('efaktura', '', 'live', 'live')->environment)->toBe('live');
});

it('computes the end of retention from the legal dates in the issuer zone, never from UTC', function () {
    Carbon::setTestNow('2026-12-31 23:30:00'); // already 2027-01-01 in Bratislava
    $result = afinaDocRegistry()->record(afinaDocInvoice(dates: new DocumentDates('Europe/Bratislava', issue: '2027-01-01'), issuedAt: Carbon::now()));

    expect($result->document->issuedAt)->toBe('2026-12-31T23:30:00.000Z')
        ->and($result->document->dates->issue)->toBe('2027-01-01')
        ->and($result->document->retainUntil)->toBe('2037-12-31')
        ->and(Elcreator\aFina\Documents\DocumentRetention::mayDelete($result->document, '2037-12-31'))->toBeFalse()
        ->and(Elcreator\aFina\Documents\DocumentRetention::mayDelete($result->document, '2038-01-01'))->toBeTrue()
        ->and(afinaDocRegistry()->record(afinaDocInvoice(externalId: 'pl', number: 'P1', jurisdiction: 'PL'))->document->retainUntil)->toBeNull()
        ->and(afinaDocRegistry()->record(afinaDocInvoice(externalId: 'nodate', number: 'N1', dates: null))->document->retainUntil)->toBeNull();
});

it('keeps a Czech document to the end of the tenth year after its legal issue date', function () {
    $document = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'cz', number: 'C1', jurisdiction: 'CZ', dates: new DocumentDates('Europe/Prague', issue: '2026-12-31')))->document;

    expect($document->retainUntil)->toBe('2036-12-31')
        ->and($document->retentionBasis)->toContain('235/2004');
});

it('counts retention from the year a document relates to, not from the year of issue', function (string $jurisdiction, string $kind, array $dates, ?array $periods, string $until) {
    $document = afinaDocRegistry()->record(afinaDocInvoice(kind: $kind, jurisdiction: $jurisdiction, dates: new DocumentDates('Europe/Bratislava', ...$dates),
        servicePeriods: $periods))->document;

    expect($document->retainUntil)->toBe($until);
})->with([
    'supplied the year before' => ['SK', 'invoice', ['issue' => '2027-01-10', 'supply' => '2026-12-31'], null, '2036-12-31'],
    'supplied the year before, Czech' => ['CZ', 'invoice', ['issue' => '2027-01-10', 'supply' => '2026-12-31'], null, '2036-12-31'],
    'supplied the year after' => ['SK', 'invoice', ['issue' => '2026-12-20', 'supply' => '2027-01-05'], null, '2037-12-31'],
    'the later of supply and tax point' => ['CZ', 'invoice', ['issue' => '2027-01-10', 'supply' => '2026-12-31', 'taxPoint' => '2027-01-02'], null, '2037-12-31'],
    'the payment of an advance' => ['SK', 'tax_invoice', ['issue' => '2027-01-10', 'payment' => '2026-12-30'], null, '2036-12-31'],
    'a payment beside a supply counts for nothing' => ['SK', 'invoice', ['issue' => '2026-12-20', 'supply' => '2026-12-20', 'payment' => '2027-01-05'], null, '2036-12-31'],
    'only an issue date' => ['SK', 'invoice', ['issue' => '2027-01-10'], null, '2037-12-31'],
    'a credit note of an earlier supply' => ['SK', 'credit_note', ['issue' => '2027-01-10', 'supply' => '2026-06-01'], null, '2037-12-31'],
    'a service into the next year' => ['SK', 'invoice', ['issue' => '2026-12-20', 'supply' => '2026-12-20'],
        [new ServicePeriod('subscriptions', '1', start: '2026-12-20', end: '2027-12-19', endIncluded: true)], '2037-12-31'],
    // 2026-12-31T23:00Z is midnight of 1 January in Bratislava.
    'a service to local midnight of the new year' => ['SK', 'invoice', ['issue' => '2026-12-01', 'supply' => '2026-12-01'],
        [new ServicePeriod('subscriptions', '1', end: '2026-12-31T23:00:00.000Z', endIncluded: false)], '2036-12-31'],
    'the same end, not known to be excluded' => ['SK', 'invoice', ['issue' => '2026-12-01', 'supply' => '2026-12-01'],
        [new ServicePeriod('subscriptions', '1', end: '2026-12-31T23:00:00.000Z')], '2037-12-31'],
    'an open service' => ['SK', 'invoice', ['issue' => '2026-12-20', 'supply' => '2026-12-20'],
        [new ServicePeriod('subscriptions', '1', start: '2027-01-01', end: ServicePeriod::OPEN)], '2037-12-31'],
    'a service that ended before the supply shortens nothing' => ['SK', 'invoice', ['issue' => '2027-01-10', 'supply' => '2027-01-10'],
        [new ServicePeriod('subscriptions', '1', start: '2026-01-01', end: '2026-12-31', endIncluded: true)], '2037-12-31'],
]);

it('moves a last day that came too early later, none earlier, and announces nothing', function () {
    Illuminate\Container\Container::getInstance()['config']->set('cms.settings.aFina.documents', (require afinaPath('config/aFina.php'))['documents']);
    $registry = afinaDocRegistry();
    $record = static fn (string $id, array $dates, array $more = []) => $registry->record(afinaDocInvoice(...$more + ['externalId' => $id, 'number' => $id,
        'dates' => new DocumentDates('Europe/Bratislava', ...$dates)]))->document->id;
    $ids = [
        'early' => $record('A1', ['issue' => '2026-12-20', 'supply' => '2027-01-05']),
        'service' => $record('A2', ['issue' => '2026-12-20'], ['servicePeriods' => [new ServicePeriod('subscriptions', '1', start: '2026-12-20', end: '2027-12-19', endIncluded: true)]]),
        'late' => $record('A3', ['issue' => '2027-01-10', 'supply' => '2026-12-31']),
        'unreadable' => $record('A4', ['issue' => '2026-12-20', 'supply' => '2027-01-05']),
        'open' => $record('A5', ['issue' => '2026-12-20', 'supply' => '2027-01-05'], ['jurisdiction' => 'PL']),
        'other years' => $record('A6', ['issue' => '2026-12-20', 'supply' => '2027-01-05']),
    ];
    // As recorded before: from the year of issue, the last one while the setting said 12 years.
    foreach (['early' => '2036-12-31', 'service' => '2036-12-31', 'late' => '2037-12-31', 'unreadable' => '2036-12-31', 'other years' => '2038-12-31'] as $key => $until) {
        DB::table('afina_documents')->where('uuid', $ids[$key])->update(['retain_until' => $until, 'retention_year' => null]);
    }
    DB::table('afina_documents')->where('uuid', $ids['unreadable'])->update(['dates' => '{"time_zone":"Nowhere"}']);
    $events = DB::table('afina_events')->count();
    $ends = static fn () => array_map(static fn (string $id) => ($v = DB::table('afina_documents')->where('uuid', $id)->value('retain_until')) === null ? null : substr((string) $v, 0, 10), $ids);
    $migration = require afinaPath('database/migrations/2027_02_05_000001_extend_afina_document_retention.php');
    $expected = ['early' => '2037-12-31', 'service' => '2037-12-31', 'late' => '2037-12-31', 'unreadable' => '2036-12-31', 'open' => null, 'other years' => '2039-12-31'];
    // Shortened since: what was recorded keeps its own number of years.
    Illuminate\Container\Container::getInstance()['config']->set('cms.settings.aFina.documents.retention.SK.years', 5);

    $migration->up();
    expect($ends())->toBe($expected)->and(DB::table('afina_events')->count())->toBe($events);

    // Run again, also after a run that stopped halfway, and beside a document recorded by the new code.
    DB::table('afina_documents')->where('uuid', $ids['service'])->update(['retain_until' => '2036-12-31', 'retention_year' => null]);
    $new = $record('A7', ['issue' => '2026-12-20', 'supply' => '2027-01-05']);
    $migration->up();
    $migration->up();
    expect($ends())->toBe($expected)->and(substr((string) DB::table('afina_documents')->where('uuid', $new)->value('retain_until'), 0, 10))->toBe('2037-12-31');
});

it('counts from the issue date until the migration ran, which then moves the last day once', function () {
    Schema::table('afina_documents', fn ($table) => $table->dropColumn('retention_year'));
    $id = afinaDocRegistry()->record(afinaDocInvoice(dates: new DocumentDates('Europe/Bratislava', issue: '2026-12-20', supply: '2027-01-05')))->document->id;
    $end = static fn () => substr((string) DB::table('afina_documents')->where('uuid', $id)->value('retain_until'), 0, 10);
    expect($end())->toBe('2036-12-31');

    $migration = require afinaPath('database/migrations/2027_02_05_000001_extend_afina_document_retention.php');
    $migration->up();
    $migration->up();
    expect($end())->toBe('2037-12-31');
});

it('keeps the document JSON Schema and the PHP contract in step', function () {
    $schema = json_decode((string) file_get_contents(afinaPath('resources/schemas/document-events.v1.json')), true, 512, JSON_THROW_ON_ERROR);
    $defs = $schema['$defs'];
    $statuses = array_values(array_unique(array_merge(...array_values(DocumentStatus::VALUES))));

    expect($schema['properties']['event_type']['enum'])->toBe([...DocumentContract::TYPES, ...DocumentContract::DEADLINE_TYPES])
        ->and('/' . $defs['deadline_kind']['pattern'] . '/D')->toBe('/^[a-z][a-z0-9_]{1,31}$/D')
        ->and($schema['properties']['schema_version']['const'])->toBe(DocumentContract::VERSION)
        ->and($defs['kind']['enum'])->toBe(LegalDocument::KINDS)
        ->and($defs['format']['enum'])->toBe(LegalDocument::FORMATS)
        ->and($defs['direction']['enum'])->toBe(LegalDocument::DIRECTIONS)
        ->and($defs['dimension']['enum'])->toBe(DocumentStatus::DIMENSIONS)
        ->and($defs['status']['enum'])->toBe($statuses)
        ->and(array_map(static fn (array $p) => $p['enum'], $defs['statuses']['properties']))->toBe(DocumentStatus::VALUES)
        ->and($defs['files']['items']['properties']['role']['enum'])->toBe(DocumentFile::ROLES)
        ->and($defs['payments']['items']['properties']['relation']['enum'])->toBe(DocumentLink::RELATIONS[DocumentLink::PAYMENT])
        ->and($defs['documents']['items']['properties']['relation']['enum'])->toBe(DocumentLink::RELATIONS[DocumentLink::DOCUMENT])
        ->and('/' . $defs['provider']['pattern'] . '/D')->toBe(DocumentChange::PROVIDER)
        ->and('/' . $defs['uuid']['pattern'] . '/D')->toBe(DocumentContract::UUID)
        ->and('/' . $defs['files']['items']['properties']['mime']['pattern'] . '/D')->toBe(str_replace('\/', '/', DocumentFile::MIME));

    foreach ([...DocumentContract::TYPES, ...DocumentContract::DEADLINE_TYPES] as $type) {
        expect($defs[$type]['required'])->toBe(DocumentContract::required($type))
            ->and(array_keys($defs[$type]['properties']))->toBe(DocumentContract::MEMBERS[$type])
            ->and($defs[$type]['additionalProperties'])->toBeFalse();
    }

    foreach (DocumentContract::ITEMS as $list => $members) {
        expect(array_keys($defs[$list]['items']['properties']))->toBe($members);
    }
});

it('never moves a status back or grows the history when a record() is retried later', function () {
    $change = afinaDocInvoice(statuses: [new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::PENDING)]);
    $id = afinaDocRegistry()->record($change)->document->id;
    afinaAdvance(60);
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::ACCEPTED));
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED));
    $events = count(afinaDocEvents());
    $rows = DB::table('afina_document_statuses')->count();

    afinaAdvance(60);
    $retry = afinaDocRegistry()->record(afinaDocInvoice(statuses: [new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::PENDING)]));
    afinaAdvance(60);
    $draft = afinaDocRegistry()->record(afinaDocInvoice(lifecycle: DocumentStatus::DRAFT));

    expect($retry->changed)->toBeFalse()
        ->and($retry->document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and($draft->document->status())->toBe(DocumentStatus::CANCELLED)
        ->and(count(afinaDocEvents()))->toBe($events)
        ->and(DB::table('afina_document_statuses')->count())->toBe($rows);
});

it('publishes a file whose hash holds a card-like digit run between letters', function () {
    $sha = 'a4111111111111111b' . str_repeat('c', 46);
    $file = new DocumentFile(DocumentFile::ORIGINAL, 'application/xml', $sha, 10, 'storage', 'afina/documents/a4/' . $sha);
    Illuminate\Container\Container::getInstance()->make('filesystem')->disk('storage')->put($file->path, 'demo bytes');
    $result = afinaDocRegistry()->record(afinaDocInvoice(files: [$file]));

    expect($result->eventIds)->toHaveCount(1)
        ->and((new EventStore())->find($result->eventIds[0])->event->payload['files'][0]['sha256'])->toBe($sha);
});

it('advances the time of a repeated status so an older report stays late', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
    $registry = afinaDocRegistry();
    $registry->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, '2027-01-15T10:00:00.000Z'));
    $again = $registry->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, '2027-01-15T12:00:00.000Z', source: 'peppol'));
    $old = $registry->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::FAILED, '2027-01-15T11:00:00.000Z'));

    expect($again->eventIds)->toBe([])
        ->and($again->document->statusTimes[DocumentStatus::DELIVERY])->toBe('2027-01-15T12:00:00.000Z')
        ->and($old->late)->toHaveCount(1)
        ->and($old->document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED)
        ->and(array_map(static fn (StatusReport $r) => [$r->status, $r->applied], afinaDocQueries()->history($id, DocumentStatus::DELIVERY)))
        ->toBe([[DocumentStatus::DELIVERED, true], [DocumentStatus::DELIVERED, true], [DocumentStatus::FAILED, false]]);
});

it('refuses two different originals in one attach or amend call', function () {
    $files = afinaDocFiles();
    $a = $files->put(AFINA_DOC_UBL, DocumentFile::ORIGINAL, 'application/xml');
    $b = $files->put(str_replace('0001', '0009', AFINA_DOC_UBL), DocumentFile::ORIGINAL, 'application/xml');
    $id = afinaDocRegistry()->record(afinaDocInvoice())->document->id;

    expect(fn () => afinaDocRegistry()->attach($id, $a, $b))->toThrow(DocumentConflictException::class)
        ->and(fn () => afinaDocRegistry()->amend($id, files: [$a, $b]))->toThrow(DocumentConflictException::class)
        ->and(afinaDocQueries()->find($id)->files)->toBe([])
        ->and(afinaDocRegistry()->attach($id, $a, $a)->files)->toHaveCount(1);
});

it('refuses an issued report for a draft that was cancelled without being issued', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(lifecycle: DocumentStatus::DRAFT))->document->id;
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED));

    expect(fn () => afinaDocRegistry()->record(afinaDocInvoice()))->toThrow(DocumentTransitionException::class, 'from cancelled to issued');
});

it('takes the stream counter before the wake signal counter when it records a document linked to an order', function () {
    $counters = [];
    DB::listen(function ($query) use (&$counters) {
        if (str_starts_with(afinaPlainSql(strtolower($query->sql)), 'update afina_sequences') && !in_array($query->bindings[0] ?? null, $counters, true)) {
            $counters[] = $query->bindings[0] ?? null;
        }
    });

    afinaDocRegistry()->record(afinaDocInvoice(links: [DocumentLink::order('scommerce', '42')]));

    // A publisher that then wakes an order takes them in this order; the other one can deadlock against it.
    expect($counters)->toBe([OutboxPublisher::STREAM, Parking::SIGNALS])
        ->and(DB::table('afina_wake_signals')->where('subject_key', 'scommerce/order/42')->count())->toBe(1);
});

it('wakes the deliveries parked on an order linked later', function () {
    $park = function (string $id, string $order): void {
        DB::table('afina_deliveries')->insert(['id' => $id, 'event_id' => IntegrationEvent::newId(), 'consumer_id' => 'tests/invoices', 'status' => 'parked',
            'next_at' => '2027-01-16 00:00:00.000', 'created_at' => '2027-01-15 09:00:00.000', 'updated_at' => '2027-01-15 09:00:00.000']);
        DB::table('afina_delivery_wakes')->insert(['subject_key' => "scommerce/order/{$order}", 'delivery_id' => $id]);
    };
    $next = static fn (string $id) => substr((string) DB::table('afina_deliveries')->where('id', $id)->value('next_at'), 0, 19);
    $park('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e21', '77');
    $park('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e22', '78');
    $id = afinaDocRegistry()->record(afinaDocInvoice())->document->id;

    afinaDocRegistry()->amend($id, links: [DocumentLink::order('scommerce', '77')]);
    afinaDocRegistry()->record(afinaDocInvoice(links: [DocumentLink::order('scommerce', '42'), DocumentLink::order('scommerce', '78')]));

    expect($next('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e21'))->toBe('2027-01-15 09:30:00')
        ->and($next('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e22'))->toBe('2027-01-15 09:30:00');
});
