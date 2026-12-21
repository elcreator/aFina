<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Commerce\CaptureRecordsInterface;
use Elcreator\aFina\Commerce\OrderCapture;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\SCommerce\OrderMapper;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Payment\PaymentFlow;

/**
 * Which captures of an order have their row in the sCommerce payments ledger: by the key LedgerSubscriber writes, or by the
 * fact id in the row's metadata, for a row a package wrote under a key of its own.
 */
final class RecordedCaptures implements CaptureRecordsInterface
{
    public function recorded(OrderIdentity $order, array $captures): ?array
    {
        if (!(new PaymentFlow())->ledgerAvailable()) {
            return null;
        }

        $rows = $facts = [];

        if ($order->localType === CheckoutPayments::ORDER_TYPE && ctype_digit($order->localId)) {
            foreach (DB::table('s_order_payments')->where('order_id', (int) $order->localId)->where('kind', '<>', 'refund')
                ->get(['provider', 'provider_ref', 'metadata']) as $row) {
                $rows[$row->provider . "\n" . $row->provider_ref] = true;
                $facts[(string) (OrderMapper::json($row->metadata)['afina_fact_id'] ?? '')] = true;
            }
        }

        return array_values(array_map(static fn (OrderCapture $c) => $c->factId, array_filter($captures, static function (OrderCapture $c) use ($rows, $facts): bool {
            if ($c->provider === ShopPayments::SOURCE || isset($facts[$c->factId])) {
                return true; // a shop payment is made from a ledger row
            }

            try {
                return isset($rows[SCommerceLedger::provider($c->provider, $c->environment) . "\n" . trim($c->providerRef)]);
            } catch (\InvalidArgumentException) {
                return false; // the ledger refuses such a key, so the capture has no row
            }
        })));
    }
}
