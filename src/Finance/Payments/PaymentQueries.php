<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderCapture;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\TreatmentDecisions;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/** Read-only views of payments for packages, which never query `afina_payments` themselves. */
final class PaymentQueries
{
    /** The most rows one call returns. */
    public const MAX_LIMIT = 500;

    /** @param OrderSources|null $sources tells which captures a shop has recorded; null: that stays unknown */
    public function __construct(private ?string $connection = null, private ?OrderSources $sources = null)
    {
    }

    /**
     * Payments of a shop order in one environment, newest first; none when Finance is not installed.
     * An order is identified by source, type and id: pass the source and type when a shop has more
     * than one kind of order. Page with `$offset` until a page comes back shorter than `$limit`. A treatment decided after the
     * capture is in the record from the moment it is committed.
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

        $rows = $this->db()->table('afina_payments')
            ->where('order_local_id', $orderLocalId)->where('environment', $environment)
            ->when($commerceSource !== null, static fn ($q) => $q->where('commerce_source', $commerceSource))
            ->when($orderLocalType !== null, static fn ($q) => $q->where('order_local_type', $orderLocalType))
            ->orderByDesc('id')->limit(max(1, min(self::MAX_LIMIT, $limit)))->offset(max(0, $offset))
            ->get(['id', 'uuid', 'connection_id', 'provider', 'environment', 'commerce_source', 'order_local_type', 'order_local_id', 'amount_minor', 'currency',
                'status', 'captured_minor', 'refunded_minor', 'created_at', 'remote_payment_id', 'pending_stage', 'method_code',
                ...($this->db()->getSchemaBuilder()->hasColumns('afina_payments', ['created_ts', 'day_zone']) ? ['created_ts', 'day_zone'] : [])]);
        // Only a source inside the shop, which has no connection, gives a treatment.
        $treatments = TreatmentDecisions::ofPayments($rows->where('connection_id', '')->map(static fn (object $p) => (int) $p->id)->values()->all(), $this->connection);

        return $rows->map(static fn (object $p) => new PaymentRecord(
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
                EventTime::told($p, 'created_at'),
                $p->remote_payment_id === null ? null : (string) $p->remote_payment_id,
                PaymentStatus::stage((string) $p->status, $p->pending_stage),
                (string) $p->method_code === '' ? null : (string) $p->method_code,
                $treatments[(int) $p->id]['treatment'] ?? null,
                isset($treatments[(int) $p->id]['decided_at']) ? Carbon::parse($treatments[(int) $p->id]['decided_at'], 'UTC')->toImmutable() : null,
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

        $pending = $this->db()->table('afina_payments')->where('connection_id', $connectionId)->where('status', PaymentStatus::PENDING);

        return RowTimes::until($pending, 'afina_payments', 'created_at', Carbon::now()->subMinutes(max(0, $olderThanMinutes)))
            ->when($stage !== null, static fn ($q) => $q->where('pending_stage', $stage))
            ->orderBy('id')->limit(max(1, min(self::MAX_LIMIT, $limit)))->offset(max(0, $offset))
            ->get()->map(static fn (object $p) => PendingPayment::fromRow($p))->values()->all();
    }

    /**
     * The money of an order the shop does not show yet: payments the customer submitted, and captures the order source has
     * not recorded. For a package that is about to take other money for the order (a gift card). The order's money stays
     * locked until the caller's transaction ends: a payment submitted or captured meanwhile waits, and one recorded before
     * is in the answer, also when the transaction began earlier.
     *
     * Call it in the transaction that takes the money, after locking the shop's order row and before locking rows of your
     * own or publishing an event; read the shop's own sums after locking the order row. Call no provider until the commit.
     *
     * @throws FinanceException outside a transaction, and before the aFina migrations ran: then nothing can be locked
     */
    public function onItsWay(OrderIdentity $order): MoneyOnItsWay
    {
        $db = $this->db();

        if ($db->transactionLevel() === 0) {
            throw new FinanceException('The money of an order on its way is read inside the transaction that takes other money for it.');
        }

        if (!$db->getSchemaBuilder()->hasTable('afina_payments')) {
            return new MoneyOnItsWay([], []);
        }

        $noted = OrderMoneyLock::take($order->environment, $order->source, $order->localType, $order->localId, $this->connection)
            ?? throw new FinanceException('The table of the order money lock is missing; run the aFina migrations.');
        $ids = $db->table('afina_payments')->where('order_local_id', $order->localId)->where('environment', $order->environment)
            ->where('commerce_source', $order->source)->where('order_local_type', $order->localType)->pluck('id')->map(static fn ($id) => (int) $id)->all();
        $ids = array_unique([...$ids, ...OrderMoneyLock::ids($noted->payment_ids)]);
        sort($ids);
        $payments = $submitted = $unknown = [];

        foreach ($ids as $id) {
            // One by one by primary key and with a lock: the current row, without a gap lock (OrderMoneyLock).
            $payment = $db->table('afina_payments')->where('id', $id)->sharedLock()->first();

            if ($payment === null) {
                continue;
            }

            $payments[$id] = $payment;
            $rest = (int) $payment->amount_minor - (int) $payment->captured_minor;

            match (self::rest($payment)) {
                true => $submitted[] = new PaymentOnItsWay((string) $payment->uuid, $rest, (string) $payment->currency),
                null => $unknown[] = (string) $payment->uuid,
                false => null,
            };
        }

        return new MoneyOnItsWay($submitted, $this->unrecorded($order, $payments, OrderMoneyLock::ids($noted->capture_ids)), $unknown);
    }

    /** Whether the uncaptured part of a payment is on its way; null when aFina cannot tell. */
    private static function rest(object $payment): ?bool
    {
        return match ($payment->status) {
            PaymentStatus::PENDING => match (PaymentStatus::stage($payment->status, $payment->pending_stage)) {
                PaymentStatus::PROCESSING => true,
                PaymentStatus::AWAITING_CUSTOMER => false,
                default => null,
            },
            // The provider may have opened a payment, or even charged a saved one, without aFina having its answer.
            PaymentStatus::CREATED, PaymentStatus::UNKNOWN => null,
            PaymentStatus::PARTIALLY_CAPTURED => $payment->failure_code === null
                && ($payment->capture_due_at !== null || $payment->pending_stage === PaymentStatus::PROCESSING) ? true : null,
            default => false,
        };
    }

    /**
     * @param array<int, object> $payments by id
     * @param list<string> $noted fact ids a snapshot of the caller may not show
     * @return list<OrderCapture>|null
     */
    private function unrecorded(OrderIdentity $order, array $payments, array $noted): ?array
    {
        $db = $this->db();
        $rows = $payments === [] ? [] : $db->table('afina_transactions')->whereIn('payment_id', array_keys($payments))
            ->where('type', FactKind::CAPTURE->value)->get()->keyBy('fact_id')->all();

        foreach (array_diff($noted, array_map('strval', array_keys($rows))) as $factId) {
            $row = $db->table('afina_transactions')->where('fact_id', $factId)->sharedLock()->first();
            $rows += $row === null || !isset($payments[(int) $row->payment_id]) ? [] : [$factId => $row];
        }

        if ($rows === []) {
            return [];
        }

        usort($rows, static fn (object $a, object $b) => (int) $a->id <=> (int) $b->id);
        $captures = array_map(static fn (object $t) => new OrderCapture((string) $t->fact_id, (string) $payments[(int) $t->payment_id]->uuid, (string) $t->provider,
            (string) $t->provider_fact_id, (string) $t->environment, (int) $t->amount_minor, (string) $t->currency), $rows);
        $recorded = $this->sources?->captureRecords($order->source)?->recorded($order, $captures);

        return $recorded === null ? null : array_values(array_filter($captures, static fn (OrderCapture $c) => !in_array($c->factId, $recorded, true)));
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
