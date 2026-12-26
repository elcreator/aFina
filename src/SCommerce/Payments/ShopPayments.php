<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\Internal\InternalRefundExceedsCapture;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Money the shop took without aFina: a captured row of the sCommerce payments ledger that aFina did not write
 * (an order marked paid, a receipt recorded on the order, an offline settlement, a gateway of sCommerce's own).
 * Each becomes one internal capture of the source `scommerce`, so consumers get the same `PaymentCaptured`.
 * A refund row the shop wrote against such a row becomes one internal refund of it (`PaymentRefunded`).
 *
 * Called after sCommerce committed the row, by its domain events, and by the scan for rows they did not report.
 * Rows captured before the first run are history and never become captures, nor refunds.
 */
final class ShopPayments
{
    /** Internal payment source; LedgerSubscriber skips it, because the row is already in the ledger. */
    public const SOURCE = 'scommerce';

    /** sCommerce's provider of a row made by marking an order paid; also the method code when nothing names the method. */
    public const MANUAL = 'manual';

    /** Returned packaging set off against an order (sCommerce ContainerDeposit): no money came in. */
    private const CONTAINER_DEPOSIT = 'container_deposit';

    /** Statuses of a refund row whose money went back. */
    public const REFUNDED = ['refunded', 'partially_refunded'];

    private const KINDS = ['deposit', 'final', 'manual'];
    private const OVERLAP_SECONDS = 300;

    /** @param class-string<Model> $paymentModel */
    public function __construct(
        private string $paymentModel,
        private SCommerceAdapter $adapter,
        private InternalPayments $payments,
        private CheckpointRepository $checkpoints,
        private LoggerInterface $logger = new NullLogger(),
        private bool $enabled = true,
        private ?ManualMoney $manual = null,
        private bool $holdPaidFlags = true,
    ) {
    }

    /** A committed ledger row sCommerce reported; $created is false for a status change. */
    public function reported(int $rowId, bool $created): void
    {
        if ($rowId <= 0) {
            return;
        }

        $cursor = $this->checkpoints->get(self::scope())->cursor ?? [];

        if (!$this->enabled) {
            $this->skipPaid($cursor);

            return;
        }

        $row = $this->rows()->where('id', $rowId)->first();

        if ($row === null) {
            return;
        }

        if (!self::isMoney($row)) {
            // Marked unpaid again, or a refund taken back: a question still waiting for a decision is gone.
            $this->manual?->withdraw((int) $row->id);
        }

        if ($cursor === []) {
            // The first payment came before the first scan: it is new, everything before it is history.
            if (!$created && ($row->captured_at === null || Carbon::parse($row->captured_at)->lt(Carbon::now()->subSeconds(self::OVERLAP_SECONDS)))) {
                return;
            }

            $cursor = $this->begin($row, $created);
        }

        $this->record($row, $cursor);
    }

    /** @return int captures and refunds recorded */
    public function scan(int $limit = 200): int
    {
        if (!Schema::connection($this->model()->getConnectionName())->hasTable($this->model()->getTable())) {
            return 0;
        }

        $cursor = $this->checkpoints->get(self::scope())->cursor ?? [];

        if (!$this->enabled) {
            $this->skipPaid($cursor);

            return 0;
        }

        if ($cursor === []) {
            $this->begin();

            return 0;
        }

        $at = (string) $cursor['updated_at'];
        $id = (int) $cursor['id'];
        // Every status: refunds in the same pass and checkpoint (record() still takes a capture before its refund), and
        // rows the shop took back, whose questions close also when their event was missed.
        $rows = $this->rows()
            ->where(static fn ($q) => $q->where('updated_at', '>', $at)->orWhere(static fn ($q) => $q->where('updated_at', $at)->where('id', '>', $id)))
            ->orderBy('updated_at')->orderBy('id')->limit(max(1, $limit))->get();
        $this->manual?->withdraw(...$rows->reject(self::isMoney(...))->map(static fn ($row) => (int) $row->id)->values()->all());
        $recorded = 0;
        $next = null;
        $failed = false;

        foreach ($rows as $row) {
            try {
                $recorded += $this->record($row, $cursor);
            } catch (\Throwable $e) {
                // The later rows are still tried, but the next scan starts again at this one. Logged once per scan.
                if (!$failed) {
                    $this->logger->warning('aFina could not record a sCommerce payment; the next scan retries it.', ['ledger_row' => (int) $row->id, 'exception' => $e::class]);
                }

                $failed = true;
            }

            if (!$failed) {
                $next = ['updated_at' => SCommerceAdapter::keysetTime($row->updated_at), 'id' => (int) $row->id];
            }
        }

        if (!$failed && $rows->count() < max(1, $limit)) {
            $next = ['updated_at' => Carbon::now()->subSeconds(self::OVERLAP_SECONDS)->format('Y-m-d H:i:s'), 'id' => 0];
        }

        if ($next !== null) {
            $this->checkpoints->locked(self::scope(), static fn (Checkpoint $current) => $next + $current->cursor);
        }

        return $recorded;
    }

    /**
     * @param array<string, mixed> $cursor
     * @return int captures and refunds recorded
     */
    private function record(object $row, array $cursor): int
    {
        if ($row->kind === 'refund') {
            return $this->refund($row, $cursor) ? 1 : 0;
        }

        if (!self::isNew($row, $cursor) || $row->status !== 'captured' || !in_array($row->kind, self::KINDS, true) || (float) $row->amount <= 0
            || $row->provider === self::CONTAINER_DEPOSIT || $this->writtenByAfina($row)) {
            return 0;
        }

        $order = $this->adapter->orders()->whereKey((int) $row->order_id)->first();
        $reference = 'ledger:' . $row->id;

        if ($order === null) {
            return 0;
        }

        // Asked first: the order's payment method may have changed since, which a repeat would refuse.
        if (DB::table('afina_payments')->where(['provider' => self::SOURCE, 'connection_id' => '', 'remote_payment_id' => $reference])->exists()) {
            // Again after a refund of it failed, or a refund the scan met before its capture.
            return $this->refundsOf($row, $cursor);
        }

        if ($this->manual?->keepsOut((int) $row->id)) {
            return 0;
        }

        $environment = CheckoutPayments::context($order)[0];
        $method = self::chosen($row) ?? $this->methodCode($order, strtolower(trim((string) $row->provider)));

        // A paid status is no money until a person says it was received.
        if ($this->manual !== null && $this->holdPaidFlags && ManualMoney::paidFlag($row)) {
            $this->manual->hold($row, $order, $environment, $method);

            return 0;
        }

        $now = Carbon::now();
        $metadata = OrderMapper::json($row->metadata ?? null);
        // A receipt was captured in the zone its day was told in; the website may have moved since.
        $zone = ManualMoney::zoneTold($metadata);
        $capturedAt = $row->captured_at === null ? $now : Carbon::parse($row->captured_at, $zone)->min($now);

        try {
            $capture = new InternalCapture(
                source: self::SOURCE,
                reference: $reference,
                money: SCommerceLedger::money((string) $row->amount, strtoupper((string) $row->currency)),
                environment: $environment,
                ledgerKind: $row->kind,
                commerceSource: OrderMapper::SOURCE,
                orderLocalId: (string) $order->getKey(),
                methodCode: $method,
                occurredAt: ManualMoney::occurredAt(is_string($metadata[ManualMoney::PAID_ON] ?? null) ? $metadata[ManualMoney::PAID_ON] : null, $capturedAt, $zone),
                actorId: ManualMoney::recordedBy($row),
                shopRecorded: true,
                dayZone: $zone,
                dayZoneAssumed: ManualMoney::zoneAssumed($metadata),
            );
        } catch (FinanceException|MoneyException $e) {
            // The row itself is wrong, so repeating would not help. What capture() refuses may be the setup: that is retried.
            $this->logger->warning('aFina cannot record a sCommerce payment: ' . $e->getMessage(), ['ledger_row' => (int) $row->id]);

            return 0;
        }

        $recorded = DB::transaction(function () use ($capture, $row, $order, $environment, $method): bool {
            $result = $this->payments->capture($capture);
            $this->manual?->recorded($row, $order, $environment, $method, $result->paymentId);

            return !$result->duplicate();
        });
        return ($recorded ? 1 : 0) + $this->refundsOf($row, $cursor);
    }

    /**
     * A refund row of a capture recorded here: one internal refund `ledger:<row id>` of it. A row naming no parent
     * (sCommerce's "Record return") returns money of the order's payments of its method: the oldest one that still holds
     * all of it. Rows before the baseline, refunds of rows aFina wrote (PaymentRefunder::countOutside() takes those) and
     * a repeat change nothing. More than a capture still holds opens a review instead.
     *
     * @param array<string, mixed> $cursor
     */
    private function refund(object $row, array $cursor, ?object $parent = null): bool
    {
        if ((int) $row->id <= (int) $cursor['baseline_id'] || !in_array($row->status, self::REFUNDED, true) || (float) $row->amount <= 0) {
            return false;
        }

        $reference = 'ledger:' . $row->id;

        // Once, whichever capture took it.
        if (DB::table('afina_refunds')->where('idempotency_key', InternalPayments::refundKey(self::SOURCE, $reference))->exists()
            || $this->manual?->keepsOut((int) $row->id)) {
            return false;
        }

        try {
            $money = SCommerceLedger::money((string) $row->amount, strtoupper((string) $row->currency));
        } catch (MoneyException $e) {
            $this->logger->warning('aFina cannot record a sCommerce refund: ' . $e->getMessage(), ['ledger_row' => (int) $row->id]);

            return false;
        }

        $parent ??= self::parentOf($row);
        $parents = $parent !== null ? collect([$parent]) : (self::parentRef($row) !== '' ? collect() : $this->rows()->where('order_id', $row->order_id)
            ->where('provider', $row->provider)->whereIn('kind', self::KINDS)->where('status', 'captured')->orderBy('id')->get());
        $payments = $parents->isEmpty() ? collect() : DB::table('afina_payments')->where(['provider' => self::SOURCE, 'connection_id' => ''])
            ->whereIn('remote_payment_id', $parents->map(static fn ($p) => 'ledger:' . $p->id)->all())->orderBy('id')->get()->keyBy('remote_payment_id');
        $counted = $payments->keys()->all();
        $payments = $payments->filter(static fn ($p) => $p->currency === $money->currency);

        // None counted in Finance: money it never had.
        if ($payments->isEmpty()) {
            return false;
        }

        $holds = static fn (object $p): int => (int) $p->captured_minor - (int) $p->refunded_minor;
        $reason = OrderMapper::json($row->metadata ?? null)['reason'] ?? null;
        $now = Carbon::now();
        $payment = null;

        try {
            return DB::transaction(function () use ($payments, $counted, $holds, $parents, $cursor, $money, $reference, $reason, $row, $now, &$payment): bool {
                // Chosen and recorded under the order's lock, against balances read under it: a refund recorded meanwhile counts.
                $order = static fn ($p): string => implode('|', [$p->environment, $p->commerce_source, $p->order_local_type, $p->order_local_id]);
                $payments->unique($order)->sortBy($order)->each(static function ($p): void {
                    OrderMoneyLock::ofPayment($p);
                });
                // By id, as InternalPayments locks them: a locking read by reference would take gap locks on InnoDB.
                $locked = DB::table('afina_payments')->whereIn('id', $payments->pluck('id')->all())->orderBy('id')->lockForUpdate()->get()->keyBy('remote_payment_id');

                // Recorded by another process (an event, a scan) since the check above: never a second choice or a review. A plain
                // read, as a locking one of no rows takes a gap lock; a locking one once a balance moved meanwhile, which a
                // snapshot taken before the lock (MySQL) does not show.
                $moved = $locked->contains(static fn ($p) => (int) $p->refunded_minor !== (int) $payments->firstWhere('id', $p->id)?->refunded_minor);
                $seen = DB::table('afina_refunds')->where('idempotency_key', InternalPayments::refundKey(self::SOURCE, $reference));

                if ($moved ? $seen->lockForUpdate()->first() !== null : $seen->exists()) {
                    return false;
                }

                // Oldest in the shop's ledger first, whichever Finance counted first.
                $payments = $parents->map(static fn ($p) => $locked->get('ledger:' . $p->id))->filter()->keyBy('remote_payment_id');
                $payment = $payments->first(static fn ($p) => $holds($p) >= $money->amount_minor);

                // A capture still to come takes this refund when recorded.
                if ($payments->isEmpty() || ($payment === null && $parents->contains(fn ($p) => !in_array('ledger:' . $p->id, $counted, true)
                    && $this->comes($p, $money->currency, $cursor)))) {
                    return false;
                }

                $payment ??= $payments->sortByDesc($holds)->first();
                $refund = new InternalRefund(
                    source: self::SOURCE,
                    reference: $reference,
                    captureReference: (string) $payment->remote_payment_id,
                    money: $money,
                    reason: is_string($reason) ? mb_strcut(trim($reason), 0, 255, 'UTF-8') : '',
                    occurredAt: Timestamp::format($row->created_at === null ? $now : Carbon::parse($row->created_at)->min($now)),
                );

                if ($holds($payment) < $money->amount_minor) {
                    throw new InternalRefundExceedsCapture('The refund is more than its payment still holds.');
                }

                return !$this->payments->refund($refund)->duplicate();
            });
        } catch (InternalRefundExceedsCapture) {
            // A person decides; the scan goes on.
            $this->manual?->exceeds($row, $payment, $money);
            $this->logger->warning('aFina did not record a sCommerce refund above what its payment still holds.', ['ledger_row' => (int) $row->id]);

            return false;
        }
    }

    /**
     * A captured row the scan will count by itself, as record() does, in $currency: never one held for a person's
     * decision or decided not to be money, which would leave a refund deferred to it out of Finance for good.
     *
     * @param array<string, mixed> $cursor
     */
    private function comes(object $row, string $currency, array $cursor): bool
    {
        return strtoupper((string) $row->currency) === $currency && self::isNew($row, $cursor) && (float) $row->amount > 0
            && $row->provider !== self::CONTAINER_DEPOSIT && !$this->writtenByAfina($row)
            && ($this->manual === null || (!$this->manual->keepsOut((int) $row->id) && !($this->holdPaidFlags && ManualMoney::paidFlag($row))));
    }

    /**
     * A paid status a person said was received (ManualMoney::decide()): refunds the shop recorded of it meanwhile, in the
     * transaction of its capture. A failure is thrown, so the decision rolls back and stays open.
     */
    public function counted(int $rowId): void
    {
        $cursor = $this->checkpoints->get(self::scope())->cursor ?? [];
        $row = $cursor === [] ? null : $this->rows()->where('id', $rowId)->first();

        try {
            $row === null || $this->refundsOf($row, $cursor);
        } catch (\Throwable $e) {
            $this->logger->warning('aFina could not record the sCommerce refunds of a payment being counted; the decision is not saved.', ['ledger_row' => $rowId, 'exception' => $e::class]);

            throw $e;
        }
    }

    /**
     * Refund rows of $capture's order and method that name it, or no payment at all.
     *
     * @param array<string, mixed> $cursor
     * @return int refunds recorded
     */
    private function refundsOf(object $capture, array $cursor): int
    {
        $ref = (string) $capture->provider_ref;
        $recorded = 0;

        foreach ($this->rows()->where('order_id', $capture->order_id)->where('provider', $capture->provider)->where('kind', 'refund')
            ->whereIn('status', self::REFUNDED)->orderBy('id')->get() as $row) {
            $parent = self::parentRef($row);

            if ($parent === '' || (trim($ref) !== '' && $parent === $ref)) {
                $recorded += $this->refund($row, $cursor, $parent === '' ? null : $capture) ? 1 : 0;
            }
        }

        return $recorded;
    }

    /**
     * A row after the baseline; an older row counts when the money arrived later, e.g. a pending transfer.
     *
     * @param array<string, mixed> $cursor
     */
    private static function isNew(object $row, array $cursor): bool
    {
        return (int) $row->id > (int) $cursor['baseline_id']
            || ($row->captured_at !== null && SCommerceAdapter::keysetTime($row->captured_at) >= (string) $cursor['baseline_at']
                && !in_array((int) $row->id, (array) ($cursor['baseline_captured'] ?? []), true));
    }

    /** A captured payment row, or a refund row whose money went back. */
    private static function isMoney(object $row): bool
    {
        return in_array($row->status, $row->kind === 'refund' ? self::REFUNDED : ['captured'], true);
    }

    /** The payment row a refund row names: same order and provider, the parent's provider reference. */
    public static function parentOf(object $refund): ?object
    {
        $ref = self::parentRef($refund);

        return $ref === '' ? null : DB::table('s_order_payments')->where('provider', $refund->provider)->where('provider_ref', $ref)
            ->where('order_id', $refund->order_id)->whereIn('kind', self::KINDS)->first();
    }

    private static function parentRef(object $refund): string
    {
        $ref = OrderMapper::json($refund->metadata ?? null)['_ledger']['parent_provider_ref'] ?? null;

        return is_string($ref) ? $ref : '';
    }

    /**
     * The checkout key of the method, as the order snapshot has it, so one mapping serves both. sCommerce does not
     * store how an order marked paid was paid: that is the method the order has. A row of another sCommerce method
     * than the order's is that method. An aFina method never applies: aFina did not take this money.
     */
    private function methodCode(Model $order, string $provider): string
    {
        $key = trim((string) (OrderMapper::json($order->getAttributes()['payment_info'] ?? null)['method'] ?? ''));
        $methods = DB::table('s_payment_methods')->get(['name', 'identifier']);
        $own = $methods->first(static fn ($m) => $m->name . $m->identifier === $key);
        $exact = $methods->first(static fn ($m) => (string) $m->identifier !== '' && strtolower($m->name . $m->identifier) === $provider);
        // sCommerce itself writes the name only, which several methods may share.
        $named = $methods->filter(static fn ($m) => strtolower($m->name) === $provider);

        $code = match (true) {
            $exact !== null => $exact->name . $exact->identifier,
            $named->isNotEmpty() && !$named->contains('name', $own?->name) => $named->count() === 1 ? $named->first()->name . $named->first()->identifier : $named->first()->name,
            $key === '' || str_starts_with($key, CheckoutPayments::NAME . '_') || $own?->name === CheckoutPayments::NAME => $provider,
            default => $key,
        };

        return match (true) {
            $code === '' => self::MANUAL,
            strlen($code) > 64 => $provider,
            default => $code,
        };
    }

    /** The method a manager chose for this very row (ManualReceipts), also when the order has another. */
    private static function chosen(object $row): ?string
    {
        $method = OrderMapper::json($row->metadata ?? null)[ManualReceipts::METHOD] ?? null;
        $method = is_string($method) ? trim($method) : '';

        return $method !== '' && strlen($method) <= 64 ? $method : null;
    }

    /** By the ids aFina leaves in the row, or by a capture of this order with the row's reference. */
    private function writtenByAfina(object $row): bool
    {
        $metadata = OrderMapper::json($row->metadata ?? null);

        if (isset($metadata['afina_payment_id']) || isset($metadata['afina_fact_id'])) {
            return true;
        }

        $reference = preg_replace('/#\d+$/D', '', trim((string) $row->provider_ref));

        return $reference !== '' && DB::table('afina_transactions as t')
            ->join('afina_payments as p', 'p.id', '=', 't.payment_id')
            ->where('t.type', FactKind::CAPTURE->value)
            ->where('t.provider_fact_id', $reference)
            ->where('p.commerce_source', OrderMapper::SOURCE)
            ->where('p.order_local_id', (string) $row->order_id)
            ->exists();
    }

    /**
     * While this is off: what is paid now stays out when it is switched on again.
     *
     * @param array<string, mixed> $cursor
     */
    private function skipPaid(array $cursor): void
    {
        if ($cursor !== []) {
            $this->checkpoints->locked(self::scope(), fn () => $this->baseline());
        }
    }

    /** @return array<string, mixed> the stored cursor, also when another process began first */
    private function begin(?object $first = null, bool $created = false): array
    {
        return $this->checkpoints->locked(self::scope(), fn (Checkpoint $current) => $current->cursor === [] ? $this->baseline($first, $created) : null)->cursor;
    }

    /**
     * @param object|null $first a ledger row that is new already: $created now, or an older one paid now
     * @return array<string, mixed>
     */
    private function baseline(?object $first = null, bool $created = false): array
    {
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $at = $first === null || $first->captured_at === null ? $now : min($now, SCommerceAdapter::keysetTime($first->captured_at));
        $upTo = $first !== null && $created ? (int) $first->id - 1 : (int) $this->rows()->max('id');

        return [
            'baseline_id' => $upTo,
            'baseline_at' => $at,
            // Captured since then already, most often in this very second; any other row is paid only later.
            'baseline_captured' => $this->rows()->where('status', 'captured')->where('captured_at', '>=', $at)->where('id', '<=', $upTo)
                ->when($first !== null, static fn ($q) => $q->where('id', '!=', $first->id))->pluck('id')->map(static fn ($id) => (int) $id)->all(),
            'updated_at' => $at,
            'id' => 0,
        ];
    }

    private function rows(): Builder
    {
        return $this->model()->newQuery()->toBase();
    }

    private function model(): Model
    {
        return new $this->paymentModel();
    }

    private static function scope(): CheckpointScope
    {
        return new CheckpointScope('scommerce.shop-payments', 'ledger_row', source: OrderMapper::SOURCE);
    }
}
