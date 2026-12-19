<?php

namespace Elcreator\aFina\ServicePeriods;

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\LegalDocument;

/**
 * The recorded service periods as a table for the accountant: one row per interval sold, ended or credited, as its
 * source stated it. It spreads no amount over months. An unknown fact is written as `unknown`; an id, a reason or a
 * detail of the proration that nobody gave stays empty.
 */
final class ServicePeriodExport
{
    public const COLUMNS = ['period', 'kind', 'reason', 'original', 'subscription', 'billing_period', 'order', 'line', 'start', 'end', 'end_included', 'time_zone',
        'first_day', 'last_day', 'amount', 'currency', 'amount_includes_tax', 'proration', 'part', 'whole', 'full_price', 'proof', 'documents', 'connection', 'environment'];

    private const INCOMPLETE = 'The export could not be written in full.';

    public function __construct(private ServicePeriodQueries $queries, private DocumentQueries $documents)
    {
    }

    /**
     * See ServicePeriodQueries::between().
     *
     * @return \Generator<int, array<string, string>> rows by COLUMNS
     */
    public function rows(string $environment, ?string $from = null, ?string $to = null): \Generator
    {
        foreach ($this->queries->between($environment, $from, $to) as $record) {
            $p = $record->period;
            $open = $p->end === ServicePeriod::OPEN;
            $or = static fn (?string $v): string => $v ?? ServicePeriod::UNKNOWN;
            $flag = static fn (?bool $v): string => $v === null ? ServicePeriod::UNKNOWN : ($v ? 'yes' : 'no');

            yield array_combine(self::COLUMNS, [
                $p->key(), $p->kind, (string) $p->reason, $p->original ?? (in_array('original', $p->unknowns(), true) ? ServicePeriod::UNKNOWN : ''),
                (string) $p->subscriptionId, (string) $p->billingPeriodId,
                $record->order === null ? '' : implode(':', $record->order->toArray()), (string) $p->line,
                $or($p->start), $or($p->end), $open ? '' : $flag($p->endIncluded), $or($p->timeZone),
                $or($p->firstDay()), $open ? ServicePeriod::OPEN : $or($p->lastDay()),
                $or($p->amount?->toDecimalString()), (string) $p->currency(), $flag($p->amountIncludesTax),
                $or($p->proration?->method), (string) $p->proration?->part, (string) $p->proration?->whole, (string) $p->proration?->full?->toDecimalString(),
                (string) $p->proration?->reference, $record->order === null ? '' : $this->numbers($environment, $record->order), $record->connectionId, $record->environment,
            ]);
        }
    }

    /**
     * Writes the rows as CSV with a header line, UTF-8.
     *
     * @param resource $stream
     * @return int the number of entries
     * @throws \RuntimeException when not everything could be written: what is there is no export
     */
    public function csv($stream, string $environment, ?string $from = null, ?string $to = null): int
    {
        $count = 0;
        self::write($stream, self::COLUMNS);

        foreach ($this->rows($environment, $from, $to) as $row) {
            foreach ($row as $column => $value) {
                // A spreadsheet runs a text that starts like a formula. Amounts are ours and may be negative.
                $row[$column] = !in_array($column, ['amount', 'full_price'], true) && preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
            }

            self::write($stream, $row);
            $count++;
        }

        if (!fflush($stream)) {
            throw new \RuntimeException(self::INCOMPLETE);
        }

        return $count;
    }

    /**
     * fputcsv() on the target tells of no line that was written in part, so the line is made first.
     *
     * @param resource $stream
     * @param array<array-key, string> $fields
     */
    private static function write($stream, array $fields): void
    {
        $memory = fopen('php://memory', 'w+');
        fputcsv($memory, $fields, ',', '"', '');
        rewind($memory);
        $line = (string) stream_get_contents($memory);
        fclose($memory);

        if (@fwrite($stream, $line) !== strlen($line)) {
            throw new \RuntimeException(self::INCOMPLETE);
        }
    }

    /** Kind and legal number of the documents of the order, oldest first. Their dates are in the document register. */
    private function numbers(string $environment, Subject $order): string
    {
        $documents = $this->documents->forOrder($order->entityId, $environment, $order->source, $order->entityType, DocumentQueries::MAX_LIMIT);

        return implode(' ', array_map(static fn (LegalDocument $d) => $d->kind . ':' . ($d->number ?? ServicePeriod::UNKNOWN), array_reverse($documents)));
    }
}
