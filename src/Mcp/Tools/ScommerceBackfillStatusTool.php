<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.scommerce.backfill_status')]
#[Description('Read-only. The current or last backfill of existing sCommerce orders: status (queued, running, cancelling, done, completed_with_errors, cancelled, failed), progress (done of total, percent, published, errors), the failed order ids with their last error class, filter, consumers, who started it and why; plus the status codes of the orders a backfill can reach with their counts. backfill is null when none ran.')]
#[IsReadOnly]
class ScommerceBackfillStatusTool extends AfinaTool
{
    /** Listed only while the sCommerce order adapter is active. */
    public function shouldRegister(): bool
    {
        return Operations::scommerceOrdersActive();
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->scommerceBackfillStatus($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
