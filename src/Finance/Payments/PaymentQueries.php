<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/** Read-only views of payments for packages, which never query `afina_payments` themselves. */
final class PaymentQueries
{
    /** The most rows one call returns. */
    public const MAX_LIMIT = 500;

    public function __construct(private ?string $connection = null)
    {
    }

    /**
     * Payments of a shop order in one environment, newest first; none when Finance is not installed.
     * An order is identified by source, type and id: pass the source and type when a shop has more
     * than one kind of order. Page with `$offset` until a page comes back shorter than `$limit`.
     *
     * @param string|null $commerceSource the shop the order belongs to, such as `scommerce`; null: any
     * @param string|null $orderLocalType the order's type within that shop; null: any
     * @param int $limit 1 to MAX_LIMIT
     * @return list<PaymentRecord>
     */
    public function forOrder(string $orderLocalId, string $environment, ?string $commerceSource = null, ?string $orderLocalType = null,
        int $limit = 100, int $offset = 0): array
    {
        if ($orderLocalId === '' || !$this->db()->getSchemaBuilder()->hasTable('afina_payments')) {
            return [];
        }

        return $this->db()->table('afina_payments')
            ->where('order_local_id', $orderLocalId)->where('environment', $environment)
            ->when($commerceSource !== null, static fn ($q) => $q->where('commerce_source', $commerceSource))
            ->when($orderLocalType !== null, static fn ($q) => $q->where('order_local_type', $orderLocalType))
            ->orderByDesc('id')->limit(max(1, min(self::MAX_LIMIT, $limit)))->offset(max(0, $offset))
            ->get(['uuid', 'connection_id', 'provider', 'environment', 'commerce_source', 'order_local_type', 'order_local_id', 'amount_minor', 'currency',
                'status', 'captured_minor', 'refunded_minor', 'created_at', 'remote_payment_id', 'pending_stage'])
            ->map(static fn (object $p) => new PaymentRecord(
                (string) $p->uuid,
                (string) $p->connection_id,
                (string) $p->provider,
                (string) $p->environment,
                (string) $p->commerce_source,
                (string) $p->order_local_type,
                (string) $p->order_local_id,
                (int) $p->amount_minor,
                (string) $p->currency,
                (string) $p->status,
                (int) $p->captured_minor,
                (int) $p->refunded_minor,
                $p->created_at === null ? null : Carbon::parse((string) $p->created_at)->utc()->toImmutable(),
                $p->remote_payment_id === null ? null : (string) $p->remote_payment_id,
                PaymentStatus::stage((string) $p->status, $p->pending_stage),
            ))->values()->all();
    }

    /**
     * Pending payments of a connection that are at least $olderThanMinutes old, oldest first; none when Finance
     * is not installed. For a provider package that sweeps its unsettled payments with their remote ids and age.
     * Page with `$offset` until a page comes back shorter than `$limit`.
     *
     * @param string|null $stage only PaymentStatus::AWAITING_CUSTOMER or PROCESSING; null: any
     * @param int $limit 1 to MAX_LIMIT
     * @return list<PendingPayment>
     */
    public function pending(string $connectionId, int $olderThanMinutes = 0, ?string $stage = null, int $limit = 100, int $offset = 0): array
    {
        if ($connectionId === '' || !$this->db()->getSchemaBuilder()->hasTable('afina_payments')) {
            return [];
        }

        return $this->db()->table('afina_payments')
            ->where('connection_id', $connectionId)->where('status', PaymentStatus::PENDING)
            ->where('created_at', '<=', Carbon::now()->subMinutes(max(0, $olderThanMinutes)))
            ->when($stage !== null, static fn ($q) => $q->where('pending_stage', $stage))
            ->orderBy('id')->limit(max(1, min(self::MAX_LIMIT, $limit)))->offset(max(0, $offset))
            ->get()->map(static fn (object $p) => PendingPayment::fromRow($p))->values()->all();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
