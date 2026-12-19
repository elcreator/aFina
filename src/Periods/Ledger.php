<?php

namespace Elcreator\aFina\Periods;

use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Events\EventValidator;

/** The books whose periods are opened and locked together: one ledger of one legal entity at one connection. */
final readonly class Ledger
{
    public const GENERAL = 'general';

    public string $connectionId;

    /**
     * @param string $provider the accounting system, such as zoho
     * @param string $entity the legal entity as that system names it, such as its organization id; '' when not known
     * @param string $ledger a part that is locked by itself, such as `sales` or `vat`; GENERAL when there is one
     */
    public function __construct(public string $provider, public string $environment, public string $entity = '', public string $ledger = self::GENERAL, ?string $connectionId = null)
    {
        $this->connectionId = $connectionId ?? '';

        if (preg_match(DocumentChange::PROVIDER, $provider) !== 1 || !in_array($environment, ['live', 'test'], true) || strlen($this->connectionId) > 64
            || !EventValidator::boundedString($entity, 0, 64) || preg_match(DocumentChange::CODE, $ledger) !== 1) {
            throw new \InvalidArgumentException('A ledger has a lowercase provider, the environment live or test, an entity and a connection id of at most 64 characters and a lowercase ledger code.');
        }
    }
}
