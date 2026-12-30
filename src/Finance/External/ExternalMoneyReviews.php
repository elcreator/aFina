<?php

namespace Elcreator\aFina\Finance\External;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Elcreator\aFina\Support\RowTimes;

/**
 * Review source `external_money`: money an accounting service shows that aFina could not count by itself, and adopted
 * payments the service changed afterwards, or whose invoice is no longer the order's. It closes only through a decision, or by itself when a recheck settles it.
 * The id carries the revision, so a page shown before the case changed, and a form sent twice, are refused.
 */
final class ExternalMoneyReviews implements ResolvesWithActionInputs
{
    public const KEY = 'external_money';

    public function __construct(private ExternalMoneyLedger $ledger, private ?Translator $translator = null)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_external_money';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return !$this->installed() ? 0 : $this->query()->when($since !== null, static fn ($q) => RowTimes::since($q, ExternalMoneyLedger::TABLE, 'opened_at', $since))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        if (!$this->installed()) {
            return [];
        }

        $code = $filters['code'] ?? null;

        return array_values(array_map($this->item(...), $this->query()->when($code !== null, static fn ($q) => $q->where('code', $code))
            ->orderBy('opened_at')->orderBy('id')->forPage(max(1, $page), self::PAGE_SIZE)->get()->all()));
    }

    public function find(string $id): ?ReviewItem
    {
        [$row, $revision] = $this->parse($id);
        $row = $row === null || !$this->installed() ? null : $this->query()->where('id', $row)->where('revision', $revision)->first();

        return $row === null ? null : $this->item($row);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('Money of an accounting service is counted or declined only with one of its decisions.');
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
        [$row, $revision] = $this->parse($id);

        if ($row === null) {
            throw new ReviewException('The review is unknown.');
        }

        $this->ledger->decide($row, $revision, $action, $actor, $reason, $inputs);
    }

    /** @return array{0: int|null, 1: int} */
    private function parse(string $id): array
    {
        return preg_match('/^(\d{1,18})\.(\d{1,9})$/D', $id, $m) === 1 ? [(int) $m[1], (int) $m[2]] : [null, 0];
    }

    private function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable(ExternalMoneyLedger::TABLE);
    }

    private function query(): Builder
    {
        return DB::table(ExternalMoneyLedger::TABLE)->whereNotNull('code');
    }

    private function item(object $row): ReviewItem
    {
        $code = (string) $row->code;
        $candidates = $this->ledger->candidates($row);
        $amount = (new Money((int) $row->amount_minor, (string) $row->currency))->toDecimalString() . ' ' . $row->currency;
        $details = ['source' => $row->source, 'environment' => $row->environment, 'kind' => $row->kind, 'remote_id' => $row->remote_id,
            'allocation_id' => $row->allocation_id, 'organization' => $row->organization, 'amount' => $amount, 'basis' => $row->basis, 'evidence' => $row->evidence,
            'order' => $row->order_local_id === null ? null : "{$row->commerce_source}:{$row->order_local_type}:{$row->order_local_id}", 'payment' => $row->payment_uuid];

        $days = $this->ledger->daysOf($row);

        if ($days !== null) {
            [$details['day_adopted'], $details['day_now']] = $days;
        }

        $details['day_to_count'] = $this->ledger->dayToCount($row);
        $difference = $this->ledger->difference($row);
        $details['difference'] = $difference === null ? null : ExternalMoneyLedger::amountText($difference);

        if ($code === ExternalMoneyLedger::UNBOUND) {
            $details['invoice_unlinked'] = $this->ledger->unlinkedInvoice($row);
        }

        $open = $this->ledger->openShown($row);

        foreach ($candidates as $i => $candidate) {
            $due = $candidate->dueMinor === null ? '?' : (new Money($candidate->dueMinor, $candidate->currency))->toDecimalString();
            $details['candidate.' . ($i + 1)] = trim($candidate->key() . ' ' . $candidate->label . " ({$due} {$candidate->currency})");
            $left = $open[$candidate->key()] ?? null;
            $details['candidate.' . ($i + 1) . '.open'] = $left === null ? null : (new Money($left, $candidate->currency))->toDecimalString() . ' ' . $candidate->currency;
        }

        $actions = array_map(fn (string $action) => $this->action($action, $candidates, $row, $details['difference']), $this->ledger->actionsFor($row));

        return new ReviewItem(
            "{$row->id}.{$row->revision}",
            $code,
            "external_money:{$row->uuid}",
            RowTimes::told($row, 'opened_at'),
            $this->text('review_' . strtolower($code), ['source' => (string) $row->source, 'amount' => $amount, 'count' => (string) count($candidates),
                'day' => $days[1] ?? '', 'adopted' => $days[0] ?? '']),
            $this->text('review_' . strtolower($code) . '_remedy'),
            array_filter($details, static fn ($v) => $v !== null && $v !== ''),
            $actions,
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
            consequence: $this->text(match (true) {
                $code === ExternalMoneyLedger::UNBOUND => 'review_external_money_unbound_waits',
                in_array($code, ExternalMoneyLedger::CASH, true) => 'review_external_money_cash_waits',
                default => 'review_external_money_waits',
            }),
        );
    }

    /** @param list<AdoptionTarget> $candidates */
    private function action(string $action, array $candidates, object $row, ?string $difference): ReviewAction
    {
        // The same decisions, in the words of an unlinked invoice; a credit or write-off is not in Finance.
        $name = $row->code !== ExternalMoneyLedger::UNBOUND ? $action : match (true) {
            $action === ExternalMoneyLedger::SETTLED => 'keep',
            $row->kind === ExternalMovement::PAYMENT => 'take_out_unbound',
            default => 'take_off',
        };
        $label = 'aFina::global.review_external_money_' . $name;

        // Taking a payment out of Finance refunds its capture: the capture permission and a confirmation. Taking a credit
        // or write-off off the order changes what it owes, so it needs the same.
        if ($action === ExternalMoneyLedger::TAKE_OUT) {
            return new ReviewAction($action, $label, $label . '_confirm', true, [], 'afina_capture');
        }

        // Money leaves the books on somebody's word about a change in the service: a person confirms the exact amount.
        if ($action === ExternalMoneyLedger::TAKE_DIFFERENCE) {
            return new ReviewAction($action, $label, $this->text('review_external_money_take_difference_confirm', ['amount' => (string) $difference]), true,
                [new ReviewActionInput('amount', 'enum', 'aFina::global.review_external_money_difference', true, [(string) $difference])], 'afina_capture', peopleOnly: true);
        }

        if ($action !== ExternalMoneyLedger::ADOPT) {
            return new ReviewAction($action, $label, $label . '_confirm');
        }

        // Adopting a payment records money in Finance: it needs the capture permission, the order and a confirmation.
        return new ReviewAction($action, $label, $label . '_confirm', true, [new ReviewActionInput('target', 'enum', 'aFina::global.review_external_money_target', true,
            array_map(static fn (AdoptionTarget $c) => $c->key(), $candidates))], 'afina_capture');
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
