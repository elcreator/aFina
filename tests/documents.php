<?php

use Carbon\Carbon;
use Elcreator\aFina\Documents\DeadlineWatcher;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRecipient;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentRetention;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Container\Container;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\DB;

/**
 * Legal document test wiring, required by the document test files: the database, the outbox, a private
 * `storage` disk and a `public` one in a temporary folder, and the registry with the shipped retention
 * rules. Demo values only.
 */

const AFINA_DOC_UBL = '<?xml version="1.0" encoding="UTF-8"?><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><cbc:ID>FA-2027-0001</cbc:ID></Invoice>';
const AFINA_DOC_PDF = "%PDF-1.7\n% demo rendering of FA-2027-0001\n%%EOF\n";
const AFINA_DOC_BIS3 = 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0';

function afinaDocumentsBoot(): Container
{
    return afinaDocumentsWire(afinaBoot());
}

/** The disks, the outbox and the document services in a booted container. */
function afinaDocumentsWire(Container $app): Container
{
    Carbon::setTestNow('2027-01-15 09:30:00');

    $root = AFINA_TEST_ROOT . '/disks-' . bin2hex(random_bytes(4));
    $app['config']->set('filesystems.disks', [
        'storage' => ['driver' => 'local', 'root' => $root . '/storage'],
        'public' => ['driver' => 'local', 'root' => $root . '/public', 'visibility' => 'public', 'url' => '/assets'],
    ]);
    $app->instance('filesystem', new FilesystemManager($app));
    $app->singleton(SubscriptionRegistry::class);
    $app->singleton(EventPublisher::class, static fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));

    $settings = (require afinaPath('config/aFina.php'))['documents'];
    $app->singleton(DocumentFiles::class, static fn () => DocumentFiles::fromSettings($settings));
    $app->singleton(DocumentQueries::class);
    $app->singleton(DocumentRegistry::class, static fn ($app) => new DocumentRegistry(
        $app->make(EventPublisher::class),
        DocumentRetention::fromSettings($settings),
        $app->make(DocumentQueries::class),
    ));
    $app->singleton(DeadlineWatcher::class, static fn ($app) => DeadlineWatcher::fromSettings($settings, $app->make(EventPublisher::class)));

    return $app;
}

function afinaDocRegistry(): DocumentRegistry
{
    return Container::getInstance()->make(DocumentRegistry::class);
}

function afinaDocFiles(): DocumentFiles
{
    return Container::getInstance()->make(DocumentFiles::class);
}

function afinaDocQueries(): DocumentQueries
{
    return Container::getInstance()->make(DocumentQueries::class);
}

/** A Slovak invoice for order 42 as an efaktura.sk package reports it, issued; named arguments override. */
function afinaDocInvoice(mixed ...$override): DocumentChange
{
    return new DocumentChange(...$override + [
        'provider' => 'efaktura',
        'environment' => 'test',
        'kind' => LegalDocument::INVOICE,
        'externalId' => 'ef-7781',
        'issuerId' => '2020123456',
        'jurisdiction' => 'SK',
        'series' => 'FA',
        'number' => 'FA-2027-0001',
        'format' => LegalDocument::PEPPOL_BIS3,
        'dates' => new DocumentDates('Europe/Bratislava', issue: '2027-01-15', supply: '2027-01-14'),
        'totals' => new DocumentTotals(new Money(12300, 'EUR'), new Money(10000, 'EUR'), new Money(2300, 'EUR'),
            [['rate' => '23', 'base_minor' => 10000, 'vat_minor' => 2300, 'category' => 'S']]),
        'recipient' => new DocumentRecipient('Odberateľ s.r.o.', 'SK', companyId: '12345678', taxId: '2021234567',
            vatId: 'SK2021234567', peppolScheme: '0245', peppolId: '2021234567'),
        'links' => [DocumentLink::order('scommerce', '42')],
    ]);
}

/**
 * The document events in the outbox, oldest first.
 *
 * @return list<array{type: string, entity: string, payload: array<string, mixed>}>
 */
function afinaDocEvents(): array
{
    return DB::table('afina_events')->whereIn('event_type', ['DocumentIssued', 'DocumentStatusChanged'])->orderBy('stream_seq')->get()
        ->map(static fn (object $r) => ['type' => $r->event_type, 'entity' => "{$r->source}/{$r->source_entity_type}/{$r->source_entity_id}",
            'payload' => json_decode($r->payload, true)])->all();
}
