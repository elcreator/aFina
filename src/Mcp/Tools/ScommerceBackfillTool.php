<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.scommerce.backfill')]
#[Description('DESTRUCTIVE: send sCommerce orders that existed before aFina (by default they are never sent) as OrderCreated with backfill=true to every consumer of OrderCreated, such as the ERP. Cannot be taken back. First call with dry_run=true: it counts the orders and lists the consumers; tell the owner, and start only after their explicit yes, with confirm=true. One run at a time, in the background; read progress with afina.scommerce.backfill_status. cancel=true stops a running one. retry_failed=true (with reason and confirm) sends again only the orders the last run could not send; the status lists them.')]
class ScommerceBackfillTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    /** Listed only while the sCommerce order adapter is active. */
    public function shouldRegister(): bool
    {
        return Operations::scommerceOrdersActive();
    }

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return match (true) {
            filter_var($args['cancel'] ?? false, FILTER_VALIDATE_BOOLEAN) => $operations->scommerceBackfillCancel($args),
            filter_var($args['retry_failed'] ?? false, FILTER_VALIDATE_BOOLEAN) => $operations->scommerceBackfillRetryFailed($args),
            default => $operations->scommerceBackfill($args),
        };
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('First creation day of the orders, YYYY-MM-DD'),
            'to' => $schema->string()->description('Last creation day of the orders, YYYY-MM-DD'),
            'status' => $schema->string()->description('Only these sCommerce status codes, comma-separated (afina.scommerce.backfill_status lists them)'),
            'ids' => $schema->string()->description('Only these order ids, comma-separated'),
            'dry_run' => $schema->boolean()->description('Only count the orders and list the consumers; sends nothing'),
            'cancel' => $schema->boolean()->description('Stop the running backfill between two batches instead of starting one'),
            'retry_failed' => $schema->boolean()->description('Send again only the failed orders of the last run instead of starting a new one; needs reason and confirm'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept with the run (not needed for dry_run)'),
            'confirm' => $schema->boolean()->description('Must be true to start, set only after the owner agreed to exactly this'),
        ];
    }
}
