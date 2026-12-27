<?php

namespace Elcreator\aFina\Finance\Refunds;

use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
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

        return $this->records($this->db()->table('afina_refunds as r')->where('r.payment_id', $paymentId));
    }

    /**
     * Every refund of the payment of a provider subscription invoice, oldest first, whatever its status (e.g. a refund
     * made in the provider's dashboard as well); none for an unknown or unpaid invoice or without Finance.
     *
     * @param string $invoiceRef the provider's invoice id (SubscriptionInvoicePaid `invoice_id`)
     * @param string|null $connectionId the payment connection; null: the invoice id on any connection
     * @return list<RefundRecord>
     */
    public function forInvoice(string $invoiceRef, ?string $connectionId = null): array
    {
        $schema = $this->db()->getSchemaBuilder();

        if ($invoiceRef === '' || !$schema->hasTable('afina_subscription_invoices') || !$schema->hasTable('afina_refunds')) {
            return [];
        }

        $payments = $this->db()->table('afina_subscription_invoices')->where('invoice_ref', $invoiceRef)->whereNotNull('payment_id')
            ->when($connectionId !== null, static fn ($q) => $q->where('connection_id', $connectionId))->pluck('payment_id')->all();

        return $payments === [] ? [] : $this->records($this->db()->table('afina_refunds as r')->whereIn('r.payment_id', $payments));
    }

    /** @return list<RefundRecord> */
    private function records(Builder $query): array
    {
        $schema = $this->db()->getSchemaBuilder();
        $invoices = $schema->hasTable('afina_subscription_invoices');
        $times = $schema->hasColumns('afina_refunds', ['created_ts', 'day_zone']) ? ['r.created_ts', 'r.day_zone'] : [];

        return $query->when($invoices, static fn ($q) => $q->leftJoin('afina_subscription_invoices as i', 'i.payment_id', '=', 'r.payment_id'))
            ->orderBy('r.id')
            ->get(['r.uuid', 'r.provider_refund_id', 'r.status', 'r.amount_minor', 'r.currency', 'r.idempotency_key', 'r.request_key', 'r.error_code',
                'r.created_at', $invoices ? 'i.invoice_ref' : $this->db()->raw('NULL as invoice_ref'), ...$times])
            ->map(static fn (object $r) => new RefundRecord(
                (string) $r->uuid,
                $r->provider_refund_id === null ? null : (string) $r->provider_refund_id,
                (string) $r->status,
                (int) $r->amount_minor,
                (string) $r->currency,
                // Only PaymentRefunder writes a key; a refund recorded from a fact alone has none.
                $r->idempotency_key === null ? RefundRecord::ORIGIN_PROVIDER : RefundRecord::ORIGIN_AFINA,
                EventTime::told($r, 'created_at'),
                $r->error_code === null ? null : (string) $r->error_code,
                $r->request_key === null ? null : (string) $r->request_key,
                ($r->invoice_ref ?? null) === null ? null : (string) $r->invoice_ref,
            ))->values()->all();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
