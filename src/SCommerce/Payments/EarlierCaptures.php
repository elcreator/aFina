<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A person's decision on a payment that was counted from a paid status alone (ManualMoney::earlier()): it is right, or it
 * is taken back. One payment at a time and once for good. Confirming changes nothing in Finance and tells no consumer.
 * Reversing records an internal refund of what the capture still holds, now: the capture and its day stay as they were.
 * Money that came on another day or another way is recorded again as any receipt, which is a payment of its own.
 */
final class EarlierCaptures
{
    public const MAX_REASON = 500;

    /** Reason of the refund that consumers get: the person's own words stay in aFina. */
    public const REASON = 'paid_status_reversed';

    public function __construct(private ManualMoney $money, private InternalPayments $payments)
    {
    }

    /**
     * @param string $payment the payment's uuid, as listed
     * @param string $reference where it was found in the bank, such as the statement line; '' for none
     * @return bool false when it was confirmed already
     * @throws ReviewException
     */
    public function confirm(string $payment, string $actor, string $reason, string $reference = ''): bool
    {
        if (!ManualMoney::validRef($reference)) {
            throw new ReviewException('The reference is at most 191 characters, on one line.');
        }

        return $this->decide($payment, ManualMoney::CONFIRMED, $actor, $reason, $reference, static fn () => null);
    }

    /**
     * @param string $order the order id the person was shown
     * @param int $heldMinor what the payment still held when it was shown: another amount now is refused
     * @return bool false when it was reversed already
     * @throws ReviewException
     */
    public function reverse(string $payment, string $order, int $heldMinor, string $actor, string $reason): bool
    {
        return $this->decide($payment, ManualMoney::REVERSED, $actor, $reason, '', function (object $row) use ($order, $heldMinor, $actor): void {
            $held = (int) $row->captured_minor - (int) $row->refunded_minor;

            if ($held <= 0) {
                throw new ReviewException('The whole payment was refunded, so nothing is left to reverse.');
            }

            if ($held !== $heldMinor || (string) $row->order_local_id !== $order) {
                throw new ReviewException('The payment changed since it was shown; nothing was reversed. Read it again.');
            }

            try {
                // One reference per payment, in a namespace no refund row of the shop (`ledger:`) uses.
                $refund = $this->payments->refund(new InternalRefund(ShopPayments::SOURCE, 'reversal:' . $row->uuid, (string) $row->remote_payment_id,
                    new Money($held, (string) $row->currency), self::REASON, actorId: substr($actor, 0, 64)));
            } catch (FinanceException $e) {
                throw new ReviewException('Finance could not reverse the payment: ' . $e->getMessage(), 0, $e);
            }

            if ($refund->duplicate()) {
                throw new ReviewException('Finance has a reversal of this payment already.');
            }
        });
    }

    /** @return list<object> the latest decisions, newest first */
    public function decided(int $limit = 20): array
    {
        return !$this->money->installed() ? [] : DB::table(ManualMoney::TABLE)->whereIn('state', [ManualMoney::CONFIRMED, ManualMoney::REVERSED])
            ->orderByDesc('decided_at')->orderByDesc('id')->limit($limit)->get()->all();
    }

    /** @param \Closure(object): void $apply gets the locked payment row */
    private function decide(string $uuid, string $state, string $actor, string $reason, string $reference, \Closure $apply): bool
    {
        if (!$this->money->installed()) {
            throw new ReviewException('Run the migrations of aFina first; nothing was recorded.');
        }

        $seen = DB::table('afina_payments')->where('uuid', $uuid)->first();

        if ($seen === null || $seen->provider !== ShopPayments::SOURCE || $seen->connection_id !== '' || !str_starts_with((string) $seen->remote_payment_id, 'ledger:')) {
            throw new ReviewException('No payment of the shop has this id.');
        }

        return DB::transaction(function () use ($seen, $state, $actor, $reason, $reference, $apply): bool {
            // The order before the payment, as every writer of its money. Two people decide one after the other.
            OrderMoneyLock::ofPayment($seen);
            $payment = DB::table('afina_payments')->where('id', $seen->id)->lockForUpdate()->first();
            $rowId = (int) substr((string) $payment->remote_payment_id, 7);
            $now = Carbon::now();
            $entry = $this->money->zone(EventTime::zoneOf($payment), ($payment->day_zone_from ?? null) ?? EventTime::ASSUMED) + [
                'environment' => (string) $payment->environment, 'order_local_id' => (string) $payment->order_local_id, 'kind' => 'receipt',
                'basis' => ManualMoney::PAID_FLAG, 'currency' => (string) $payment->currency, 'amount_minor' => (int) $payment->captured_minor,
                'method_code' => (string) $payment->method_code, 'transaction_ref' => $reference === '' ? null : $reference, 'state' => $state, 'code' => null,
                'payment_uuid' => (string) $payment->uuid, 'decision' => $state, 'decided_by' => substr($actor, 0, 64), 'reason' => $reason === '' ? null : $reason,
                'decided_at' => $now, 'updated_at' => $now,
            ];

            if (DB::table(ManualMoney::TABLE)->insertOrIgnore($entry + ['uuid' => (string) Str::uuid(), 'commerce_source' => OrderMapper::SOURCE, 'ledger_row_id' => $rowId, 'created_at' => $now]) === 0) {
                // There now, so a locking read takes no gap lock and shows what another process decided meanwhile.
                $other = DB::table(ManualMoney::TABLE)->where('commerce_source', OrderMapper::SOURCE)->where('ledger_row_id', $rowId)->lockForUpdate()->first();

                if ($other?->payment_uuid === $payment->uuid && $other->state === $state) {
                    return false;
                }

                // Only a question the shop took back before aFina was set to count paid statuses at once.
                if ($other === null || $other->state !== ManualMoney::WITHDRAWN || $other->payment_uuid !== null) {
                    throw new ReviewException(match ($other?->state) {
                        ManualMoney::CONFIRMED => 'Somebody confirmed this payment already; nothing was reversed.',
                        ManualMoney::REVERSED => 'Somebody reversed this payment already.',
                        default => 'This payment was decided on before.',
                    });
                }

                DB::table(ManualMoney::TABLE)->where('id', $other->id)->update($entry + ['revision' => (int) $other->revision + 1]);
            }

            $row = DB::table('s_order_payments')->where('id', $rowId)->first();

            // Without its row nothing tells that a paid status made the payment.
            if ($row === null || (string) $row->order_id !== (string) $payment->order_local_id || !ManualMoney::flagged($row)) {
                throw new ReviewException('The shop does not show the paid status of this payment any more; nothing was recorded.');
            }

            $apply($payment);

            return true;
        });
    }
}
