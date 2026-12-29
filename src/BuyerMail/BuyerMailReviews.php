<?php

namespace Elcreator\aFina\BuyerMail;

use Carbon\Carbon;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * E-mails to buyers a person is asked about, one review each: those nobody knows the end of, and those an agent proposed to
 * send again. Only "send again" sends. An unclear one closes by itself when the service proves later that it was sent.
 */
final class BuyerMailReviews implements ResolvesWithAction
{
    public const KEY = 'buyer_mail';
    public const CODE = 'BUYER_MAIL_UNCONFIRMED';

    public const PROPOSED = 'BUYER_MAIL_RESEND_PROPOSED';

    public const WAS_SENT = 'was_sent';
    private const NOT_SENT = 'not_sent';
    private const SEND_AGAIN = 'send_again';
    private const DECLINE = 'decline';

    public function __construct(private BuyerMails $mails, private ?Translator $translator = null)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_buyer_mail';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return $this->mails->installed() ? $this->query()->when($since !== null, static fn (Builder $q) => $q->where(static fn (Builder $q) => $q
            ->where(static fn (Builder $q) => self::unclear($q)->where('settled_ts', '>=', $since->getTimestamp()))->orWhere('proposed_ts', '>=', $since->getTimestamp())))->count() : 0;
    }

    public function open(int $page, array $filters = []): array
    {
        $code = (string) ($filters['code'] ?? '');

        if (!$this->mails->installed() || !in_array($code, ['', self::CODE, self::PROPOSED], true)) {
            return [];
        }

        return $this->query()->when($code === self::CODE, self::unclear(...))->when($code === self::PROPOSED, static fn (Builder $q) => $q->where('status', '<>', BuyerMail::UNCONFIRMED))
            ->orderBy('settled_ts')->orderBy('id')->offset((max(1, $page) - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->get()
            ->map($this->item(...))->values()->all();
    }

    public function find(string $id): ?ReviewItem
    {
        $row = $this->mails->installed() ? $this->query()->where('uuid', $id)->first() : null;

        return $row === null ? null : $this->item($row);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('Say whether the e-mail was sent.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('Say whether the e-mail was sent.');
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $open = $this->mails->installed() ? $this->query()->where('uuid', $id)->first() : null;

        if ($open === null || !in_array($action, array_map(static fn (ReviewAction $a) => $a->key, self::actions($open)), true)) {
            throw new ReviewException($open === null ? 'The review is unknown or decided already.' : 'Unknown decision.');
        }

        if ($action === self::SEND_AGAIN) {
            try {
                $this->mails->resend($id, $actor, $reason);
            } catch (BuyerMailException $e) {
                throw new ReviewException($e->getMessage(), 0, $e);
            }

            return;
        }

        $end = match ($action) {
            self::WAS_SENT => ['status' => BuyerMail::SENT, 'reason' => null, 'error_code' => null],
            self::NOT_SENT => ['status' => BuyerMail::FAILED, 'reason' => BuyerMail::NOT_SENT],
            default => null,
        };
        // Only what was read is settled: a proposal that came meanwhile is asked about again.
        $row = $this->query()->where('uuid', $id)->where('status', $open->status);

        foreach (array_keys(BuyerMails::NO_PROPOSAL) as $column) {
            $open->{$column} === null ? $row->whereNull($column) : $row->where($column, $open->{$column});
        }


        if ($row->update(BuyerMails::NO_PROPOSAL + ($end === null ? [] : $end + [
            'reviewed_ts' => Carbon::now()->getTimestamp(), 'reviewed_by' => mb_strcut($actor, 0, 64), 'review_reason' => $reason === '' ? null : mb_strcut($reason, 0, 2000),
        ])) !== 1) {
            throw new ReviewException('The review changed meanwhile or is decided already. Look at it again.');
        }
    }

    private function query(): Builder
    {
        return DB::table(BuyerMails::TABLE)->where(static fn (Builder $q) => $q->where(self::unclear(...))->orWhereNotNull('proposed_ts'));
    }

    private static function unclear(Builder $q): Builder
    {
        return $q->where('status', BuyerMail::UNCONFIRMED)->whereNull('resent_ts');
    }

    /** @return list<ReviewAction> */
    private static function actions(object $row): array
    {
        $action = static fn (string $key, string $confirm = '') => new ReviewAction($key, 'aFina::global.review_buyer_mail_' . $key, $confirm, peopleOnly: true);

        return [
            ...($row->status === BuyerMail::UNCONFIRMED ? [$action(self::WAS_SENT), $action(self::NOT_SENT)] : []),
            ...(BuyerMails::repeatable($row) ? [$action(self::SEND_AGAIN, 'aFina::global.' . self::warning((string) $row->status, $row->reason))] : []),
            ...($row->status === BuyerMail::UNCONFIRMED ? [] : [$action(self::DECLINE)]),
        ];
    }

    /** The key of what a person reads before an e-mail that ended like this is sent again. */
    public static function warning(string $status, ?string $reason = null): string
    {
        return 'ui_mail_again_' . ($reason === BuyerMail::SENT_ELSEWHERE ? BuyerMail::SENT : (in_array($status, [BuyerMail::SENT, BuyerMail::UNCONFIRMED], true) ? $status : 'first'));
    }

    private function item(object $row): ReviewItem
    {
        $document = $row->purpose === BuyerMail::PAYMENT_THANKS ? null : DB::table('afina_documents')->where('uuid', $row->occasion)->value('number');
        $unclear = $row->status === BuyerMail::UNCONFIRMED;
        $utc = static fn (mixed $seconds) => $seconds === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $seconds);

        return new ReviewItem(
            (string) $row->uuid,
            $unclear ? self::CODE : self::PROPOSED,
            'order:' . $row->local_id,
            new \DateTimeImmutable('@' . (int) ($unclear ? $row->settled_ts : $row->proposed_ts)),
            $this->text($unclear ? 'review_buyer_mail_title' : 'review_buyer_mail_proposed_title', ['order' => (string) $row->local_id]),
            $this->text($unclear ? 'remedy_buyer_mail_unconfirmed' : 'remedy_buyer_mail_proposed'),
            [
                'email' => $row->purpose,
                $row->purpose === BuyerMail::PAYMENT_THANKS ? 'payment' : 'document' => $document ?? $row->occasion,
                'sender' => $row->sender === BuyerMail::AFINA ? BuyerMail::AFINA : $row->provider,
                'environment' => $row->environment,
                'tried_at' => $utc($row->claimed_ts),
                'code' => $row->error_code,
            ] + ($unclear ? [] : ['status' => $row->status, 'reason' => $row->reason])
                + ($row->proposed_ts === null ? [] : ['proposed_by' => $row->proposed_by, 'proposed_at' => $utc($row->proposed_ts), 'proposal_reason' => $row->proposed_reason]),
            self::actions($row),
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
            pending: $row->proposed_ts === null ? '' : $this->text('review_buyer_mail_proposed'),
            written: ['proposal_reason'],
        );
    }

    /** @param array<string, string> $replace */
    private function text(string $key, array $replace = []): string
    {
        $text = $this->translator?->get('aFina::global.' . $key, $replace);

        return is_string($text) ? $text : $key . ($replace === [] ? '' : ' ' . implode(' ', $replace));
    }
}
