<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Security\SecretMask;

/**
 * One open review as a source reports it. Everything shown to the operator is cut and scrubbed of secret-looking
 * text by {@see toArray()}; a source still passes only what is safe to show: no customer data, no credentials.
 */
final readonly class ReviewItem
{
    /**
     * @param string $code a stable code such as POSSIBLE_DUPLICATE_REFUND
     * @param string $subject what it is about, as an id (`order:42`), not a person
     * @param string $title one line
     * @param string $remedy what to do, as finished text in the operator's language
     * @param array<string, scalar|null> $details safe facts (amounts, ids, dates)
     * @param list<ReviewAction|array{key: string, label: string, confirm?: string}> $actions decisions shown as buttons (needs ResolvesWithAction)
     * @param string $closableBy `any`, or `actions_only`: Resolve and Dismiss are refused, only an action closes it
     * @param list<ReviewLink> $links where to look at it or correct the cause
     * @param string|null $deadline the last day to decide, as YYYY-MM-DD
     * @param string $consequence what happens while nobody decides, as finished text like $pending
     * @param string $pending what was decided already and waits
     * @param bool $pagedDetails the review may have more than LIST_DETAILS details: lists show the first ones and the page of
     *        the review all of them. Needs ShowsReviewCase or ResolvesWithAction. Without it the rest is dropped
     * @param list<string> $written names of the details that hold what people or agents wrote (a reason, evidence): their
     *        values are shown only to accounts with afina_manage
     */
    public const MAX_ID_BYTES = 1024;
    public const MAX_ACTIONS = 10;
    public const MAX_LINKS = 6;
    public const LIST_DETAILS = 20;
    public const DETAILS_PAGE = 50;
    public const MAX_DETAILS = 1000;
    public const CLOSABLE_ANY = 'any';
    public const CLOSABLE_ACTIONS_ONLY = 'actions_only';

    /** @var list<ReviewAction> */
    public array $actions;

    public function __construct(
        public string $id,
        public string $code,
        public string $subject,
        public \DateTimeInterface $createdAt,
        public string $title,
        public string $remedy = '',
        public array $details = [],
        array $actions = [],
        public string $closableBy = self::CLOSABLE_ANY,
        public array $links = [],
        public ?string $deadline = null,
        public string $consequence = '',
        public string $pending = '',
        public bool $pagedDetails = false,
        public array $written = [],
    ) {
        if ($pagedDetails && count($details) > self::MAX_DETAILS) {
            throw new \InvalidArgumentException('A review has at most ' . self::MAX_DETAILS . ' details.');
        }

        self::assertExtras($links, $deadline);

        // the id goes back to resolve()/dismiss() as shown, so it is never cut: a source keeps it within the limit
        if ($id === '' || strlen($id) > self::MAX_ID_BYTES) {
            throw new \InvalidArgumentException('A review id is 1 to ' . self::MAX_ID_BYTES . ' bytes.');
        }

        $list = [];

        foreach (array_values($actions) as $action) {
            $action = ReviewAction::from($action);

            if (isset($list[$action->key])) {
                throw new \InvalidArgumentException("The review action {$action->key} is listed twice.");
            }

            $list[$action->key] = $action;
        }

        if (count($list) > self::MAX_ACTIONS) {
            throw new \InvalidArgumentException('A review has at most ' . self::MAX_ACTIONS . ' actions.');
        }

        if (!in_array($closableBy, [self::CLOSABLE_ANY, self::CLOSABLE_ACTIONS_ONLY], true)) {
            throw new \InvalidArgumentException('closableBy is any or actions_only.');
        }

        if ($closableBy === self::CLOSABLE_ACTIONS_ONLY && $list === []) {
            throw new \InvalidArgumentException('A review closable only through an action needs an action.');
        }

        $this->actions = array_values($list);
    }

    /**
     * @param list<ReviewLink> $links
     * @internal
     */
    public static function assertExtras(array $links, ?string $deadline): void
    {
        if (count($links) > self::MAX_LINKS || array_filter($links, static fn ($link) => !$link instanceof ReviewLink) !== []) {
            throw new \InvalidArgumentException('A review has at most ' . self::MAX_LINKS . ' links, each a ReviewLink.');
        }

        if ($deadline !== null && (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $deadline, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
            throw new \InvalidArgumentException('The deadline of a review is a real date as YYYY-MM-DD.');
        }
    }

    /** @internal the same review for somebody who may not read what people wrote: $shown stands in place of each such value */
    public function withoutWritten(string $shown): self
    {
        $details = $this->details;

        foreach ($this->written as $name) {
            if (($details[$name] ?? '') !== '') {
                $details[$name] = $shown;
            }
        }

        return new self($this->id, $this->code, $this->subject, $this->createdAt, $this->title, $this->remedy, $details, $this->actions, $this->closableBy,
            $this->links, $this->deadline, $this->consequence, $this->pending, $this->pagedDetails, $this->written);
    }

    public function action(string $key): ?ReviewAction
    {
        foreach ($this->actions as $action) {
            if ($action->key === $key) {
                return $action;
            }
        }

        return null;
    }

    /** @return array{id: string, code: string, subject: string, created_at: string, title: string, remedy: string, details: array<string, string>, actions: list<array{key: string, label: string, confirm: string, needs_confirm: bool}>, closable_by: string, links?: list<array{label: string, url: string}>, deadline?: string, consequence?: string, pending?: string, details_total?: int} the last five only when set */
    public function toArray(): array
    {
        $details = [];

        foreach (array_slice($this->details, 0, self::LIST_DETAILS, true) as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $details[mb_substr((string) $key, 0, 64)] = self::shownDetail($value);
            }
        }

        return [
            'id' => $this->id,
            'code' => mb_substr($this->code, 0, 64),
            'subject' => SecretMask::redact($this->subject, 191),
            'created_at' => \DateTimeImmutable::createFromInterface($this->createdAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'title' => SecretMask::redact($this->title, 200),
            'remedy' => SecretMask::redact($this->remedy, 1000),
            'details' => $details,
            'actions' => array_map(static fn (ReviewAction $a) => $a->toArray(), $this->actions),
            'closable_by' => $this->closableBy,
        ] + array_filter([
            'links' => array_map(static fn (ReviewLink $l) => $l->toArray(), $this->links),
            'deadline' => (string) $this->deadline,
            'consequence' => SecretMask::redact($this->consequence, 500),
            'pending' => SecretMask::redact($this->pending, 500),
        ], static fn (array|string $v) => $v !== [] && $v !== '')
            + ($this->pagedDetails && count($this->details) > self::LIST_DETAILS ? ['details_total' => count($this->details)] : []);
    }

    /**
     * All details, a page (from 1) at a time, masked like the ones in the list.
     *
     * @return array{rows: list<array{name: string, value: string}>, page: int, has_more: bool, total: int}
     */
    public function detailsPage(int $page = 1): array
    {
        $from = (max(1, $page) - 1) * self::DETAILS_PAGE;
        $rows = [];

        foreach (array_slice($this->details, $from, self::DETAILS_PAGE, true) as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $rows[] = ['name' => mb_substr((string) $key, 0, 64), 'value' => self::shownDetail($value)];
            }
        }

        return ['rows' => $rows, 'page' => max(1, $page), 'has_more' => count($this->details) > $from + self::DETAILS_PAGE, 'total' => count($this->details)];
    }

    private static function shownDetail(string|int|float|bool|null $value): string
    {
        return SecretMask::redact(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 300);
    }
}
