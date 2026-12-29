<?php

namespace Elcreator\aFina\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Where packages record the legal documents they issue and report what happens to them. Each call is one
 * transaction on the kernel connection, joining the caller's when one is open, and publishes its events
 * through the outbox in it: `DocumentIssued` once, when the lifecycle reaches issued, and
 * `DocumentStatusChanged` for every other status that becomes current. Each event also wakes the
 * deliveries parked on the document's orders.
 *
 * Issued evidence is frozen: once issued, a report with other content, another original file or another
 * value of a provider identifier is refused with DocumentConflictException and nothing changes. A
 * correction or cancellation is a new document linked to the original (DocumentLink::document()).
 *
 * Idempotent: a report already recorded changes nothing; a status older than the current one of its
 * dimension is kept in the history only, without an event. In record(), a status without its own time
 * that its dimension already had is skipped, so retrying a record() never moves a status back; report
 * a retry with transition() or with the provider's time.
 *
 * What happens to an issued document later in its service (an edit, a void, a deletion, another file, a following
 * document) goes into observe(): records beside it, which change nothing here.
 *
 * Deadlines are watched by DeadlineWatcher; a status that becomes current fulfils the deadlines that name it
 * in the same transaction, and fulfil() reports one met otherwise. noLongerApplies() takes one off that does not
 * bind the document any more.
 */
final class DocumentRegistry
{
    private DocumentQueries $queries;
    private DocumentRetention $retention;

    public function __construct(private EventPublisher $publisher, ?DocumentRetention $retention = null, ?DocumentQueries $queries = null,
        private ?string $connection = null, private ?DocumentFiles $files = null)
    {
        $this->retention = $retention ?? new DocumentRetention();
        $this->queries = $queries ?? new DocumentQueries($connection);
    }

    /**
     * Records a document, or what is new about one already recorded under the same provider, connection,
     * environment and external id.
     *
     * @throws DocumentConflictException issued content, the original file or a provider identifier would change,
     *         or the legal number is taken by another document
     * @throws DocumentTransitionException a lifecycle move the document cannot make (cancelled -> issued)
     * @throws DocumentException a document link names no recorded document
     */
    public function record(DocumentChange $change): DocumentResult
    {
        return $this->db()->transaction(function (DbConnection $db) use ($change) {
            $this->checkLinks($db, $change->links);
            $row = $this->locate($db, $change);
            $created = false;

            if ($row === null) {
                $this->assertNumberFree($db, $change, null);
                $row = $this->create($db, $change);
                $created = $row !== null;
                // Nothing inserted: a concurrent record() of the same document won, or took the number meanwhile.
                $row ??= $this->locate($db, $change) ?? throw self::numberTaken($change);
            }

            $changed = $created;

            if (!$created && $row->content_hash !== $change->contentHash()) {
                if ($row->lifecycle === DocumentStatus::DRAFT) {
                    $this->writeContent($db, $row, $change);
                    $changed = true;
                } elseif (!$change->sameBesideDetail((string) $row->content_hash, ($issued = $this->hydrate($row))->totals, $issued->servicePeriods)) {
                    throw new DocumentConflictException(self::contentDiff($issued, $change),
                        "Document {$change->provider}:{$change->externalId} is issued with other content; record a correcting document that links it instead.");
                }
                // Else what was issued stays as it was recorded: newly reported tax detail or service periods are not stored, the result shows what is recorded.
            }

            $wakes = [];
            $changed = $this->append($db, $row, $change->links, $change->files, $change->identifiers, $change->deadlines, $change->checks, $wakes) || $changed;
            $events = [];
            $late = [];
            $reports = [];

            // A lifecycle the document already had, or a draft once it is past draft, is a replay of an older report.
            $replayed = $this->had($db, $row, DocumentStatus::LIFECYCLE, $change->lifecycle)
                || ($change->lifecycle === DocumentStatus::DRAFT && $row->lifecycle !== DocumentStatus::DRAFT);

            if ($created || ($change->lifecycle !== $row->lifecycle && !$replayed)) {
                $reports[] = new StatusReport(DocumentStatus::LIFECYCLE, $change->lifecycle, $change->issuedAt ?? Carbon::now(), source: $change->provider);
            }

            // Without its own time a status in a replayed report cannot be ordered: one the dimension had is skipped.
            $statuses = array_filter($change->statuses, fn (StatusReport $r) => !$r->defaultTime || !$this->had($db, $row, $r->dimension, $r->status));

            foreach ([...$reports, ...$statuses] as $report) {
                [$event, $isLate, $moved] = $this->report($db, $row, $report, $created && $report->dimension === DocumentStatus::LIFECYCLE);
                $events = $event === null ? $events : [...$events, $event];
                $late = $isLate ? [...$late, $report] : $late;
                $changed = $changed || $moved;
            }

            // After the reports: a publish locks the stream counter before the wake signal counter (Parking::wakeKey()).
            // A published report has woken every linked order already.
            if ($events === []) {
                self::wake($db, $wakes);
            }

            return new DocumentResult($this->reload($db, $row), $created, $changed, $events, $late);
        });
    }

    /**
     * Reports a status of one dimension of a recorded document.
     *
     * @throws DocumentException an unknown document
     * @throws DocumentTransitionException a lifecycle move the document cannot make
     */
    public function transition(string $documentId, StatusReport $report): DocumentResult
    {
        return $this->db()->transaction(function (DbConnection $db) use ($documentId, $report) {
            $row = $this->lockById($db, $documentId);
            [$event, $late, $moved] = $this->report($db, $row, $report);

            return new DocumentResult($this->reload($db, $row), false, $moved, $event === null ? [] : [$event], $late ? [$report] : []);
        });
    }

    /**
     * Adds files to a recorded document: receipts, acknowledgements, delivery evidence, a rendering, or the
     * original if it has none yet. A file it already holds in the same role is skipped.
     *
     * @throws DocumentException an unknown document
     * @throws DocumentConflictException another original
     */
    public function attach(string $documentId, DocumentFile ...$files): LegalDocument
    {
        return $this->amend($documentId, files: $files);
    }

    /**
     * Adds what became known after the document was recorded, without repeating its content.
     *
     * @param list<DocumentLink> $links
     * @param list<DocumentFile> $files
     * @param array<string, string> $identifiers such as the KSeF number or the Peppol message id
     * @param list<DocumentDeadline> $deadlines
     * @param list<RecipientCheck> $checks
     * @throws DocumentException an unknown document, or a document link to an unknown one
     * @throws DocumentConflictException another original, or another value of an identifier
     */
    public function amend(string $documentId, array $links = [], array $files = [], array $identifiers = [], array $deadlines = [], array $checks = []): LegalDocument
    {
        return $this->db()->transaction(function (DbConnection $db) use ($documentId, $links, $files, $identifiers, $deadlines, $checks) {
            $this->checkLinks($db, $links);
            $row = $this->lockById($db, $documentId);
            $wakes = [];
            $this->append($db, $row, $links, $files, $identifiers, $deadlines, $checks, $wakes);
            self::wake($db, $wakes);

            return $this->reload($db, $row);
        });
    }

    /**
     * Keeps, replaces or removes (null) the address where the buyer opens the document without a login, such as the
     * public page of an invoice in its service. It may be set at any time, also once the document is issued: it is no
     * legal content, so no hash or status changes, no event is published and no delivery wakes. Whoever has it can open the document, so
     * aFina gives it only to the shop's templates (SCommerce\BuyerDocuments) and to people who may open the document's files.
     *
     * @param string|null $url an https address of at most 2048 bytes without user name and password; its query string is kept
     * @return bool whether something changed. False also for a document restricted by an erasure, which gets no link again
     * @throws \InvalidArgumentException another kind of address; the message never contains it
     * @throws DocumentException an unknown document, or the migrations did not run
     * @throws CryptException aFina has no usable secret key
     */
    public function setBuyerLink(string $documentId, #[\SensitiveParameter] ?string $url): bool
    {
        $url = $url === null ? null : BuyerLink::checked($url);

        return $this->db()->transaction(function (DbConnection $db) use ($documentId, $url) {
            $row = $this->lockById($db, $documentId);

            if (!property_exists($row, BuyerLink::COLUMN)) {
                throw new DocumentException('aFina cannot keep links of documents yet; run the migrations.');
            }

            $stored = $row->{BuyerLink::COLUMN};

            if (($url === null ? $stored === null : BuyerLink::opened($documentId, $stored) === $url) || ($url !== null && $row->restricted_at !== null)) {
                return false;
            }

            $db->table('afina_documents')->where('id', $row->id)
                ->update([BuyerLink::COLUMN => $url === null ? null : BuyerLink::sealed($documentId, $url), 'updated_at' => Carbon::now()]);

            return true;
        });
    }

    /**
     * Records what was seen later of a document in the service that keeps it. The issued record, its files, statuses
     * and links stay as they are, no event is published and no delivery wakes, so nothing issues a document because of
     * it. Idempotent: what the latest observation already says is not recorded again.
     *
     * It joins the caller's transaction. After a DocumentConflictException record it once the refused transaction
     * has ended, or it is rolled back with that one.
     *
     * @return RecordedObservation|null null when there is nothing new, when aFina kept nothing to compare with, and for
     *         the content, file or follower of a document that was never issued
     * @throws DocumentException an unknown document, following document or reconciliation record, or the migrations did not run
     */
    public function observe(string $documentId, DocumentObservation $seen): ?RecordedObservation
    {
        return $this->db()->transaction(function (DbConnection $db) use ($documentId, $seen) {
            if (!ObservationStore::installed($db)) {
                throw new DocumentException('aFina cannot keep observations of documents yet; run the migrations.');
            }

            $row = $this->lockById($db, $documentId);
            $follower = $seen->data['document_id'] ?? null;

            if ($seen->aspect === DocumentObservation::FOLLOWER && $follower !== null) {
                if ($follower === (string) $row->uuid || !$db->table('afina_documents')->where('uuid', $follower)->exists()) {
                    throw new DocumentException("The following document is not another recorded one: {$follower}.");
                }
            }

            if ($seen->by->reconciliationId !== null && (new ReconciliationQueries($this->connection))->get($seen->by->reconciliationId) === null) {
                throw new DocumentException("No reconciliation record {$seen->by->reconciliationId}.");
            }

            return $row->issued_at === null && $seen->aspect !== DocumentObservation::STATE ? null : ObservationStore::add($db, (int) $row->id, $this->hydrate($row), $seen);
        }, 3); // two documents without observations can deadlock on the same index gap in MySQL
    }

    /**
     * Marks a deadline of the document met: it leaves the watch, also when it was overdue already (its
     * `DocumentDeadlineMissed` stays published; `late()` tells). Idempotent: a deadline already closed
     * stays as it is.
     *
     * @param string $kind the deadline's kind, such as DocumentDeadline::REPORT_BY
     * @param \DateTimeInterface|string|null $at when it was met (RFC 3339 UTC); now by default
     * @param string|null $evidence a reference to the proof: a document file id, a provider message id, a receipt number
     * @throws DocumentException an unknown document, or a document without a deadline of that kind
     */
    public function fulfil(string $documentId, string $kind, \DateTimeInterface|string|null $at = null, ?string $evidence = null): WatchedDeadline
    {
        $at = $at instanceof \DateTimeInterface ? Timestamp::format($at) : ($at ?? Timestamp::format(Carbon::now()));

        if (Timestamp::parse($at) === null) {
            throw new \InvalidArgumentException('A fulfilment time is an RFC 3339 UTC time with milliseconds or a DateTimeInterface.');
        }

        self::assertEvidence($evidence);

        return $this->onDeadline($documentId, $kind, static fn (DbConnection $db, object $row) => DeadlineStore::fulfil($db, $row, $at, null, $evidence, Carbon::now()));
    }

    /**
     * Says that a deadline the package set no longer applies, such as after the invoice was cancelled or handed over
     * another way. It leaves the watch without counting as met or as waived by an operator, and the code, the time and
     * the evidence stay with it. A `DocumentDeadlineMissed` published before stays published. Idempotent: a deadline
     * already closed stays as it is, so a retry or a late cancellation is harmless; the returned state tells.
     *
     * @param string $kind the deadline's kind, such as DocumentDeadline::REPORT_BY
     * @param string $code why, as a code of the package such as `INVOICE_CANCELLED`; never text or personal data
     * @param string|null $evidence a reference to the proof, such as the id of the cancelling document
     * @throws DocumentException an unknown document, a document without a deadline of that kind, or missing migrations
     */
    public function noLongerApplies(string $documentId, string $kind, string $code, ?string $evidence = null): WatchedDeadline
    {
        if (preg_match('/^[A-Z][A-Z0-9_]{2,63}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('A reason code is 3 to 64 upper-case letters, digits and underscores, such as INVOICE_CANCELLED.');
        }

        self::assertEvidence($evidence);

        return $this->onDeadline($documentId, $kind, static fn (DbConnection $db, object $row) => DeadlineStore::noLongerApplies($db, $row, $code, $evidence, Carbon::now()));
    }

    /**
     * Sets a watched deadline aside with the operator's reason. Idempotent for a waived one.
     *
     * @throws DocumentException an unknown document or deadline, or one that is fulfilled or no longer applies
     * @internal for the admin layer, which checks afina_manage; packages use fulfil() or noLongerApplies()
     */
    public function waive(string $documentId, string $kind, string $reason, string $actor): WatchedDeadline
    {
        if (trim($reason) === '' || trim($actor) === '') {
            throw new \InvalidArgumentException('Waiving a deadline needs a reason and an actor.');
        }

        return $this->onDeadline($documentId, $kind, static fn (DbConnection $db, object $row, object $document) => DeadlineStore::waive($db, $row, trim($reason),
            trim($actor), $document->restricted_at !== null, Carbon::now()));
    }

    private static function assertEvidence(?string $evidence): void
    {
        if ($evidence !== null && ($evidence === '' || mb_strlen($evidence) > 191)) {
            throw new \InvalidArgumentException('The evidence of a deadline is 1 to 191 characters.');
        }
    }

    /** @param \Closure(DbConnection, object, object): bool $move */
    private function onDeadline(string $documentId, string $kind, \Closure $move): WatchedDeadline
    {
        return $this->db()->transaction(function (DbConnection $db) use ($documentId, $kind, $move) {
            $document = $this->lockById($db, $documentId);
            $row = DeadlineStore::locked($db, (int) $document->id, $kind) ?? throw new DocumentException("Document {$documentId} has no {$kind} deadline.");
            $move($db, $row, $document);

            return DeadlineStore::hydrate($db->table(DeadlineStore::TABLE)->where('id', $row->id)->first(), (string) $document->uuid);
        });
    }

    /** @return object|null the new row; null when a unique key made the insert a no-op */
    private function create(DbConnection $db, DocumentChange $change): ?object
    {
        $now = Carbon::now();
        $uuid = (string) Str::uuid();
        // insertOrIgnore: a duplicate does not abort the caller's transaction on PostgreSQL.
        $db->table('afina_documents')->insertOrIgnore([
            'uuid' => $uuid,
            'provider' => $change->provider,
            'connection_id' => $change->connectionId,
            'environment' => $change->environment,
            'external_id' => $change->externalId,
            'lifecycle' => DocumentStatus::DRAFT, // report() moves it to the reported lifecycle
            'status_times' => '{}',
            'created_at' => $now,
            'updated_at' => $now,
        ] + self::contentColumns($change));

        return $db->table('afina_documents')->where('uuid', $uuid)->first();
    }

    /** @throws DocumentConflictException another document holds the legal number */
    private function assertNumberFree(DbConnection $db, DocumentChange $change, ?int $ownId): void
    {
        if ($change->issuerId === null || $change->number === null || $change->jurisdiction === null) {
            return;
        }

        $taken = $db->table('afina_documents')->where('environment', $change->environment)->where('jurisdiction', $change->jurisdiction)
            ->where('issuer_id', $change->issuerId)->where('series', $change->series)->where('number', $change->number)
            ->when($ownId !== null, static fn ($q) => $q->where('id', '!=', $ownId))->exists();

        if ($taken) {
            throw self::numberTaken($change);
        }
    }

    private function writeContent(DbConnection $db, object $row, DocumentChange $change): void
    {
        // Without the key a draft whose periods were withdrawn would keep them; before the migration there is no such column.
        $columns = self::contentColumns($change) + (property_exists($row, 'service_periods') ? ['service_periods' => null] : []);

        if ($row->restricted_at !== null) {
            unset($columns['recipient']); // an erased copy is not refilled
        }

        $this->assertNumberFree($db, $change, (int) $row->id);
        $db->table('afina_documents')->where('id', $row->id)->update($columns + ['updated_at' => Carbon::now()]);
    }

    /** @return array<string, mixed> */
    private static function contentColumns(DocumentChange $change): array
    {
        return [
            'kind' => $change->kind,
            'direction' => $change->direction,
            'issuer_id' => $change->issuerId,
            'jurisdiction' => $change->jurisdiction,
            'series' => $change->series,
            'number' => $change->number,
            'format' => $change->format ?? LegalDocument::OTHER,
            'issue_date' => $change->dates?->issue,
            'dates' => self::json($change->dates?->toArray()),
            'total_minor' => $change->totals?->total->amount_minor,
            'currency' => $change->totals?->total->currency,
            'totals' => self::json($change->totals?->toArray()),
            'recipient' => self::json($change->recipient?->toArray()),
            'content_hash' => $change->contentHash(),
        ] + ($change->servicePeriods === null ? [] : ['service_periods' => self::json(ServicePeriod::arrays($change->servicePeriods))]);
    }

    /**
     * Applies one status report.
     *
     * @param bool $initial the first lifecycle of a new document: draft is then a status to record, not a no-op
     * @return array{0: ?string, 1: bool, 2: bool} the event published, whether the report came late, whether a status changed
     */
    private function report(DbConnection $db, object $row, StatusReport $report, bool $initial = false): array
    {
        $row = $db->table('afina_documents')->where('id', $row->id)->first();
        $dimension = $report->dimension;
        $current = $initial ? null : $row->{$dimension};
        $times = (array) json_decode((string) ($row->status_times ?? '{}'), true);
        $history = $db->table('afina_document_statuses')->where('document_id', $row->id)->where('dimension', $dimension);

        if ($history->clone()->where('status', $report->status)->where('status_at', self::column($report->at))->exists()) {
            return [null, false, false];
        }

        $restricted = $row->restricted_at !== null;

        // The same status reported again later: its time moves on so an older report stays late; no event.
        if ($report->status === $current) {
            if (isset($times[$dimension]) && $report->at > $times[$dimension]) {
                $db->table('afina_document_statuses')->insert(self::historyRow($row, $report, $current, true, null, $restricted));
                $times[$dimension] = $report->at;
                $db->table('afina_documents')->where('id', $row->id)->update(['status_times' => self::json($times), 'updated_at' => Carbon::now()]);
            }

            return [null, false, false];
        }

        $late = $dimension === DocumentStatus::LIFECYCLE
            ? !DocumentStatus::allowed($dimension, $current, $report->status)
            : isset($times[$dimension]) && $report->at < $times[$dimension];

        if ($late && $dimension === DocumentStatus::LIFECYCLE && !$history->clone()->where('status', $report->status)->exists()) {
            throw new DocumentTransitionException((string) $current, $report->status);
        }

        $eventId = $late ? null : IntegrationEvent::newId();
        $db->table('afina_document_statuses')->insert(self::historyRow($row, $report, $current, !$late, $eventId, $restricted));

        if ($late) {
            return [null, true, false];
        }

        $times[$dimension] = $report->at;
        $update = [$dimension => $report->status, 'status_times' => self::json($times), 'updated_at' => Carbon::now()];

        if ($dimension === DocumentStatus::LIFECYCLE && $report->status === DocumentStatus::ISSUED) {
            $document = $this->hydrate($row);
            // Without the column the migration is still to come: it moves what counts from the issue date only.
            $counted = property_exists($row, 'retention_year');
            $dates = $counted || $document->dates === null ? $document->dates : new DocumentDates($document->dates->timeZone, $document->dates->issue);
            $retention = $this->retention->for($document->jurisdiction, $document->kind, $dates, $counted ? $document->servicePeriods : null);
            $counted && $update['retention_year'] = $dates === null ? null : DocumentRetention::yearOf($document->kind, $dates, $document->servicePeriods);
            $update += ['issued_at' => self::column($report->at), 'retention_basis' => $retention['basis'], 'retain_until' => $retention['until']];
        }

        $db->table('afina_documents')->where('id', $row->id)->update($update);
        DeadlineStore::closeByStatus($db, (int) $row->id, $dimension, $report->status, $report->at, $report->evidence, Carbon::now());
        $document = $this->reload($db, $row);

        if ($dimension === DocumentStatus::LIFECYCLE && $report->status === DocumentStatus::DRAFT) {
            return [null, false, true]; // a new draft: nothing to announce yet
        }

        $this->publisher->publish($dimension === DocumentStatus::LIFECYCLE && $report->status === DocumentStatus::ISSUED
            ? DocumentEvents::issued($document, $eventId)
            : DocumentEvents::statusChanged($document, $dimension, $current, $eventId));

        foreach ($document->orderSubjects() as $subject) {
            Parking::wakeKey($db, $subject->key(), Carbon::now());
        }

        return [$eventId, false, true];
    }

    /** @param list<string> $subjectKeys */
    private static function wake(DbConnection $db, array $subjectKeys): void
    {
        foreach (array_unique($subjectKeys) as $key) {
            Parking::wakeKey($db, $key, Carbon::now());
        }
    }

    /**
     * @param list<DocumentLink> $links
     * @param list<DocumentFile> $files
     * @param array<string, string> $identifiers
     * @param list<DocumentDeadline> $deadlines
     * @param list<RecipientCheck> $checks
     * @param list<string> $wakes receives the subject keys of newly linked orders, for the caller to wake (wake())
     * @return bool whether anything was added
     */
    private function append(DbConnection $db, object $row, array $links, array $files, array $identifiers, array $deadlines, array $checks, array &$wakes): bool
    {
        $document = $this->hydrate($db->table('afina_documents')->where('id', $row->id)->first());
        $restricted = $document->restrictedAt !== null;
        $now = Carbon::now();
        $changed = false;

        // The stored original and every incoming one must be the same content.
        $originals = array_map(static fn (DocumentFile $f) => $f->sha256,
            array_filter([$document->original(), ...$files], static fn (?DocumentFile $f) => $f?->role === DocumentFile::ORIGINAL));

        if (count(array_unique($originals)) > 1) {
            throw new DocumentConflictException(['original'], "Document {$document->id} would hold two different original files; an original is never replaced.");
        }

        $held = array_map(static fn (DocumentLink $l) => $l->key(), $document->links);

        foreach ($links as $link) {
            if (!in_array($link->key(), $held, true)) {
                $db->table('afina_document_links')->insert(['document_id' => $row->id, 'type' => $link->type, 'relation' => $link->relation,
                    'source' => $link->source, 'local_type' => $link->localType, 'target_id' => $link->id, 'created_at' => $now]);
                $held[] = $link->key();
                $changed = true;

                // A delivery parked on the newly linked order may have waited for this document.
                if ($link->type === DocumentLink::ORDER) {
                    $wakes[] = Subject::of(['source' => $link->source, 'entity_type' => $link->localType, 'entity_id' => $link->id])->key();
                }
            }
        }

        $stored = $document->files;

        $locked = false;

        foreach ($files as $file) {
            // After an erasure renderings stay removed.
            if (($restricted && $file->role === DocumentFile::VISUAL) || array_filter($stored, static fn (DocumentFile $f) => $f->sameAs($file)) !== []) {
                continue;
            }

            // Under the files lock an erasure cannot delete these bytes between this check and the commit.
            if (!$locked) {
                DocumentFiles::lock($db);
                $locked = true;
            }

            if (!($this->files ?? Container::getInstance()->make(DocumentFiles::class))->exists($file)) {
                throw new DocumentFileException("The bytes of the {$file->role} file are missing on its disk; store it again with DocumentFiles::put().");
            }

            $db->table('afina_document_files')->insert([
                'uuid' => (string) Str::uuid(), 'document_id' => $row->id, 'role' => $file->role, 'mime' => $file->mime, 'name' => $file->name,
                'profile' => $file->profile, 'sha256' => $file->sha256, 'size' => $file->size, 'disk' => $file->disk, 'path' => $file->path,
                'source_url' => $file->sourceUrl, 'created_at' => $now,
            ]);
            $stored[] = $file;
            $changed = true;
        }

        $update = [];
        $ids = $document->identifiers;

        foreach ($identifiers as $key => $value) {
            if (isset($ids[$key]) && $ids[$key] !== $value) {
                throw new DocumentConflictException(["identifiers.{$key}"], "Document {$document->id} already has another {$key}.");
            }

            if (!isset($ids[$key])) {
                $ids[$key] = $value;
                $update['identifiers'] = self::json($ids);
            }
        }

        $dues = [];
        $watch = [];

        foreach ($document->deadlines as $deadline) {
            $dues[$deadline->kind] = $deadline->toArray();
        }

        foreach ($deadlines as $deadline) {
            if (($dues[$deadline->kind] ?? null) !== $deadline->toArray()) {
                $dues[$deadline->kind] = $deadline->toArray();
                $watch[$deadline->kind] = $deadline;
                $update['deadlines'] = self::json(array_values($dues));
            }
        }

        if ($watch !== [] && DeadlineStore::installed($db)) {
            foreach ($watch as $deadline) {
                DeadlineStore::put($db, (int) $row->id, $deadline, $now);
            }

            // A deadline recorded after the status that meets it is met already.
            DeadlineStore::closeByHistory($db, (int) $row->id, $now);
        }

        $latest = array_map(static fn (RecipientCheck $c) => $c->toArray(), $document->checks);

        foreach ($restricted ? [] : $checks as $check) {
            if (!isset($latest[$check->kind]) || $latest[$check->kind]['at'] < $check->at) {
                $latest[$check->kind] = $check->toArray();
                $update['checks'] = self::json($latest);
            }
        }

        if ($update !== [] || $changed) {
            $db->table('afina_documents')->where('id', $row->id)->update($update + ['updated_at' => $now]);
        }

        return $update !== [] || $changed;
    }

    /**
     * A status history row; after an erasure without the reason and the actor, which may name a person.
     *
     * @return array<string, mixed>
     */
    private static function historyRow(object $row, StatusReport $report, ?string $previous, bool $applied, ?string $eventId, bool $restricted): array
    {
        $reason = !$restricted && $report->reason !== null ? SecretMask::redact($report->reason, 500) : null;

        return [
            'document_id' => $row->id,
            'dimension' => $report->dimension,
            'status' => $report->status,
            'previous_status' => $previous,
            'reason' => $reason === '' ? null : $reason,
            'source' => $report->source,
            'actor' => $restricted ? null : $report->actor,
            'evidence' => $report->evidence,
            'status_at' => self::column($report->at),
            'applied' => $applied,
            'event_id' => $eventId,
            'created_at' => Carbon::now(),
        ];
    }

    private function had(DbConnection $db, object $row, string $dimension, string $status): bool
    {
        return $db->table('afina_document_statuses')->where('document_id', $row->id)->where('dimension', $dimension)->where('status', $status)->exists();
    }

    /** @param list<DocumentLink> $links */
    private function checkLinks(DbConnection $db, array $links): void
    {
        foreach ($links as $link) {
            if ($link->type === DocumentLink::DOCUMENT && !$db->table('afina_documents')->where('uuid', $link->id)->exists()) {
                throw new DocumentException("The link {$link->relation} names no recorded document: {$link->id}.");
            }
        }
    }

    /** @return list<string> the content fields that differ */
    private static function contentDiff(LegalDocument $document, DocumentChange $change): array
    {
        $stored = DocumentChange::normalise([
            'kind' => $document->kind, 'direction' => $document->direction, 'issuer_id' => $document->issuerId, 'jurisdiction' => $document->jurisdiction,
            'series' => $document->series, 'number' => $document->number, 'format' => $document->format, 'dates' => $document->dates?->toArray(),
            'totals' => $document->totals?->toArray(), 'recipient' => $document->recipient?->toArray(),
            'service_periods' => ServicePeriod::arrays($document->servicePeriods),
        ]);
        $given = $change->content();
        $fields = array_values(array_filter(array_unique([...array_keys($stored), ...array_keys($given)]), static fn ($k) => ($stored[$k] ?? null) != ($given[$k] ?? null)));

        return $fields === [] ? ['content'] : $fields;
    }

    private static function numberTaken(DocumentChange $change): DocumentConflictException
    {
        return new DocumentConflictException(['number'], "Another document already holds number {$change->number} of issuer {$change->issuerId}"
            . ($change->series === '' ? '' : " in series {$change->series}") . '.');
    }

    private function locate(DbConnection $db, DocumentChange $change): ?object
    {
        return $db->table('afina_documents')->where('provider', $change->provider)->where('connection_id', $change->connectionId)
            ->where('environment', $change->environment)->where('external_id', $change->externalId)->lockForUpdate()->first();
    }

    private function lockById(DbConnection $db, string $documentId): object
    {
        return $db->table('afina_documents')->where('uuid', $documentId)->lockForUpdate()->first() ?? throw new DocumentException("No document {$documentId}.");
    }

    private function hydrate(object $row): LegalDocument
    {
        return $this->queries->hydrateMany([$row])[0];
    }

    private function reload(DbConnection $db, object $row): LegalDocument
    {
        return $this->hydrate($db->table('afina_documents')->where('id', $row->id)->first());
    }

    private static function json(?array $value): ?string
    {
        return $value === null ? null : json_encode($value === [] ? new \stdClass() : $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function column(string $time): string
    {
        return (string) Timestamp::parse($time)?->format('Y-m-d H:i:s.v');
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
