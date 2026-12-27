<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.buyer_mail.list')]
#[Description('Read-only. The log of e-mails to buyers about invoices, proformas, corrections and payments, newest first, at most 50 per page: order, document or payment, sender (afina, or the service by name), masked address, status and why one was not sent (`reason`, `reason_text`). Answers "did the buyer get the invoice?": `sent` means the mail server or the service took it, not that it was read; `unconfirmed` means nobody knows. No text, link or whole address is shown. Use an id with `can_send_again` in afina.buyer_mail.propose.')]
#[IsReadOnly]
class BuyerMailsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->buyerMailLog()->list($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Only e-mails about this order id'),
            'document' => $schema->string()->description('Only e-mails about this document: its number or aFina id'),
            'purpose' => $schema->string()->description('invoice, proforma, correction or payment_thanks'),
            'status' => $schema->string()->description('waiting, sending, sent, skipped (decided not to send), failed or unconfirmed'),
            'environment' => $schema->string()->description('live or test'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Items per page, at most 50 (default 20)'),
        ];
    }
}
