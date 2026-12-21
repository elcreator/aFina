<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\ServicePeriods\ServicePeriod;

/**
 * What a package reports about one legal document, for DocumentRegistry::record(). The report is
 * identified by provider, connection, environment and the issuing system's own id (`externalId`);
 * recording it again changes nothing.
 *
 * The content (kind, direction, issuer, jurisdiction, series, number, format, dates, totals, recipient, service periods)
 * may change while the document is a draft and is frozen once it is issued: a report with other content
 * is refused. Links, files, provider identifiers, deadlines, recipient checks and statuses are added
 * later, never taken away.
 */
final readonly class DocumentChange
{
    public const PROVIDER = '/^[a-z][a-z0-9_.-]{1,63}$/D';
    public const CODE = '/^[a-z][a-z0-9_]{1,31}$/D';

    public string $connectionId;
    public ?string $issuedAt;

    /**
     * @param string $provider lowercase id of the issuing system or service, such as `efaktura`, `ksef` or `dolibarr`
     * @param string $externalId the issuing system's id of the document (1 to 191 characters)
     * @param string|null $issuerId the issuer's identity as it numbers documents, such as the seller's DIČ or NIP
     * @param string|null $jurisdiction ISO 3166-1 alpha-2 country whose rules the document follows, such as SK
     * @param string $series the numbering series the issuer uses, '' for none
     * @param string|null $number the legal number the issuer gave, unique per issuer, series and environment
     * @param string|null $format a LegalDocument::FORMATS value; `other` when null
     * @param list<DocumentLink> $links orders, payments and documents it belongs to
     * @param list<DocumentFile> $files from DocumentFiles::put()
     * @param array<string, string> $identifiers ids other systems gave it, such as `ksef_number`, `peppol_message_id`
     *        or `payment_reference`; one value per key, never changed
     * @param list<DocumentDeadline> $deadlines
     * @param list<RecipientCheck> $checks recipient discovery and VAT id validation
     * @param string $lifecycle draft, issued or cancelled
     * @param list<StatusReport> $statuses reports of the other dimensions (submission, delivery, response, reporting)
     * @param \DateTimeInterface|string|null $issuedAt when it was issued (UTC); the time of recording when issued now
     * @param list<ServicePeriod>|null $servicePeriods the service periods the document states, each with its line and amount; an
     *        empty list: it has none, null: the issuing system told nothing. Its dates are never filled in from them
     */
    public function __construct(
        public string $provider,
        public string $environment,
        public string $kind,
        public string $externalId,
        ?string $connectionId = null,
        public ?string $issuerId = null,
        public ?string $jurisdiction = null,
        public string $series = '',
        public ?string $number = null,
        public ?string $format = null,
        public ?DocumentDates $dates = null,
        public ?DocumentTotals $totals = null,
        public ?DocumentRecipient $recipient = null,
        public array $links = [],
        public array $files = [],
        public array $identifiers = [],
        public array $deadlines = [],
        public array $checks = [],
        public string $lifecycle = DocumentStatus::ISSUED,
        public array $statuses = [],
        \DateTimeInterface|string|null $issuedAt = null,
        public string $direction = LegalDocument::OUTBOUND,
        public ?array $servicePeriods = null,
    ) {
        $this->connectionId = $connectionId ?? '';
        $this->issuedAt = $issuedAt instanceof \DateTimeInterface ? Timestamp::format($issuedAt) : $issuedAt;

        $errors = [];
        $check = static function (bool $ok, string $error) use (&$errors): void {
            if (!$ok) {
                $errors[] = $error;
            }
        };

        $check(preg_match(self::PROVIDER, $provider) === 1, 'provider is a lowercase id');
        $check(in_array($environment, ['live', 'test'], true), 'environment is live or test');
        $check(in_array($kind, LegalDocument::KINDS, true), 'kind is one of ' . implode(', ', LegalDocument::KINDS));
        $check(in_array($direction, LegalDocument::DIRECTIONS, true), 'direction is outbound or inbound');
        $check(EventValidator::boundedString($externalId, 1, 191), 'externalId is 1 to 191 characters');
        $check(strlen($this->connectionId) <= 64, 'connectionId is at most 64 characters');
        $check($issuerId === null || EventValidator::boundedString($issuerId, 1, 64), 'issuerId is 1 to 64 characters');
        $check($jurisdiction === null || preg_match('/^[A-Z]{2}$/D', $jurisdiction) === 1, 'jurisdiction is an ISO 3166-1 alpha-2 code in upper case');
        $check(EventValidator::boundedString($series, 0, 64), 'series is at most 64 characters');
        $check($number === null || EventValidator::boundedString($number, 1, 191), 'number is 1 to 191 characters');
        $check($format === null || in_array($format, LegalDocument::FORMATS, true), 'format is one of ' . implode(', ', LegalDocument::FORMATS));
        $check(in_array($lifecycle, DocumentStatus::VALUES[DocumentStatus::LIFECYCLE], true), 'lifecycle is draft, issued or cancelled');
        $check($this->issuedAt === null || Timestamp::parse($this->issuedAt) !== null, 'issuedAt is an RFC 3339 UTC time with milliseconds');

        foreach ($identifiers as $key => $value) {
            $check(is_string($key) && preg_match(self::CODE, $key) === 1 && EventValidator::boundedString($value, 1, 191),
                'identifiers map lowercase keys such as ksef_number to strings of 1 to 191 characters');
        }

        foreach (['links' => DocumentLink::class, 'files' => DocumentFile::class, 'deadlines' => DocumentDeadline::class,
            'checks' => RecipientCheck::class, 'statuses' => StatusReport::class] as $name => $class) {
            foreach ($$name as $item) {
                $check($item instanceof $class, "{$name} are " . substr(strrchr($class, '\\'), 1) . ' objects');
            }
        }

        foreach ($statuses as $report) {
            $check(!$report instanceof StatusReport || $report->dimension !== DocumentStatus::LIFECYCLE, 'the lifecycle is given as lifecycle, not in statuses');
        }

        try {
            ServicePeriod::assertList($servicePeriods, $totals?->total->currency);
        } catch (\InvalidArgumentException $e) {
            $errors[] = rtrim($e->getMessage(), '.');
        }

        $originals = array_filter($files, static fn ($f) => $f instanceof DocumentFile && $f->role === DocumentFile::ORIGINAL);
        $check(count(array_unique(array_map(static fn (DocumentFile $f) => $f->sha256, $originals))) <= 1, 'a document has one original file');

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid document: ' . implode('; ', $errors) . '.');
        }
    }

    /**
     * The content frozen at issue, normalised.
     *
     * @param DocumentTotals|null $totals in place of the reported ones
     * @return array<string, mixed>
     */
    public function content(?DocumentTotals $totals = null): array
    {
        return $this->contentWith($totals ?? $this->totals, $this->servicePeriods);
    }

    /**
     * @param list<ServicePeriod>|null $servicePeriods
     * @return array<string, mixed>
     */
    private function contentWith(?DocumentTotals $totals, ?array $servicePeriods): array
    {
        return self::normalise([
            'kind' => $this->kind,
            'direction' => $this->direction,
            'issuer_id' => $this->issuerId,
            'jurisdiction' => $this->jurisdiction,
            'series' => $this->series,
            'number' => $this->number,
            'format' => $this->format ?? LegalDocument::OTHER,
            'dates' => $this->dates?->toArray(),
            'totals' => $totals?->toArray(),
            'recipient' => $this->recipient?->toArray(),
            'service_periods' => ServicePeriod::arrays($servicePeriods),
        ]);
    }

    public function contentHash(): string
    {
        return Jcs::hash($this->content());
    }

    /**
     * Whether this report is the content stored under $hash, where only one of the two has the tax detail: a package
     * that began or ceased to send it repeats a report of the same document, it does not change the document.
     */
    public function sameBesideTaxDetail(string $hash, ?DocumentTotals $stored): bool
    {
        return $this->sameBesideDetail($hash, $stored, $this->servicePeriods);
    }

    /**
     * The same for the tax detail and the service periods: each may be on one side only, the rest has to be equal.
     *
     * @param list<ServicePeriod>|null $storedPeriods
     */
    public function sameBesideDetail(string $hash, ?DocumentTotals $stored, ?array $storedPeriods): bool
    {
        $tax = $this->totals !== null && $stored !== null && $this->totals->hasTaxDetail() !== $stored->hasTaxDetail();
        $periods = ($this->servicePeriods === null) !== ($storedPeriods === null);

        return ($tax || $periods) && $hash === Jcs::hash($this->contentWith(
            $tax ? $this->totals->withTaxDetailOf($stored) : $this->totals,
            $periods ? $storedPeriods : $this->servicePeriods,
        ));
    }

    /**
     * Nulls dropped at every level, so a member left out and a null compare equal.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function normalise(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value === null) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::normalise($value);
            }
        }

        return $data;
    }
}
