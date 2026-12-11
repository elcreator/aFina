<?php

namespace Elcreator\aFina\Finance\Console;

use Elcreator\aFina\Finance\Payments\ApprovalCaptures;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Illuminate\Console\Command;

/**
 * Resolves refunds of unknown or pending outcome by asking the provider; never sends a refund itself. Then moves approved
 * refund requests whose refund settled to refunded or failed, and runs the captures approved payments owe (ApprovalCaptures).
 */
class RecoverCommand extends Command
{
    protected $signature = 'afina:finance:recover {--limit=50 : Most refunds to look at in this run}';

    protected $description = 'Resolve aFina Finance refunds whose outcome is unknown or pending by looking them up at the provider, and capture approved payments.';

    public function handle(PaymentRefunder $refunder, ?RefundRequests $requests = null, ?ApprovalCaptures $captures = null): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $changed = $refunder->recover($limit);
        $settled = $requests?->sync($limit) ?? 0;
        $captured = $captures?->sweep($limit) ?? 0;
        $this->info("[afina:finance:recover] resolved {$changed}." . ($settled > 0 ? " Refund requests settled: {$settled}." : '')
            . ($captured > 0 ? " Captures settled: {$captured}." : ''));

        return self::SUCCESS;
    }
}
