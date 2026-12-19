<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundOutcome;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\SCommerce\OrderMapper;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Payment\PaymentOperationRequest;
use Seiger\sCommerce\Payment\PaymentOperationResult;

/**
 * The delegated payment operations of AFinaPaymentMethod: the "Refund" button of the sCommerce
 * order screen runs PaymentRefunder, which holds the operation, the reservation and the recovery.
 *
 * sCommerce resolves the method by the order (`payment_info.method`), not by the ledger row, so
 * the row is checked here: it must be a capture aFina wrote for this order through a provider
 * connection (a gift card row or another method's row is refused). sCommerce's key changes with
 * every opened form; double refunds are prevented by aFina's reservation, not by that key.
 *
 * `succeeded` is returned only after the refund row is in the ledger (written here at once, and
 * again idempotently by the ledger consumer on PaymentRefunded); `pending` while the outcome is
 * open; `failed` only for a refusal before anything was sent or a definitive provider rejection.
 */
final class PaymentOperations
{
    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private PaymentRefunder $refunder,
        private SCommerceLedger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    /** Whether the row's provider declares refunds; inactive rows still refund what they took. */
    public function supportsRefund(string $identifier): bool
    {
        $parsed = CheckoutPayments::parse($identifier);

        if ($parsed === null) {
            return false;
        }

        try {
            $provider = $this->connections->getByPublicId($parsed[0])->provider();
        } catch (ConnectionException) {
            return false;
        }

        return $this->providers->has($provider) && $this->providers->manifest($provider)->supportsRefund();
    }

    public function run(PaymentOperationRequest $request): PaymentOperationResult
    {
        if ($request->action !== 'refund') {
            return self::failed('refund_refused_refund_unsupported');
        }

        $capture = $this->capture($request->order, $request->payment);

        if ($capture === null) {
            return self::failed('refund_refused_not_afina');
        }

        try {
            $money = SCommerceLedger::money((float) $request->amount, strtoupper($request->currency));
            $outcome = $this->refunder->refund(new RefundInstruction(
                $capture->payment_uuid,
                $money,
                $request->idempotencyKey,
                'manager:' . $request->actorId,
                $request->reason,
                $capture->provider_fact_id,
                CheckoutPayments::context($request->order)[0],
            ));
        } catch (RefundRefusedException $e) {
            return self::failed('refund_refused_' . $e->reason);
        } catch (MoneyException|\InvalidArgumentException) {
            return self::failed('refund_refused_invalid_amount');
        }

        return match ($outcome->status) {
            RefundStatus::CONFIRMED => $this->project($request, $outcome, $capture->payment_uuid),
            RefundStatus::FAILED => $outcome->errorCode === PaymentRefunder::RECORDED_ELSEWHERE
                ? self::failed('refund_failed_recorded_elsewhere') : self::failed('refund_failed', ['code' => (string) $outcome->errorCode]),
            RefundStatus::UNKNOWN => new PaymentOperationResult(PaymentOperationResult::PENDING, $outcome->providerRefundId,
                (string) __('aFina::global.' . ($outcome->errorCode === PaymentRefunder::RECORDED_ELSEWHERE ? 'refund_recorded_elsewhere' : 'refund_unknown'))),
            default => new PaymentOperationResult(PaymentOperationResult::PENDING, $outcome->providerRefundId, (string) __('aFina::global.refund_pending')),
        };
    }

    /**
     * Hundredths of a ledger row that refunds hold and the ledger does not show yet: sCommerce takes them off what it lets
     * a manager return. $exceptKey leaves out the request being repeated.
     */
    public function reservedRefundMinor(object $row, ?string $exceptKey = null): int
    {
        $ref = self::captureRef($row);

        if ($ref === '') {
            return 0;
        }

        $refunds = DB::table('afina_refunds as r')
            ->join('afina_transactions as t', 't.fact_id', '=', 'r.parent_fact_id')
            ->join('afina_payments as p', 'p.id', '=', 'r.payment_id')
            ->where('t.type', FactKind::CAPTURE->value)
            ->where('t.provider_fact_id', $ref)
            ->where('p.connection_id', '!=', '')
            ->where('p.commerce_source', OrderMapper::SOURCE)
            ->where('p.order_local_id', (string) $row->order_id)
            ->whereIn('r.status', RefundStatus::RESERVING)
            ->get(['r.amount_minor', 'r.currency', 'r.provider_refund_id', 'r.request_key', 't.provider', 't.environment'])
            ->filter(static fn (object $r) => $r->provider . '-' . $r->environment === (string) $row->provider
                && ($exceptKey === null || $r->request_key !== $exceptKey));
        $shown = DB::table('s_order_payments')->where('provider', (string) $row->provider)->where('kind', 'refund')
            ->whereIn('status', ['pending', 'refunded', 'partially_refunded'])
            ->whereIn('provider_ref', $refunds->pluck('provider_refund_id')->filter()->values()->all())->pluck('provider_ref')->all();

        return (int) $refunds->reject(static fn (object $r) => in_array((string) $r->provider_refund_id, $shown, true))
            ->sum(static fn (object $r) => SCommerceLedger::hundredths((int) $r->amount_minor, (string) $r->currency));
    }

    /** The confirmed refund as a ledger row now, as the contract of `succeeded` asks; if that fails, the consumer writes it later. */
    private function project(PaymentOperationRequest $request, RefundOutcome $outcome, string $paymentUuid): PaymentOperationResult
    {
        $row = $request->payment;
        $environment = CheckoutPayments::context($request->order)[0];
        $metadata = array_filter([
            'environment' => $environment,
            'afina_payment_id' => $paymentUuid,
            'afina_fact_id' => (string) DB::table('afina_refunds')->where('uuid', $outcome->refundId)->value('fact_id'),
            'afina_refund_id' => $outcome->refundId,
        ], static fn ($v) => $v !== '') + SCommerceLedger::orderScreenRequest($outcome->refundId);

        try {
            $this->ledger->refunded($request->order, new Money($outcome->amountMinor, $outcome->currency), (string) $row->provider,
                (string) $outcome->providerRefundId, (string) $row->provider_ref, $metadata);
        } catch (\Throwable $e) {
            $this->logger->warning('aFina could not write a confirmed refund to the sCommerce ledger yet; the ledger consumer will.', [
                'refund' => $outcome->refundId, 'error' => $e->getMessage()]);

            return new PaymentOperationResult(PaymentOperationResult::PENDING, $outcome->providerRefundId, (string) __('aFina::global.refund_ledger_pending'));
        }

        return new PaymentOperationResult(PaymentOperationResult::SUCCEEDED, $outcome->providerRefundId, '', ['afina_refund_id' => $outcome->refundId]);
    }

    /**
     * The aFina capture behind a ledger row of this order: written by the ledger consumer under
     * `<provider>-<environment>` with the provider fact id (plus `#<n>` for split allocations),
     * through a provider connection, never an internal source.
     */
    private function capture(Model $order, object $row): ?object
    {
        $ref = self::captureRef($row);

        if ($ref === '') {
            return null;
        }

        $candidates = DB::table('afina_transactions as t')
            ->join('afina_payments as p', 'p.id', '=', 't.payment_id')
            ->where('t.type', FactKind::CAPTURE->value)
            ->where('t.provider_fact_id', $ref)
            ->where('p.connection_id', '!=', '')
            ->where('p.commerce_source', OrderMapper::SOURCE)
            ->where('p.order_local_id', (string) $order->getKey())
            ->get(['t.provider_fact_id', 't.provider', 't.environment', 'p.uuid as payment_uuid']);

        foreach ($candidates as $capture) {
            try {
                $key = SCommerceLedger::provider((string) $capture->provider, (string) $capture->environment);
            } catch (\InvalidArgumentException) {
                continue;
            }

            if ($key === (string) $row->provider && $this->providers->has((string) $capture->provider)
                && !$this->providers->hasInternalSource((string) $capture->provider)) {
                return $capture;
            }
        }

        return null;
    }

    private static function captureRef(object $row): string
    {
        return (string) preg_replace('/#\d+$/D', '', trim((string) $row->provider_ref));
    }

    private static function failed(string $key, array $replace = []): PaymentOperationResult
    {
        return new PaymentOperationResult(PaymentOperationResult::FAILED, null, (string) __('aFina::global.' . $key, $replace));
    }
}
