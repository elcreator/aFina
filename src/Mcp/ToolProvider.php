<?php

namespace Elcreator\aFina\Mcp;

use Elcreator\aFina\Admin\Operations;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;
use Illuminate\Container\Container;

/**
 * Offers aFina to AI agents through eMCP (evolution-cms/emcp), a soft dependency: the service
 * provider registers this class only when eMCP is installed, so nothing under Mcp is loaded on
 * a site without it. The sCommerce payment tools join only while the sCommerce payment bridge is
 * active, the order backfill tools while the order adapter is, the personal data tools only when
 * the owner turned on `mcp.subject_tools`.
 */
final class ToolProvider implements Contract
{
    public const CORE = [
        Tools\HealthTool::class, Tools\ConnectionsTool::class, Tools\DeliveriesTool::class, Tools\DeliveryShowTool::class,
        Tools\ConsumersTool::class, Tools\MappingsTool::class, Tools\PaymentsTool::class, Tools\RefundRequestsTool::class, Tools\DocumentsTool::class, Tools\ReviewsTool::class, Tools\OperationsTool::class,
        Tools\ConsumerPauseTool::class, Tools\ConsumerResumeTool::class, Tools\MappingSaveTool::class,
        Tools\OperationRunTool::class, Tools\IgnoreTool::class, Tools\MappingDeleteTool::class,
        Tools\RetryTool::class, Tools\RetryCodeTool::class, Tools\WakeTool::class,
        Tools\ConnectionSaveTool::class, Tools\ConnectionTestTool::class, Tools\ConnectionChoicesTool::class,
        Tools\RefundRequestApproveTool::class, Tools\RefundRequestRejectTool::class, Tools\ReviewActTool::class, Tools\ReviewProposeTool::class, Tools\PaymentCancelTool::class, Tools\ExternalMoneyReportTool::class,
        Tools\ObligationsTool::class, Tools\ObligationFulfilTool::class, Tools\ObligationReopenTool::class,
        Tools\SetupTool::class, Tools\AdviceRecordTool::class, Tools\AdviceAskTool::class, Tools\AdviceAnswersTool::class, Tools\AdviceReviewTool::class,
        Tools\SettingPreviewTool::class, Tools\SettingApplyTool::class, Tools\SettingPlanTool::class, Tools\SettingCancelTool::class, Tools\SettingRevertTool::class, Tools\SettingHistoryTool::class,
        Tools\ProfileListTool::class,
        Tools\BuyerMailsTool::class, Tools\BuyerMailProposeTool::class, Tools\PackageMailsTool::class,
    ];

    public const SCOMMERCE = [Tools\PaymentMethodsTool::class, Tools\PaymentMethodAddTool::class];

    /** Listed while the sCommerce order adapter is active, payment bridge or not. */
    public const SCOMMERCE_ORDERS = [Tools\ScommerceBackfillStatusTool::class, Tools\ScommerceBackfillTool::class];

    public const SUBJECT = [Tools\SubjectFindTool::class, Tools\SubjectExportTool::class, Tools\SubjectEraseTool::class, Tools\SubjectReviewTool::class, Tools\SubjectReviewRowTool::class, Tools\SubjectReviewKeepTool::class, Tools\SubjectReviewEraseTool::class];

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
            ...(Operations::scommerceOrdersActive() ? self::SCOMMERCE_ORDERS : []),
            ...(Operations::subjectToolsEnabled() ? self::SUBJECT : []),
        ];
    }
}
