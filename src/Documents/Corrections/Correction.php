<?php

namespace Elcreator\aFina\Documents\Corrections;

use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventValidator;

/**
 * A correction of an issued document as its source reports it: a credit note, a debit note, a tax-only correction,
 * a cancellation or a replacement. Its source and key are its stable identity: reporting it again changes nothing.
 */
final readonly class Correction
{
    public const CORRECTS = 'corrects';
    public const CANCELS = 'cancels';
    public const REPLACES = 'replaces';
    public const RELATIONS = [self::CORRECTS, self::CANCELS, self::REPLACES];

    /** Issued through the issuer's API by a package. */
    public const API = 'api';
    /** Issued outside it, such as by hand in the issuer's own screens when its API cannot issue it; needs evidence and an actor. */
    public const EXTERNAL = 'external';
    public const ROUTES = [self::API, self::EXTERNAL];

    /**
     * @param string $originalId the aFina id of the document corrected
     * @param string $source the package that reports it, or `manager`
     * @param string $key the source's stable id of the correction, such as the issuer's id of the credit note
     * @param list<CorrectionLine> $lines the changes; empty for a cancellation or replacement, which takes everything left,
     *        or for a correcting document whose VAT breakdown tells them
     * @param string|null $documentId the aFina id of the correcting document, once recorded
     * @param string|null $issuedOn its legal issue date (Y-m-d)
     * @param string|null $evidence where the outside route left its proof, such as the issuer's number of the credit note
     * @param string|null $actor who issued it by the outside route, such as `manager:7`
     * @param string|null $reasonCode why, as a code (`return`, `discount`, `tax_rate`, ...)
     * @param string|null $documentExternalId the source's external id the correcting document will have, when it differs
     *        from the key: while the correction has no document yet, a document of the source recorded under that id is
     *        its document and is not counted apart from it. A documentId equal to the originalId is a cancellation in
     *        place: the issuer cancelled the original itself and made no correcting document (CANCELS, external route).
     */
    public function __construct(
        public string $originalId,
        public string $source,
        public string $key,
        public string $currency,
        public array $lines = [],
        public string $relation = self::CORRECTS,
        public ?string $documentId = null,
        public ?string $issuedOn = null,
        public string $route = self::API,
        public ?string $evidence = null,
        public ?string $actor = null,
        public ?string $reasonCode = null,
        public ?string $documentExternalId = null,
    ) {
        $errors = [];
        $check = static function (bool $ok, string $error) use (&$errors): void {
            $ok || $errors[] = $error;
        };

        $check(EventValidator::boundedString($originalId, 1, 191), 'the original document id');
        $check(preg_match(DocumentChange::PROVIDER, $source) === 1, 'the source (a lowercase id)');
        $check(EventValidator::boundedString($key, 1, 191), 'a key of 1 to 191 characters');
        $check(CurrencyTable::exponent($currency) !== null, 'a known currency');
        $check(in_array($relation, self::RELATIONS, true), 'the relation: ' . implode(', ', self::RELATIONS));
        $check(in_array($route, self::ROUTES, true), 'the route: ' . implode(', ', self::ROUTES));
        $check(array_is_list($lines) && array_reduce($lines, static fn (bool $ok, mixed $l) => $ok && $l instanceof CorrectionLine, true), 'lines as CorrectionLine');
        $check($documentId === null || EventValidator::boundedString($documentId, 1, 191), 'the correcting document id');
        $check($issuedOn === null || DocumentDates::date($issuedOn), 'the issue date as Y-m-d');
        $check($evidence === null || EventValidator::boundedString($evidence, 1, 191), 'evidence of 1 to 191 characters');
        $check($actor === null || EventValidator::boundedString($actor, 1, 64), 'an actor of 1 to 64 characters');
        $check($reasonCode === null || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $reasonCode) === 1, 'the reason as a lowercase code');
        $check($route === self::API || ($evidence !== null && $actor !== null), 'evidence and an actor for the external route');
        $check($documentExternalId === null || EventValidator::boundedString($documentExternalId, 1, 191), 'a document external id of 1 to 191 characters');
        $check($documentId !== $originalId || ($relation === self::CANCELS && $route === self::EXTERNAL),
            'a cancellation by the external route to name the original as its own document');

        $keys = array_map(static fn (CorrectionLine $l) => $l->treatment() . '|' . $l->lineKey, array_filter($lines, static fn ($l) => $l instanceof CorrectionLine));
        $check(count($keys) === count(array_unique($keys)), 'each treatment of a line once');

        if ($errors !== []) {
            throw new \InvalidArgumentException('A correction needs ' . implode('; ', $errors) . '.');
        }
    }

    /** These lines in place of the given ones. */
    public function withLines(array $lines): self
    {
        return new self($this->originalId, $this->source, $this->key, $this->currency, $lines, $this->relation, $this->documentId, $this->issuedOn,
            $this->route, $this->evidence, $this->actor, $this->reasonCode, $this->documentExternalId);
    }

    /** Whether it records the original's own cancellation by the issuer, with no correcting document. */
    public function inPlace(): bool
    {
        return $this->documentId === $this->originalId;
    }

    public function netMinor(): int
    {
        return array_sum(array_map(static fn (CorrectionLine $l) => $l->baseDeltaMinor + $l->vatDeltaMinor, $this->lines));
    }
}
