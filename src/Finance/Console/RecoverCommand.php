<?php

namespace Elcreator\aFina\Finance\Console;

use Elcreator\aFina\Finance\Payments\PendingPayments;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Illuminate\Console\Command;

/**
 * Resolves refunds of unknown or pending outcome by asking the provider; never sends a refund itself. Then moves approved
 * refund requests whose refund settled to refunded or failed, and asks providers with ReportsPaymentStatus about their due
 * pending payments.
 */
class RecoverCommand extends Command
{
    protected $signature = 'afina:finance:recover {--limit=50 : Most refunds, and most pending payments, to look at in this run}';

    protected $description = 'Resolve aFina Finance refunds whose outcome is unknown or pending, and pending payments, by looking them up at the provider.';

    public function handle(PaymentRefunder $refunder, ?RefundRequests $requests = null, ?PendingPayments $payments = null): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $changed = $refunder->recover($limit);
        $settled = $requests?->sync($limit) ?? 0;
        $polled = $payments?->poll($limit) ?? 0;
        $this->info("[afina:finance:recover] resolved {$changed}." . ($settled > 0 ? " Refund requests settled: {$settled}." : '')
            . ($polled > 0 ? " Pending payments changed: {$polled}." : ''));

        return self::SUCCESS;
    }
}
