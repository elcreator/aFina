<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.payment.cancel')]
#[Description('Always refused: it changes nothing. Only a person ends a payment, a manager with afina_capture in the Payments tab of the aFina module. Read the state with afina.payment.list (can_cancel) and tell the owner the payment, the order, the amount and why it should be canceled.')]
#[IsReadOnly]
class PaymentCancelTool extends AfinaTool
{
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
            'reason' => $schema->string()->description('Not used any more; kept so that older clients still get the explanation'),
            'confirm' => $schema->boolean()->description('Not used any more'),
        ];
    }
}
