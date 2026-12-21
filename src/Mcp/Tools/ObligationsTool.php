<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.obligation.list')]
#[Description('Read-only. What still has to happen on the accounting side, by source: document deadlines, reads of the accounting service that failed or went stale, accounting work a connection cannot do as it is set up (an export switched off, a missing permission), open reviews and what connectors add. Each duty has a state (due, overdue, blocked, skipped, unknown, manually_fulfilled, verified; `outstanding` is true for the first five), where it comes from (`origin`), the legal entity, connection, order and period, its last day, when its source last looked (`last_checked_at`, null: never), flags (disabled_export, stale_poll, historical_gap, missing_configuration), links to the evidence, configuration or review, and what to do. A delivered event is not an outcome: delivery success never makes a duty verified. Default state filter is outstanding; `all` or one state. Amounts only with afina_documents_view; who fulfilled a duty by hand and what they wrote is shown on the manager pages only (here `manual` carries just the time); no customer data. A source that cannot apply a filter is named in `unscoped`; a failed source says `failed`, never zero. 50 per source and page.')]
#[IsReadOnly]
class ObligationsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->obligationsForAgent($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Only this source (deadlines, polls, configuration, review_<key> or a connector\'s)'),
            'state' => $schema->string()->description('outstanding (default), all, due, overdue, blocked, skipped, unknown, manually_fulfilled or verified'),
            'entity' => $schema->string()->description('Only this legal entity (the issuer id of the documents)'),
            'connection' => $schema->string()->description('Only this connection id'),
            'environment' => $schema->string()->description('live or test'),
            'order' => $schema->string()->description('Only the duties of this order'),
            'period' => $schema->string()->description('Only this month, as YYYY-MM'),
            'code' => $schema->string()->description('Only this kind of duty or review code'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
        ];
    }
}
