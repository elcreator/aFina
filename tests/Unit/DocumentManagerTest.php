<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentObservation;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\ObservedBy;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Manager\ModuleController;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaManagerBoot());
    $files = afinaDocFiles();
    $this->ubl = $files->put(AFINA_DOC_UBL, DocumentFile::ORIGINAL, 'application/xml', 'FA-2027-0001.xml', AFINA_DOC_BIS3);
    $this->document = afinaDocRegistry()->record(afinaDocInvoice(files: [$this->ubl]))->document;
    afinaDocRegistry()->transition($this->document->id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::FAILED, reason: 'recipient_not_registered'));
    $this->download = fn () => (new ModuleController())->documentFile(Request::create('/modules/' . md5('aFina') . '/documents/file', 'GET',
        ['document' => $this->document->id, 'file' => $this->document->original()->id]));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('shows a document with its statuses and files, the recipient and the download link only with the documents permission', function () {
    $viewer = (string) afinaManagerGet(['tab' => 'documents', 'order' => '42'])->getContent();

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::DOCUMENTS]);
    $holder = (string) afinaManagerGet(['tab' => 'documents', 'order' => '42'])->getContent();

    expect($viewer)->toContain('FA-2027-0001')
        ->and($viewer)->toContain('Delivery: failed')
        ->and($viewer)->toContain(substr($this->ubl->sha256, 0, 16))
        ->and($viewer)->not->toContain('2021234567')
        ->and($viewer)->not->toContain('documents/file')
        ->and($viewer)->not->toContain('recipient_not_registered')
        ->and($holder)->toContain('2021234567')
        ->and($holder)->toContain('recipient_not_registered')
        ->and($holder)->toContain('documents/file?document=' . $this->document->id);
});

it('shows what was seen later of a document beside the issued one, and filters by it', function () {
    $by = static fn (int $minute): ObservedBy => new ObservedBy('efaktura.poll', sprintf('2027-01-20T10:%02d:00.000Z', $minute), actor: 'user:12', reason: 'asked <b>twice</b>');
    $observe = fn (DocumentObservation $seen) => afinaDocRegistry()->observe($this->document->id, $seen);
    $without = (string) afinaManagerGet(['tab' => 'documents', 'changed' => '1'])->getContent();
    $observe(DocumentObservation::content($by(1), ['number' => 'FA-2027-0099', 'total' => new Money(99900, 'EUR'), 'vat' => null, 'recipient' => true]));
    $observe(DocumentObservation::file($by(2), hash('sha256', 'other'), 5));
    $observe(DocumentObservation::followedBy($by(3), 'replaces', 'ef-9000', 'FA-2027-0100'));
    $observe(DocumentObservation::deleted($by(4), DeletionEvidence::event('evt-1')));
    $observe(DocumentObservation::inForce($by(5)));

    $viewer = (string) afinaManagerGet(['tab' => 'documents', 'changed' => '1'])->getContent();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::DOCUMENTS]);
    $holder = (string) afinaManagerGet(['tab' => 'documents', 'changed' => '1'])->getContent();

    expect($without)->not->toContain('FA-2027-0001')
        ->and($viewer)->toContain('<code>FA-2027-0001</code>')->toContain('issued FA-2027-0001, seen FA-2027-0099')->toContain('issued 123.00 EUR, seen 999.00 EUR')
        ->toContain('issued 23.00 EUR, seen empty')->toContain('<code>recipient</code>')->toContain('Another file in the service')->toContain('replaced by <code>FA-2027-0100</code>')
        ->toContain('Deleted in the service')->toContain('evt-1')->toContain('In force again in the service')->toContain('efaktura.poll')
        ->and(substr_count($viewer, '<span class="af-badge is-warn">Deleted in the service'))->toBe(0) // it is there again
        ->and($viewer)->not->toContain('user:12')->not->toContain('twice')->not->toContain('aFina::global.')
        ->and($holder)->toContain('user:12')->toContain('asked &lt;b&gt;twice&lt;/b&gt;');
});

it('says that a document has no original file, and that a stored one is missing on the disk', function () {
    afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-2', number: 'FA-2027-0002'));
    $none = (string) afinaManagerGet(['tab' => 'documents', 'number' => 'FA-2027-0002'])->getContent();
    $kept = (string) afinaManagerGet(['tab' => 'documents', 'number' => 'FA-2027-0001'])->getContent();
    $this->app->make('filesystem')->disk('storage')->delete($this->ubl->path);
    $lost = (string) afinaManagerGet(['tab' => 'documents', 'number' => 'FA-2027-0001'])->getContent();

    expect($none)->toContain('aFina holds no original file')
        ->and($kept)->not->toContain('aFina holds no original file')->not->toContain('file missing on the disk')
        ->and($lost)->toContain('file missing on the disk');
});

it('downloads a file as a checked attachment that never renders inline', function () {
    $refused = ($this->download)();

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::DOCUMENTS]);
    $response = ($this->download)();
    ob_start();
    $response->sendContent();
    $body = ob_get_clean();

    expect($refused->getStatusCode())->toBe(403)
        ->and($response)->toBeInstanceOf(StreamedResponse::class)
        ->and($body)->toBe(AFINA_DOC_UBL)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment; filename="FA-2027-0001.xml"')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Type'))->toBe('application/xml');
});

it('routes the download as a GET behind the module group', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::DOCUMENTS]);

    $response = afinaManagerRoute('GET', '/documents/file', ['document' => $this->document->id, 'file' => $this->document->original()->id]);

    expect($response->getStatusCode())->toBe(200)
        ->and(fn () => afinaManagerRoute('POST', '/documents/file'))->toThrow(Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class);
});
