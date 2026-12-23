<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Review source `shop_manual_money`: an order marked paid in the shop without a recorded receipt. It closes only through
 * a decision (received, with method and day, or no money), or by itself when the shop takes the paid status back.
 * Also a refund recorded in the shop above what its payment still holds in Finance: closed by a person who deals with it
 * outside Finance, which records nothing, or by itself when the shop takes the refund back.
 */
final class ManualMoneyReviews implements ResolvesWithActionInputs
{
    public const KEY = 'shop_manual_money';

    public function __construct(private ManualMoney $money, private ?Translator $translator = null)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_shop_manual_money';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return !$this->money->installed() ? 0 : $this->query()->when($since !== null, static fn ($q) => $q->where('opened_at', '>=', Carbon::instance($since)))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        if (!$this->money->installed()) {
            return [];
        }

        $code = $filters['code'] ?? null;

        return array_values(array_map($this->item(...), $this->query()->when($code !== null, static fn ($q) => $q->where('code', $code))
            ->orderBy('opened_at')->orderBy('id')->forPage(max(1, $page), self::PAGE_SIZE)->get()->all()));
    }

    public function find(string $id): ?ReviewItem
    {
        [$row, $revision] = $this->parse($id);
        $row = $row === null || !$this->money->installed() ? null : $this->query()->where('id', $row)->where('revision', $revision)->first();

        return $row === null ? null : $this->item($row);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('A paid status is counted as money or declined only with one of its decisions.');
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

        $this->money->decide($row, $revision, $action, $actor, $reason, $inputs);
    }

    /** @return array{0: int|null, 1: int} */
    private function parse(string $id): array
    {
        return preg_match('/^(\d{1,18})\.(\d{1,9})$/D', $id, $m) === 1 ? [(int) $m[1], (int) $m[2]] : [null, 0];
    }

    private function query(): Builder
    {
        return DB::table(ManualMoney::TABLE)->whereNotNull('code');
    }

    private function item(object $row): ReviewItem
    {
        if ($row->kind === ManualMoney::REFUND) {
            return $this->refundItem($row);
        }

        $amount = ManualMoney::amount($row);
        $details = ['order' => "scommerce:order:{$row->order_local_id}", 'amount' => $amount, 'environment' => $row->environment,
            'ledger_row' => (string) $row->ledger_row_id, 'method' => $row->method_code, 'marked_by' => $row->actor];
        $methods = $this->money->methodsOf($row);
        // Recording money takes the capture permission, the method, the day and a confirmation.
        $received = new ReviewAction(ManualMoney::RECEIVED, 'aFina::global.review_shop_manual_money_received', 'aFina::global.review_shop_manual_money_received_confirm',
            true, [
                new ReviewActionInput('method', 'enum', 'aFina::global.review_shop_manual_money_method', true, $methods),
                new ReviewActionInput('paid_on', 'date', 'aFina::global.review_shop_manual_money_paid_on', true),
                new ReviewActionInput('transaction_ref', 'text', 'aFina::global.review_shop_manual_money_reference', false,
                    help: 'aFina::global.review_shop_manual_money_reference_help', maxLength: ManualMoney::MAX_REF),
            ], 'afina_capture');
        $none = new ReviewAction(ManualMoney::NO_MONEY, 'aFina::global.review_shop_manual_money_no_money', 'aFina::global.review_shop_manual_money_no_money_confirm');

        return new ReviewItem(
            "{$row->id}.{$row->revision}",
            (string) $row->code,
            "shop_manual_money:{$row->uuid}",
            Carbon::parse((string) $row->opened_at),
            $this->text('review_' . strtolower((string) $row->code), ['amount' => $amount, 'order' => (string) $row->order_local_id]),
            $this->text('review_' . strtolower((string) $row->code) . '_remedy'),
            array_filter($details, static fn ($v) => $v !== null && $v !== ''),
            $methods === [] ? [$none] : [$received, $none],
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
            consequence: $this->text('review_shop_manual_money_waits'),
        );
    }

    private function refundItem(object $row): ReviewItem
    {
        $amount = ManualMoney::amount($row);
        $payment = DB::table('afina_payments')->where('uuid', (string) $row->payment_uuid)->first(['uuid', 'captured_minor', 'refunded_minor', 'currency']);
        $money = static fn (int $minor) => (new Money($minor, (string) $payment->currency))->toDecimalString() . ' ' . $payment->currency;
        $holds = $payment === null ? '' : $money(max(0, (int) $payment->captured_minor - (int) $payment->refunded_minor));
        $details = ['order' => "scommerce:order:{$row->order_local_id}", 'amount' => $amount, 'environment' => $row->environment,
            'ledger_row' => (string) $row->ledger_row_id, 'payment' => $payment?->uuid, 'captured' => $payment === null ? null : $money((int) $payment->captured_minor),
            'refunded' => $payment === null ? null : $money((int) $payment->refunded_minor), 'still_holds' => $holds];
        $handled = new ReviewAction(ManualMoney::HANDLED, 'aFina::global.review_shop_refund_handled', 'aFina::global.review_shop_refund_handled_confirm');

        return new ReviewItem(
            "{$row->id}.{$row->revision}",
            (string) $row->code,
            "shop_manual_money:{$row->uuid}",
            Carbon::parse((string) $row->opened_at),
            $this->text('review_' . strtolower((string) $row->code), ['amount' => $amount, 'order' => (string) $row->order_local_id, 'holds' => $holds]),
            $this->text('review_' . strtolower((string) $row->code) . '_remedy'),
            array_filter($details, static fn ($v) => $v !== null && $v !== ''),
            [$handled],
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
            consequence: $this->text('review_shop_refund_waits'),
        );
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
