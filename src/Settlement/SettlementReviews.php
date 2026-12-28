<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Connections\ProviderZone;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
use Elcreator\aFina\Support\SiteDay;

/**
 * Review source `settlement`: one case per balance and currency of a period that does not add up or is not fully known.
 * It closes by itself once nothing is open, or by a named decision. The id is the review's own row: when the numbers
 * change the case is replaced, and a late decision closes nothing.
 */
final class SettlementReviews implements ResolvesWithAction
{
    public const KEY = 'settlement';

    /** The numbers are right as they are; the reason says why. */
    public const EXPLAIN = 'explain';
    /** The provider took the movements back: they do not count any more. */
    public const WITHDRAWN = 'withdrawn';
    /** The accountant settles it outside aFina. */
    public const EXTERNAL = 'external';

    /** No explanation makes these known. */
    private const UNKNOWN = [SettlementReconciler::PARTIAL, SettlementReconciler::BALANCE_UNKNOWN, SettlementReconciler::MOVEMENT_UNKNOWN, SettlementReconciler::FEE_UNKNOWN];

    public function __construct(private SettlementLedger $ledger, private ?Translator $translator = null)
    {
    }

    /**
     * @param list<string> $codes of the findings of one review
     * @return list<string>
     */
    public static function actionsOf(array $codes): array
    {
        return [...(array_diff($codes, self::UNKNOWN) === [] ? [] : [self::EXPLAIN]), ...(in_array(SettlementReconciler::NOT_LISTED, $codes, true) ? [self::WITHDRAWN] : []), self::EXTERNAL];
    }

    /** Whether a decision settles a finding of its review; one it does not settle opens a review of its own. */
    public static function covers(string $action, string $code): bool
    {
        return $action === self::EXTERNAL || ($action === self::EXPLAIN && !in_array($code, self::UNKNOWN, true));
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_settlement';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return !$this->installed() ? 0 : $this->query()->when($since !== null, static fn ($q) => RowTimes::since($q, SettlementQueries::REVIEWS, 'r.opened_at', $since))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        if (!$this->installed()) {
            return [];
        }

        $code = $filters['code'] ?? null;

        $rows = $this->query()->when($code !== null, static fn ($q) => $q->where('r.code', $code))
            ->orderBy('r.opened_at')->orderBy('r.id')->forPage(max(1, $page), self::PAGE_SIZE)->get()->all();
        $zones = ProviderZone::ofConnections(array_column($rows, 'connection_id'));

        return array_values(array_map(fn (object $row) => $this->item($row, $zones), $rows));
    }

    public function find(string $id): ?ReviewItem
    {
        $row = ctype_digit($id) && strlen($id) < 19 && $this->installed() ? $this->query()->where('r.id', (int) $id)->first() : null;

        return $row === null ? null : $this->item($row, ProviderZone::ofConnections([(string) $row->connection_id]));
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('A settlement review closes with one of its decisions, or once nothing in it is open.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->resolve($id, $actor, $reason);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        if (!ctype_digit($id) || strlen($id) > 18) {
            throw new ReviewException('The settlement review is unknown.');
        }

        $this->ledger->decide((int) $id, $action, $actor, $reason);
    }

    private function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable(SettlementQueries::REVIEWS);
    }

    private function query(): Builder
    {
        $schema = DB::connection()->getSchemaBuilder();
        $later = [...($schema->hasColumn(SettlementQueries::REVIEWS, 'opened_ts') ? ['r.opened_ts'] : []),
            ...($schema->hasColumns(SettlementQueries::PERIODS, ['day_zone', 'day_zone_from']) ? ['p.day_zone', 'p.day_zone_from'] : [])];

        return DB::table(SettlementQueries::REVIEWS . ' as r')->join(SettlementQueries::PERIODS . ' as p', 'p.id', '=', 'r.period_id')->whereNull('r.closed_at')
            ->select(['r.id', 'r.code', 'r.findings', 'r.opened_at', 'r.balance', 'r.currency', 'p.uuid', 'p.provider', 'p.environment', 'p.connection_id', 'p.account', 'p.period_from', 'p.period_to', ...$later]);
    }

    /** @param array<string, string> $zones of the providers, by connection id */
    private function item(object $row, array $zones): ReviewItem
    {
        $code = (string) $row->code;
        $findings = SettlementQueries::decode($row->findings);
        $details = ['provider' => $row->provider, 'environment' => $row->environment, 'account' => $row->account, 'from' => $row->period_from, 'to' => $row->period_to,
            'balance' => trim("{$row->balance} {$row->currency}")];

        foreach ($findings as $name => $finding) {
            foreach ($finding['numbers'] as $key => $value) {
                // The first finding is the title; of the others the numbers say which one they belong to.
                $details[$name === $code ? $key : strtolower(str_replace('SETTLEMENT_', '', (string) $name)) . ".{$key}"] = $value;
            }
        }

        if (count($findings) > 1) {
            $details = array_slice($details, 0, 6, true) + ['also' => implode(', ', array_slice(array_keys($findings), 1))] + $details;
        }

        $details += $this->conversionNumbers($row, $findings);
        $key = 'review_' . strtolower($code);
        $reason = $findings[$code]['numbers']['reason'] ?? null;
        // A partial reading whose source said why is named by that reason.
        $why = $code === SettlementReconciler::PARTIAL && in_array($reason, SettlementPage::REASONS, true) ? (string) $reason : null;

        return new ReviewItem(
            (string) $row->id,
            $code,
            "settlement:{$row->uuid}",
            RowTimes::told($row, 'opened_at'),
            $this->text($why === null ? $key : "{$key}_reason", ['provider' => (string) $row->provider, 'currency' => (string) $row->currency,
                'from' => SiteDay::of(new \DateTimeImmutable((string) $row->period_from), self::dayZone($row, $zones)), 'difference' => $findings[$code]['numbers']['difference'] ?? '', 'count' => $findings[$code]['numbers']['count'] ?? '',
                'reason' => $why === null ? '' : $this->text("settlement_reason_{$why}")]),
            $this->text($why === null ? "{$key}_remedy" : "{$key}_{$why}_remedy"),
            array_filter($details, static fn ($v) => $v !== null && $v !== ''),
            array_map($this->action(...), self::actionsOf(array_keys($findings))),
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
            pagedDetails: count($details) > ReviewItem::LIST_DETAILS,
        );
    }

    /**
     * The zone the title names the day in: the one the request named, else the one its connection works in, else the one
     * assumed when the period was first read. The period itself is not changed.
     *
     * @param array<string, string> $zones
     */
    private static function dayZone(object $row, array $zones): string
    {
        $kept = EventTime::isZone((string) ($row->day_zone ?? '')) ? (string) $row->day_zone : null;
        $named = $kept !== null && ($row->day_zone_from ?? null) === EventTime::RECORDED;

        return SettlementRequest::dayZone($named ? $kept : $zones[(string) $row->connection_id] ?? $kept, (string) $row->period_from);
    }

    /**
     * The numbers providers gave for the conversion of the movements in question, in words that cannot be read as a rate.
     *
     * @param array<string, array<string, mixed>> $findings
     * @return array<string, string>
     */
    private function conversionNumbers(object $row, array $findings): array
    {
        $ids = array_values(array_unique(array_merge(...array_values(array_map(static fn (array $f): array => $f['movements'] ?? [], $findings)))));
        $out = [];

        foreach ((new SettlementQueries())->named(SettlementScope::ofRow($row), $ids) as $record) {
            $entry = $record->entry;
            $given = $entry->conversionNumber;

            if ($given === null) {
                continue;
            }

            $text = match (true) {
                $entry->rate !== null => $this->text('settlement_number_with_rate', ['number' => $given->number, 'rate' => $entry->rate->text()]),
                $entry->original !== null => $this->text('settlement_number_no_rate', ['number' => $given->number]),
                default => $this->text('settlement_number_no_currency', ['number' => $given->number]),
            };
            $out['conversion_number.' . (count($out) + 1)] = implode('; ', array_filter([$text, $given->unit === null ? '' : $this->text("settlement_number_{$given->unit}"), $entry->sourceId]));
        }

        return $out;
    }

    private function action(string $action): ReviewAction
    {
        $label = 'aFina::global.review_settlement_' . $action;

        return new ReviewAction($action, $label, $action === self::EXPLAIN ? '' : $label . '_confirm');
    }

    /** @param array<string, string> $replace */
    private function text(string $key, array $replace = []): string
    {
        $full = 'aFina::global.' . $key;

        foreach ($this->translator === null ? [] : [null, 'en'] as $locale) {
            $text = $this->translator->get($full, $replace, $locale);

            if (is_string($text) && $text !== $full) {
                return $text;
            }
        }

        return implode(' ', [$key, ...array_values(array_filter($replace, static fn (string $v) => $v !== ''))]);
    }
}
