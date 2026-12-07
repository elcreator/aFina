<?php

namespace Elcreator\aFina\Mcp;

use Elcreator\aFina\Admin\Operations;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;
use Illuminate\Container\Container;

/**
 * Offers aFina to AI agents through eMCP (evolution-cms/emcp), a soft dependency: the service
 * provider registers this class only when eMCP is installed, so nothing under Mcp is loaded on
 * a site without it. The sCommerce tools join only while the sCommerce payment bridge is active,
 * the personal data tools only when the owner turned on `mcp.subject_tools`.
 */
final class ToolProvider implements Contract
{
    public const CORE = [
        Tools\HealthTool::class, Tools\ConnectionsTool::class, Tools\DeliveriesTool::class, Tools\DeliveryShowTool::class,
        Tools\ConsumersTool::class, Tools\MappingsTool::class, Tools\PaymentsTool::class, Tools\OperationsTool::class,
        Tools\ConsumerPauseTool::class, Tools\ConsumerResumeTool::class, Tools\RedeliverTool::class, Tools\MappingSaveTool::class,
        Tools\OperationRunTool::class, Tools\IgnoreTool::class, Tools\MappingDeleteTool::class,
        Tools\RetryNowTool::class, Tools\RetryCodeTool::class, Tools\WakeTool::class,
    ];

    public const SCOMMERCE = [Tools\PaymentMethodsTool::class, Tools\PaymentMethodAddTool::class];

    public const SUBJECT = [Tools\SubjectFindTool::class, Tools\SubjectExportTool::class, Tools\SubjectEraseTool::class];

    public function server(): string
    {
        $app = Container::getInstance();

        return $app->bound('config') ? (string) $app['config']->get('cms.settings.aFina.mcp.server', 'content') : 'content';
    }

    public function tools(): array
    {
        return [
            ...self::CORE,
            ...(Operations::scommerceActive() ? self::SCOMMERCE : []),
            ...(Operations::subjectToolsEnabled() ? self::SUBJECT : []),
        ];
    }
}
