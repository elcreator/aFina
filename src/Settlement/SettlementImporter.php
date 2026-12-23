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
     * @param int $maxPages read by this call
     * @param bool $resume go on where the newest reading of the period stopped, when it did before its last page: a
     *        source that threw, a page that was incomplete (read again) or a process that was killed. The pages it read
     *        are not asked for again. Without such a reading the period is read from the start
     * @throws SettlementException no package reports for this provider, or it told two balances for one
     * @throws \Throwable what the source threw; the pages before it stay recorded and the reading is partial
     */
    public function import(SettlementScope $scope, \DateTimeInterface|string $from, \DateTimeInterface|string $to, int $maxPages = 2000, bool $resume = false): SettlementStatement
    {
        $request = new SettlementRequest($scope, $from, $to);
        $source = $this->sources->get($scope->provider) ?? throw new SettlementException("No package reports the settlements of {$scope->provider}.");
        $import = $this->ledger->begin($request, $resume);
        $problem = self::FAILED;
        $reason = $note = null;
        $balances = [];
        $read = [];

        if ($resume) {
            $at = $this->ledger->position($import);
            $request = $request->at($at['cursor']);

            foreach ($at['balances'] as $known) {
                $balances["{$known['balance']} {$known['currency']}"] = $known;
            }

            // A circle may take more pages than one call reads.
            $read = $at['read'];
        }

        try {
            for ($pages = 1; ; $pages++) {
                $page = $source->movements($request);
                $told = $balances;

                // An incomplete page is read again: its provisional balances neither count nor clash with the known ones.
                foreach ($page->complete ? $page->balances : [] as $balance) {
                    $told = self::told($told, $balance);
                }

                // An incomplete page is read again; the last one, and one that leads back to a page read already, leave nothing to go on with.
                $here = self::key($request->cursor);
                $loops = $page->complete && $page->next !== null && in_array(self::key($page->next), [...$read, $here], true);
                $this->ledger->store($import, $page, $loops ? null : ($page->complete ? $page->next : $request->cursor), array_values($told), $here);
                $balances = $told;

                if (!$page->complete || $page->next === null) {
                    $problem = $page->complete ? null : self::CUT_SHORT;
                    [$reason, $note] = [$page->reason, $page->note];
                    break;
                }

                $read[] = $here;

                if ($pages >= $maxPages || $loops) {
                    $problem = self::ENDLESS;
                    break;
                }

                $request = $request->at($page->next);
            }
        } finally {
            $this->ledger->finish($import, $problem, array_values($balances), $reason, $note);
        }

        return $this->queries->statement($request) ?? throw new SettlementException('The period is not recorded.');
    }

    /**
     * A short key of a cursor: two cursors that are the same after a round trip through JSON have the same one.
     *
     * @param array<string, mixed> $cursor
     */
    private static function key(array $cursor): string
    {
        return substr(hash('sha256', json_encode($cursor, JSON_THROW_ON_ERROR)), 0, 16);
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
