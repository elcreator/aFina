<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Events\Jcs;
use Illuminate\Support\Facades\DB;

/**
 * @internal The lock of one order's money (`afina_order_money`). Whoever records that a payment of the order was
 * submitted or captured holds it, and so does PaymentQueries::onItsWay() until its caller commits: one of the two
 * always sees the other.
 *
 * Lock order: the shop's order row, the invoice row of a subscription payment, this lock, the remote
 * payment id, the payment row, its refunds, the outbox counter. So a payment is never locked before its order's money.
 * Only a notification about several payments locks the money of all their orders ahead of any invoice row; it is retried on a deadlock.
 *
 * The row also lists the payments and captures recorded under it. It is read with the lock and so is always current,
 * while on MySQL (REPEATABLE READ) a plain read shows the snapshot of the caller's transaction, and a locking read by
 * order would take gap locks that deadlock two callers of neighbouring orders.
 */
final class OrderMoneyLock
{
    public const TABLE = 'afina_order_money';

    /** @return object|null the locked row; null for money without an order, and before the migration ran: money received is recorded even then */
    public static function take(string $environment, string $source, string $type, string $id, ?string $connection = null): ?object
    {
        if ($id === '' || !DB::connection($connection)->getSchemaBuilder()->hasTable(self::TABLE)) {
            return null;
        }

        $key = self::key($environment, $source, $type, $id);
        $row = static fn () => DB::connection($connection)->table(self::TABLE)->where('order_key', $key);

        if (!$row()->exists()) {
            $now = Carbon::now();
            // Not insertOrIgnore: on InnoDB two ignored duplicates share a lock that neither can then upgrade.
            DB::connection($connection)->table(self::TABLE)->upsert([['order_key' => $key, 'created_at' => $now, 'updated_at' => $now]], ['order_key'], ['updated_at']);
        }

        return $row()->lockForUpdate()->first();
    }

    /** The lock of the order a payment row names. */
    public static function ofPayment(object $payment): ?object
    {
        return self::take((string) $payment->environment, (string) $payment->commerce_source, (string) $payment->order_local_type, (string) $payment->order_local_id);
    }

    /**
     * Lists a payment that was submitted or captured, and its captures, under the lock of its order.
     *
     * @param list<string> $captures afina_transactions.fact_id
     */
    public static function note(object $payment, array $captures = []): void
    {
        $row = self::ofPayment($payment);

        if ($row === null) {
            return;
        }

        $payments = self::ids($row->payment_ids);
        $known = self::ids($row->capture_ids);
        $update = array_filter([
            'payment_ids' => in_array((int) $payment->id, $payments, true) ? null : json_encode([...$payments, (int) $payment->id]),
            'capture_ids' => array_diff($captures, $known) === [] ? null : json_encode(array_values(array_unique([...$known, ...$captures]))),
        ]);

        if ($update !== []) {
            DB::table(self::TABLE)->where('order_key', $row->order_key)->update($update + ['updated_at' => Carbon::now()]);
        }
    }

    /** @return list<int|string> */
    public static function ids(?string $json): array
    {
        return $json === null ? [] : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function key(string $environment, string $source, string $type, string $id): string
    {
        return hash('sha256', Jcs::encode([$environment, $source, $type, $id]));
    }
}
