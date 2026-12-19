<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('afina.delivery.retry')]
#[Description('Retry ONE delivery by id at the next worker pass, whatever it waits for or failed on. A waiting one (queued, retry, parked) runs now instead of at its scheduled time, without using an attempt; a dead one, or one closed with afina.delivery.ignore, is queued again with a fresh attempt budget and the same event id (the consumer stays idempotent). Fix the cause first (afina.mapping.save, connection). For many deliveries with one error use afina.delivery.retry_by_code. Idempotent: changed=false when it was due already. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class RetryTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->deliveryRetryNow($args, true);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'delivery' => $schema->string()->description('Delivery id from afina.delivery.list')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
