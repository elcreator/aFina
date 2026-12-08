<?php

namespace Elcreator\aFina\Finance\Refunds;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Which afina_refunds row holds a provider refund id of a connection (afina_refund_claims). A provider refund is linked
 * to one refund row only: PaymentJournal claims it before it stores the id on a row or journals money for it, and a
 * writer that finds another refund holding it links nothing.
 *
 * @internal Finance writes claims inside the transaction that links the refund row, after locking the payment and that row.
 */
final class RefundClaims
{
    public const TABLE = 'afina_refund_claims';

    /**
     * Claims the provider refund id for $refundUuid unless another refund holds it, and locks the claim.
     * Insert first, then lock by the key: a locking read of a missing key would take an InnoDB gap lock.
     *
     * @return string the uuid of the refund that holds it, $refundUuid when this call won or it held it already
     */
    public static function claim(string $connectionId, int $paymentId, string $providerRefundId, string $refundUuid, ?string $connection = null): string
    {
        $db = DB::connection($connection);
        $db->table(self::TABLE)->insertOrIgnore(['connection_id' => $connectionId, 'provider_refund_id' => $providerRefundId,
            'refund_uuid' => $refundUuid, 'payment_id' => $paymentId, 'created_at' => Carbon::now()]);

        return (string) $db->table(self::TABLE)->where('connection_id', $connectionId)->where('provider_refund_id', $providerRefundId)
            ->lockForUpdate()->value('refund_uuid');
    }

    /** The claim of a provider refund id, or null when no refund holds it. */
    public static function holder(string $connectionId, string $providerRefundId, ?string $connection = null): ?object
    {
        return DB::connection($connection)->table(self::TABLE)->where('connection_id', $connectionId)
            ->where('provider_refund_id', $providerRefundId)->first();
    }
}
