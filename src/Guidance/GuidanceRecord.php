<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Documents\DocumentDates;

/**
 * One version of what is known about a topic for one jurisdiction and one registration of the seller. A released version
 * is never edited or removed: a changed rule or text is the next version of the same id, so a decision that names
 * `id@version` still finds the text and the sources it was made with. It holds no value for any setting.
 */
final readonly class GuidanceRecord
{
    /** @var list<GuidanceStatement> */
    public array $statements;

    /** @var list<string> */
    public array $limits;

    public string $reviewer;

    /**
     * @param string $id stable, starting with the package's name: `afina.sk_vat_payer.invoice_date`
     * @param int $version from 1; on a day that several versions of an id cover, the highest one applies
     * @param string $jurisdiction ISO 3166 code of the country, or the part of it, where the seller is registered
     * @param string $registration kind of registration there, as Capability::$entity (`vat_payer`). Required: a country
     *        alone selects no guidance
     * @param string $title translation key or plain text, as every text here
     * @param string $question what to ask an accountant or tax adviser
     * @param list<GuidanceStatement> $statements at least one law; product limits and examples beside it
     * @param list<string> $limits what it does not cover; at least one
     * @param string $effectiveFrom first day it covers, Y-m-d: not before the first day of the text that was read
     * @param string $reviewBy day by which the sources have to be read again
     * @param string|null $effectiveUntil last day it covers
     * @param string $reviewer the professional who answers for the content, as they agreed to be named; '' while nobody
     *        has reviewed it. Whoever read the sources for the package is not a reviewer
     * @param string|null $withdrawnOn day the package withdrew this version: it stays for history and is never relied on
     *        from that day. Adding it to a released version is allowed, as the review is
     * @param string $withdrawnReason why, as a translation key or plain text; required with the day
     */
    public function __construct(
        public string $id,
        public int $version,
        public GuidanceTopic $topic,
        public string $jurisdiction,
        public string $registration,
        public string $title,
        public string $question,
        array $statements,
        array $limits,
        public string $effectiveFrom,
        public string $reviewBy,
        public ?string $effectiveUntil = null,
        string $reviewer = '',
        public ?string $reviewedOn = null,
        public ?string $withdrawnOn = null,
        public string $withdrawnReason = '',
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+$/D', $id) !== 1 || strlen($id) > 120 || $version < 1) {
            throw new GuidanceException('Guidance has an id such as afina.sk_vat_payer.invoice_date and a version from 1.');
        }

        $name = "{$id}@{$version}";
        // Blanks name nobody, also a no-break space.
        $this->reviewer = (string) preg_replace('/^[\s\p{Z}\p{C}]+|[\s\p{Z}\p{C}]+$/u', '', $reviewer);

        if ($jurisdiction === '' || !Capability::jurisdiction($jurisdiction) || $registration === '' || !Capability::entity($registration)) {
            throw new GuidanceException("{$name}: guidance names the jurisdiction by its ISO 3166 code and the registration there, such as SK and vat_payer.");
        }

        if (trim($title) === '' || trim($question) === '') {
            throw new GuidanceException("{$name}: a title and a question for the adviser are required.");
        }

        if ($limits === [] || array_filter($limits, static fn ($l) => !is_string($l) || trim($l) === '') !== []) {
            throw new GuidanceException("{$name}: say what it does not cover.");
        }

        if (array_filter($statements, static fn ($s) => !$s instanceof GuidanceStatement) !== []) {
            throw new GuidanceException("{$name}: statements are a list of " . GuidanceStatement::class . '.');
        }

        foreach ([$effectiveFrom, $effectiveUntil, $reviewBy, $reviewedOn, $withdrawnOn] as $date) {
            if ($date !== null && !DocumentDates::date($date)) {
                throw new GuidanceException("{$name}: dates are calendar dates Y-m-d.");
            }
        }

        if ($effectiveUntil !== null && $effectiveUntil < $effectiveFrom) {
            throw new GuidanceException("{$name}: it ends before it starts.");
        }

        if (($this->reviewer === '') !== ($reviewedOn === null)) {
            throw new GuidanceException("{$name}: a review has a reviewer and a day.");
        }

        if ($withdrawnOn !== null && trim($withdrawnReason) === '') {
            throw new GuidanceException("{$name}: a withdrawal says why.");
        }

        if ($withdrawnOn === null && $withdrawnReason !== '') {
            throw new GuidanceException("{$name}: a withdrawal reason needs the day of the withdrawal.");
        }

        $laws = 0;

        foreach ($statements as $s) {
            if ($s->source === null) {
                continue;
            }

            $laws++;
            $source = $s->source;

            if ($source->jurisdiction !== $jurisdiction || !in_array($source->entity, ['', $registration], true) || $source->area !== $topic->area
                || !in_array($source->transaction, [TransactionType::ANY, $topic->transaction], true)) {
                throw new GuidanceException("{$name}: {$source->id} is about another jurisdiction, registration or topic.");
            }

            if (($source->effectiveFrom ?? '') > $effectiveFrom || ($source->effectiveUntil ?? '9999-12-31') < ($effectiveUntil ?? '9999-12-31')) {
                throw new GuidanceException("{$name}: {$source->id} does not cover all of its days.");
            }
        }

        if ($laws === 0) {
            throw new GuidanceException("{$name}: guidance names at least one source.");
        }

        $this->statements = array_values($statements);
        $this->limits = array_values($limits);
    }

    /** What a decision keeps: GuidanceLibrary::version() finds this version by it later. */
    public function ref(): string
    {
        return $this->id . '@' . $this->version;
    }

    /** Whether it is about the topic; one for TransactionType::ANY is about every transaction type of its area. */
    public function answers(GuidanceTopic $topic): bool
    {
        return $this->topic->area === $topic->area && in_array($this->topic->transaction, [TransactionType::ANY, $topic->transaction], true);
    }

    /** @return list<string> every text of it, as a translation key or plain text */
    public function texts(): array
    {
        return [$this->title, $this->question, ...$this->limits, ...array_map(static fn (GuidanceStatement $s) => $s->text, $this->statements)];
    }

    /** Whether it was withdrawn on or before the day. */
    public function withdrawn(string $day): bool
    {
        return $this->withdrawnOn !== null && $this->withdrawnOn <= $day;
    }

    public function covers(string $day): bool
    {
        return $this->effectiveFrom <= $day && ($this->effectiveUntil === null || $day <= $this->effectiveUntil);
    }

    /** The day the sources were read: of several, the earliest. Null while one of them was never verified. */
    public function sourcesCheckedOn(): ?string
    {
        $days = [];

        foreach ($this->statements as $s) {
            if ($s->source !== null) {
                $days[] = $s->source->checkedOn;
            }
        }

        return $days === [] || in_array(null, $days, true) ? null : min($days);
    }

    /** @return array<string, mixed> plain data for a decision record: the version and its sources, without the texts */
    public function toArray(): array
    {
        $sources = [];

        foreach ($this->statements as $s) {
            if ($s->source !== null) {
                $sources[] = ['id' => $s->source->id, 'provision' => $s->source->provision, 'version' => $s->source->version, 'source' => $s->source->source, 'checked_on' => $s->source->checkedOn] + ($s->source->authority === '' ? [] : ['authority' => $s->source->authority]);
            }
        }

        // Only what exists is listed, so the data of a version without it stays as it was.
        return [
            'ref' => $this->ref(),
            'topic' => (string) $this->topic,
            'jurisdiction' => $this->jurisdiction,
            'registration' => $this->registration,
            'effective_from' => $this->effectiveFrom,
            'effective_until' => $this->effectiveUntil,
            'sources' => $sources,
            'review_by' => $this->reviewBy,
            'reviewer' => $this->reviewer,
            'reviewed_on' => $this->reviewedOn,
        ] + ($this->withdrawnOn === null ? [] : ['withdrawn_on' => $this->withdrawnOn, 'withdrawn_reason' => $this->withdrawnReason]);
    }
}
