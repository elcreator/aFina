<?php

namespace Elcreator\aFina\Finance\Console;

use Elcreator\aFina\Console\WaitsForSecret;
use Elcreator\aFina\Finance\Payments\ApprovalCaptures;
use Elcreator\aFina\Finance\Payments\PendingPayments;
use Elcreator\aFina\Finance\Payments\RefundReconciliation;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Illuminate\Console\Command;

/**
 * Resolves refunds of unknown or pending outcome by asking the provider; never sends a refund itself. Then moves approved
 * refund requests whose refund settled to refunded or failed, asks providers with ReportsPaymentStatus about their due
 * pending payments, runs the captures approved payments owe (ApprovalCaptures), and asks providers with ReportsRefunds
 * for refunds of captured payments aFina was not told about (RefundReconciliation).
 */
class RecoverCommand extends Command
{
    use WaitsForSecret;

    protected $signature = 'afina:finance:recover {--limit=50 : Most refunds, pending payments, owed captures and captured payments to look at in this run}';

    protected $description = 'Resolve aFina Finance refunds whose outcome is unknown or pending, and pending payments, by looking them up at the provider, capture approved payments, and find refunds no notification reported.';

    public function handle(PaymentRefunder $refunder, ?RefundRequests $requests = null, ?PendingPayments $payments = null, ?ApprovalCaptures $captures = null,
        ?RefundReconciliation $refunds = null): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $changed = $refunder->recover($limit);
        $settled = $requests?->sync($limit) ?? 0;
        // Lookups first: a failure they record takes the payment off the capture queue before the sweep.
        $polled = $payments?->poll($limit) ?? 0;
        $captured = $captures?->sweep($limit) ?? 0;
        $found = $refunds?->scan($limit) ?? 0;
        $this->info("[afina:finance:recover] resolved {$changed}." . ($settled > 0 ? " Refund requests settled: {$settled}." : '')
            . ($polled > 0 ? " Pending payments changed: {$polled}." : '')
            . ($captured > 0 ? " Captures settled: {$captured}." : '')
            . ($found > 0 ? " Refunds found: {$found}." : ''));

        return self::SUCCESS;
    }
}
