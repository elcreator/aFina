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

#[Name('afina.refund_request.reject')]
#[Description('DESTRUCTIVE: reject a waiting refund request; nothing is refunded and the request cannot be approved afterwards. The reason is required and the requester\'s package may pass it on to the customer. Needs the afina_refund permission. Only on the owner\'s explicit decision: tell them what is rejected and why, then call with confirm=true.')]
class RefundRequestRejectTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::REFUND;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->refundRequestReject($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'request' => $schema->string()->description('Refund request id from afina.refund_requests')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; the requester\'s package may pass it on to the customer')->required(),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
