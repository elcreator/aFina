<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\ServicePeriods\ServicePeriod;

/**
 * A legal document a package issued, as aFina holds it: an invoice delivered through Peppol or KSeF, a
 * fiscal receipt, an ERP invoice. aFina stores what the package reports and never builds, numbers or
 * checks the document itself. UTC times are RFC 3339 with milliseconds; legal dates are in `dates`.
 */
final readonly class LegalDocument
{
    public const INVOICE = 'invoice';
    public const CREDIT_NOTE = 'credit_note';
    public const ADVANCE_INVOICE = 'advance_invoice';
    public const TAX_INVOICE = 'tax_invoice';
    public const FISCAL_RECEIPT = 'fiscal_receipt';
    public const OTHER = 'other';
    public const KINDS = [self::INVOICE, self::CREDIT_NOTE, self::ADVANCE_INVOICE, self::TAX_INVOICE, self::FISCAL_RECEIPT, self::OTHER];

    public const PEPPOL_BIS3 = 'peppol_bis3';
    public const KSEF_FA = 'ksef_fa';
    public const ISDOC = 'isdoc';
    public const FACTUR_X = 'factur_x';
    public const UBL = 'ubl';
    public const PDF = 'pdf';
    public const FORMATS = [self::PEPPOL_BIS3, self::KSEF_FA, self::ISDOC, self::FACTUR_X, self::UBL, self::PDF, self::OTHER];

    /** Inbound is reserved for received invoices; aFina has no logic for them yet. */
    public const OUTBOUND = 'outbound';
    public const INBOUND = 'inbound';
    public const DIRECTIONS = [self::OUTBOUND, self::INBOUND];

    /** Event source and entity type of document events. */
    public const SOURCE = 'afina';
    public const ENTITY = 'legal_document';

    /**
     * @param string $connectionId the package's connection, '' when none
     * @param array<string, ?string> $statuses current status per dimension (DocumentStatus::DIMENSIONS), null when none was reported
     * @param array<string, ?string> $statusTimes when each current status happened, UTC
     * @param list<DocumentLink> $links
     * @param list<DocumentFile> $files
     * @param array<string, string> $identifiers ids other systems gave it (ksef_number, peppol_message_id, ...)
     * @param list<DocumentDeadline> $deadlines
     * @param array<string, RecipientCheck> $checks the latest discovery and VAT validation, by kind
     * @param string|null $retainUntil the last day it must be kept (Y-m-d), null until a period applies
     * @param string|null $restrictedAt set by an erasure: access restricted, renderings and copies of personal data removed
     * @param list<ServicePeriod>|null $servicePeriods as the document states them; empty: it has none, null: nobody told
     */
    public function __construct(
        public string $id,
        public string $connectionId,
        public string $provider,
        public string $environment,
        public string $externalId,
        public string $kind,
        public string $direction,
        public ?string $issuerId,
        public ?string $jurisdiction,
        public string $series,
        public ?string $number,
        public string $format,
        public ?DocumentDates $dates,
        public ?DocumentTotals $totals,
        public ?DocumentRecipient $recipient,
        public ?string $issuedAt,
        public array $statuses,
        public array $statusTimes,
        public array $links,
        public array $files,
        public array $identifiers,
        public array $deadlines,
        public array $checks,
        public ?string $retentionBasis,
        public ?string $retainUntil,
        public string $createdAt,
        public string $updatedAt,
        public ?string $restrictedAt = null,
        public ?array $servicePeriods = null,
    ) {
    }

    public function status(string $dimension = DocumentStatus::LIFECYCLE): ?string
    {
        return $this->statuses[$dimension] ?? null;
    }

    /** The original file: the structured document, or the PDF where it is the invoice. */
    public function original(): ?DocumentFile
    {
        return $this->filesOf(DocumentFile::ORIGINAL)[0] ?? null;
    }

    /** @return list<DocumentFile> */
    public function filesOf(string $role): array
    {
        return array_values(array_filter($this->files, static fn (DocumentFile $file) => $file->role === $role));
    }

    public function file(string $fileId): ?DocumentFile
    {
        foreach ($this->files as $file) {
            if ($file->id === $fileId) {
                return $file;
            }
        }

        return null;
    }

    /** @return list<DocumentLink> */
    public function linksOf(string $type): array
    {
        return array_values(array_filter($this->links, static fn (DocumentLink $link) => $link->type === $type));
    }

    /** The subject of its events: the document itself (`afina:legal_document:<id>`). */
    public function subject(): Subject
    {
        return Subject::of(['source' => self::SOURCE, 'entity_type' => self::ENTITY, 'entity_id' => $this->id]);
    }

    /**
     * The orders it belongs to as event subjects (`scommerce:order:42`): its events wake deliveries parked on them.
     *
     * @return list<Subject>
     */
    public function orderSubjects(): array
    {
        return array_map(static fn (DocumentLink $l) => Subject::of(['source' => $l->source, 'entity_type' => $l->localType, 'entity_id' => $l->id]),
            $this->linksOf(DocumentLink::ORDER));
    }

    /**
     * Metadata for lists, exports and agent tools: no file location. The recipient and the checks, personal data
     * for a sole trader, only with $personal; so are the free text and the evidence reference of a tax exemption.
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $personal = false): array
    {
        $out = [
            'id' => $this->id,
            'connection_id' => $this->connectionId,
            'provider' => $this->provider,
            'environment' => $this->environment,
            'external_id' => $this->externalId,
            'kind' => $this->kind,
            'direction' => $this->direction,
            'issuer_id' => $this->issuerId,
            'jurisdiction' => $this->jurisdiction,
            'series' => $this->series,
            'number' => $this->number,
            'format' => $this->format,
            'dates' => $this->dates?->toArray(),
            'totals' => $personal ? $this->totals?->toArray() : self::publicTotals($this->totals),
            'service_periods' => ServicePeriod::arrays($this->servicePeriods),
            'issued_at' => $this->issuedAt,
            'statuses' => $this->statuses,
            'status_times' => $this->statusTimes,
            'orders' => array_map(static fn (DocumentLink $l) => ['source' => $l->source, 'type' => $l->localType, 'id' => $l->id], $this->linksOf(DocumentLink::ORDER)),
            'payments' => array_map(static fn (DocumentLink $l) => ['id' => $l->id, 'relation' => $l->relation], $this->linksOf(DocumentLink::PAYMENT)),
            'documents' => array_map(static fn (DocumentLink $l) => ['id' => $l->id, 'relation' => $l->relation], $this->linksOf(DocumentLink::DOCUMENT)),
            'files' => array_map(static fn (DocumentFile $file) => $file->toArray(), $this->files),
            'identifiers' => $this->identifiers,
            'deadlines' => array_map(static fn (DocumentDeadline $d) => $d->toArray(), $this->deadlines),
            'retention_basis' => $this->retentionBasis,
            'retain_until' => $this->retainUntil,
            'restricted' => $this->restrictedAt !== null,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        if ($personal) {
            $out['recipient'] = $this->recipient?->toArray();
            $out['checks'] = array_map(static fn (RecipientCheck $c) => $c->toArray(), $this->checks);
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function publicTotals(?DocumentTotals $totals): ?array
    {
        $out = $totals?->toArray();

        foreach ($out['tax_components'] ?? [] as $i => $component) {
            $hidden = array_keys(array_diff_key(array_filter($component['exemption'] ?? [], static fn ($v) => $v !== null), ['code' => 1]));

            if ($hidden !== []) {
                // Named, so that hidden does not read as unknown.
                $out['tax_components'][$i]['exemption'] = ['code' => $component['exemption']['code'], 'hidden' => $hidden];
            }
        }

        return $out;
    }
}
