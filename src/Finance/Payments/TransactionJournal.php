<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Finance\Data\FactKind;
use Illuminate\Support\Facades\DB;

/**
 * @internal The money journal (`afina_transactions`): one row per provider fact id and type within a provider
 * account and environment, whichever connection or payment brought it.
 */
final class TransactionJournal
{
    private const TABLE = 'afina_transactions';

    /**
     * The row journaled under the provider fact id and type in this provider account; null when none.
     * $lock reads the current row, not the transaction's snapshot, which may predate a concurrent writer's commit.
     */
    public static function find(string $provider, string $accountKey, string $environment, string $providerFactId, FactKind $type, bool $lock = false): ?object
    {
        $query = DB::table(self::TABLE)
            ->where('provider', $provider)
            ->where('account_key', $accountKey)
            ->where('environment', $environment)
            ->where('provider_fact_id', $providerFactId)
            ->where('type', $type->value);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /** The same, in the provider account of $payment; the row may belong to another payment. */
    public static function findFor(object $payment, string $providerFactId, FactKind $type, bool $lock = false): ?object
    {
        return self::find((string) $payment->provider, (string) $payment->account_key, (string) $payment->environment, $providerFactId, $type, $lock);
    }

    /**
     * Journals a row of $payment in its provider account.
     *
     * @param array<string, mixed> $row the columns the payment does not give, provider_fact_id included
     */
    public static function insert(object $payment, string $connectionId, FactKind $type, array $row): void
    {
        DB::table(self::TABLE)->insert([
            'payment_id' => $payment->id,
            'connection_id' => $connectionId,
            'provider' => $payment->provider,
            'account_key' => $payment->account_key,
            'environment' => $payment->environment,
            'type' => $type->value,
        ] + $row);
    }
}
