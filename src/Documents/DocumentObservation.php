<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\Unavailable;

/**
 * What a package saw of an issued document later, in the service that keeps it, for DocumentRegistry::observe(). It
 * stands beside the issued record and never changes it, its files, its lifecycle or its links.
 *
 * Something that could not be read is no observation: leave a field out or pass Unavailable, and record no deletion
 * without DeletionEvidence.
 */
final readonly class DocumentObservation
{
    public const CONTENT = 'content';
    public const STATE = 'state';
    public const FILE = 'file';
    public const FOLLOWER = 'follower';

    /** Fields aFina compares with what was issued and keeps the values of. */
    public const TEXTS = ['number', 'series', 'kind', 'payment_reference'];
    public const DATES = ['issue', 'supply', 'tax_point', 'payment'];
    public const MONEY = ['total', 'tax_base', 'vat'];

    /**
     * @param array<string, mixed> $data
     * @internal use the named constructors
     */
    private function __construct(
        public ObservedBy $by,
        public string $aspect,
        public string $subject,
        public string $kind,
        public array $data,
        public ?string $evidenceKind = null,
        public ?string $evidence = null,
    ) {
    }

    /**
     * The content as the service has it now. aFina compares it with what was issued.
     *
     * @param array<string, string|Money|bool|Unavailable|null> $fields the fields that were read: TEXTS as strings, DATES as
     *        Y-m-d, MONEY as Money, null for one known to be empty. Any other lowercase name, such as `recipient` or `lines`,
     *        says with true that the package found it different and with false that it is as issued; no value is kept of those.
     */
    public static function content(ObservedBy $by, array $fields): self
    {
        $read = [];

        foreach ($fields as $name => $value) {
            if (!is_string($name) || preg_match(DocumentChange::CODE, $name) !== 1) {
                throw new \InvalidArgumentException('An observed field has a lowercase name of 2 to 32 characters.');
            }

            if ($value instanceof Unavailable) {
                continue;
            }

            $ok = match (true) {
                in_array($name, self::TEXTS, true) => $value === null || EventValidator::boundedString($value, 1, 191),
                in_array($name, self::DATES, true) => $value === null || DocumentDates::date($value),
                in_array($name, self::MONEY, true) => $value === null || $value instanceof Money,
                default => is_bool($value),
            };

            if (!$ok) {
                throw new \InvalidArgumentException("The observed {$name} has the wrong type; see DocumentObservation::content().");
            }

            $read[$name] = $value instanceof Money ? $value->toArray() : $value;
        }

        return new self($by, self::CONTENT, '', RecordedObservation::EDITED, $read);
    }

    /**
     * The document is void or cancelled in the service. Report the lifecycle beside it with transition(): an observation
     * does not move it.
     */
    public static function voided(ObservedBy $by): self
    {
        return new self($by, self::STATE, '', RecordedObservation::VOIDED, []);
    }

    /** The service shows the document in force; recorded only after it was void, cancelled or deleted. */
    public static function inForce(ObservedBy $by): self
    {
        return new self($by, self::STATE, '', RecordedObservation::REOPENED, []);
    }

    /** The service no longer has the document. */
    public static function deleted(ObservedBy $by, DeletionEvidence $evidence): self
    {
        return new self($by, self::STATE, '', RecordedObservation::DELETED, [], $evidence->kind, $evidence->note);
    }

    /**
     * The file the service serves now, compared with the one aFina keeps in that role. Report it only when the service
     * gives the same bytes each time: many build a PDF anew for every download, and another hash then says nothing.
     */
    public static function file(ObservedBy $by, string $sha256, int $size, string $role = DocumentFile::ORIGINAL): self
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1 || $size < 0 || !in_array($role, DocumentFile::ROLES, true)) {
            throw new \InvalidArgumentException('An observed file has a SHA-256 of 64 lowercase hex characters, a size and a role of DocumentFile.');
        }

        return new self($by, self::FILE, $role, RecordedObservation::FILE_REPLACED, ['sha256' => $sha256, 'size' => $size]);
    }

    /**
     * Another document in the service that corrects, cancels or replaces this one, made there by somebody. It is only named
     * here, nothing is recorded or issued for it. One recorded in aFina links the original itself (DocumentLink::document()).
     *
     * @param string $relation corrects, cancels or replaces
     * @param string $externalId the service's id of the other document
     * @param string|null $documentId its id in aFina, when it is recorded there
     */
    public static function followedBy(ObservedBy $by, string $relation, string $externalId, ?string $number = null, ?string $documentId = null): self
    {
        if (!in_array($relation, ['corrects', 'cancels', 'replaces'], true) || !EventValidator::boundedString($externalId, 1, 191)
            || ($number !== null && !EventValidator::boundedString($number, 1, 191))) {
            throw new \InvalidArgumentException('A following document corrects, cancels or replaces, with an id and a number of 1 to 191 characters.');
        }

        return new self($by, self::FOLLOWER, $externalId, RecordedObservation::FOLLOWED,
            ['relation' => $relation, 'external_id' => $externalId, 'number' => $number, 'document_id' => $documentId]);
    }
}
