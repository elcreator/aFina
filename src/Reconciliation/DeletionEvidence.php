<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Security\SecretMask;

/**
 * What proves that an entity is deleted. Nothing else makes one missing: a timeout, a refusal, an incomplete page
 * or an entity no list names is not in this list, and the last one is a reason to read the entity by its id.
 */
final readonly class DeletionEvidence
{
    /** The service knows no such id, and the connection is proven to read that scope. */
    public const NOT_FOUND_BY_ID = 'not_found_by_id';
    /** The service returned the entity marked as deleted. */
    public const TOMBSTONE = 'tombstone';
    /** Its verified event or audit log says so. */
    public const EVENT = 'event';
    /** The shop's own record is gone. */
    public const LOCAL_RECORD = 'local_record';

    private function __construct(public string $kind, public string $note)
    {
    }

    /** @param string $accessProof what the same connection read in the same scope right before or after, such as `GET /organizations/1` */
    public static function notFoundById(string $accessProof): self
    {
        return self::of(self::NOT_FOUND_BY_ID, $accessProof);
    }

    /** @param string $note the field and value that mark it */
    public static function tombstone(string $note): self
    {
        return self::of(self::TOMBSTONE, $note);
    }

    /** @param string $eventId id of the verified event or log entry */
    public static function event(string $eventId): self
    {
        return self::of(self::EVENT, $eventId);
    }

    public static function localRecord(string $note): self
    {
        return self::of(self::LOCAL_RECORD, $note);
    }

    private static function of(string $kind, string $note): self
    {
        $note = trim(SecretMask::redact($note, 191));

        if ($note === '') {
            throw new \InvalidArgumentException('A deletion needs its evidence.');
        }

        return new self($kind, $note);
    }

    /** @return array{kind: string, note: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'note' => $this->note];
    }
}
