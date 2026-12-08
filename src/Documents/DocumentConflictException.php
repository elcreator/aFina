<?php

namespace Elcreator\aFina\Documents;

/**
 * A record() or attach() that would change issued evidence: other content than the issued document,
 * another original file, or another value of a provider identifier. Nothing was changed; a correction
 * is a new document that links the original.
 */
final class DocumentConflictException extends DocumentException
{
    /** @param list<string> $fields the fields that differ */
    public function __construct(public readonly array $fields, string $message)
    {
        parent::__construct($message);
    }
}
