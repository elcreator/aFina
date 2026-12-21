<?php

namespace Elcreator\aFina\Obligations;

use Elcreator\aFina\Review\ReviewLink;
use Elcreator\aFina\Security\SecretMask;

/**
 * One duty a source reports, as a row for the manager and the agent tools. Everything shown is cut and scrubbed of
 * secret-looking text; a source passes no customer data, and an amount only when the scope allows it.
 */
final readonly class Obligation
{
    public const FLAG_DISABLED_EXPORT = 'disabled_export';
    public const FLAG_STALE_POLL = 'stale_poll';
    public const FLAG_HISTORICAL_GAP = 'historical_gap';
    public const FLAG_MISSING_CONFIGURATION = 'missing_configuration';
    public const FLAGS = [self::FLAG_DISABLED_EXPORT, self::FLAG_STALE_POLL, self::FLAG_HISTORICAL_GAP, self::FLAG_MISSING_CONFIGURATION];

    public const MAX_REF_BYTES = 1024;
    public const MAX_LINKS = 6;

    /**
     * @param string $source the key of the source that reports it
     * @param string $ref its id inside the source; a new revision of the duty has a new one, so a decision about the
     *        old one never covers it
     * @param string $kind a stable code such as `report_by`
     * @param string $title a translation key or plain text
     * @param array<string, scalar> $titleParams replaces `:name` in the title
     * @param string $state one of {@see ObligationState::ALL}, as the source says; manual fulfilment is applied on top
     * @param string $origin where the duty comes from: the legal basis a package recorded, or the rule that raises it
     * @param string|null $dueDate the last day as a calendar date in its own time zone (YYYY-MM-DD)
     * @param string|null $dueAt that day's end in UTC (RFC 3339)
     * @param string|null $period YYYY-MM the duty belongs to
     * @param string|null $lastCheckedAt when the source last looked, RFC 3339 UTC; null: never
     * @param list<string> $flags of {@see FLAGS}
     * @param list<ReviewLink> $links the evidence, the missing configuration, the review or the recheck
     * @param array{source: string, id: string}|null $review the open review that decides it
     * @param string $remedy what to do, a translation key or plain text
     * @param int|null $amountMinor only when the scope allows amounts
     * @param array<string, scalar|null> $details safe facts
     * @param string|null $evidence what closed it, from the source
     * @param list<string> $orders every order the duty belongs to, when it belongs to more than the one in `$order`
     * @param array{at: string, by: string, reason: ?string, evidence: ?string}|null $manual who said it was done by hand; the
     *        free text is for the manager pages only ({@see toArray()} keeps it for the caller to cut)
     */
    public function __construct(
        public string $source,
        public string $ref,
        public string $kind,
        public string $title,
        public string $state,
        public string $origin = '',
        public array $titleParams = [],
        public ?string $legalEntity = null,
        public ?string $connectionId = null,
        public ?string $provider = null,
        public ?string $environment = null,
        public ?string $order = null,
        public ?string $period = null,
        public ?string $dueDate = null,
        public ?string $dueAt = null,
        public ?string $lastCheckedAt = null,
        public array $flags = [],
        public array $links = [],
        public ?array $review = null,
        public string $remedy = '',
        public ?int $amountMinor = null,
        public ?string $currency = null,
        public array $details = [],
        public ?string $evidence = null,
        public ?array $manual = null,
        public array $orders = [],
    ) {
        if ($ref === '' || strlen($ref) > self::MAX_REF_BYTES || $source === '' || !in_array($state, ObligationState::ALL, true)) {
            throw new \InvalidArgumentException('An obligation has a source, a ref of 1 to ' . self::MAX_REF_BYTES . ' bytes and one of the states ' . implode(', ', ObligationState::ALL) . '.');
        }

        if (array_diff($flags, self::FLAGS) !== [] || count($links) > self::MAX_LINKS || array_filter($links, static fn ($l) => !$l instanceof ReviewLink) !== []
            || ($dueDate !== null && preg_match('/^\d{4}-\d\d-\d\d$/D', $dueDate) !== 1) || ($period !== null && preg_match('/^\d{4}-\d\d$/D', $period) !== 1)) {
            throw new \InvalidArgumentException('An obligation has known flags, at most ' . self::MAX_LINKS . ' links, a date as YYYY-MM-DD and a period as YYYY-MM.');
        }
    }

    /**
     * Whether a person may mark it as done by hand. A review is decided in its own tab, and a setting is changed, not
     * claimed: a statement about either would outlive the cause or hide a review that is still open.
     */
    public function manualAllowed(): bool
    {
        return $this->source !== ConfigurationObligations::KEY && !str_starts_with($this->source, ObligationSources::REVIEW_PREFIX);
    }

    /** The key a manual fulfilment is recorded under: the source and the ref, both as they are. */
    public function key(): string
    {
        return ObligationMarks::key($this->source, $this->ref);
    }

    /** @param array{at: string, by: string, reason: ?string, evidence: ?string} $manual */
    public function fulfilledBy(array $manual): self
    {
        return new self(...[...get_object_vars($this), 'state' => ObligationState::MANUALLY_FULFILLED, 'manual' => $manual]);
    }

    public function outstanding(): bool
    {
        return ObligationState::outstanding($this->state);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $details = [];

        foreach (array_slice($this->details, 0, 20, true) as $name => $value) {
            if (is_scalar($value) || $value === null) {
                $details[mb_substr((string) $name, 0, 64)] = SecretMask::redact(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 300);
            }
        }

        return [
            'source' => $this->source,
            'ref' => $this->ref,
            'kind' => mb_substr($this->kind, 0, 64),
            'title' => SecretMask::redact($this->title, 200),
            'title_params' => array_map(static fn ($v) => SecretMask::redact((string) $v, 100), $this->titleParams),
            'state' => $this->state,
            'outstanding' => $this->outstanding(),
            'manual_allowed' => $this->manualAllowed(),
            'origin' => SecretMask::redact($this->origin, 300),
            'legal_entity' => $this->legalEntity,
            'connection_id' => $this->connectionId,
            'provider' => $this->provider,
            'environment' => $this->environment,
            'order' => $this->order,
            'period' => $this->period,
            'due_date' => $this->dueDate,
            'due_at' => $this->dueAt,
            'last_checked_at' => $this->lastCheckedAt,
            'flags' => $this->flags,
            'links' => array_map(static fn (ReviewLink $l) => $l->toArray(), $this->links),
            'review' => $this->review,
            'remedy' => SecretMask::redact($this->remedy, 1000),
            'evidence' => $this->evidence === null ? null : SecretMask::redact($this->evidence, 300),
            'details' => $details,
        ] + ($this->amountMinor === null ? [] : ['amount_minor' => $this->amountMinor, 'currency' => $this->currency])
            + ($this->manual === null ? [] : ['manual' => [
                'at' => $this->manual['at'], 'by' => $this->manual['by'],
                'reason' => $this->manual['reason'] === null ? null : SecretMask::redact($this->manual['reason'], 500),
                'evidence' => $this->manual['evidence'] === null ? null : SecretMask::redact($this->manual['evidence'], 500),
            ]]);
    }
}
