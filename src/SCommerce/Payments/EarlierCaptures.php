<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A person's answer that a payment counted from a paid status alone (ManualMoney::earlier()) is right. One payment at a
 * time and once for good. It changes nothing in Finance and tells no consumer. There is no reversal: consumers would take
 * it for money given back and correct the invoice of a sale that stands.
 */
final class EarlierCaptures
{
    public const MAX_REASON = 500;

    public function __construct(private ManualMoney $money)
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

        if (!$this->money->installed()) {
            throw new ReviewException('Run the migrations of aFina first; nothing was recorded.');
        }

        $seen = DB::table('afina_payments')->where('uuid', $payment)->first();

        if ($seen === null || $seen->provider !== ShopPayments::SOURCE || $seen->connection_id !== '' || !str_starts_with((string) $seen->remote_payment_id, 'ledger:')) {
            throw new ReviewException('No payment of the shop has this id.');
        }

        return DB::transaction(function () use ($seen, $actor, $reason, $reference): bool {
            // The order before the payment, as every writer of its money. Two people decide one after the other.
            OrderMoneyLock::ofPayment($seen);
            $payment = DB::table('afina_payments')->where('id', $seen->id)->lockForUpdate()->first();
            $rowId = (int) substr((string) $payment->remote_payment_id, 7);
            $now = Carbon::now();
            $entry = $this->money->zone(EventTime::zoneOf($payment), ($payment->day_zone_from ?? null) ?? EventTime::ASSUMED) + [
                'environment' => (string) $payment->environment, 'order_local_id' => (string) $payment->order_local_id, 'kind' => 'receipt',
                'basis' => ManualMoney::PAID_FLAG, 'currency' => (string) $payment->currency, 'amount_minor' => (int) $payment->captured_minor,
                'method_code' => (string) $payment->method_code, 'transaction_ref' => $reference === '' ? null : $reference, 'state' => ManualMoney::CONFIRMED, 'code' => null,
                'payment_uuid' => (string) $payment->uuid, 'decision' => ManualMoney::CONFIRMED, 'decided_by' => substr($actor, 0, 64), 'reason' => $reason === '' ? null : $reason,
                'decided_at' => $now, 'updated_at' => $now,
            ];

            if (DB::table(ManualMoney::TABLE)->insertOrIgnore($entry + ['uuid' => (string) Str::uuid(), 'commerce_source' => OrderMapper::SOURCE, 'ledger_row_id' => $rowId, 'created_at' => $now]) === 0) {
                // There now, so a locking read takes no gap lock and shows what another process decided meanwhile.
                $other = DB::table(ManualMoney::TABLE)->where('commerce_source', OrderMapper::SOURCE)->where('ledger_row_id', $rowId)->lockForUpdate()->first();

                if ($other?->payment_uuid === $payment->uuid && $other->state === ManualMoney::CONFIRMED) {
                    return false;
                }

                // Only a question the shop took back before aFina was set to count paid statuses at once.
                if ($other === null || $other->state !== ManualMoney::WITHDRAWN || $other->payment_uuid !== null) {
                    throw new ReviewException('This payment was decided on before.');
                }

                DB::table(ManualMoney::TABLE)->where('id', $other->id)->update($entry + ['revision' => (int) $other->revision + 1]);
            }

            $row = DB::table('s_order_payments')->where('id', $rowId)->first();

            // Without its row nothing tells that a paid status made the payment.
            if ($row === null || (string) $row->order_id !== (string) $payment->order_local_id || !ManualMoney::flagged($row)) {
                throw new ReviewException('The shop does not show the paid status of this payment any more; nothing was recorded.');
            }

            return true;
        });
    }

    /** @return list<object> the latest decisions, newest first */
    public function decided(int $limit = 20): array
    {
        return !$this->money->installed() ? [] : DB::table(ManualMoney::TABLE)->where('state', ManualMoney::CONFIRMED)
            ->orderByDesc('decided_at')->orderByDesc('id')->limit($limit)->get()->all();
    }
}
