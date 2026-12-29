<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.package_mail.list')]
#[Description('Read-only. The e-mails other packages sent through aFina, such as gift cards or notices to subscribers, one entry per attempt, newest first, at most 50 per page: package, kind, audience, order, reference, masked address and how it ended. `sent` means the mail server took it, not that it was read; `unconfirmed` means nobody knows. No text, link, code or whole address is shown. They cannot be sent again from here. E-mails about invoices and payments are in afina.buyer_mail.list.')]
#[IsReadOnly]
class PackageMailsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->packageMailLog()->forAgent($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'package' => $schema->string()->description('Only e-mails of this package, as in `packages` of the answer'),
            'order' => $schema->string()->description('Only e-mails about this order id or with this reference'),
            'status' => $schema->string()->description('sent, failed or unconfirmed'),
            'environment' => $schema->string()->description('live or test'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Items per page, at most 50 (default 20)'),
        ];
    }
}
