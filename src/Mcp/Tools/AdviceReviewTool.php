<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.advice.review')]
#[Description('Accept or turn down one answer of afina.advice.answers. An answer is reviewed once. Accepting one that proposes a value of a setting takes two calls: the first, without a token, answers done=false with the settings `preview` and changes nothing; show it to the owner, then call again with its `token` and confirm=true to apply the value (or plan it, when the request names a later date). To record the advice and change no setting, pass advice_only=true instead. An answer without such a value is accepted in one call and changes no setting. Refused when the token is stale (preview again), when the answer is outdated (ask the accountant again) and for an answer of the account you work for (another person who manages aFina reviews it). When somebody else is accepting it, the refusal gives `retry_at`: tell the owner, and call again after that time only if they still want it; nothing retries by itself. Needs the afina_manage permission. By default tell the owner the answer and what accepting or turning it down does, and ask before calling; if they already told you to skip confirmations, act directly. Either way pass confirm=true yourself. Give the owner\'s own reason when they gave one; if they say to skip it, omit `reason`, and never invent a placeholder such as "requested by agent".')]
class AdviceReviewTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->questionnaireAdmin()->review($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'answer' => $schema->integer()->description('Number of the answer, `id` in afina.advice.answers')->required(),
            'decision' => $schema->string()->enum(['accept', 'reject'])->description('accept, or reject: turn it down, the question stays open')->required(),
            'token' => $schema->string()->description('To apply the proposed value: `token` of the preview the owner agreed to'),
            'advice_only' => $schema->boolean()->description('true: accept the advice and leave the setting as it is, although the answer proposes a value. Only when the owner wants that'),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations. Not needed for the call that only previews'),
        ];
    }
}
