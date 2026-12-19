<?php

namespace Elcreator\aFina\Settings;

/** One decision about settings, or one recorded write: who, when, why and what became of it. */
final readonly class SettingChange
{
    /** In force. */
    public const APPLIED = 'applied';
    /** Waits for its date. */
    public const SCHEDULED = 'scheduled';
    /** Its date came and nothing of it was applied: a person decides again. */
    public const NEEDS_REVIEW = 'needs_review';
    /** Withdrawn before it applied, or closed after a review. */
    public const CANCELLED = 'cancelled';

    /**
     * @param ?string $actor null when not known
     * @param ?string $reason null when none was given
     * @param list<array<string, mixed>> $impact as previewed, see SettingImpact::toArray()
     * @param list<array<string, mixed>> $proposal the settings of a change for later, without secrets
     * @param ?string $code why it needs review, or why it is still scheduled after its date; a SettingException reason
     */
    public function __construct(
        public int $id,
        public string $status,
        public string $origin,
        public ?string $actor,
        public ?string $reason,
        public ?string $effectiveOn,
        public ?string $timeZone,
        public ?\DateTimeImmutable $effectiveAt,
        public \DateTimeImmutable $decidedAt,
        public ?\DateTimeImmutable $appliedAt,
        public array $impact,
        public array $proposal,
        public ?string $code,
        public ?string $message,
        public ?int $revertsId,
        public ?string $closedBy,
        public ?string $closedReason,
        public ?\DateTimeImmutable $closedAt,
    ) {
    }

    public static function fromRow(object $row): self
    {
        $time = static fn (?string $at) => $at === null ? null : SettingClock::read($at);
        $json = static fn (?string $text) => $text === null ? [] : json_decode($text, true, SettingRedactor::DEPTH, JSON_THROW_ON_ERROR);

        return new self((int) $row->id, $row->status, $row->origin, $row->actor_id, $row->reason, $row->effective_on, $row->time_zone, $time($row->effective_at),
            SettingClock::read($row->decided_at), $time($row->applied_at), $json($row->impact), $json($row->proposal), $row->code, $row->message,
            $row->reverts_id === null ? null : (int) $row->reverts_id, $row->closed_by, $row->closed_reason, $time($row->closed_at));
    }

    /** Whether the setting is in the plan, changed by it or only listed with the value it has: either way the plan is based on it. */
    public function proposes(SettingKey $key): bool
    {
        foreach ($this->proposal as $item) {
            if (SettingKey::fromArray($item['key'])->hash === $key->hash) {
                return true;
            }
        }

        return false;
    }

    /** Whether the plan gives the setting another value. */
    public function changes(SettingKey $key): bool
    {
        foreach ($this->proposal as $item) {
            if ($item['diff'] !== [] && SettingKey::fromArray($item['key'])->hash === $key->hash) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $time = static fn (?\DateTimeImmutable $at) => $at?->format('Y-m-d\TH:i:s.v\Z');

        return ['id' => $this->id, 'status' => $this->status, 'origin' => $this->origin, 'actor' => $this->actor, 'reason' => $this->reason,
            'effective_on' => $this->effectiveOn, 'time_zone' => $this->timeZone, 'effective_at' => $time($this->effectiveAt), 'decided_at' => $time($this->decidedAt),
            'applied_at' => $time($this->appliedAt), 'impact' => $this->impact, 'code' => $this->code, 'message' => $this->message, 'reverts' => $this->revertsId,
            'proposal' => array_map(static fn (array $item) => ['setting' => $item['key'], 'label' => $item['label'], 'diff' => $item['diff']], $this->proposal),
            'closed_by' => $this->closedBy, 'closed_reason' => $this->closedReason, 'closed_at' => $time($this->closedAt)];
    }
}
