<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Commerce\CaptureRecordsInterface;
use Elcreator\aFina\Commerce\OrderCapture;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Payment\PaymentFlow;

/** Which captures of an order have their row in the sCommerce payments ledger, by the key LedgerSubscriber writes. */
final class RecordedCaptures implements CaptureRecordsInterface
{
    public function recorded(OrderIdentity $order, array $captures): ?array
    {
        if (!(new PaymentFlow())->ledgerAvailable()) {
            return null;
        }

        $rows = [];

        if ($order->localType === CheckoutPayments::ORDER_TYPE && ctype_digit($order->localId)) {
            foreach (DB::table('s_order_payments')->where('order_id', (int) $order->localId)->whereNotNull('provider_ref')->get(['provider', 'provider_ref']) as $row) {
                $rows[$row->provider . "\n" . $row->provider_ref] = true;
            }
        }

        return array_values(array_map(static fn (OrderCapture $c) => $c->factId, array_filter($captures, static function (OrderCapture $c) use ($rows): bool {
            if ($c->provider === ShopPayments::SOURCE) {
                return true; // made from a ledger row
            }

            try {
                return isset($rows[SCommerceLedger::provider($c->provider, $c->environment) . "\n" . trim($c->providerRef)]);
            } catch (\InvalidArgumentException) {
                return false; // the ledger refuses such a key, so the capture has no row
            }
        })));
    }
}
