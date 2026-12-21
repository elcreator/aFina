<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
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
 *
 * Called after sCommerce committed the row, by its domain events, and by the scan for rows they did not report.
 * Rows captured before the first run are history and never become captures.
 */
final class ShopPayments
{
    /** Internal payment source; LedgerSubscriber skips it, because the row is already in the ledger. */
    public const SOURCE = 'scommerce';

    /** sCommerce's provider of a row made by marking an order paid; also the method code when nothing names the method. */
    public const MANUAL = 'manual';

    /** Returned packaging set off against an order (sCommerce ContainerDeposit): no money came in. */
    private const CONTAINER_DEPOSIT = 'container_deposit';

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

        if ($row->status !== 'captured') {
            // Marked unpaid again: a paid status still waiting for a decision is gone.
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

    /** @return int captures recorded */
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
        $rows = $this->rows()
            ->where('status', 'captured')
            ->where(static fn ($q) => $q->where('updated_at', '>', $at)->orWhere(static fn ($q) => $q->where('updated_at', $at)->where('id', '>', $id)))
            ->orderBy('updated_at')->orderBy('id')->limit(max(1, $limit))->get();
        $recorded = 0;
        $next = null;
        $failed = false;

        foreach ($rows as $row) {
            try {
                $recorded += $this->record($row, $cursor) ? 1 : 0;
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

    /** @param array<string, mixed> $cursor */
    private function record(object $row, array $cursor): bool
    {
        // An older row counts when the money arrived later, e.g. a pending transfer.
        $new = (int) $row->id > (int) $cursor['baseline_id']
            || ($row->captured_at !== null && SCommerceAdapter::keysetTime($row->captured_at) >= (string) $cursor['baseline_at']
                && !in_array((int) $row->id, (array) ($cursor['baseline_captured'] ?? []), true));

        if (!$new || $row->status !== 'captured' || !in_array($row->kind, self::KINDS, true) || (float) $row->amount <= 0
            || $row->provider === self::CONTAINER_DEPOSIT || $this->writtenByAfina($row)) {
            return false;
        }

        $order = $this->adapter->orders()->whereKey((int) $row->order_id)->first();
        $reference = 'ledger:' . $row->id;

        // Asked first: the order's payment method may have changed since, which a repeat would refuse.
        if ($order === null || DB::table('afina_payments')->where(['provider' => self::SOURCE, 'connection_id' => '', 'remote_payment_id' => $reference])->exists()
            || $this->manual?->keepsOut((int) $row->id)) {
            return false;
        }

        $environment = CheckoutPayments::context($order)[0];
        $method = self::chosen($row) ?? $this->methodCode($order, strtolower(trim((string) $row->provider)));

        // A paid status is no money until a person says it was received.
        if ($this->manual !== null && $this->holdPaidFlags && ManualMoney::paidFlag($row)) {
            $this->manual->hold($row, $order, $environment, $method);

            return false;
        }

        $now = Carbon::now();
        $capturedAt = $row->captured_at === null ? $now : Carbon::parse($row->captured_at)->min($now);
        $metadata = OrderMapper::json($row->metadata ?? null);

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
                occurredAt: ManualMoney::occurredAt(is_string($metadata[ManualMoney::PAID_ON] ?? null) ? $metadata[ManualMoney::PAID_ON] : null, $capturedAt),
                actorId: ManualMoney::recordedBy($row),
                shopRecorded: true,
            );
        } catch (FinanceException|MoneyException $e) {
            // The row itself is wrong, so repeating would not help. What capture() refuses may be the setup: that is retried.
            $this->logger->warning('aFina cannot record a sCommerce payment: ' . $e->getMessage(), ['ledger_row' => (int) $row->id]);

            return false;
        }

        return DB::transaction(function () use ($capture, $row, $order, $environment, $method): bool {
            $result = $this->payments->capture($capture);
            $this->manual?->recorded($row, $order, $environment, $method, $result->paymentId);

            return !$result->duplicate();
        });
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
