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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('afina.scommerce.payment_method.add')]
#[Description('Add an sCommerce payment method backed by a live aFina payment connection, idempotently: a repeated call returns the existing method and never changes what the admin set (a switched-off method stays off).')]
#[IsDestructive(false)]
#[IsIdempotent]
class PaymentMethodAddTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    /** Listed only while the sCommerce payment bridge is active. */
    public function shouldRegister(): bool
    {
        return Operations::scommerceActive();
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->paymentMethodAdd($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Live payment connection id from afina.connections')->required(),
            'method' => $schema->string()->description('Method code the provider offers, such as card')->required(),
            'active' => $schema->boolean()->description('Offer it at checkout right away (default true)'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
