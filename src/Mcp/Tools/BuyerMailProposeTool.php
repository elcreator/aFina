<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.buyer_mail.propose')]
#[Description('Propose to send an e-mail to a buyer again, such as an invoice the buyer did not get. Nothing is sent: the proposal and its reason are shown to a person in the Reviews tab of the manager and replace an earlier proposal, and only the person sends. Refused, with the reason, for an e-mail that cannot be sent again: a cancelled document, an order whose service delivers its documents itself, one still being sent. Do not propose again what a person declined. Tell the owner that they still have to decide. Needs the afina_manage permission.')]
class BuyerMailProposeTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->buyerMailLog()->propose($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('Id of the e-mail from afina.buyer_mail.list')->required(),
            'reason' => $schema->string()->description('Why it should be sent again, at most 300 bytes (about 150 Cyrillic letters). No customer data')->required(),
        ];
    }
}
