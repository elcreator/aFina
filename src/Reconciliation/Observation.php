<?php

namespace Elcreator\aFina\Reconciliation;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Timestamp;

/**
 * What one side looked like when it was read, in the fields of an EntitySchema. The connector translates both sides
 * into the same words: the same VAT rate, customer or status is the same string on both.
 */
final readonly class Observation
{
    public const PRESENT = 'present';
    public const DELETED = 'deleted';
    public const UNAVAILABLE = 'unavailable';

    public string $observedAt;

    /** @param array<string, mixed> $fields */
    private function __construct(
        public string $state,
        public array $fields = [],
        public ?DeletionEvidence $evidence = null,
        public ?Unavailable $unavailable = null,
        public ?string $revision = null,
        ?\DateTimeInterface $observedAt = null,
    ) {
        if ($revision !== null && !EventValidator::boundedString($revision, 1, 191)) {
            throw new \InvalidArgumentException('The revision of an observation is 1 to 191 characters.');
        }

        $this->observedAt = Timestamp::format($observedAt ?? Carbon::now());
    }

    /**
     * @param array<string, mixed> $fields by field key. null is known to be empty; a field that was not read is an
     *        Unavailable or left out, never null or zero.
     * @param string|null $revision the side's own revision, such as a last-modified time or an ETag; null when it has
     *        none that moves with every change
     */
    public static function present(array $fields, ?string $revision = null, ?\DateTimeInterface $observedAt = null): self
    {
        return new self(self::PRESENT, $fields, revision: $revision, observedAt: $observedAt);
    }

    public static function deleted(DeletionEvidence $evidence, ?\DateTimeInterface $observedAt = null): self
    {
        return new self(self::DELETED, evidence: $evidence, observedAt: $observedAt);
    }

    /** @param string $reason one of Unavailable's reasons */
    public static function unavailable(string $reason, ?\DateTimeInterface $observedAt = null): self
    {
        return new self(self::UNAVAILABLE, unavailable: new Unavailable($reason), observedAt: $observedAt);
    }
}
