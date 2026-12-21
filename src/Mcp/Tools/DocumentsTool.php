<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.document.list')]
#[Description('Read-only. Legal documents (invoices, credit notes, receipts) that packages recorded, newest first, at most 50 per page: issuer, jurisdiction, series and legal number, kind, format, legal dates with their time zone, totals with the VAT breakdown and, where the issuer gave them, the tax components (null or `unknown` means not known, never zero), gross and withheld amount, the service periods the document states (start, end, time zone and amount of each interval, null: not known; they are no accounting periods), the status of each dimension (lifecycle: draft, issued, cancelled; submission; delivery; response, the buyer\'s answer; reporting to the tax authority) with its history, linked orders, payments and documents, provider identifiers, deadlines with their state (open, warned, overdue, fulfilled, waived; the date and basis come from the issuing package, aFina does not check them legally), the retention end, what was seen later of the document in its service (`observations`: edited, voided, deleted, reopened, another file, a following document; the issued values stay in the document itself), the recorded documents that follow it (`followed_by`) and file metadata (role, type, SHA-256, size). `deadlines` in the answer counts the documents with an approaching and an overdue deadline. No recipient data, no reason texts and no file content; files are downloaded in the manager.')]
#[IsReadOnly]
class DocumentsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->documents($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Only documents linked to this order id'),
            'number' => $schema->string()->description('Only this legal number, such as FA-2027-0001'),
            'provider' => $schema->string()->description('Only documents of this provider id, such as efaktura'),
            'environment' => $schema->string()->description('test or live'),
            'kind' => $schema->string()->description('invoice, credit_note, advance_invoice, tax_invoice, fiscal_receipt or other'),
            'deadline' => $schema->string()->enum(['approaching', 'overdue'])
                ->description('Only documents with a deadline within its warning time (approaching) or past its last day and still watched: not met, not waived and not marked as no longer applicable (overdue)'),
            'changed' => $schema->boolean()->description('true: only documents seen changed, void or deleted in their service after they were issued'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Items per page, at most 50 (default 20)'),
        ];
    }
}
