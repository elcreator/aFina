<?php

namespace Elcreator\aFina\Documents;

/** What a DocumentRegistry call did. */
final readonly class DocumentResult
{
    /**
     * @param bool $created a new document
     * @param bool $changed the stored document changed: content of a draft, a status, a link, a file, an identifier, a deadline or a check
     * @param list<string> $eventIds the events published, in order
     * @param list<StatusReport> $late reports older than the current status of their dimension, or a lifecycle the document had
     *        already passed: kept in the history only
     */
    public function __construct(
        public LegalDocument $document,
        public bool $created,
        public bool $changed,
        public array $eventIds = [],
        public array $late = [],
    ) {
    }
}
