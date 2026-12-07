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
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Illuminate\Contracts\Config\Repository as Config;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Records each `PaymentCaptured` allocated to a sCommerce order as a `captured` row of the
 * sCommerce payments ledger, which derives the order payment status. Takes test and live
 * events: the ledger itself refuses an environment other than the order's.
 */
final class LedgerSubscriber implements EventSubscriberInterface
{
    public const ID = 'afina/scommerce/ledger.v1';

    /** Minimisation policy: the capture and its order link, no execution context or provider account. */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/payment_id', '/fact_id', '/provider', '/provider_ref', '/amount_minor', '/currency', '/captured_at',
            '/ledger_kind', '/method_code', '/environment',
            '/allocations/*/commerce_source', '/allocations/*/order_local_id', '/allocations/*/amount_minor'],
        'mask' => [],
    ];

    private const KINDS = ['deposit', 'final', 'manual'];

    /** Logged when a capture leaves the order paid above its cost, e.g. a late capture of an abandoned attempt. */
    public const OVERPAID = 'AFINA_SCOMMERCE_OVERPAID';

    public function __construct(private SCommerceAdapter $adapter, private SCommerceLedger $ledger, private LoggerInterface $logger = new NullLogger())
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function eventTypes(): array
    {
        return [PaymentCaptured::TYPE];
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

        if ($event->event_type !== PaymentCaptured::TYPE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        if (!isset($p['provider_ref'], $p['provider'], $p['currency'], $p['ledger_kind'], $p['environment'])) {
            return DeliveryOutcome::permanent('MINIMISATION_POLICY_MISSING: the view lacks the capture fields.', 'aFina::global.scommerce_minimisation_policy_missing', 'minimisation_policy_missing');
        }

        $allocations = array_values(array_filter((array) ($p['allocations'] ?? []), static fn ($a) => is_array($a)
            && ($a['commerce_source'] ?? null) === OrderMapper::SOURCE && (string) ($a['order_local_id'] ?? '') !== ''));

        if ($allocations === []) {
            return DeliveryOutcome::succeeded(['skipped' => 'no_scommerce_allocation']);
        }

        if (!in_array($p['ledger_kind'], self::KINDS, true)) {
            return DeliveryOutcome::permanent("UNSUPPORTED_KIND: ledger kind {$p['ledger_kind']}.", 'aFina::global.scommerce_ledger_rejected', 'unsupported_kind');
        }

        $recorded = [];

        foreach ($allocations as $index => $allocation) {
            $orderId = (string) $allocation['order_local_id'];
            $order = ctype_digit($orderId) ? $this->adapter->orders()->whereKey((int) $orderId)->first() : null;

            if ($order === null) {
                // The capture may arrive before the order is visible to this process.
                throw new RetryableIntegrationException("ORDER_NOT_FOUND: sCommerce order {$orderId}.");
            }

            $currency = strtoupper((string) $order->getAttribute('currency'));

            if ($currency !== $p['currency']) {
                return DeliveryOutcome::permanent("CURRENCY_MISMATCH: captured {$p['currency']}, order {$orderId} is in {$currency}.",
                    'aFina::global.scommerce_ledger_currency_mismatch', 'currency_mismatch');
            }

            if (CheckoutPayments::context($order)[0] !== $p['environment']) {
                return DeliveryOutcome::permanent("ENVIRONMENT_MISMATCH: a {$p['environment']} capture for order {$orderId}.",
                    'aFina::global.scommerce_ledger_rejected', 'environment_mismatch');
            }

            // Several allocations of one fact need distinct references in the ledger.
            $ref = count($allocations) > 1 ? $p['provider_ref'] . '#' . $index : (string) $p['provider_ref'];
            $at = Timestamp::parse((string) ($p['captured_at'] ?? ''));

            try {
                $written = $this->ledger->captured(
                    $order,
                    $p['ledger_kind'],
                    new Money((int) ($allocation['amount_minor'] ?? $p['amount_minor'] ?? 0), $p['currency']),
                    SCommerceLedger::provider((string) $p['provider'], (string) $p['environment']),
                    $ref,
                    array_filter([
                        'environment' => $p['environment'],
                        'afina_payment_id' => $p['payment_id'] ?? null,
                        'afina_fact_id' => $p['fact_id'] ?? null,
                        'method_code' => $p['method_code'] ?? null,
                    ], static fn ($v) => is_string($v) && $v !== ''),
                    $at,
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
}
