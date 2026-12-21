<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Events\Money;

/**
 * Reads a period of an account page by page and records it. Read a period as often as needed: what is known already
 * changes nothing. Call it outside a transaction, since it waits for the provider.
 */
final class SettlementImporter
{
    /** A page said that something of it is missing. */
    public const CUT_SHORT = 'cut_short';
    /** The provider's data did not reach the end of the period yet. */
    public const NOT_FINAL = 'not_final';
    /** More pages than allowed, or a page that leads back to one already read. */
    public const ENDLESS = 'endless';
    /** The source threw. */
    public const FAILED = 'failed';
    /** It was stopped, or is still running. */
    public const UNFINISHED = 'unfinished';

    public function __construct(private SettlementSources $sources, private SettlementLedger $ledger, private SettlementQueries $queries)
    {
    }

    /**
     * @throws SettlementException no package reports for this provider, or it told two balances for one
     * @throws \Throwable what the source threw; the pages before it stay recorded and the reading is partial
     */
    public function import(SettlementScope $scope, \DateTimeInterface|string $from, \DateTimeInterface|string $to, int $maxPages = 2000): SettlementStatement
    {
        $request = new SettlementRequest($scope, $from, $to);
        $source = $this->sources->get($scope->provider) ?? throw new SettlementException("No package reports the settlements of {$scope->provider}.");
        $import = $this->ledger->begin($request);
        $problem = self::FAILED;
        $balances = [];
        $read = [];

        try {
            for ($pages = 1; ; $pages++) {
                $page = $source->movements($request);
                $this->ledger->store($import, $page);

                foreach ($page->balances as $balance) {
                    $balances = self::told($balances, $balance);
                }

                if (!$page->complete || $page->next === null) {
                    $problem = $page->complete ? null : self::CUT_SHORT;
                    break;
                }

                $read[] = $request->cursor;

                if ($pages >= $maxPages || in_array($page->next, $read, true)) {
                    $problem = self::ENDLESS;
                    break;
                }

                $request = $request->at($page->next);
            }
        } finally {
            $this->ledger->finish($import, $problem, array_values($balances));
        }

        return $this->queries->statement($request) ?? throw new SettlementException('The period is not recorded.');
    }

    /**
     * @param array<string, array<string, int|string>> $balances
     * @return array<string, array<string, int|string>>
     */
    private static function told(array $balances, SettlementBalance $balance): array
    {
        $key = "{$balance->balance} {$balance->currency}";
        $known = $balances[$key] ?? ['balance' => $balance->balance, 'currency' => $balance->currency];

        foreach (['opening' => $balance->opening, 'closing' => $balance->closing] as $side => $money) {
            if (!$money instanceof Money) {
                continue;
            }

            if (isset($known[$side]) && $known[$side] !== $money->amount_minor) {
                throw new SettlementException("One report told two {$side} balances in {$balance->currency}.");
            }

            $known[$side] = $money->amount_minor;
        }

        $balances[$key] = $known;

        return $balances;
    }
}
