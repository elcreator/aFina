<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('afina.advice.ask')]
#[Description('Put open decisions of one connection to the owner\'s accountant, in steps. action=subjects lists the connections with open decisions, and their subject ids and labels, and changes nothing; `known: false` means that the checks did not run or are out of date, so tell the owner that decisions may be missing. action=draft stores a request nobody else sees and answers with its preview: exactly what the accountant will see, whom it is for, and a `hash`. action=share makes that preview readable for the accountant until the end of the last day. action=preview shows a stored request again and changes nothing. It changes no setting, and aFina sends no message: the owner tells the accountant. When share is refused because the questions changed since the preview, draft a new request. Needs the afina_manage permission. By default tell the owner the questions, the connection and the accountant before draft, show them the preview and the last day before share, and ask each time; if they already told you to skip confirmations, act directly. Either way pass confirm=true yourself for draft and share. Ask the owner who the accountant is and never guess the account or the name. Give the owner\'s own reason when they gave one; if they say to skip it, omit `reason`, and never invent a placeholder such as "requested by agent".')]
#[IsDestructive(false)]
class AdviceAskTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->questionnaireAdmin()->ask($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['subjects', 'draft', 'preview', 'share'])->description('subjects: list what a draft may be about; draft: store the questions; preview: show a stored request; share: let the accountant read and answer what was previewed')->required(),
            'connection' => $schema->string()->description('For draft: the connection id the decisions belong to, as action=subjects or afina.setup.list shows it; one connection per request. For subjects, optional: only this connection'),
            'subjects' => $schema->array()->items($schema->string())->description('For draft: setting ids of open decisions of that connection, exactly as action=subjects or `advice` of afina.setup.list shows them, at most 50'),
            'recipient_user_id' => $schema->integer()->description('For draft: number of the accountant\'s own manager account, as the owner gave it; never the account you work for'),
            'recipient' => $schema->string()->description('For draft: the name of the accountant, as the owner gave it; a role alone ("my accountant") is refused'),
            'effective_on' => $schema->string()->description('For draft, optional: business date the decision is meant to apply from, YYYY-MM-DD; an accepted value is then planned for it'),
            'time_zone' => $schema->string()->description('IANA time zone of the business, such as Europe/Bratislava; required with effective_on, never guessed'),
            'request' => $schema->string()->description('For preview and share: the id of the request that draft answered with'),
            'hash' => $schema->string()->description('For share: `hash` of the preview the owner agreed to'),
            'expires_on' => $schema->string()->description('For share, optional: the last day the accountant can answer, YYYY-MM-DD (UTC), at most 90 days ahead; 30 days ahead when omitted'),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations. Needed for draft and share'),
        ];
    }
}
