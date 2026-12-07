<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.delivery.show')]
#[Description('Read-only. One delivery in detail: attempts, timings, error, error code, translated remedy, operator actions so far, and the event in its minimised observe view (id, status, amount, currency, time). Raw payloads and receipts are never shown.')]
#[IsReadOnly]
class DeliveryShowTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->deliveryShow($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'delivery' => $schema->string()->description('Delivery id from afina.deliveries')->required(),
        ];
    }
}
