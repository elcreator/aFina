<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Seiger\sCommerce\Payment\LedgerConflictException;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentMethodResolver;

/**
 * The payment method row a ledger row belongs to. sCommerce after 1.4.2 offers *Refund* by this binding and no longer
 * by the order's method; an aFina row has the provider `<aFina provider>-<environment>`, which names no method, so
 * without the binding it has no *Refund*. sCommerce 1.4.2 knows no binding: everything here is then empty.
 *
 * The binding never picks the account to refund: PaymentOperations finds the payment by the ledger row. So any aFina
 * row of the payment's provider will do, the closest one first. A missing binding never holds a receipt back.
 */
final class LedgerMethods
{
    public function __construct(
        private SCommerceAdapter $adapter,
        private ConnectionRepository $connections,
        private CheckpointRepository $checkpoints,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public static function supported(): bool
    {
        return property_exists(LedgerEntry::class, 'methodKey') && property_exists(LedgerEntry::class, 'methodId');
    }

    /**
     * The method of a capture about to be recorded; empty when it is bound already, as sCommerce refuses another one.
     *
     * @return array{methodKey?: string, methodId?: int} named arguments of LedgerEntry
     */
    public function ofCapture(Model $order, string $paymentUuid, string $provider, string $providerRef): array
    {
        if (!self::supported()) {
            return [];
        }

        try {
            $row = (new PaymentFlow())->findByProviderRef($provider, $providerRef);

            return $row !== null && self::bound($row->metadata) ? [] : $this->ofPayment($order, $paymentUuid);
        } catch (\Throwable $e) {
            $this->logger->warning('aFina records a payment without its sCommerce method: the method could not be read.', [
                'order' => (string) $order->getKey(), 'exception' => $e::class]);

            return [];
        }
    }

    /**
     * The method of a checkout key, only when sCommerce itself would accept the pair.
     *
     * @return array{methodKey?: string, methodId?: int}
     */
    public static function named(string $key): array
    {
        if ($key === '' || !self::supported()) {
            return [];
        }

        $method = PaymentMethodResolver::forKey($key);

        return $method === null || $method->getId() < 1 ? [] : ['methodKey' => $key, 'methodId' => $method->getId()];
    }

    /**
     * Binds captures recorded before sCommerce had the binding, once, in pages; no amount or status changes.
     *
     * @return int rows bound
     */
    public function bindRecorded(int $limit = 200): int
    {
        if (!self::supported() || !(new PaymentFlow())->ledgerAvailable()) {
            return 0;
        }

        $scope = new CheckpointScope('scommerce.ledger-methods', 'ledger_row', source: OrderMapper::SOURCE);
        $after = (int) ($this->checkpoints->get($scope)->cursor['id'] ?? 0);
        $last = $after;
        $count = 0;

        foreach (DB::table('s_order_payments')->where('id', '>', $after)->orderBy('id')->limit(max(1, $limit))->get() as $row) {
            try {
                $count += $this->bind($row) ? 1 : 0;
            } catch (LedgerConflictException|\InvalidArgumentException $e) {
                // sCommerce refuses this row for good; it stays as it was.
                $this->logger->notice('aFina could not name the method of a sCommerce payment.', ['ledger_row' => (int) $row->id, 'exception' => $e::class]);
            } catch (\Throwable $e) {
                $this->logger->warning('aFina could not name the method of a sCommerce payment; the next scan retries it.', ['ledger_row' => (int) $row->id, 'exception' => $e::class]);

                break;
            }

            $last = (int) $row->id;
        }

        if ($last > $after) {
            $this->checkpoints->locked($scope, static fn (Checkpoint $current) => ['id' => max($last, (int) ($current->cursor['id'] ?? 0))]);
        }

        return $count;
    }

    private function bind(object $row): bool
    {
        $paymentUuid = OrderMapper::json($row->metadata)['afina_payment_id'] ?? null;

        if ($row->status !== 'captured' || $row->kind === 'refund' || !is_string($paymentUuid) || (string) $row->provider_ref === '' || self::bound($row->metadata)) {
            return false;
        }

        $order = $this->adapter->orders()->whereKey((int) $row->order_id)->first();
        $method = $order === null ? [] : $this->ofPayment($order, $paymentUuid);

        if ($method === []) {
            return false;
        }

        // The same entry again: sCommerce adds the binding to the row it finds.
        (new PaymentFlow())->record($order, new LedgerEntry((string) $row->kind, 'captured', PaymentFlow::toMinor($row->amount) / 100,
            (string) $row->currency, (string) $row->provider, (string) $row->provider_ref, ...$method));

        return true;
    }

    /** @return array{methodKey?: string, methodId?: int} */
    private function ofPayment(Model $order, string $paymentUuid): array
    {
        $payment = DB::table('afina_payments')->where('uuid', $paymentUuid)->first(['provider', 'connection_id', 'method_code']);

        // A gift card or another internal source refunds through its own package.
        if ($payment === null || (string) $payment->connection_id === '') {
            return [];
        }

        $own = trim((string) (OrderMapper::json($order->getAttributes()['payment_info'] ?? null)['method'] ?? ''));
        $ranked = [];

        foreach (DB::table('s_payment_methods')->where('name', CheckoutPayments::NAME)->orderBy('id')->pluck('identifier') as $identifier) {
            $parsed = CheckoutPayments::parse((string) $identifier);

            try {
                $connection = $parsed === null ? null : $this->connections->getByPublicId($parsed[0]);
            } catch (ConnectionException) {
                $connection = null;
            }

            if ($connection === null || $connection->provider() !== $payment->provider) {
                continue;
            }

            $key = CheckoutPayments::NAME . $identifier;
            $sameCode = $parsed[1] === $payment->method_code;
            $ranked[match (true) {
                $sameCode && $connection->id() === $payment->connection_id => 0,
                // A test order is paid through a test connection, but its method names the live one.
                $key === $own => 1,
                $sameCode => 2,
                default => 3,
            }][] = $key;
        }

        ksort($ranked);

        foreach (array_merge(...$ranked) as $key) {
            if (($method = self::named($key)) !== []) {
                return $method;
            }
        }

        return [];
    }

    private static function bound(mixed $metadata): bool
    {
        return isset(OrderMapper::json($metadata)['_ledger']['method_key']);
    }
}
