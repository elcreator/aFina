<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;

/**
 * Adds up a period: per balance and currency the opening balance, the movements and the closing balance, with what
 * does not fit. It only reads, and it has no tolerance: a cent nobody explains is a difference.
 *
 * @phpstan-type Finding array{numbers: array<string, string>, hash: string, movements?: list<string>}
 */
final class SettlementReconciler
{
    /** No reading got the whole period after it ended. */
    public const PARTIAL = 'SETTLEMENT_PARTIAL';
    /** The provider did not tell the opening or the closing balance. */
    public const BALANCE_UNKNOWN = 'SETTLEMENT_BALANCE_UNKNOWN';
    /** Movements without fees and net: by how much they moved the balance is unknown. */
    public const MOVEMENT_UNKNOWN = 'SETTLEMENT_MOVEMENT_UNKNOWN';
    /** Opening balance and movements do not make the closing balance. */
    public const DIFFERENCE = 'SETTLEMENT_DIFFERENCE';
    /** The period does not begin with what the one before it ended with. */
    public const OPENING_GAP = 'SETTLEMENT_OPENING_GAP';
    /** Gross less fees is not the net the provider told. */
    public const NET_VARIANCE = 'SETTLEMENT_NET_VARIANCE';
    public const FEE_UNKNOWN = 'SETTLEMENT_FEE_UNKNOWN';
    /** A payout is not what the movements it carried add up to. */
    public const PAYOUT_VARIANCE = 'SETTLEMENT_PAYOUT_VARIANCE';
    /** A conversion or a move between balances lacks its other side, or the sides do not fit. */
    public const TRANSFER_OPEN = 'SETTLEMENT_TRANSFER_OPEN';
    /** A newer complete reading does not have the movement any more. It still counts. */
    public const NOT_LISTED = 'SETTLEMENT_NOT_LISTED';
    /** The provider reported a movement anew with other values. */
    public const CORRECTED = 'SETTLEMENT_CORRECTED';

    /** Ids an operator sees; the hash covers all of them. */
    private const SHOWN = 10;

    /** @internal for SettlementQueries */
    public function statement(DbConnection $db, object $period): SettlementStatement
    {
        [$whole, $lines, $import] = $this->reconcile($db, $period);
        $last = $this->lastImport($db, $period);
        $why = $this->why($last);

        return new SettlementStatement((string) $period->uuid, SettlementScope::ofRow($period), (string) $period->period_from, (string) $period->period_to, $import !== null,
            $import?->as_of, $last === null || $last->status === 'running' ? SettlementImporter::UNFINISHED : $last->problem,
            array_map(static fn (array $line) => $line['line'], $lines), self::numbers($whole), $why['reason'] ?? null, $why['note'] ?? null);
    }

    /**
     * @return array{0: array<string, Finding>, 1: list<array{line: SettlementLine, findings: array<string, Finding>}>, 2: object|null}
     *         findings about the whole period, its lines, the reading they are based on
     * @internal
     */
    public function reconcile(DbConnection $db, object $period): array
    {
        $import = $this->completeImport($db, (int) $period->id);
        $told = self::balances($import);
        $sums = [];
        $rows = $this->counted($db, $period)->groupBy('balance', 'currency', 'kind')->orderBy('kind')->select(['balance', 'currency', 'kind'])
            ->selectRaw('count(*) as n, sum(amount_minor) as amount, sum(fee_minor) as fee, sum(net_minor) as net, count(fee_minor) as fees, count(net_minor) as nets')->get();

        foreach ($rows as $row) {
            $sums["{$row->balance} {$row->currency}"][] = $row;
        }

        $keys = array_keys($told + $sums);
        sort($keys);
        $lines = [];

        foreach ($keys as $key) {
            [$balance, $currency] = explode(' ', $key);
            $lines[] = $this->line($db, $period, $import, $balance, $currency, $told[$key] ?? [], $sums[$key] ?? []);
        }

        $whole = match (true) {
            // Only a reason the source gave adds numbers, so a review of a source that gives none stays as it was.
            $import === null => self::finding([], self::PARTIAL, $this->why($this->lastImport($db, $period))),
            $lines === [] => self::finding([], self::BALANCE_UNKNOWN, []),
            default => [],
        };

        return [$whole, $lines, $import];
    }

    /**
     * The movements of a balance the newest complete reading left out although an older reading had them.
     * What was seen only later, in whatever reading, may have come after it.
     *
     * @internal
     */
    public function notListed(DbConnection $db, object $period, string $balance, string $currency): Builder
    {
        $import = $this->completeImport($db, (int) $period->id);
        $of = $this->counted($db, $period, $balance, $currency);

        // Without a complete reading nothing says that a movement is gone.
        return $import === null ? $of->whereRaw('1 = 0') : $of
            ->whereNotExists(static fn (Builder $q) => $q->from(SettlementQueries::SIGHTINGS)->whereColumn(SettlementQueries::SIGHTINGS . '.entry_id', SettlementQueries::ENTRIES . '.id')
                ->where(SettlementQueries::SIGHTINGS . '.import_id', $import->id))
            ->whereExists(static fn (Builder $q) => $q->from(SettlementQueries::SIGHTINGS)->whereColumn(SettlementQueries::SIGHTINGS . '.entry_id', SettlementQueries::ENTRIES . '.id')
                ->where(SettlementQueries::SIGHTINGS . '.as_of', '<', $import->as_of));
    }

    /**
     * @param array<string, mixed> $told
     * @param list<object> $sums by kind
     * @return array{line: SettlementLine, findings: array<string, Finding>}
     */
    private function line(DbConnection $db, object $period, ?object $import, string $balance, string $currency, array $told, array $sums): array
    {
        $money = static fn (int|string|null $minor): Money => new Money((int) $minor, $currency);
        $opening = isset($told['opening']) ? $money($told['opening']) : null;
        $closing = isset($told['closing']) ? $money($told['closing']) : null;
        $net = $fees = $unknownFees = $unknownMovements = 0;
        $totals = [];

        foreach ($sums as $sum) {
            $totals[(string) $sum->kind] = $money($sum->amount);
            $net += (int) $sum->net;
            // A fee booked by itself is the movement's own amount.
            $fees += (int) $sum->fee - ($sum->kind === SettlementEntry::FEE ? (int) $sum->amount : 0);
            $unknownFees += (int) $sum->n - (int) $sum->fees;
            $unknownMovements += (int) $sum->n - (int) $sum->nets;
        }

        $movements = $unknownMovements > 0 || $import === null ? null : $money($net);
        $difference = $opening === null || $closing === null || $movements === null ? null : $closing->subtract($opening)->subtract($movements);
        $of = fn (): Builder => $this->counted($db, $period, $balance, $currency);
        $findings = [];

        if ($import !== null && ($opening === null || $closing === null)) {
            $findings = self::finding($findings, self::BALANCE_UNKNOWN, ['opening' => self::text($opening), 'closing' => self::text($closing)]);
        }

        $findings = self::listed($findings, self::MOVEMENT_UNKNOWN, $of()->whereNull('net_minor'));

        if ($difference !== null && $difference->amount_minor !== 0) {
            $findings = self::finding($findings, self::DIFFERENCE, ['difference' => self::text($difference), 'opening' => self::text($opening), 'movements' => self::text($movements),
                'closing' => self::text($closing), 'calculated' => self::text($opening->add($movements))]);
        }

        $findings = $this->openingGap($db, $period, $balance, $currency, $opening, $findings);
        $findings = self::listed($findings, self::NET_VARIANCE, $of()->where('gap_minor', '<>', 0), 'gap_minor', $currency);
        $findings = self::listed($findings, self::FEE_UNKNOWN, $of()->whereNull('fee_minor')->whereNotNull('net_minor'), 'amount_minor - net_minor', $currency);
        $findings = $this->payouts($db, $period, $of(), $currency, $findings);
        $findings = $this->transfers($db, $period, $balance, $currency, $findings);
        $findings = self::listed($findings, self::NOT_LISTED, $this->notListed($db, $period, $balance, $currency), 'net_minor', $currency);
        $findings = self::listed($findings, self::CORRECTED, $of()->whereNotNull('corrected_revision'), 'corrected_revision');
        $state = match (true) {
            $difference === null => SettlementLine::UNKNOWN,
            $difference->amount_minor === 0 => SettlementLine::BALANCED,
            default => SettlementLine::DIFFERENCE,
        };

        return ['line' => new SettlementLine($balance, $currency, $state, $opening, $movements, $closing, $difference, $totals, $unknownFees > 0 ? null : $money($fees),
            $unknownFees, $unknownMovements, self::numbers($findings)), 'findings' => $findings];
    }

    /**
     * @param array<string, Finding> $findings
     * @return array<string, Finding>
     */
    private function openingGap(DbConnection $db, object $period, string $balance, string $currency, ?Money $opening, array $findings): array
    {
        $before = $opening === null ? [] : $db->table(SettlementQueries::PERIODS)->where(SettlementScope::ofRow($period)->toArray())
            ->where('period_to', $period->period_from)->orderBy('id')->pluck('id');

        foreach ($before as $id) {
            $closing = self::balances($this->completeImport($db, (int) $id))["{$balance} {$currency}"]['closing'] ?? null;

            if ($closing !== null && $closing !== $opening->amount_minor) {
                return self::finding($findings, self::OPENING_GAP, ['opening' => self::text($opening), 'closing_before' => self::text(new Money($closing, $currency))]);
            }
        }

        return $findings;
    }

    /**
     * Each payout whose movements are all reported, against their sum. They may have been posted long before it.
     *
     * @param array<string, Finding> $findings
     * @return array<string, Finding>
     */
    private function payouts(DbConnection $db, object $period, Builder $line, string $currency, array $findings): array
    {
        $paid = $line->where('kind', SettlementEntry::PAYOUT)->where('itemized', true)->whereNotNull('net_minor')->groupBy('payout_id')->orderBy('payout_id')
            ->selectRaw('payout_id, sum(net_minor) as net')->get();
        $wrong = [];

        foreach ($paid->chunk(500) as $payouts) {
            $carried = $this->inEffect($db, $period)->whereIn('payout_id', $payouts->pluck('payout_id')->all())->where('kind', '<>', SettlementEntry::PAYOUT)->groupBy('payout_id')
                ->selectRaw('payout_id, sum(net_minor) as net, count(*) as n, count(net_minor) as nets, min(currency) as low, max(currency) as high')->get()->keyBy('payout_id');

            foreach ($payouts as $payout) {
                $sum = $carried[$payout->payout_id] ?? null;
                $gap = (int) ($sum->net ?? 0) + (int) $payout->net;

                if ($sum !== null && ($sum->low !== $currency || $sum->high !== $currency)) {
                    $wrong[] = "{$payout->payout_id}: movements in another currency";
                } elseif ($sum !== null && (int) $sum->n !== (int) $sum->nets) {
                    $wrong[] = "{$payout->payout_id}: movements of unknown size";
                } elseif ($gap !== 0) {
                    $wrong[] = "{$payout->payout_id}: " . self::text(new Money($gap, $currency));
                }
            }
        }

        return self::these($findings, self::PAYOUT_VARIANCE, $wrong);
    }

    /**
     * Told at the side that gave the money, so each transfer opens one review.
     *
     * @param array<string, Finding> $findings
     * @return array<string, Finding>
     */
    private function transfers(DbConnection $db, object $period, string $balance, string $currency, array $findings): array
    {
        $movements = $this->counted($db, $period, $balance, $currency)->where('kind', SettlementEntry::CONVERSION)->whereNull('transfer_id')->orderBy('source_id')->pluck('source_id')->all();
        $open = array_map(static fn (mixed $id) => "{$id}: names no other side", $movements);
        $ids = $this->counted($db, $period, $balance, $currency)->whereNotNull('transfer_id')->distinct()->orderBy('transfer_id')->pluck('transfer_id');

        foreach ($ids->chunk(500) as $chunk) {
            $transfers = $this->inEffect($db, $period)->whereIn('transfer_id', $chunk->all())->orderBy('transfer_id')->orderBy('amount_minor')->orderBy('id')
                ->get(['source_id', 'transfer_id', 'balance', 'currency', 'posted_at', 'amount_minor'])->groupBy('transfer_id');

            foreach ($transfers as $id => $sides) {
                $first = $sides->first();

                if ($first->balance !== $balance || $first->currency !== $currency || $first->posted_at < $period->period_from || $first->posted_at >= $period->period_to) {
                    continue;
                }

                $sum = (int) $sides->sum(static fn (object $side): int => (int) $side->amount_minor);

                if ($sides->count() > 2) {
                    $open[] = "{$id}: {$sides->count()} sides instead of two";
                } elseif ((int) $first->amount_minor >= 0 || (int) $sides->last()->amount_minor <= 0) {
                    $open[] = "{$id}: one side only";
                } elseif ($sum !== 0 && $sides->pluck('currency')->unique()->count() === 1) {
                    $open[] = "{$id}: " . self::text(new Money($sum, $currency));
                } else {
                    continue;
                }

                array_push($movements, ...$sides->pluck('source_id')->all());
            }
        }

        return self::naming(self::these($findings, self::TRANSFER_OPEN, $open), self::TRANSFER_OPEN, $movements);
    }

    private function lastImport(DbConnection $db, object $period): ?object
    {
        return $db->table(SettlementQueries::IMPORTS)->where('period_id', $period->id)->orderByDesc('id')->first();
    }

    /** @return array<string, string|null> the reason a finished partial reading has from its source, and the note to it */
    private function why(?object $import): array
    {
        return $import === null || $import->status !== 'partial' || ($import->reason ?? null) === null ? [] : ['reason' => $import->reason, 'note' => $import->reason_note];
    }

    private function completeImport(DbConnection $db, int $periodId): ?object
    {
        return $db->table(SettlementQueries::IMPORTS)->where('period_id', $periodId)->where('status', 'complete')->orderByDesc('as_of')->orderByDesc('id')->first();
    }

    /** @return array<string, array<string, mixed>> by balance and currency */
    private static function balances(?object $import): array
    {
        $out = [];

        foreach (SettlementQueries::decode($import?->balances) as $row) {
            $out["{$row['balance']} {$row['currency']}"] = $row;
        }

        return $out;
    }

    private function inEffect(DbConnection $db, object $period): Builder
    {
        return $db->table(SettlementQueries::ENTRIES)->where(SettlementScope::ofRow($period)->toArray())->whereNotNull('current_revision')->where('withdrawn', false);
    }

    private function counted(DbConnection $db, object $period, ?string $balance = null, ?string $currency = null): Builder
    {
        return $this->inEffect($db, $period)->where('posted_at', '>=', $period->period_from)->where('posted_at', '<', $period->period_to)
            ->when($balance !== null, static fn (Builder $q) => $q->where('balance', $balance)->where('currency', $currency));
    }

    /**
     * @param array<string, Finding> $findings
     * @param string|null $number SQL of a number each movement has; with a currency it is shown as a sum
     * @return array<string, Finding>
     */
    private static function listed(array $findings, string $code, Builder $query, ?string $number = null, ?string $currency = null): array
    {
        $rows = $query->orderBy('source_id')->select('source_id')->selectRaw(($number ?? 'null') . ' as number')->get();
        $known = !$rows->contains(static fn (object $row) => $row->number === null);
        $sum = $currency !== null && $known ? self::text(new Money((int) $rows->sum(static fn (object $row): int => (int) $row->number), $currency)) : null;

        $ids = $rows->pluck('source_id')->all();

        return self::naming(self::these($findings, $code, $ids, ['sum' => $sum],
            $rows->map(static fn (object $row) => $row->number === null ? null : (string) $row->number)->all()), $code, $ids);
    }

    /**
     * Adds the first movements a finding is about, for the review to look up. They are not part of its hash.
     *
     * @param array<string, Finding> $findings
     * @param list<string> $movements
     * @return array<string, Finding>
     */
    private static function naming(array $findings, string $code, array $movements): array
    {
        if ($movements !== []) {
            $findings[$code]['movements'] = array_map(strval(...), array_slice($movements, 0, self::SHOWN));
        }

        return $findings;
    }

    /**
     * @param array<string, Finding> $findings
     * @param list<string> $items
     * @param array<string, string|null> $more
     * @param list<string|null> $numbers
     * @return array<string, Finding>
     */
    private static function these(array $findings, string $code, array $items, array $more = [], array $numbers = []): array
    {
        return $items === [] ? $findings : self::finding($findings, $code, ['count' => (string) count($items)] + $more
            + ['which' => implode(', ', array_slice($items, 0, self::SHOWN)) . (count($items) > self::SHOWN ? ', ...' : '')], [$items, $numbers]);
    }

    /**
     * @param array<string, Finding> $findings
     * @param array<string, string|null> $numbers
     * @param list<mixed> $all what the hash covers besides the numbers
     * @return array<string, Finding>
     */
    private static function finding(array $findings, string $code, array $numbers, array $all = []): array
    {
        $numbers = array_filter($numbers, static fn (?string $v) => $v !== null);
        $findings[$code] = ['numbers' => $numbers, 'hash' => Jcs::hash([$code, array_keys($numbers), array_values($numbers), $all])];

        return $findings;
    }

    /**
     * @param array<string, Finding> $findings
     * @return array<string, array<string, string>>
     */
    private static function numbers(array $findings): array
    {
        return array_map(static fn (array $finding) => $finding['numbers'], $findings);
    }

    private static function text(?Money $money): ?string
    {
        return $money === null ? null : $money->toDecimalString() . ' ' . $money->currency;
    }
}
