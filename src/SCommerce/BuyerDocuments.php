<?php

namespace Elcreator\aFina\SCommerce;

use Elcreator\aFina\Documents\BuyerLink;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservationStore;
use Elcreator\aFina\Documents\RecordedObservation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * The invoices of an order for its order page and e-mails, with the address where the buyer opens each one.
 * Whoever has such an address can open the document: show it only to the buyer of the order.
 */
final class BuyerDocuments
{
    public function __construct(private ?LoggerInterface $logger = null)
    {
    }

    /**
     * The issued documents of the order that have a link, in the order's own environment, oldest first and a correction
     * right after the document it corrects. Left out: drafts, cancelled documents and those last seen void or deleted in their
     * service, received ones, and those restricted by an erasure. A correction is listed when it is linked to this order itself.
     * An empty list when there is nothing to show, before the migrations ran and after an error: a shop page must open without it.
     *
     * @return list<array{kind: string, number: ?string, issue_date: ?string, url: string}> kind is one of
     *         LegalDocument::KINDS, issue_date the legal date (Y-m-d)
     */
    public function of(Model $order): array
    {
        try {
            $id = (string) $order->getKey();

            return $id === '' ? [] : $this->read($id, OrderMapper::environmentOf($order->getAttributes()));
        } catch (\Throwable $e) {
            try {
                $this->logger?->warning('aFina could not list the documents of an order for its buyer.', ['exception' => $e::class]);
            } catch (\Throwable) {
            }

            return [];
        }
    }

    /** @return list<array{kind: string, number: ?string, issue_date: ?string, url: string}> */
    private function read(string $orderId, string $environment): array
    {
        $db = DB::connection();

        // Asked first: a failed query would abort a surrounding PostgreSQL transaction.
        if (!$db->getSchemaBuilder()->hasTable('afina_documents') || !$db->getSchemaBuilder()->hasColumn('afina_documents', BuyerLink::COLUMN)) {
            return [];
        }

        $rows = $db->table('afina_documents')->where('environment', $environment)->where('direction', LegalDocument::OUTBOUND)
            ->where('lifecycle', DocumentStatus::ISSUED)->whereNull('restricted_at')->whereNotNull(BuyerLink::COLUMN)
            ->whereIn('id', static fn ($q) => $q->select('document_id')->from('afina_document_links')->where('type', DocumentLink::ORDER)
                ->where('source', OrderMapper::SOURCE)->where('local_type', 'order')->where('target_id', $orderId))
            ->orderBy('id')->get(['id', 'uuid', 'kind', 'number', 'issue_date', BuyerLink::COLUMN]);

        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->map(static fn (object $r) => (int) $r->id)->all();
        $seen = ObservationStore::forDocuments($db, $ids);
        $corrected = $db->table('afina_document_links')->whereIn('document_id', $ids)->where('type', DocumentLink::DOCUMENT)->where('relation', 'corrects')
            ->orderByDesc('id')->pluck('target_id', 'document_id')->all();
        $shown = [];

        foreach ($rows as $row) {
            $gone = array_filter($seen[(int) $row->id] ?? [], static fn (RecordedObservation $o) => $o->standing
                && in_array($o->kind, [RecordedObservation::VOIDED, RecordedObservation::DELETED], true));

            $url = BuyerLink::opened((string) $row->uuid, (string) $row->{BuyerLink::COLUMN});

            if ($gone !== [] || $url === null) {
                continue;
            }

            $shown[(string) $row->uuid] = [
                'kind' => (string) $row->kind,
                'number' => $row->number === null ? null : (string) $row->number,
                'issue_date' => $row->issue_date === null ? null : substr((string) $row->issue_date, 0, 10),
                'url' => $url,
            ];
        }

        $under = [];

        foreach ($rows as $row) {
            if (isset($shown[(string) $row->uuid])) {
                $parent = (string) ($corrected[$row->id] ?? '');
                $under[isset($shown[$parent]) && $parent !== (string) $row->uuid ? $parent : ''][] = (string) $row->uuid;
            }
        }

        // Each document, then what corrects it, then the next one.
        $list = [];
        $next = array_reverse($under[''] ?? []);

        while ($next !== []) {
            $id = array_pop($next);
            $list[] = $shown[$id];
            array_push($next, ...array_reverse($under[$id] ?? []));
        }

        return $list;
    }
}
