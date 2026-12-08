<?php

require_once __DIR__ . '/../documents.php';

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    $files = afinaDocFiles();
    $this->ubl = $files->put(AFINA_DOC_UBL, DocumentFile::ORIGINAL, 'application/xml', 'FA-2027-0001.xml');
    $this->document = afinaDocRegistry()->record(afinaDocInvoice(files: [$this->ubl]))->document;
    afinaDocRegistry()->transition($this->document->id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::FAILED, reason: 'recipient_not_registered'));
    afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-other', number: 'FA-2027-0002', links: []));
    $this->ops = function (array $permissions, string $channel = Access::MANAGER, int $role = 2): Operations {
        AfinaTestCore::$loginUserId = 7;
        AfinaTestCore::$permissions = $permissions;
        $_SESSION['mgrRole'] = $role;

        return new Operations(Container::getInstance(), new Access(7, $channel));
    };
});

it('lists documents with statuses, history and file metadata, the recipient only for documents holders on the manager pages', function () {
    $viewer = ($this->ops)([Permissions::VIEW])->documents(['order' => '42']);
    $holder = ($this->ops)([Permissions::VIEW, Permissions::DOCUMENTS])->documents(['order' => '42']);
    $agent = ($this->ops)([Permissions::VIEW, Permissions::DOCUMENTS], Access::MCP)->documents([]);
    $first = $viewer['documents'][0];

    expect($viewer['total'])->toBe(1)
        ->and($viewer['can_download'])->toBeFalse()
        ->and($first['number'])->toBe('FA-2027-0001')
        ->and($first['statuses'][DocumentStatus::DELIVERY])->toBe(DocumentStatus::FAILED)
        ->and($first['files'][0])->toMatchArray(['role' => 'original', 'sha256' => $this->ubl->sha256])
        ->and($first['files'][0])->not->toHaveKeys(['path', 'disk'])
        ->and($first)->not->toHaveKey('recipient')
        ->and(array_column($first['history'], 'status'))->toBe([DocumentStatus::ISSUED, DocumentStatus::FAILED])
        ->and($first['history'][1])->not->toHaveKey('reason')
        ->and($holder['can_download'])->toBeTrue()
        ->and($holder['documents'][0]['recipient']['tax_id'])->toBe('2021234567')
        ->and($holder['documents'][0]['history'][1]['reason'])->toBe('recipient_not_registered')
        ->and($agent['total'])->toBe(2)
        ->and(json_encode($agent))->not->toContain('2021234567')
        ->and(fn () => ($this->ops)([])->documents([]))->toThrow(AdminFailure::class);
});

it('hands out a verified file only with the documents permission, and with manage once restricted', function () {
    $args = ['document' => $this->document->id, 'file' => $this->document->original()->id];

    expect(fn () => ($this->ops)([Permissions::VIEW, Permissions::MANAGE])->documentFile($args))->toThrow(AdminFailure::class, 'afina_documents_view')
        ->and(fn () => ($this->ops)([Permissions::DOCUMENTS])->documentFile(['document' => $this->document->id, 'file' => 'nope']))->toThrow(AdminFailure::class, 'No such');

    $download = ($this->ops)([Permissions::DOCUMENTS])->documentFile($args);

    expect(stream_get_contents($download['stream']))->toBe(AFINA_DOC_UBL)
        ->and($download['file']->name)->toBe('FA-2027-0001.xml');

    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');

    expect(fn () => ($this->ops)([Permissions::DOCUMENTS])->documentFile($args))->toThrow(AdminFailure::class, 'afina_manage')
        ->and(stream_get_contents(($this->ops)([Permissions::DOCUMENTS, Permissions::MANAGE])->documentFile($args)['stream']))->toBe(AFINA_DOC_UBL)
        ->and(($this->ops)([Permissions::VIEW])->documents(['order' => '42'])['documents'][0]['restricted'])->toBeTrue();
});

it('gives the documents permission to administrators by default', function () {
    expect(($this->ops)([], Access::MANAGER, 1)->documents([])['can_download'])->toBeTrue();
});

it('lists the deliveries of a document event under the deliveries of its order', function () {
    $event = Illuminate\Support\Facades\DB::table('afina_events')->where('event_type', 'DocumentIssued')->orderBy('stream_seq')->value('event_id');
    Illuminate\Support\Facades\DB::table('afina_deliveries')->insert(['id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e10', 'event_id' => $event, 'consumer_id' => 'tests/invoices',
        'status' => 'succeeded', 'created_at' => '2027-01-15 09:30:00.000', 'updated_at' => '2027-01-15 09:30:00.000']);

    expect(array_map(static fn (array $d) => $d['event']['type'], ($this->ops)([Permissions::VIEW])->deliveries(['order' => '42'])['deliveries']))->toBe(['DocumentIssued'])
        ->and(($this->ops)([Permissions::VIEW])->deliveries(['order' => '43'])['deliveries'])->toBe([]);
});
