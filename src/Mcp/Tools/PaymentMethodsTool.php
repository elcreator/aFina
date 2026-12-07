<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.scommerce.payment_methods')]
#[Description('Read-only. sCommerce payment methods backed by aFina connections: method code, provider, connection, position, the admin switch (active) and whether checkout can use it now, with the reason when not (method_disabled, connection_needs_reauth, connection_without_credentials, provider_unavailable...).')]
#[IsReadOnly]
class PaymentMethodsTool extends AfinaTool
{
    /** Listed only while the sCommerce payment bridge is active. */
    public function shouldRegister(): bool
    {
        return Operations::scommerceActive();
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->paymentMethods($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
