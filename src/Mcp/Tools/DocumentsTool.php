<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.documents')]
#[Description('Read-only. Legal documents (invoices, credit notes, receipts) that packages recorded, newest first, at most 50 per page: issuer, jurisdiction, series and legal number, kind, format, legal dates with their time zone, totals with the VAT breakdown, the status of each dimension (lifecycle: draft, issued, cancelled; submission; delivery; response, the buyer\'s answer; reporting to the tax authority) with its history, linked orders, payments and documents, provider identifiers, deadlines, the retention end and file metadata (role, type, SHA-256, size). No recipient data, no reason texts and no file content; files are downloaded in the manager.')]
#[IsReadOnly]
class DocumentsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->documents($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Only documents linked to this order id'),
            'number' => $schema->string()->description('Only this legal number, such as FA-2027-0001'),
            'provider' => $schema->string()->description('Only documents of this provider id, such as efaktura'),
            'environment' => $schema->string()->description('test or live'),
            'kind' => $schema->string()->description('invoice, credit_note, advance_invoice, tax_invoice, fiscal_receipt or other'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Items per page, at most 50 (default 20)'),
        ];
    }
}
