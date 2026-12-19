<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.payment.cancel')]
#[Description('DESTRUCTIVE, money: cancel a pending payment at its payment provider (an unpaid checkout or an order the payer never approved), e.g. when the customer pays another way; the next checkout opens a new attempt. Cannot be undone. Only for a pending payment whose provider can cancel (can_cancel in afina.payment.list); refused while an approval capture is queued or in flight. Outcome canceled, or captured/failed when the provider had settled it already (the money is recorded, nothing canceled), or unknown (it stays pending and status lookups decide). Calling again replays the first outcome, never a second cancel. Needs afina_manage and a reason. Only on the owner\'s explicit decision: tell them the payment, amount and order, then call with confirm=true.')]
class PaymentCancelTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->paymentCancel($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'payment' => $schema->string()->description('Payment id (uuid) from afina.payment.list')->required(),
            'reason' => $schema->string()->description('Why it is canceled, in the owner\'s words; kept in the audit trail')->required(),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
