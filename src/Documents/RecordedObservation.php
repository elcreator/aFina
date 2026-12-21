<?php

namespace Elcreator\aFina\Documents;

/** One later observation of an issued document as aFina keeps it: DocumentRegistry::observe(), DocumentQueries::observations(). */
final readonly class RecordedObservation
{
    /** The content differs from what was issued. */
    public const EDITED = 'edited';
    /** Every field that differed is as issued again. */
    public const RESTORED = 'restored';
    public const VOIDED = 'voided';
    public const DELETED = 'deleted';
    /** In force again after it was void, cancelled or deleted. */
    public const REOPENED = 'reopened';
    public const FILE_REPLACED = 'file_replaced';
    public const FILE_RESTORED = 'file_restored';
    /** Another document corrects, cancels or replaces it. */
    public const FOLLOWED = 'followed';

    public const KINDS = [self::EDITED, self::RESTORED, self::VOIDED, self::DELETED, self::REOPENED, self::FILE_REPLACED, self::FILE_RESTORED, self::FOLLOWED];

    /** Those that end an earlier one. */
    public const ENDS = [self::RESTORED, self::REOPENED, self::FILE_RESTORED];

    /**
     * @param array<string, mixed> $data of `edited`: by field `issued`, `observed` and `seen_at` (of a field without values only
     *        the last); of a file: `role`, `issued_sha256`, `sha256`, `size`; of `followed`: `relation`, `external_id`, `number`, `document_id`
     * @param string|null $occurredAt null when the service did not say
     * @param bool $applied false for one read before a later one that was recorded already: history only
     * @param bool $standing whether it is the latest of its kind of observation and says that something differs
     */
    public function __construct(
        public string $id,
        public string $kind,
        public array $data,
        public string $source,
        public string $seenAt,
        public ?string $occurredAt,
        public string $recordedAt,
        public ?string $actor = null,
        public ?string $reason = null,
        public ?string $evidenceKind = null,
        public ?string $evidence = null,
        public ?string $reconciliationId = null,
        public bool $applied = true,
        public bool $standing = false,
    ) {
    }

    /**
     * @param bool $personal with the actor and the reason, which may name a person
     * @return array<string, mixed>
     */
    public function toArray(bool $personal = false): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'data' => $this->data,
            'source' => $this->source,
            'seen_at' => $this->seenAt,
            'occurred_at' => $this->occurredAt,
            'recorded_at' => $this->recordedAt,
            'evidence_kind' => $this->evidenceKind,
            'evidence' => $this->evidence,
            'reconciliation_id' => $this->reconciliationId,
            'applied' => $this->applied,
            'standing' => $this->standing,
        ] + ($personal ? ['actor' => $this->actor, 'reason' => $this->reason] : []);
    }
}
