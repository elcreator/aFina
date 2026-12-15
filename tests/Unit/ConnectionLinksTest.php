<?php

require_once __DIR__ . '/../connections.php';
require_once __DIR__ . '/../documents.php';

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\LinkingConnectionSource;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Security\Permissions;

/** Links into a service's web app next to its connections and documents, in the manager only. */

final class AfinaLinkingSource extends AbstractConnectionSource implements LinkingConnectionSource
{
    public static bool $down = false;

    /** @var list<mixed> */
    public static array $extra = [];

    public function schemas(): array
    {
        return [new ConnectionSchema('fakelinks', 'erp', ['live', 'test'], [], 'Fake Links')];
    }

    public function connectionLinks(Connection $connection): array
    {
        if (self::$down) {
            throw new RuntimeException('token=' . AFINA_MCP_MARKER);
        }

        return [['label' => 'Organization', 'url' => 'https://books.example.test/app/' . $connection->accountKey()], ...self::$extra];
    }

    public function documentLinks(Connection $connection, LegalDocument $document): array
    {
        return [
            ['label' => 'Invoice', 'url' => "https://books.example.test/app/{$connection->accountKey()}#/invoices/{$document->externalId}"],
            ['label' => 'Contact', 'url' => "https://books.example.test/app/{$connection->accountKey()}#/contacts/" . ($document->identifiers['contact_id'] ?? '')],
        ];
    }
}

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaConnectionsBoot());
    $this->app->make(ConnectionSources::class)->add(new AfinaLinkingSource());
    AfinaLinkingSource::$down = false;
    AfinaLinkingSource::$extra = [];
    $_SESSION['mgrValidated'] = 1;
    $this->connection = afinaConnections()->create('fakelinks', 'erp', 'live', 'acme')->connection;
    $this->sources = $this->app->make(ConnectionSources::class);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('links a connection to the service for whoever sees the tab', function () {
    $html = (string) afinaManagerGet(['tab' => 'connections'])->getContent();

    expect($html)->toContain('<a href="https://books.example.test/app/acme" target="_blank" rel="noopener noreferrer">Organization');
});

it('links a document to its invoice and contact, and none without its connection', function () {
    afinaDocRegistry()->record(afinaDocInvoice(provider: 'fakelinks', environment: 'live', externalId: '4600', connectionId: $this->connection->id(), identifiers: ['contact_id' => '77']));
    afinaDocRegistry()->record(afinaDocInvoice(externalId: 'other', number: 'FA-2027-0002'));
    $html = (string) afinaManagerGet(['tab' => 'documents'])->getContent();

    expect($html)->toContain('href="https://books.example.test/app/acme#/invoices/4600"')
        ->and($html)->toContain('href="https://books.example.test/app/acme#/contacts/77"')
        ->and(substr_count($html, 'books.example.test'))->toBe(2);
});

it('shows https addresses only', function (mixed $link) {
    AfinaLinkingSource::$extra = [$link];

    expect($this->sources->links($this->connection))->toHaveCount(1);
})->with([
    [['label' => 'x', 'url' => 'javascript:alert(1)']],
    [['label' => 'x', 'url' => 'http://books.example.test']],
    [['label' => 'x', 'url' => 'https://user:pass@books.example.test']],
    [['label' => 'x', 'url' => "https://books.example.test/\nx"]],
    [['label' => 'x', 'url' => '//books.example.test']],
    [['label' => '', 'url' => 'https://books.example.test']],
    [['url' => 'https://books.example.test']],
    ['https://books.example.test'],
]);

it('shows the page without links when the package fails, and leaves them out of the agent tools', function () {
    $tool = (new Operations($this->app, new Access(1, Access::MCP)))->connections([])['connections'];
    AfinaLinkingSource::$down = true;
    $html = (string) afinaManagerGet(['tab' => 'connections'])->getContent();

    expect($html)->toContain('fakelinks')
        ->and($html)->not->toContain('books.example.test')
        ->and($html)->not->toContain(AFINA_MCP_MARKER)
        ->and($tool[0])->not->toHaveKey('links');
});
