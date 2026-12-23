<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Events\PaymentRefunded;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Records each `PaymentCaptured` allocated to a sCommerce order as a `captured` row of the
 * sCommerce payments ledger, and each `PaymentRefunded` as a `refund` row linked to that capture
 * row; the ledger derives the order payment status (sCommerce: 6 refunded, 7 partially refunded).
 * Takes test and live events: the ledger itself refuses an environment other than the order's.
 */
final class LedgerSubscriber implements EventSubscriberInterface
{
    public const ID = 'afina/scommerce/ledger.v1';

    /** Minimisation policy: the money movement, its order link and treatment, no execution context, provider account or reason. */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/payment_id', '/fact_id', '/provider', '/provider_ref', '/amount_minor', '/currency', '/captured_at',
            '/ledger_kind', '/method_code', '/environment', '/refund_id', '/parent_provider_ref', '/refunded_at',
            '/allocations/*/commerce_source', '/allocations/*/order_local_id', '/allocations/*/amount_minor',
            '/treatment/role', '/treatment/voucher_treatment', '/treatment/movement_ref'],
        'mask' => [],
    ];

    private const KINDS = ['deposit', 'final', 'manual'];

    /** Logged when a capture leaves the order paid above its cost, e.g. a late capture of an abandoned attempt. */
    public const OVERPAID = 'AFINA_SCOMMERCE_OVERPAID';

    public function __construct(private SCommerceAdapter $adapter, private SCommerceLedger $ledger, private LoggerInterface $logger = new NullLogger(), private ?LedgerMethods $methods = null)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function eventTypes(): array
    {
        return [PaymentCaptured::TYPE, PaymentRefunded::TYPE];
    }

    /** Subscribes for every environment and installs the policy unless the operator configured one for this id. */
    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        self::installPolicy($config);
        $registry->register($this, '', SubscriptionRegistry::ALL);
    }

    public static function installPolicy(Config $config): void
    {
        // The whole map is written: consumer ids contain dots and slashes, which config keys would split.
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[self::ID])) {
            $recipients[self::ID] = self::MINIMISATION;
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $p = $event->payload;

        if ($event->event_type === PaymentRefunded::TYPE) {
            return $this->refunded($p);
        }

        if ($event->event_type !== PaymentCaptured::TYPE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        if (!isset($p['provider_ref'], $p['provider'], $p['currency'], $p['ledger_kind'], $p['environment'])) {
            return self::policyMissing('capture');
        }

        // Its ledger row is what the capture was made from; a second row would pay the order twice.
        if ($p['provider'] === ShopPayments::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'shop_payment']);
        }

        $allocations = self::allocations($p);

        if ($allocations === []) {
            return DeliveryOutcome::succeeded(['skipped' => 'no_scommerce_allocation']);
        }

        if (!in_array($p['ledger_kind'], self::KINDS, true)) {
            return DeliveryOutcome::permanent("UNSUPPORTED_KIND: ledger kind {$p['ledger_kind']}.", 'aFina::global.scommerce_ledger_rejected', 'unsupported_kind');
        }

        $recorded = [];

        foreach ($allocations as $index => $allocation) {
            $order = $this->order($allocation, $p, 'capture');

            if ($order instanceof DeliveryOutcome) {
                return $order;
            }

            $orderId = (string) $allocation['order_local_id'];
            $ref = self::ref((string) $p['provider_ref'], $index, count($allocations));
            $at = Timestamp::parse((string) ($p['captured_at'] ?? ''));

            try {
                $provider = SCommerceLedger::provider((string) $p['provider'], (string) $p['environment']);
                $written = $this->ledger->captured(
                    $order,
                    $p['ledger_kind'],
                    new Money((int) ($allocation['amount_minor'] ?? $p['amount_minor'] ?? 0), $p['currency']),
                    $provider,
                    $ref,
                    self::metadata($p, ['method_code' => $p['method_code'] ?? null, 'treatment_role' => $p['treatment']['role'] ?? null,
                        'voucher_treatment' => $p['treatment']['voucher_treatment'] ?? null, 'treatment_movement' => $p['treatment']['movement_ref'] ?? null]),
                    $at,
                    $this->methods?->ofCapture($order, (string) ($p['payment_id'] ?? ''), $provider, $ref) ?? [],
                );
            } catch (\Seiger\sCommerce\Payment\LedgerConflictException $e) {
                return DeliveryOutcome::permanent('LEDGER_CONFLICT: ' . $e->getMessage(), 'aFina::global.scommerce_ledger_conflict', 'ledger_conflict');
            } catch (\InvalidArgumentException|MoneyException $e) {
                return DeliveryOutcome::permanent('LEDGER_REJECTED: ' . $e->getMessage(), 'aFina::global.scommerce_ledger_rejected', 'ledger_rejected');
            }

            // Recorded, not refused: the money was received. A manager refunds the surplus.
            if ($written['created'] && $written['overpaid_minor'] > 0) {
                $this->logger->warning('aFina recorded a capture that overpays a sCommerce order.', [
                    'code' => self::OVERPAID, 'order' => $orderId, 'provider_ref' => $ref, 'overpaid' => $written['overpaid_minor']]);
            }

            $recorded[] = ['order' => $orderId, 'created' => $written['created']] + ($written['overpaid_minor'] > 0 ? ['overpaid_minor' => $written['overpaid_minor']] : []);
        }

        return DeliveryOutcome::succeeded(['ledger' => $recorded]);
    }

    /** A refund row per allocation, after the capture row it returns; a bridge that already wrote it gets no second one. */
    private function refunded(array $p): DeliveryOutcome
    {
        if (!isset($p['provider_ref'], $p['parent_provider_ref'], $p['provider'], $p['currency'], $p['environment'])) {
            return self::policyMissing('refund');
        }

        // The shop's own refund row is what the refund was made from; a second would refund the order twice.
        if ($p['provider'] === ShopPayments::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'shop_refund']);
        }

        $allocations = self::allocations($p);

        if ($allocations === []) {
            return DeliveryOutcome::succeeded(['skipped' => 'no_scommerce_allocation']);
        }

        if (count($allocations) > 1) {
            // Finance refunds one order's capture; a split refund has no single ledger reference the order screen could match.
            return DeliveryOutcome::permanent('LEDGER_REJECTED: a refund split over several allocations is not supported.',
                'aFina::global.scommerce_ledger_rejected', 'ledger_rejected');
        }

        $recorded = [];

        foreach ($allocations as $index => $allocation) {
            $order = $this->order($allocation, $p, 'refund');

            if ($order instanceof DeliveryOutcome) {
                return $order;
            }

            $orderId = (string) $allocation['order_local_id'];
            $parent = self::ref((string) $p['parent_provider_ref'], $index, count($allocations));

            try {
                $provider = SCommerceLedger::provider((string) $p['provider'], (string) $p['environment']);

                if (!$this->ledger->has($provider, $parent)) {
                    // Deliveries keep the order of a payment, so the capture row is only late, e.g. a replay.
                    throw new RetryableIntegrationException("PARENT_NOT_FOUND: capture {$parent} of order {$orderId} is not in the ledger yet.");
                }

                $written = $this->ledger->refunded(
                    $order,
                    new Money((int) ($allocation['amount_minor'] ?? $p['amount_minor'] ?? 0), $p['currency']),
                    $provider,
                    self::ref((string) $p['provider_ref'], $index, count($allocations)),
                    $parent,
                    self::metadata($p, ['afina_refund_id' => $p['refund_id'] ?? null] + SCommerceLedger::orderScreenRequest(isset($p['refund_id']) ? (string) $p['refund_id'] : null)),
                );
            } catch (\Seiger\sCommerce\Payment\LedgerConflictException $e) {
                return DeliveryOutcome::permanent('LEDGER_CONFLICT: ' . $e->getMessage(), 'aFina::global.scommerce_ledger_conflict', 'ledger_conflict');
            } catch (\InvalidArgumentException|MoneyException $e) {
                return DeliveryOutcome::permanent('LEDGER_REJECTED: ' . $e->getMessage(), 'aFina::global.scommerce_ledger_rejected', 'ledger_rejected');
            }

            $recorded[] = ['order' => $orderId, 'created' => $written['created']];
        }

        return DeliveryOutcome::succeeded(['ledger' => $recorded]);
    }

    /** The order of an allocation in the event's currency and environment, or why it cannot take the row. */
    private function order(array $allocation, array $p, string $what): Model|DeliveryOutcome
    {
        $orderId = (string) $allocation['order_local_id'];
        $order = ctype_digit($orderId) ? $this->adapter->orders()->whereKey((int) $orderId)->first() : null;

        if ($order === null) {
            // The event may arrive before the order is visible to this process.
            throw new RetryableIntegrationException("ORDER_NOT_FOUND: sCommerce order {$orderId}.");
        }

        $currency = strtoupper((string) $order->getAttribute('currency'));

        if ($currency !== $p['currency']) {
            return DeliveryOutcome::permanent("CURRENCY_MISMATCH: {$what} in {$p['currency']}, order {$orderId} is in {$currency}.",
                'aFina::global.scommerce_ledger_currency_mismatch', 'currency_mismatch');
        }

        if (CheckoutPayments::context($order)[0] !== $p['environment']) {
            return DeliveryOutcome::permanent("ENVIRONMENT_MISMATCH: a {$p['environment']} {$what} for order {$orderId}.",
                'aFina::global.scommerce_ledger_rejected', 'environment_mismatch');
        }

        return $order;
    }

    /** @return list<array<string, mixed>> */
    private static function allocations(array $p): array
    {
        return array_values(array_filter((array) ($p['allocations'] ?? []), static fn ($a) => is_array($a)
            && ($a['commerce_source'] ?? null) === OrderMapper::SOURCE && (string) ($a['order_local_id'] ?? '') !== ''));
    }

    /** Several allocations of one fact need distinct references in the ledger. */
    private static function ref(string $ref, int $index, int $count): string
    {
        return $count > 1 ? $ref . '#' . $index : $ref;
    }

    /** @return array<string, string> */
    private static function metadata(array $p, array $extra): array
    {
        return array_filter([
            'environment' => $p['environment'],
            'afina_payment_id' => $p['payment_id'] ?? null,
            'afina_fact_id' => $p['fact_id'] ?? null,
        ] + $extra, static fn ($v) => is_string($v) && $v !== '');
    }

    private static function policyMissing(string $what): DeliveryOutcome
    {
        return DeliveryOutcome::permanent("MINIMISATION_POLICY_MISSING: the view lacks the {$what} fields.", 'aFina::global.scommerce_minimisation_policy_missing', 'minimisation_policy_missing');
    }
}
