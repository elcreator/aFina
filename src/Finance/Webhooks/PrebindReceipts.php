<?php

namespace Elcreator\aFina\Finance\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Support\ReceiptTimes;
use Illuminate\Support\Facades\DB;

/**
 * Payment webhooks verified while the connection's account key is still provisional. They wait in quarantine as
 * `awaiting_binding`, unprocessed and without an alert; ConnectionRepository::bindAccountKey() moves them to the real
 * key and back to `received` in the binding transaction, so the receipts run settles them once like any other. A
 * receipt still waiting after `finance.awaiting_binding_days` is moved to `binding_timeout` here: never released
 * automatically, only replayed by an operator once the account is bound.
 */
final class PrebindReceipts
{
    public const AWAITING = 'awaiting_binding';
    public const TIMEOUT = 'binding_timeout';

    public const DEFAULT_DAYS = 7;

    /** Moves receipts waiting longer than $days into `binding_timeout`; returns how many moved. */
    public static function expire(int $days, int $limit = 500): int
    {
        $cutoff = Carbon::now()->subDays(max(1, $days));
        $rows = ReceiptTimes::arrived(DB::table(ReceiptProcessor::TABLE), $cutoff, true)
            ->where('status', ReceiptProcessor::QUARANTINED)->where('last_error_code', self::AWAITING)
            ->orderBy('id')->limit($limit)->get(['id', 'connection_id', 'provider', 'environment', 'event_type']);
        $moved = 0;

        foreach ($rows as $row) {
            $now = Carbon::now();
            // Conditional: a binding that commits meanwhile releases the receipt, and then it is not timed out.
            $changed = DB::table(ReceiptProcessor::TABLE)->where('id', $row->id)
                ->where('status', ReceiptProcessor::QUARANTINED)->where('last_error_code', self::AWAITING)
                ->update(['last_error_code' => self::TIMEOUT, 'updated_at' => $now] + ReceiptTimes::at('quarantined_at', $now));

            if ($changed === 1) {
                ReceiptProcessor::quarantined($row, self::TIMEOUT);
                $moved++;
            }
        }

        return $moved;
    }
}
