<?php

namespace Elcreator\aFina\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only views of legal documents for packages, which never query `afina_documents` themselves. Every
 * answer carries the document's links and files; read a file with DocumentFiles::read(). Nothing before
 * the documents migration ran.
 */
final class DocumentQueries
{
    /** The most documents one call returns. */
    public const MAX_LIMIT = 500;

    public function __construct(private ?string $connection = null)
    {
    }

    /**
     * Documents linked to a shop order in one environment, newest first. Pass the source and type when a shop
     * has more than one kind of order. Page with `$offset` until a page comes back shorter than `$limit`.
     *
     * @param string|null $commerceSource the shop the order belongs to, such as `scommerce`; null: any
     * @param string|null $orderLocalType the order's type within that shop; null: any
     * @param int $limit 1 to MAX_LIMIT
     * @return list<LegalDocument>
     */
    public function forOrder(string $orderLocalId, string $environment, ?string $commerceSource = null, ?string $orderLocalType = null,
        int $limit = 100, int $offset = 0): array
    {
        if ($orderLocalId === '' || !$this->installed()) {
            return [];
        }

        $ids = $this->db()->table('afina_document_links')->where('type', DocumentLink::ORDER)->where('target_id', $orderLocalId)
            ->when($commerceSource !== null, static fn ($q) => $q->where('source', $commerceSource))
            ->when($orderLocalType !== null, static fn ($q) => $q->where('local_type', $orderLocalType))
            ->select('document_id');
        $rows = $this->db()->table('afina_documents')->whereIn('id', $ids)->where('environment', $environment)
            ->orderByDesc('id')->limit(max(1, min(self::MAX_LIMIT, $limit)))->offset(max(0, $offset))->get()->all();

        return $this->hydrateMany($rows);
    }

    /**
     * The providers that have an invoice, advance invoice or tax document of the order that is not cancelled, with the
     * connection of the newest one. Credit notes and receipts do not make a provider the order's issuer.
     *
     * @return array<string, string> connection id ('' when none) by provider
     */
    public function issuersOf(OrderIdentity $order): array
    {
        if (!$this->installed()) {
            return [];
        }

        return $this->db()->table('afina_documents')->where('environment', $order->environment)->where('direction', LegalDocument::OUTBOUND)
            ->whereIn('kind', [LegalDocument::INVOICE, LegalDocument::ADVANCE_INVOICE, LegalDocument::TAX_INVOICE])
            ->where(static fn ($q) => $q->whereNull('lifecycle')->orWhere('lifecycle', '!=', DocumentStatus::CANCELLED))
            ->whereIn('id', static fn ($q) => $q->select('document_id')->from('afina_document_links')->where('type', DocumentLink::ORDER)
                ->where('target_id', $order->localId)->where('source', $order->source)->where('local_type', $order->localType))
            ->orderBy('id')->pluck('connection_id', 'provider')->map(static fn ($id) => (string) $id)->all();
    }

    /** A document by its aFina id. */
    public function find(string $id): ?LegalDocument
    {
        return $this->one(fn () => $this->db()->table('afina_documents')->where('uuid', $id)->first());
    }

    /** A document by the issuing system's id, as DocumentChange names it (`connectionId` '' when none). */
    public function findByExternal(string $provider, string $connectionId, string $environment, string $externalId): ?LegalDocument
    {
        return $this->one(fn () => $this->db()->table('afina_documents')->where('provider', $provider)->where('connection_id', $connectionId)
            ->where('environment', $environment)->where('external_id', $externalId)->first());
    }

    /** A document by its legal number within the issuer's series. */
    public function findByNumber(string $environment, string $jurisdiction, string $issuerId, string $number, string $series = ''): ?LegalDocument
    {
        return $this->one(fn () => $this->db()->table('afina_documents')->where('environment', $environment)->where('jurisdiction', $jurisdiction)
            ->where('issuer_id', $issuerId)->where('series', $series)->where('number', $number)->first());
    }

    /**
     * The status reports of a document, oldest first, with `applied` false for the ones that came late.
     *
     * @param string|null $dimension one dimension, or all
     * @return list<StatusReport>
     */
    public function history(string $id, ?string $dimension = null): array
    {
        if (!$this->installed()) {
            return [];
        }

        $documentId = $this->db()->table('afina_documents')->where('uuid', $id)->value('id');

        return $documentId === null ? [] : $this->db()->table('afina_document_statuses')->where('document_id', $documentId)
            ->when($dimension !== null, static fn ($q) => $q->where('dimension', $dimension))->orderBy('id')->get()
            ->map(static fn (object $r) => new StatusReport(
                (string) $r->dimension,
                (string) $r->status,
                (string) self::time($r->status_at),
                $r->reason === null ? null : (string) $r->reason,
                $r->source === null ? null : (string) $r->source,
                $r->actor === null ? null : (string) $r->actor,
                $r->evidence === null ? null : (string) $r->evidence,
                $r->previous_status === null ? null : (string) $r->previous_status,
                (bool) $r->applied,
                $r->event_id === null ? null : (string) $r->event_id,
            ))->values()->all();
    }

    /**
     * What was seen later of a document in the service that keeps it, in the order it was recorded: never the issued
     * content, which is the document itself. `standing` marks what differs now.
     *
     * @return list<RecordedObservation>
     */
    public function observations(string $id): array
    {
        if (!$this->installed()) {
            return [];
        }

        $documentId = $this->db()->table('afina_documents')->where('uuid', $id)->value('id');

        return $documentId === null ? [] : ObservationStore::forDocuments($this->db(), [(int) $documentId])[(int) $documentId] ?? [];
    }

    /**
     * The deadlines of a document with where each stands (WatchedDeadline), the earliest end first.
     *
     * @return list<WatchedDeadline>
     */
    public function deadlines(string $id): array
    {
        if (!$this->installed()) {
            return [];
        }

        $documentId = $this->db()->table('afina_documents')->where('uuid', $id)->value('id');

        return $documentId === null ? [] : DeadlineStore::forDocuments($this->db(), [(int) $documentId => $id])[(int) $documentId] ?? [];
    }

    /**
     * @param list<object> $rows `afina_documents` rows
     * @return list<LegalDocument>
     * @internal for the kernel (DocumentRegistry, the admin layer and privacy)
     */
    public function hydrateMany(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (object $r) => $r->id, $rows);
        $files = $this->db()->table('afina_document_files')->whereIn('document_id', $ids)->orderBy('id')->get()->groupBy('document_id');
        $links = $this->db()->table('afina_document_links')->whereIn('document_id', $ids)->orderBy('id')->get()->groupBy('document_id');

        return array_map(static function (object $r) use ($files, $links) {
            $json = static fn (mixed $v) => $v === null ? null : json_decode((string) $v, true, 512, JSON_THROW_ON_ERROR);
            $dates = $json($r->dates);
            $totals = $json($r->totals);
            $recipient = $json($r->recipient);
            $periods = $json($r->service_periods ?? null); // no column before its migration ran
            $statuses = [];
            $checks = [];

            foreach ($json($r->checks) ?? [] as $kind => $check) {
                $checks[(string) $kind] = RecipientCheck::fromArray((string) $kind, $check);
            }

            foreach (DocumentStatus::DIMENSIONS as $dimension) {
                $statuses[$dimension] = $r->{$dimension} === null ? null : (string) $r->{$dimension};
            }

            return new LegalDocument(
                (string) $r->uuid,
                (string) $r->connection_id,
                (string) $r->provider,
                (string) $r->environment,
                (string) $r->external_id,
                (string) $r->kind,
                (string) $r->direction,
                $r->issuer_id === null ? null : (string) $r->issuer_id,
                $r->jurisdiction === null ? null : (string) $r->jurisdiction,
                (string) $r->series,
                $r->number === null ? null : (string) $r->number,
                (string) $r->format,
                $dates === null ? null : new DocumentDates($dates['time_zone'], $dates['issue'] ?? null, $dates['supply'] ?? null, $dates['tax_point'] ?? null, $dates['payment'] ?? null),
                $totals === null ? null : DocumentTotals::fromArray($totals),
                $recipient === null ? null : DocumentRecipient::fromArray($recipient),
                self::time($r->issued_at),
                $statuses,
                $json($r->status_times) ?? [],
                ($links->get($r->id) ?? collect())->map(static fn (object $l) => DocumentLink::fromRow((string) $l->type, (string) $l->relation,
                    (string) $l->target_id, (string) $l->source, (string) $l->local_type))->values()->all(),
                ($files->get($r->id) ?? collect())->map(static fn (object $f) => new DocumentFile(
                    (string) $f->role,
                    (string) $f->mime,
                    (string) $f->sha256,
                    (int) $f->size,
                    (string) $f->disk,
                    (string) $f->path,
                    $f->name === null ? null : (string) $f->name,
                    $f->profile === null ? null : (string) $f->profile,
                    $f->source_url === null ? null : (string) $f->source_url,
                    (string) $f->uuid,
                    Timestamp::fromLocal($f->erased_at),
                ))->values()->all(),
                $json($r->identifiers) ?? [],
                array_map(static fn (array $d) => DocumentDeadline::fromArray($d), $json($r->deadlines) ?? []),
                $checks,
                $r->retention_basis === null ? null : (string) $r->retention_basis,
                $r->retain_until === null ? null : substr((string) $r->retain_until, 0, 10),
                (string) Timestamp::fromLocal($r->created_at),
                (string) Timestamp::fromLocal($r->updated_at),
                Timestamp::fromLocal($r->restricted_at),
                $periods === null ? null : array_map(ServicePeriod::fromArray(...), $periods),
            );
        }, $rows);
    }

    private function one(\Closure $row): ?LegalDocument
    {
        if (!$this->installed()) {
            return null;
        }

        $row = $row();

        return $row === null ? null : $this->hydrateMany([$row])[0];
    }

    private function installed(): bool
    {
        return $this->db()->getSchemaBuilder()->hasTable('afina_documents');
    }

    /** A column stored in UTC without a zone; the times of a row and of an erasure are local, see Timestamp::fromLocal(). */
    private static function time(mixed $value): ?string
    {
        return $value === null ? null : Timestamp::format(Carbon::parse((string) $value, 'UTC'));
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
