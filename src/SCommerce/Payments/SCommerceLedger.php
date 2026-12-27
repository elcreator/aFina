<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;

/**
 * Writes aFina payments into the sCommerce payments ledger through `PaymentFlow`, which
 * deduplicates by `(provider, providerRef)` and derives the order payment status.
 *
 * Provider namespace is `<aFina provider>-<environment>`; each capture is a `captured` row keyed
 * by the provider fact id, each refund a `refund` row keyed by the provider refund id. Opened payments write no row: a `pending` row counts as allocated
 * money in sCommerce, so an abandoned attempt would block paying with another method.
 */
final class SCommerceLedger
{
    /** PaymentFlow limit for the provider key. */
    public const PROVIDER_MAX = 32;

    /** @throws \InvalidArgumentException when the key would not fit the ledger */
    public static function provider(string $provider, string $environment): string
    {
        $key = $provider . '-' . $environment;

        if (strlen($key) > self::PROVIDER_MAX || !preg_match('/^[a-z0-9][a-z0-9_.:-]*$/D', $key)) {
            throw new \InvalidArgumentException("Ledger provider key {$key} is longer than " . self::PROVIDER_MAX . ' characters or not a lowercase key.');
        }

        return $key;
    }

    /**
     * The ledger keeps decimals with two places; a currency with more places must have zeros there.
     *
     * @throws MoneyException
     */
    public static function amount(Money $money): float
    {
        $decimal = $money->toDecimalString();

        if (CurrencyTable::exponent($money->currency) > 2 && !preg_match('/\.\d{2}0+$/D', $decimal)) {
            throw new MoneyException('The amount has more than two decimals, which the sCommerce ledger cannot hold.');
        }

        return (float) $decimal;
    }

    /** Minor units as the ledger counts them, in hundredths; part of one counts as a whole. */
    public static function hundredths(int $minor, string $currency): int
    {
        $exponent = CurrencyTable::exponent($currency) ?? 2;

        return $exponent <= 2 ? $minor * 10 ** (2 - $exponent) : (int) ceil($minor / 10 ** ($exponent - 2));
    }

    /** sCommerce request amounts are decimals with two places. */
    public static function money(float|int|string $amount, string $currency): Money
    {
        $minor = PaymentFlow::toMinor(is_string($amount) ? $amount : sprintf('%.2F', $amount));

        if ($minor <= 0) {
            throw new MoneyException('A payment needs a positive amount.');
        }

        return Money::fromDecimalString(intdiv($minor, 100) . '.' . str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT), $currency);
    }

    /**
     * @param array<string, scalar> $metadata no personal data
     * @param \DateTimeImmutable|null $occurredAt in any zone: sCommerce keeps and shows the clock time it is given as the website's
     * @param array{methodKey?: string, methodId?: int} $method LedgerMethods; empty for sCommerce 1.4.2
     * @return array{created: bool, overpaid_minor: int} overpaid in ledger hundredths: received money above the order cost
     */
    public function captured(Model $order, string $kind, Money $money, string $provider, string $providerRef, array $metadata, ?\DateTimeImmutable $occurredAt = null, array $method = []): array
    {
        $flow = new PaymentFlow();
        $result = $flow->record($order, new LedgerEntry($kind, 'captured', self::amount($money), $money->currency, $provider, $providerRef, null, $metadata,
            $occurredAt?->setTimezone(new \DateTimeZone(SiteDay::zone())), ...$method));

        return ['created' => $result->created, 'overpaid_minor' => $flow->summary($order)->overpaidMinor()];
    }

    /**
     * A `refund` row keyed by the provider refund id, linked to the capture row it returns. The bridge
     * (right after the provider confirmed) and the ledger consumer (on PaymentRefunded) both write it
     * with the same values, so the second finds it and adds nothing.
     *
     * @param array<string, scalar> $metadata no personal data
     * @return array{created: bool}
     */
    public function refunded(Model $order, Money $money, string $provider, string $refundRef, string $parentRef, array $metadata): array
    {
        $result = (new PaymentFlow())->recordRefunded($order, self::amount($money), $money->currency, $provider, $refundRef, $parentRef, $metadata);

        return ['created' => $result->created];
    }

    /**
     * Key and reason of a refund started on the order screen: sCommerce knows a form sent again by the two in the refund
     * row. Empty for any other refund, whose reason stays in aFina.
     *
     * @return array{operation_key?: string, reason?: string}
     */
    public static function orderScreenRequest(?string $refundUuid): array
    {
        $refund = $refundUuid === null ? null : DB::table('afina_refunds')->where('uuid', $refundUuid)->first(['request_key', 'reason']);

        if ($refund === null || preg_match('~\Arefund/\d+/\d+/~', (string) $refund->request_key) !== 1) {
            return [];
        }

        return ['operation_key' => (string) $refund->request_key] + ((string) $refund->reason === '' ? [] : ['reason' => (string) $refund->reason]);
    }

    public function has(string $provider, string $providerRef): bool
    {
        return (new PaymentFlow())->findByProviderRef($provider, $providerRef) !== null;
    }
}
