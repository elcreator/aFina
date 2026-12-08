<?php

namespace Elcreator\aFina\Finance\Refunds;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;

/** Read-only views of refunds for packages, which never query `afina_refunds` themselves. */
final class RefundQueries
{
    public function __construct(private ?string $connection = null)
    {
    }

    /**
     * Every refund of a payment, oldest first, whatever its status; none for an unknown payment or without Finance.
     *
     * @param string $paymentUuid the payment's uuid (PaymentRecord::$id, RefundRequest::$paymentId)
     * @return list<RefundRecord>
     */
    public function forPayment(string $paymentUuid): array
    {
        $schema = $this->db()->getSchemaBuilder();

        if ($paymentUuid === '' || !$schema->hasTable('afina_payments') || !$schema->hasTable('afina_refunds')) {
            return [];
        }

        $paymentId = $this->db()->table('afina_payments')->where('uuid', $paymentUuid)->value('id');

        if ($paymentId === null) {
            return [];
        }

        return $this->db()->table('afina_refunds')->where('payment_id', $paymentId)->orderBy('id')
            ->get(['uuid', 'provider_refund_id', 'status', 'amount_minor', 'currency', 'idempotency_key', 'error_code', 'created_at'])
            ->map(static fn (object $r) => new RefundRecord(
                (string) $r->uuid,
                $r->provider_refund_id === null ? null : (string) $r->provider_refund_id,
                (string) $r->status,
                (int) $r->amount_minor,
                (string) $r->currency,
                // Only PaymentRefunder writes a key; a refund recorded from a fact alone has none.
                $r->idempotency_key === null ? RefundRecord::ORIGIN_PROVIDER : RefundRecord::ORIGIN_AFINA,
                $r->created_at === null ? null : Carbon::parse((string) $r->created_at)->utc()->toImmutable(),
                $r->error_code === null ? null : (string) $r->error_code,
            ))->values()->all();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
