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
 * E-mails to buyers nobody knows the end of, one review each. A person says whether it was sent; neither answer sends it
 * again. It closes by itself when the service proves later that it was sent.
 */
final class BuyerMailReviews implements ResolvesWithAction
{
    public const KEY = 'buyer_mail';
    public const CODE = 'BUYER_MAIL_UNCONFIRMED';

    private const WAS_SENT = 'was_sent';
    private const NOT_SENT = 'not_sent';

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
        return $this->mails->installed() ? $this->query()->when($since !== null, static fn (Builder $q) => $q->where('settled_ts', '>=', $since->getTimestamp()))->count() : 0;
    }

    public function open(int $page, array $filters = []): array
    {
        if (!$this->mails->installed() || (string) ($filters['code'] ?? self::CODE) !== self::CODE) {
            return [];
        }

        return $this->query()->orderBy('settled_ts')->orderBy('id')->offset((max(1, $page) - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->get()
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
        $end = match ($action) {
            self::WAS_SENT => ['status' => BuyerMail::SENT, 'reason' => null, 'error_code' => null],
            self::NOT_SENT => ['status' => BuyerMail::FAILED, 'reason' => BuyerMail::NOT_SENT],
            default => throw new ReviewException('Unknown decision.'),
        };

        if (!$this->mails->installed() || $this->query()->where('uuid', $id)->update($end + [
            'reviewed_ts' => Carbon::now()->getTimestamp(), 'reviewed_by' => mb_strcut($actor, 0, 64), 'review_reason' => $reason === '' ? null : mb_strcut($reason, 0, 2000),
        ]) !== 1) {
            throw new ReviewException('The review is unknown or decided already.');
        }
    }

    private function query(): Builder
    {
        return DB::table(BuyerMails::TABLE)->where('status', BuyerMail::UNCONFIRMED);
    }

    private function item(object $row): ReviewItem
    {
        $document = $row->purpose === BuyerMail::PAYMENT_THANKS ? null : DB::table('afina_documents')->where('uuid', $row->occasion)->value('number');

        return new ReviewItem(
            (string) $row->uuid,
            self::CODE,
            'order:' . $row->local_id,
            new \DateTimeImmutable('@' . (int) $row->settled_ts),
            $this->text('review_buyer_mail_title', ['order' => (string) $row->local_id]),
            $this->text('remedy_buyer_mail_unconfirmed'),
            [
                'email' => $row->purpose,
                $row->purpose === BuyerMail::PAYMENT_THANKS ? 'payment' : 'document' => $document ?? $row->occasion,
                'sender' => $row->sender === BuyerMail::AFINA ? BuyerMail::AFINA : $row->provider,
                'environment' => $row->environment,
                'tried_at' => $row->claimed_ts === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $row->claimed_ts),
                'code' => $row->error_code,
            ],
            [
                new ReviewAction(self::WAS_SENT, 'aFina::global.review_buyer_mail_was_sent', peopleOnly: true),
                new ReviewAction(self::NOT_SENT, 'aFina::global.review_buyer_mail_not_sent', peopleOnly: true),
            ],
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    /** @param array<string, string> $replace */
    private function text(string $key, array $replace = []): string
    {
        $text = $this->translator?->get('aFina::global.' . $key, $replace);

        return is_string($text) ? $text : $key . ($replace === [] ? '' : ' ' . implode(' ', $replace));
    }
}
