<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\TreatmentAlreadyDecided;
use Elcreator\aFina\Finance\Internal\TreatmentDecisions;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\TakesProposals;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Review source `voucher_treatment`: one question per payment made with a voucher whose treatment its source did not know,
 * for all connectors together. Only a treatment closes it, and the answer goes to the packages as PaymentTreatmentDecided.
 * The answer cannot be changed later, so only a person gives it; an agent may propose one, which the review then shows.
 */
final class TreatmentReviews implements TakesProposals
{
    public const KEY = 'voucher_treatment';
    public const CODE = 'VOUCHER_TREATMENT_UNKNOWN';

    public function __construct(private TreatmentDecisions $decisions, private ?Translator $translator = null)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_voucher_treatment';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return !TreatmentDecisions::installed() ? 0 : $this->query()
            ->when($since !== null, static fn (Builder $q) => $q->where('t.asked_at', '>=', Carbon::instance($since)->utc()->format('Y-m-d H:i:s.v')))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        if (!in_array($filters['code'] ?? '', ['', self::CODE], true) || !TreatmentDecisions::installed()) {
            return [];
        }

        $rows = $this->query()->orderBy('t.asked_at')->orderBy('t.id')->forPage(max(1, $page), self::PAGE_SIZE)->get(['p.*', 't.asked_at'])->all();

        return $this->items($rows);
    }

    public function find(string $id): ?ReviewItem
    {
        return !TreatmentDecisions::installed() ? null : $this->items($this->query()->where('p.uuid', $id)->limit(1)->get(['p.*', 't.asked_at'])->all())[0] ?? null;
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('This review closes only with a treatment: the packages wait for it.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->resolve($id, $actor, $reason);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        try {
            $result = $this->decisions->decide($id, $action, TreatmentDecisions::PERSON, $actor, $reason);
        } catch (TreatmentAlreadyDecided $e) {
            throw new ReviewException($e->getMessage(), 0, $e);
        } catch (FinanceException $e) {
            throw new ReviewException('The treatment could not be recorded: ' . $e->getMessage(), 0, $e);
        }

        if ($result->duplicate()) {
            throw new ReviewException('Somebody else has decided the same meanwhile.');
        }
    }

    public function propose(string $id, string $action, string $actor, string $reason): void
    {
        try {
            $this->decisions->propose($id, $action, $actor, $reason);
        } catch (TreatmentAlreadyDecided $e) {
            throw new ReviewException($e->getMessage(), 0, $e);
        } catch (FinanceException $e) {
            throw new ReviewException('The proposal could not be kept: ' . $e->getMessage(), 0, $e);
        }
    }

    private function query(): Builder
    {
        return DB::table(TreatmentDecisions::TABLE . ' as t')->join('afina_payments as p', 'p.id', '=', 't.payment_id')->whereNull('t.decided_at');
    }

    /**
     * @param list<object> $rows
     * @return list<ReviewItem>
     */
    private function items(array $rows): array
    {
        $captures = $rows === [] ? [] : DB::table('afina_transactions')->whereIn('payment_id', array_map(static fn (object $row) => (int) $row->id, $rows))
            ->where('type', FactKind::CAPTURE->value)->pluck('metadata', 'payment_id')->all();

        $questions = $rows === [] ? [] : DB::table(TreatmentDecisions::TABLE)->whereIn('payment_id', array_map(static fn (object $row) => (int) $row->id, $rows))->get()->keyBy('payment_id')->all();

        return array_map(fn (object $row) => $this->item($row, TreatmentDecisions::captured($captures[$row->id] ?? null)?->movementRef, $questions[$row->id] ?? null), $rows);
    }

    /** @param object|null $question its row, without the proposal columns until their migration ran */
    private function item(object $p, ?string $movement, ?object $question): ReviewItem
    {
        $money = static fn (int $minor): string => (new Money($minor, (string) $p->currency))->toDecimalString() . ' ' . $p->currency;
        $amount = $money((int) $p->captured_minor);
        $proposed = $question->proposed_treatment ?? null;

        return new ReviewItem(
            (string) $p->uuid,
            self::CODE,
            $p->order_local_id === '' ? 'payment:' . $p->uuid : 'order:' . $p->order_local_id,
            Carbon::parse((string) $p->asked_at, 'UTC'),
            $this->text('review_voucher_treatment_title', ['amount' => $amount, 'method' => (string) $p->method_code]),
            $this->text('review_voucher_treatment_remedy'),
            array_filter([
                'payment' => (string) $p->uuid,
                'order' => $p->order_local_id === '' ? null : "{$p->commerce_source}:{$p->order_local_type}:{$p->order_local_id}",
                'environment' => (string) $p->environment,
                'source' => (string) $p->provider,
                'method' => (string) $p->method_code,
                'amount' => $amount,
                'refunded' => (int) $p->refunded_minor === 0 ? null : $money((int) $p->refunded_minor),
                'reference' => (string) $p->remote_payment_id,
                'movement' => $movement,
                'proposed' => $proposed,
                'proposed_by' => $question->proposed_by ?? null,
                'proposed_at' => isset($question->proposed_at) ? Carbon::parse((string) $question->proposed_at, 'UTC')->format('Y-m-d\TH:i:s\Z') : null,
                'proposal_reason' => $question->proposed_reason ?? null,
            ], static fn (?string $value) => $value !== null && $value !== ''),
            array_map(static fn (string $treatment) => new ReviewAction($treatment, 'aFina::global.review_voucher_treatment_' . $treatment,
                'aFina::global.review_voucher_treatment_confirm', peopleOnly: true), TreatmentDecisions::TREATMENTS),
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
            consequence: $this->text('review_voucher_treatment_waits'),
            pending: $proposed === null ? '' : $this->text('review_voucher_treatment_proposed', ['treatment' => $this->text('review_voucher_treatment_' . $proposed)]),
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

        return $key;
    }
}
