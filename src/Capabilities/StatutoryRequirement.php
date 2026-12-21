<?php

namespace Elcreator\aFina\Capabilities;

use Elcreator\aFina\Documents\DocumentDates;

/**
 * What a law asks for, as the package's docs/legal-basis.md records it. It says nothing about what any package
 * does, and no capability answers for it: whether a setup meets it is for the owner and their adviser.
 */
final readonly class StatutoryRequirement
{
    /**
     * @param string $id entry of docs/legal-basis.md, such as `LB-SK-VAT-76`
     * @param string $provision act and section as read, such as `222/2004 Z. z. § 76 ods. 1`
     * @param string $version the text relied on, such as `in force on 2026-01-01`
     * @param string $source https address of the text
     * @param string $entity kind of legal entity it is for, as Capability::$entity; '' when it names none
     * @param string|null $checkedOn day it was compared with that text; null: not verified
     * @param string|null $effectiveFrom first day it applies, when known, or of the oldest text that was read
     * @param string $language language of the official text, such as `sk`; '' when not said
     * @param string $authority who publishes the text at that address, such as a ministry's legal portal; '' when not said
     */
    public function __construct(
        public string $id,
        public CapabilityArea $area,
        public string $jurisdiction,
        public string $summary,
        public string $provision = '',
        public string $version = '',
        public string $source = '',
        public ?string $checkedOn = null,
        public TransactionType $transaction = TransactionType::ANY,
        public string $entity = '',
        public ?string $effectiveFrom = null,
        public ?string $effectiveUntil = null,
        public string $language = '',
        public string $authority = '',
    ) {
        if (preg_match('/^LB-[A-Z0-9]+(?:-[A-Z0-9]+)*$/D', $id) !== 1) {
            throw new InvalidCapabilityException('A statutory requirement names its entry of docs/legal-basis.md, such as LB-SK-VAT-76.');
        }

        if ($jurisdiction === '' || !Capability::jurisdiction($jurisdiction) || !Capability::entity($entity) || trim($summary) === '') {
            throw new InvalidCapabilityException("{$id}: a jurisdiction and a summary are required.");
        }

        if ($language !== '' && preg_match('/^[a-z]{2,3}$/D', $language) !== 1) {
            throw new InvalidCapabilityException("{$id}: a language is a lowercase ISO 639 code such as sk.");
        }

        foreach ([$checkedOn, $effectiveFrom, $effectiveUntil] as $date) {
            if ($date !== null && !DocumentDates::date($date)) {
                throw new InvalidCapabilityException("{$id}: dates are calendar dates Y-m-d.");
            }
        }

        if ($checkedOn !== null && (trim($provision) === '' || trim($version) === '' || !CapabilityEvidence::address($source))) {
            throw new InvalidCapabilityException("{$id}: a checked requirement names its provision, the version read and the https address.");
        }
    }

    /** Whether its text was compared with the law; not whether anyone meets it. */
    public function verified(): bool
    {
        return $this->checkedOn !== null;
    }
}
