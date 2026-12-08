<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Manager\ModuleController;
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
