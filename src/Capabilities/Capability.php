<?php

namespace Elcreator\aFina\Capabilities;

use Elcreator\aFina\Documents\DocumentDates;

/**
 * One line of a declaration: what the package does in one area with one transaction type, for one jurisdiction,
 * kind of legal entity and API edition, from one day on. A line covers exactly what it names; list another country,
 * entity or edition as its own line, also when all that can be said about it is `unverified`.
 */
final readonly class Capability
{
    /**
     * @param string $jurisdiction ISO 3166 code (`SK`, `CA-QC`) the line was tested for; '' for behaviour that does
     *        not look at the country. '' never answers for a country, except `unsupported`.
     * @param string $entity kind of legal entity the line was tested for, as the package names it (`vat_payer`,
     *        `non_vat_payer`); '' when the package does not tell them apart
     * @param string $edition API edition as the package names it; '' when the package knows one only
     * @param CapabilityEvidence|null $evidence required for every level but `unverified`
     * @param string|null $effectiveFrom first day it holds, Y-m-d; required for every level but `unverified`
     * @param string|null $effectiveUntil last day it holds
     * @param list<string> $limits what it does not cover, translation keys or plain text
     * @param string $manualRoute what a person does instead, or besides; translation key or plain text. Required
     *        for `assisted`, `external_only` and `unsupported`
     * @param list<CapabilityNeed> $needs settings and permissions without which it does not happen
     * @param string $reviewer who answers for this line; '' while nobody has reviewed it
     */
    public function __construct(
        public CapabilityArea $area,
        public TransactionType $transaction,
        public CapabilityLevel $level,
        public string $jurisdiction = '',
        public string $entity = '',
        public string $edition = '',
        public ?CapabilityEvidence $evidence = null,
        public ?string $effectiveFrom = null,
        public ?string $effectiveUntil = null,
        public array $limits = [],
        public string $manualRoute = '',
        public array $needs = [],
        public string $reviewer = '',
        public ?string $reviewedOn = null,
    ) {
        $line = "{$area->value}/{$transaction->value}";
        $claim = $level !== CapabilityLevel::UNVERIFIED;

        if (!self::jurisdiction($jurisdiction)) {
            throw new InvalidCapabilityException("{$line}: a jurisdiction is an ISO 3166 code such as SK or CA-QC, or empty.");
        }

        if (!self::entity($entity)) {
            throw new InvalidCapabilityException("{$line}: a kind of legal entity is a lowercase code such as vat_payer, or empty.");
        }

        if ($edition !== trim($edition) || strlen($edition) > 64) {
            throw new InvalidCapabilityException("{$line}: an API edition has at most 64 characters.");
        }

        if ($claim && $evidence === null) {
            throw new InvalidCapabilityException("{$line}: {$level->value} needs evidence with a source and a reproducible test; without it declare unverified.");
        }

        foreach ([$effectiveFrom, $effectiveUntil, $reviewedOn] as $date) {
            if ($date !== null && !DocumentDates::date($date)) {
                throw new InvalidCapabilityException("{$line}: dates are calendar dates Y-m-d.");
            }
        }

        if ($claim && $effectiveFrom === null) {
            throw new InvalidCapabilityException("{$line}: {$level->value} says from which day it holds.");
        }

        if ($effectiveFrom !== null && $effectiveUntil !== null && $effectiveUntil < $effectiveFrom) {
            throw new InvalidCapabilityException("{$line}: it ends before it starts.");
        }

        if ($claim && $level !== CapabilityLevel::AUTOMATED && trim($manualRoute) === '') {
            throw new InvalidCapabilityException("{$line}: {$level->value} says what a person does.");
        }

        if (!array_is_list($limits) || array_filter($limits, static fn ($l) => !is_string($l) || trim($l) === '') !== []) {
            throw new InvalidCapabilityException("{$line}: limits are a list of texts.");
        }

        if (!array_is_list($needs) || array_filter($needs, static fn ($n) => !$n instanceof CapabilityNeed) !== []) {
            throw new InvalidCapabilityException("{$line}: needs are a list of " . CapabilityNeed::class . '.');
        }

        if ($needs !== [] && in_array($level, [CapabilityLevel::EXTERNAL_ONLY, CapabilityLevel::UNSUPPORTED], true)) {
            throw new InvalidCapabilityException("{$line}: {$level->value} depends on no setting or permission.");
        }

        if ((trim($reviewer) === '') !== ($reviewedOn === null)) {
            throw new InvalidCapabilityException("{$line}: a review has a reviewer and a day.");
        }
    }

    public static function jurisdiction(string $value): bool
    {
        return $value === '' || preg_match('/^[A-Z]{2}(?:-[A-Z0-9]{1,3})?$/D', $value) === 1;
    }

    public static function entity(string $value): bool
    {
        return $value === '' || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $value) === 1;
    }

    public function holdsOn(string $day): bool
    {
        return ($this->effectiveFrom === null || $this->effectiveFrom <= $day) && ($this->effectiveUntil === null || $day <= $this->effectiveUntil);
    }
}
