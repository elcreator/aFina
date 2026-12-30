<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\SpendsMoney;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.refund_request.approve')]
#[Description('DESTRUCTIVE, money: approve a waiting refund request and return the money to the payer through the payment provider. Cannot be undone. amount_minor may lower the requested amount, never raise it. Approving again repeats the same refund, never a second one. Needs the afina_refund permission and, where eMCP has it, the mcp:spend scope. Only on the owner\'s explicit decision: tell them the payment, amount and currency, then call with confirm=true.')]
class RefundRequestApproveTool extends AfinaTool implements DestructiveSite, SpendsMoney, WritesSite
{
    protected const PERMISSION = Permissions::REFUND;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->refundRequestApprove($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'request' => $schema->string()->description('Refund request id from afina.refund_request.list')->required(),
            'amount_minor' => $schema->integer()->min(1)->description('Amount to refund in minor units, at most the requested amount; omit for the requested amount'),
            'reason' => $schema->string()->description('Optional note on the decision; the requester\'s package may pass it on to the customer'),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
