<?php

namespace Elcreator\aFina\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;

/**
 * The rows of `afina_document_deadlines`, one per document and kind: what the package declared and the
 * watch state. Every move is a conditional update on the state it starts from, so concurrent workers
 * and late reports never move a deadline twice or back.
 *
 * @internal for the kernel (DocumentRegistry, DocumentQueries, DeadlineWatcher, the admin layer and privacy)
 */
final class DeadlineStore
{
    public const TABLE = 'afina_document_deadlines';

    public static function installed(DbConnection $db): bool
    {
        return $db->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * Records a deadline or its replacement. A replacement with another end reopens a deadline still watched,
     * so it can warn and be missed again for that end; a closed one stays so. An end already
     * announced (a replay that brings an earlier end back) gets its state and events back instead, so each end
     * is announced once.
     */
    public static function put(DbConnection $db, int $documentId, DocumentDeadline $deadline, Carbon $now): void
    {
        $row = $db->table(self::TABLE)->where('document_id', $documentId)->where('kind', $deadline->kind)->lockForUpdate()->first();
        $dueAt = self::column($deadline->dueAt());
        $data = [
            'due' => $deadline->due,
            'time_zone' => $deadline->timeZone,
            'basis' => $deadline->basis,
            'fulfilled_by' => $deadline->fulfilledBy === [] ? null : json_encode($deadline->fulfilledBy, JSON_THROW_ON_ERROR),
            'due_at' => $dueAt,
            'updated_at' => $now,
        ];

        if ($row === null) {
            $db->table(self::TABLE)->insert($data + ['document_id' => $documentId, 'kind' => $deadline->kind, 'state' => WatchedDeadline::OPEN, 'created_at' => $now]);

            return;
        }

        $moved = in_array($row->state, WatchedDeadline::WATCHED, true) && self::column($row->due_at) !== $dueAt;
        $seen = self::announced($row)[$dueAt] ?? [];
        $reset = [
            'state' => isset($seen['missed_event_id']) ? WatchedDeadline::OVERDUE : (isset($seen['approaching_event_id']) ? WatchedDeadline::WARNED : WatchedDeadline::OPEN),
            'warned_at' => $seen['warned_at'] ?? null,
            'approaching_event_id' => $seen['approaching_event_id'] ?? null,
            'overdue_at' => $seen['overdue_at'] ?? null,
            'missed_event_id' => $seen['missed_event_id'] ?? null,
        ];

        $db->table(self::TABLE)->where('id', $row->id)->update($data + ($moved ? $reset : []));
    }

    /**
     * The announcements of a row with one more for its current end, as the `announced` column stores them.
     *
     * @param array<string, string> $values warned_at and approaching_event_id, or overdue_at and missed_event_id
     */
    public static function announce(object $row, array $values): string
    {
        $announced = self::announced($row);
        $end = self::column($row->due_at);
        $announced[$end] = $values + ($announced[$end] ?? []);

        return json_encode($announced, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array<string, string>> end of the last day => what was announced for it */
    private static function announced(object $row): array
    {
        return $row->announced === null ? [] : (array) json_decode((string) $row->announced, true, 4, JSON_THROW_ON_ERROR);
    }

    /**
     * Fulfils the watched deadlines of a document that name this status, as of the status time.
     *
     * @return int how many it fulfilled
     */
    public static function closeByStatus(DbConnection $db, int $documentId, string $dimension, string $status, string $at, ?string $evidence, Carbon $now): int
    {
        if (!self::installed($db)) {
            return 0;
        }

        $closed = 0;

        foreach (self::watchedOf($db, $documentId) as $row) {
            if (self::hydrateDeadline($row)->fulfilledOn($dimension, $status)) {
                $closed += self::fulfil($db, $row, $at, "{$dimension}:{$status}", $evidence, $now) ? 1 : 0;
            }
        }

        return $closed;
    }

    /**
     * Fulfils the watched deadlines of a document whose status the document already reached: the earliest
     * applied report of any status it names, for a deadline recorded after that status.
     */
    public static function closeByHistory(DbConnection $db, int $documentId, Carbon $now): void
    {
        foreach (self::watchedOf($db, $documentId) as $row) {
            $first = null;

            foreach (self::hydrateDeadline($row)->fulfilledBy as $dimension => $statuses) {
                $report = $db->table('afina_document_statuses')->where('document_id', $documentId)->where('dimension', $dimension)
                    ->whereIn('status', $statuses)->where('applied', true)->orderBy('status_at')->orderBy('id')->first();

                if ($report !== null && ($first === null || self::column($report->status_at) < self::column($first->status_at))) {
                    $first = $report;
                }
            }

            if ($first !== null) {
                self::fulfil($db, $row, self::time($first->status_at), "{$first->dimension}:{$first->status}", $first->evidence, $now);
            }
        }
    }

    /** @return bool whether it moved: false once closed */
    public static function fulfil(DbConnection $db, object $row, string $at, ?string $status, ?string $evidence, Carbon $now): bool
    {
        return $db->table(self::TABLE)->where('id', $row->id)->whereIn('state', WatchedDeadline::WATCHED)->update([
            'state' => WatchedDeadline::FULFILLED,
            'fulfilled_at' => self::column($at),
            'fulfilled_status' => $status,
            'evidence' => $evidence,
            'updated_at' => $now,
        ]) === 1;
    }

    /** @return bool whether it moved: false once closed */
    public static function noLongerApplies(DbConnection $db, object $row, string $code, ?string $evidence, Carbon $now): bool
    {
        if (!property_exists($row, 'not_applicable_code')) {
            throw new DocumentException('Run the aFina migrations first.');
        }

        return $db->table(self::TABLE)->where('id', $row->id)->whereIn('state', WatchedDeadline::WATCHED)->update([
            'state' => WatchedDeadline::NOT_APPLICABLE,
            'not_applicable_at' => self::column($now),
            'not_applicable_code' => $code,
            'evidence' => $evidence,
            'updated_at' => $now,
        ]) === 1;
    }

    /**
     * Sets a watched deadline aside. After an erasure the reason, which may name a person, is not kept; the actor
     * is the manager's id (`manager:<id>`), staff rather than the data subject, and stays.
     *
     * @return bool whether it moved: false when waived already
     * @throws DocumentException a fulfilled deadline, or one that no longer applies
     */
    public static function waive(DbConnection $db, object $row, string $reason, string $actor, bool $restricted, Carbon $now): bool
    {
        if ($row->state === WatchedDeadline::FULFILLED) {
            throw new DocumentException("The {$row->kind} deadline is fulfilled already; there is nothing to waive.");
        }

        if ($row->state === WatchedDeadline::NOT_APPLICABLE) {
            throw new DocumentException("The {$row->kind} deadline no longer applies already; there is nothing to waive.");
        }

        $reason = $restricted ? null : SecretMask::redact($reason, 500);

        return $db->table(self::TABLE)->where('id', $row->id)->whereIn('state', WatchedDeadline::WATCHED)->update([
            'state' => WatchedDeadline::WAIVED,
            'waived_at' => $now,
            'waive_reason' => $reason === '' ? null : $reason,
            'waived_by' => mb_substr($actor, 0, 64),
            'updated_at' => $now,
        ]) === 1;
    }

    /**
     * Copies the deadlines documents recorded before the watch table existed (the migration). One a status the
     * document reached meets starts fulfilled, as at insert; one whose last day already ended otherwise starts as
     * overdue without an event: nobody reported it met, and announcing every old deadline at once on the first
     * run would flood the subscribers. Re-runnable: a row there already stays.
     */
    public static function adopt(DbConnection $db, Carbon $now): void
    {
        $db->table('afina_documents')->whereNotNull('deadlines')->select(['id', 'deadlines'])->chunkById(200, static function ($documents) use ($db, $now) {
            foreach ($documents as $document) {
                $inserted = [];

                foreach ((array) json_decode((string) $document->deadlines, true) as $data) {
                    try {
                        $deadline = DocumentDeadline::fromArray((array) $data);
                    } catch (\Throwable) {
                        continue;
                    }

                    $added = $db->table(self::TABLE)->insertOrIgnore([
                        'document_id' => $document->id,
                        'kind' => $deadline->kind,
                        'due' => $deadline->due,
                        'time_zone' => $deadline->timeZone,
                        'basis' => $deadline->basis,
                        'fulfilled_by' => $deadline->fulfilledBy === [] ? null : json_encode($deadline->fulfilledBy, JSON_THROW_ON_ERROR),
                        'due_at' => self::column($deadline->dueAt()),
                        'state' => WatchedDeadline::OPEN,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $inserted = $added === 1 ? [...$inserted, $deadline->kind] : $inserted;
                }

                if ($inserted !== []) {
                    // As at insert: a status the document reached meanwhile meets the deadline; what is left and past is overdue.
                    self::closeByHistory($db, (int) $document->id, $now);
                    $db->table(self::TABLE)->where('document_id', $document->id)->whereIn('kind', $inserted)->where('state', WatchedDeadline::OPEN)
                        ->where('due_at', '<=', self::column($now))->update(['state' => WatchedDeadline::OVERDUE, 'overdue_at' => self::column($now)]);
                }
            }
        });
    }

    /** Blanks the waiver reasons of a document (an erasure). */
    public static function forget(DbConnection $db, int $documentId): void
    {
        if (self::installed($db)) {
            $db->table(self::TABLE)->where('document_id', $documentId)->update(['waive_reason' => null]);
        }
    }

    public static function locked(DbConnection $db, int $documentId, string $kind): ?object
    {
        return self::installed($db) ? $db->table(self::TABLE)->where('document_id', $documentId)->where('kind', $kind)->lockForUpdate()->first() : null;
    }

    /**
     * The deadlines of documents, by the documents' row id, oldest end first.
     *
     * @param array<int, string> $uuids document row id => document id
     * @return array<int, list<WatchedDeadline>>
     */
    public static function forDocuments(DbConnection $db, array $uuids): array
    {
        if ($uuids === [] || !self::installed($db)) {
            return [];
        }

        $out = [];

        foreach ($db->table(self::TABLE)->whereIn('document_id', array_keys($uuids))->orderBy('due_at')->orderBy('id')->get() as $row) {
            $out[(int) $row->document_id][] = self::hydrate($row, $uuids[(int) $row->document_id]);
        }

        return $out;
    }

    public static function hydrate(object $row, string $documentId): WatchedDeadline
    {
        return new WatchedDeadline(
            $documentId,
            self::hydrateDeadline($row),
            self::time($row->due_at),
            (string) $row->state,
            self::time($row->warned_at),
            self::time($row->overdue_at),
            self::time($row->fulfilled_at),
            $row->fulfilled_status === null ? null : (string) $row->fulfilled_status,
            $row->evidence === null ? null : (string) $row->evidence,
            Timestamp::fromLocal($row->waived_at),
            $row->waive_reason === null ? null : (string) $row->waive_reason,
            $row->waived_by === null ? null : (string) $row->waived_by,
            self::time($row->not_applicable_at ?? null),
            isset($row->not_applicable_code) ? (string) $row->not_applicable_code : null,
        );
    }

    public static function hydrateDeadline(object $row): DocumentDeadline
    {
        $statuses = $row->fulfilled_by === null ? [] : json_decode((string) $row->fulfilled_by, true, 8, JSON_THROW_ON_ERROR);

        return new DocumentDeadline((string) $row->kind, (string) $row->due, (string) $row->time_zone, $row->basis === null ? null : (string) $row->basis, $statuses);
    }

    /** A UTC time as the deadline columns store it. */
    public static function column(\DateTimeInterface|string $time): string
    {
        $utc = new \DateTimeZone('UTC');
        $time = is_string($time) ? (Timestamp::parse($time) ?? new \DateTimeImmutable($time, $utc)) : $time;

        return \DateTimeImmutable::createFromInterface($time)->setTimezone($utc)->format('Y-m-d H:i:s.v');
    }

    /** @return ($value is null ? null : string) */
    public static function time(mixed $value): ?string
    {
        return $value === null ? null : Timestamp::format(Carbon::parse((string) $value, 'UTC'));
    }

    /** @return list<object> */
    private static function watchedOf(DbConnection $db, int $documentId): array
    {
        return $db->table(self::TABLE)->where('document_id', $documentId)->whereIn('state', WatchedDeadline::WATCHED)
            ->whereNotNull('fulfilled_by')->orderBy('id')->lockForUpdate()->get()->all();
    }
}
