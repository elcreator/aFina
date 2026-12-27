<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../Support/FakeModels.php';

use AfinaTests\Fake\FakeOrder;
use Carbon\Carbon;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Documents\DocumentException;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentObservation;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservedBy;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Mcp\Tools\DocumentsTool;
use Elcreator\aFina\Mcp\Tools\SubjectExportTool;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\SCommerce\BuyerDocuments;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** The link a buyer opens a document with: kept with the document, given to the shop page of that order only. */

// Found in any encoding of the address, unlike the address with its slashes.
const AFINA_BUYER_KEY = 'demo-buyer-key-7781';
const AFINA_BUYER_URL = 'https://invoices.example.com/p/ef-7781/FA?token=' . AFINA_BUYER_KEY . '&lang=sk%20SK#top';

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaManagerBoot());
    $this->order = static fn (int $id = 42, array $meta = ['integration' => ['environment' => 'test']]): FakeOrder => (new FakeOrder())->forceFill(['id' => $id, 'meta' => $meta]);
    $this->document = static fn (string $key, mixed ...$override): string => afinaDocRegistry()->record(afinaDocInvoice(...$override + ['externalId' => $key, 'number' => $key]))->document->id;
    $this->linked = function (string $key, mixed ...$override): string {
        $id = ($this->document)($key, ...$override);
        afinaDocRegistry()->setBuyerLink($id, "https://invoices.example.com/{$key}");

        return $id;
    };
    $this->numbers = fn (mixed ...$order): array => array_column((new BuyerDocuments())->of(($this->order)(...$order)), 'number');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('keeps, replaces and removes the link of an issued document and gives it to its order page with the query string', function () {
    $id = ($this->document)('FA-1');
    $row = static fn (): array => array_diff_key((array) DB::table('afina_documents')->first(), ['buyer_url' => 1, 'updated_at' => 1]);
    $before = [$row(), DB::table('afina_events')->count(), DB::table('afina_document_statuses')->count(), DB::table('afina_wake_signals')->count()];
    $registry = afinaDocRegistry();

    expect($registry->setBuyerLink($id, AFINA_BUYER_URL))->toBeTrue()
        ->and($registry->setBuyerLink($id, AFINA_BUYER_URL))->toBeFalse()
        ->and((new BuyerDocuments())->of(($this->order)()))->toBe([['kind' => 'invoice', 'number' => 'FA-1', 'issue_date' => '2027-01-15', 'url' => AFINA_BUYER_URL]])
        ->and([$row(), DB::table('afina_events')->count(), DB::table('afina_document_statuses')->count(), DB::table('afina_wake_signals')->count()])->toBe($before)
        ->and($registry->setBuyerLink($id, 'https://invoices.example.com/new'))->toBeTrue()
        ->and(array_column((new BuyerDocuments())->of(($this->order)()), 'url'))->toBe(['https://invoices.example.com/new'])
        ->and($registry->setBuyerLink($id, null))->toBeTrue()
        ->and((new BuyerDocuments())->of(($this->order)()))->toBe([])
        ->and(fn () => $registry->setBuyerLink('unknown', AFINA_BUYER_URL))->toThrow(DocumentException::class);
});

it('refuses other addresses without repeating them', function (string $url) {
    $id = ($this->document)('FA-1');

    try {
        afinaDocRegistry()->setBuyerLink($id, $url);
        $message = null;
    } catch (InvalidArgumentException $e) {
        $message = $e->getMessage();
    }

    expect($message)->toStartWith('The link of a document is')
        ->and($message)->not->toContain('demo')
        ->and(DB::table('afina_documents')->value('buyer_url'))->toBeNull();
})->with([
    'http' => 'http://demo.example.com/a',
    'script' => 'javascript:alert("demo")',
    'user and password' => 'https://user:demo@example.com/a',
    'user only' => 'https://demo@example.com/a',
    'user behind a backslash' => 'https://demo.example.com\@example.com/a',
    'no host' => 'https:///demo',
    'a line break' => "https://demo.example.com/a\nb",
    'a quote' => 'https://demo.example.com/"onclick',
    'empty' => '',
    'too long' => 'https://demo.example.com/' . str_repeat('a', 2048),
]);

it('takes a link of the greatest length and with a port', function () {
    $id = ($this->document)('FA-1');
    $url = str_pad('https://invoices.example.com:8443/?key=', 2048, 'a');

    expect(afinaDocRegistry()->setBuyerLink($id, $url))->toBeTrue()
        ->and(DB::table('afina_documents')->value('buyer_url'))->toBe($url);
});

it('lists only the issued documents of this order and environment that have a link', function () {
    ($this->linked)('mine');
    ($this->linked)('other-order', links: [DocumentLink::order('scommerce', '43')]);
    ($this->linked)('other-shop', links: [DocumentLink::order('othershop', '42')]);
    ($this->linked)('other-type', links: [DocumentLink::order('scommerce', '42', 'subscription')]);
    ($this->linked)('live', environment: 'live');
    ($this->linked)('draft', lifecycle: DocumentStatus::DRAFT);
    ($this->linked)('received', direction: LegalDocument::INBOUND);
    ($this->document)('no-link');
    $cancelled = ($this->linked)('cancelled');
    afinaDocRegistry()->transition($cancelled, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED));
    DB::table('afina_documents')->where('uuid', ($this->linked)('restricted'))->update(['restricted_at' => Carbon::now()]);

    expect(($this->numbers)())->toBe(['mine'])
        ->and(($this->numbers)(43))->toBe(['other-order'])
        ->and(($this->numbers)(42, []))->toBe(['live'])
        ->and(($this->numbers)(4))->toBe([])
        ->and((new BuyerDocuments())->of(new FakeOrder()))->toBe([]);
});

it('leaves out a document its service shows as void, until it is in force again', function () {
    $id = ($this->linked)('FA-1');
    $by = static fn (string $at): ObservedBy => new ObservedBy('tests.poll', seenAt: $at);
    afinaDocRegistry()->observe($id, DocumentObservation::voided($by('2027-01-15T10:00:00.000Z')));
    $void = ($this->numbers)();
    afinaDocRegistry()->observe($id, DocumentObservation::inForce($by('2027-01-15T11:00:00.000Z')));

    expect([$void, ($this->numbers)()])->toBe([[], ['FA-1']]);
});

it('lists a correction right after the invoice it corrects', function () {
    $first = ($this->linked)('FA-1');
    ($this->linked)('FA-2');
    ($this->linked)('CN-1', kind: LegalDocument::CREDIT_NOTE, links: [DocumentLink::order('scommerce', '42'), DocumentLink::document($first, 'corrects')]);

    expect(($this->numbers)())->toBe(['FA-1', 'CN-1', 'FA-2']);

    // Without the invoice's link the correction stands on its own.
    afinaDocRegistry()->setBuyerLink($first, null);

    expect(($this->numbers)())->toBe(['FA-2', 'CN-1']);
});

it('puts the link into no event, delivery, log, agent answer or export', function () {
    $this->app['config']->set(Operations::SUBJECT_SETTING, true);
    $id = ($this->document)('FA-1', lifecycle: DocumentStatus::DRAFT);
    // Before the events: one published afterwards would carry it.
    afinaDocRegistry()->setBuyerLink($id, AFINA_BUYER_URL);
    ($this->document)('FA-1');
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED));
    (new BuyerDocuments())->of(($this->order)());

    afinaMcpAs(AFINA_MCP_MANAGER, array_values((new ReflectionClass(Permissions::class))->getConstants(ReflectionClassConstant::IS_PUBLIC)), 1);
    $listed = afinaMcpCall(DocumentsTool::class);
    $exported = afinaMcpCall(SubjectExportTool::class, ['local' => ['order:42'], 'reason' => 'data subject request']);
    $rows = [];

    foreach (['afina_events', 'afina_deliveries', 'afina_document_statuses', 'afina_document_links', 'afina_document_files', 'afina_document_observations'] as $table) {
        $rows[$table] = DB::table($table)->get()->map(static fn (object $r) => array_map(static fn ($v) => is_resource($v) ? stream_get_contents($v) : $v, (array) $r))->all();
    }

    expect(DB::table('afina_documents')->value('buyer_url'))->toBe(AFINA_BUYER_URL)
        ->and(array_column(afinaDocEvents(), 'type'))->toBe(['DocumentIssued', 'DocumentStatusChanged'])
        ->and(print_r($rows, true))->not->toContain(AFINA_BUYER_KEY)
        ->and($listed['json'])->toContain('FA-1')
        ->and($listed['json'])->not->toContain(AFINA_BUYER_KEY)
        ->and($exported['data']['export']['locations']['documents'])->toHaveCount(1)
        ->and($exported['json'])->not->toContain(AFINA_BUYER_KEY)
        ->and(print_r((new SubjectData())->find(new SubjectSelector([['type' => 'order', 'id' => '42']])), true))->not->toContain(AFINA_BUYER_KEY)
        ->and(print_r(afinaDocQueries()->find($id), true))->not->toContain(AFINA_BUYER_KEY)
        ->and(print_r(afinaMcpLog()->records, true))->not->toContain(AFINA_BUYER_KEY);
});

it('masks the link in a database error, which still tells what went wrong', function () {
    $id = ($this->document)('FA-1');
    $armed = true;
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$armed): void {
        if ($armed && in_array(AFINA_BUYER_URL, $bindings, true)) {
            throw new QueryException('default', $sql, $bindings, new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock for ' . AFINA_BUYER_URL));
        }
    });

    try {
        afinaDocRegistry()->setBuyerLink($id, AFINA_BUYER_URL);
        $error = null;
    } catch (Throwable $e) {
        $error = $e;
    } finally {
        $armed = false;
    }

    $told = '';

    for ($e = $error; $e !== null; $e = $e->getPrevious()) {
        $told .= $e->getMessage() . ($e instanceof QueryException ? json_encode($e->getBindings()) : '');
    }

    expect($told)->toContain('Deadlock found')
        ->and($told)->not->toContain(AFINA_BUYER_KEY);
});

it('shows the link on the manager page only to those who may open the files', function () {
    afinaDocRegistry()->setBuyerLink(($this->document)('FA-1'), AFINA_BUYER_URL);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $viewer = (string) afinaManagerGet(['tab' => 'documents'])->getContent();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::DOCUMENTS]);
    $holder = (string) afinaManagerGet(['tab' => 'documents'])->getContent();

    expect($viewer)->toContain('FA-1')
        ->and($viewer)->not->toContain(AFINA_BUYER_KEY)
        ->and($holder)->toContain('href="' . e(AFINA_BUYER_URL) . '"')
        ->and($holder)->toContain('Page for the buyer');
});

it('removes the link with an erasure and takes none afterwards', function () {
    $id = ($this->linked)('FA-1');
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');

    expect(DB::table('afina_documents')->value('buyer_url'))->toBeNull()
        ->and(($this->numbers)())->toBe([])
        ->and(afinaDocRegistry()->setBuyerLink($id, AFINA_BUYER_URL))->toBeFalse()
        ->and(DB::table('afina_documents')->value('buyer_url'))->toBeNull();
});

it('works without its column and adds it once', function () {
    $id = ($this->document)('FA-1');
    $migration = require afinaPath('database/migrations/2027_01_24_000001_add_afina_document_buyer_url.php');
    $migration->down();
    $migration->down();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::DOCUMENTS]);

    expect((new BuyerDocuments())->of(($this->order)()))->toBe([])
        ->and(fn () => afinaDocRegistry()->setBuyerLink($id, AFINA_BUYER_URL))->toThrow(DocumentException::class, 'run the migrations')
        ->and((string) afinaManagerGet(['tab' => 'documents'])->getContent())->toContain('FA-1');

    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    $migration->up();
    $migration->up();

    expect(afinaDocRegistry()->setBuyerLink(($this->document)('FA-2'), AFINA_BUYER_URL))->toBeTrue()
        ->and(($this->numbers)())->toBe(['FA-2']);
});

it('answers with an empty list and logs no address when the database fails', function () {
    ($this->linked)('FA-1');
    $log = afinaMcpLog();
    $armed = true;
    DB::connection()->beforeExecuting(static function (string $sql) use (&$armed): void {
        if ($armed && str_contains($sql, 'buyer_url')) {
            throw new RuntimeException('down: ' . AFINA_BUYER_URL);
        }
    });
    $listed = (new BuyerDocuments($log))->of(($this->order)());
    $armed = false;

    expect($listed)->toBe([])
        ->and(print_r($log->records, true))->toContain('RuntimeException')
        ->and(print_r($log->records, true))->not->toContain(AFINA_BUYER_KEY);
});
