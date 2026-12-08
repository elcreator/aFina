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
     * Claims the provider refund id for $refundUuid unless another refund holds it, and locks the claim. A tombstone
     * (failed before any refund held it) of the same payment is taken over by $refundUuid and keeps its failed_at and
     * error_code; one of another payment is not.
     * Insert first, then lock by the key: a locking read of a missing key would take an InnoDB gap lock.
     *
     * @return string the uuid of the refund that holds it, $refundUuid when this call won or it held it already, or ''
     *         for a tombstone of another payment
     */
    public static function claim(string $connectionId, int $paymentId, string $providerRefundId, string $refundUuid, ?string $connection = null): string
    {
        $db = DB::connection($connection);
        $db->table(self::TABLE)->insertOrIgnore(['connection_id' => $connectionId, 'provider_refund_id' => $providerRefundId,
            'refund_uuid' => $refundUuid, 'payment_id' => $paymentId, 'created_at' => Carbon::now()]);
        $key = static fn () => $db->table(self::TABLE)->where('connection_id', $connectionId)->where('provider_refund_id', $providerRefundId);
        $claim = $key()->lockForUpdate()->first();
        $holder = trim((string) $claim->refund_uuid); // CHAR pads on some drivers

        if ($holder === '' && (int) $claim->payment_id !== $paymentId) {
            return '';
        }

        if ($holder === '') {
            $key()->where('refund_uuid', '')->update(['refund_uuid' => $refundUuid]);

            return $refundUuid;
        }

        return $holder;
    }

    /**
     * Records that the provider reported the refund failed: on the claim of $refundUuid, or as a tombstone without a
     * holder ($refundUuid empty) when no refund row has it yet. The first failure's time and code stay.
     */
    public static function fail(string $connectionId, int $paymentId, string $providerRefundId, string $refundUuid, string $errorCode): void
    {
        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore(['connection_id' => $connectionId, 'provider_refund_id' => $providerRefundId,
            'refund_uuid' => $refundUuid, 'payment_id' => $paymentId, 'created_at' => $now, 'failed_at' => $now, 'error_code' => $errorCode]);
        DB::table(self::TABLE)->where('connection_id', $connectionId)->where('provider_refund_id', $providerRefundId)
            ->where('refund_uuid', $refundUuid)->whereNull('failed_at')->update(['failed_at' => $now, 'error_code' => $errorCode]);
    }

    /** Whether a claim is a tombstone: the provider reported the refund failed before any refund row held it. */
    public static function isTombstone(?object $claim): bool
    {
        return $claim !== null && trim((string) $claim->refund_uuid) === '';
    }

    /** The claim of a provider refund id (refund_uuid empty for a tombstone), or null when no refund holds it. */
    public static function holder(string $connectionId, string $providerRefundId, ?string $connection = null): ?object
    {
        return DB::connection($connection)->table(self::TABLE)->where('connection_id', $connectionId)
            ->where('provider_refund_id', $providerRefundId)->first();
    }
}
