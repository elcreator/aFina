<?php

namespace Elcreator\aFina\Fx;

use Carbon\Carbon;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Review source `fx`: missing exchange rates, reports that contradict recorded ones and differences nothing explains.
 * Every case closes by a named decision only. The id is the review's own row, which keeps the numbers the operator
 * saw: when they change, the review is replaced and a late decision closes nothing.
 */
final class FxReviews implements ResolvesWithActionInputs
{
    public const KEY = 'fx';

    /** Enter the missing rate. */
    public const APPROVE_RATE = 'approve_rate';
    /** The contradicting report is right: it takes effect. */
    public const ACCEPT_CHANGE = 'accept_change';
    /** What was recorded stays. */
    public const KEEP_RECORDED = 'keep_recorded';
    /** The numbers are right as they are; the reason says why. */
    public const EXPLAIN = 'explain';
    /** The accountant settles it outside aFina: no package posts this entry. */
    public const EXTERNAL = FxRecord::EXTERNAL;

    public function __construct(private FxRegistry $registry, private FxQueries $queries, private ?Translator $translator = null)
    {
    }

    /** @return list<string> */
    public static function actionsOf(string $code): array
    {
        return match ($code) {
            FxFindings::RATE_MISSING => [self::APPROVE_RATE, self::EXTERNAL],
            FxFindings::RATE_CHANGED => [self::ACCEPT_CHANGE, self::KEEP_RECORDED],
            // No explanation makes the difference known.
            FxFindings::SETTLED_CURRENCY => [self::EXTERNAL],
            default => [self::EXPLAIN, self::EXTERNAL],
        };
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_fx';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return !$this->installed() ? 0 : $this->query()->when($since !== null, static fn ($q) => $q->where('r.opened_at', '>=', Carbon::instance($since)))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        if (!$this->installed()) {
            return [];
        }

        $code = $filters['code'] ?? null;
        $rows = $this->query()->when($code !== null, static fn ($q) => $q->where('r.code', $code))->orderBy('r.opened_at')->orderBy('r.id')
            ->forPage(max(1, $page), self::PAGE_SIZE)->get()->all();

        return array_map($this->item(...), $rows);
    }

    public function find(string $id): ?ReviewItem
    {
        $row = ctype_digit($id) && strlen($id) < 19 && $this->installed() ? $this->query()->where('r.id', (int) $id)->first() : null;

        return $row === null ? null : $this->item($row);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('An exchange-rate review closes with one of its decisions only.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->resolve($id, $actor, $reason);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $this->resolveWithInputs($id, $action, $actor, $reason, []);
    }

    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        $review = $this->find($id) ?? throw new ReviewException('The exchange-rate review is unknown, closed or replaced by a newer one.');

        try {
            $this->registry->decide((int) $id, $action, $actor, $reason, $action === self::APPROVE_RATE ? $this->rate($review, $inputs) : null);
        } catch (FxException $e) {
            throw new ReviewException($e->getMessage());
        }
    }

    /** @param array<string, string|bool> $inputs */
    private function rate(ReviewItem $review, array $inputs): ExchangeRate
    {
        $units = $review->action(self::APPROVE_RATE)?->input('base')->options ?? [];
        $base = (string) ($inputs['base'] ?? '');
        $quote = array_values(array_diff($units, [$base]))[0] ?? '';
        $per = (string) ($inputs['per'] ?? '1');

        if (!in_array($base, $units, true) || !ctype_digit($per) || strlen($per) > 7) {
            throw new ReviewException('Choose the currency the rate is quoted for and a whole number of its units.');
        }

        try {
            return new ExchangeRate($base, $quote, trim((string) ($inputs['rate'] ?? '')), trim((string) ($inputs['source'] ?? '')), (string) ($inputs['date'] ?? ''), per: (int) $per);
        } catch (\InvalidArgumentException $e) {
            throw new ReviewException($e->getMessage());
        }
    }

    private function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable(FxQueries::REVIEWS);
    }

    private function query(): Builder
    {
        return DB::table(FxQueries::REVIEWS . ' as r')->join(FxQueries::ENTRIES . ' as e', 'e.id', '=', 'r.entry_id')->whereNull('r.closed_at')
            ->select(['r.id', 'r.code', 'r.findings', 'r.opened_at', 'e.uuid']);
    }

    private function item(object $row): ReviewItem
    {
        $entry = $this->queries->find((string) $row->uuid);
        $code = (string) $row->code;
        $findings = json_decode((string) $row->findings, true, 8, JSON_THROW_ON_ERROR);
        $details = ['entry' => $entry->id, 'event' => "{$entry->provider} {$entry->eventKey}", 'purpose' => $entry->purpose, 'environment' => $entry->environment,
            'original' => FxFindings::text($entry->original), 'date' => $entry->date, 'document' => $entry->documentId, 'payment' => $entry->paymentId];

        foreach ($findings as $numbers) {
            $details += $numbers;
        }

        if (count($findings) > 1) {
            $details['also'] = implode(', ', array_slice(array_keys($findings), 1));
        }

        $order = $entry->orders[0] ?? null;

        return new ReviewItem(
            (string) $row->id,
            $code,
            $order === null ? "fx:{$entry->id}" : "{$order->entityType}:{$order->entityId}",
            Carbon::parse((string) $row->opened_at),
            $this->text('review_' . strtolower($code), ['original' => FxFindings::text($entry->original), 'currency' => $entry->currency]),
            $this->text('review_' . strtolower($code) . '_remedy'),
            array_filter($details, static fn ($v) => $v !== null),
            array_map(fn (string $action) => $this->action($action, $entry), self::actionsOf($code)),
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    private function action(string $action, FxRecord $entry): ReviewAction
    {
        $label = static fn (string $key): string => 'aFina::global.review_fx_' . $key;

        return new ReviewAction($action, $label($action), in_array($action, [self::ACCEPT_CHANGE, self::EXTERNAL], true) ? $label($action . '_confirm') : '',
            inputs: $action !== self::APPROVE_RATE ? [] : [
                new ReviewActionInput('base', 'enum', $label('input_base'), true, [$entry->original->currency, $entry->currency], $label('input_base_help')),
                new ReviewActionInput('rate', 'text', $label('input_rate'), true, help: $label('input_rate_help'), maxLength: 31),
                new ReviewActionInput('per', 'text', $label('input_per'), help: $label('input_per_help'), maxLength: 7),
                new ReviewActionInput('date', 'date', $label('input_date'), true),
                new ReviewActionInput('source', 'text', $label('input_source'), true, maxLength: 64),
            ]);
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

        return implode(' ', [$key, ...array_values($replace)]);
    }
}
