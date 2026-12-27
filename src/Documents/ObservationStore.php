<?php

namespace Elcreator\aFina\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Str;

/**
 * The rows of `afina_document_observations`. A row is added only when it says something the latest one of the same aspect
 * and subject does not, or names an actor, a time or a proof for the first time. So a repeated reading adds nothing, and a
 * change back and forth keeps every step.
 *
 * @internal for the kernel (DocumentRegistry, DocumentQueries, the admin layer and privacy)
 */
final class ObservationStore
{
    public const TABLE = 'afina_document_observations';
    private const MARKS = 'afina_document_observation_marks';

    public static function installed(DbConnection $db): bool
    {
        return $db->getSchemaBuilder()->hasTable(self::TABLE) && $db->getSchemaBuilder()->hasTable(self::MARKS);
    }

    /** The caller holds the lock of the document row. @return RecordedObservation|null null when it says nothing new */
    public static function add(DbConnection $db, int $documentId, LegalDocument $document, DocumentObservation $seen): ?RecordedObservation
    {
        // Locked, so a transaction that read before another one committed still sees its row.
        $latest = self::of($db, $documentId, $seen)->where('applied', true)->orderByDesc('id')->lockForUpdate()->first();
        $restricted = $document->restrictedAt !== null;
        $text = static fn (?string $value, int $max): ?string => $value === null || ($value = trim(SecretMask::redact($value, $max))) === '' ? null : $value;
        $told = [
            'actor' => $restricted ? null : $seen->by->actor,
            'reason' => $restricted ? null : $text($seen->by->reason, 500),
            'evidence' => $text($seen->evidence ?? $seen->by->evidence, 191),
            'reconciliation_id' => $seen->by->reconciliationId,
            'occurred_at' => $seen->by->occurredAt === null ? null : self::column($seen->by->occurredAt),
        ];
        $at = self::column($seen->by->seenAt);
        $stale = [];
        $mark = $watermark = null;

        if ($seen->aspect === DocumentObservation::CONTENT) {
            // Ordered field by field, so a field a reading left out keeps its latest value: each field has its own mark, its name as the subject.
            if (($read = self::read($document, $seen)) === []) {
                return null; // nothing was set against what was issued
            }

            $content = static fn () => $db->table(self::MARKS)->where(['document_id' => $documentId, 'aspect' => $seen->aspect]);

            if ($latest !== null && !$content()->where('subject', '!=', '')->exists()) {
                // Stored before each field had its own time, when content was ordered as a whole: that time, under no field's name, orders each field not read since.
                $whole = self::column((string) self::time($latest->confirmed_at ?? $latest->seen_at));
                $content()->where('subject', '')->exists() ? $content()->where('subject', '')->where('seen_at', '<', $whole)->update(['seen_at' => $whole])
                    : $content()->insert(['document_id' => $documentId, 'aspect' => $seen->aspect, 'subject' => '', 'seen_at' => $whole]);
            }

            $marks = $content()->whereIn('subject', [...$read, ''])->lockForUpdate()->pluck('seen_at', 'subject')->all();
            $whole = $marks[''] ?? null;
            unset($marks['']);
            $stale = array_values(array_filter($read, static fn (string $field) => ($marks[$field] ?? $whole) !== null && $at < self::column((string) self::time($marks[$field] ?? $whole))));

            foreach (array_diff($read, $stale) as $field) {
                $fieldMark = $db->table(self::MARKS)->where(['document_id' => $documentId, 'aspect' => $seen->aspect, 'subject' => $field]);
                isset($marks[$field]) ? $fieldMark->update(['seen_at' => $at]) : $fieldMark->insert(['document_id' => $documentId, 'aspect' => $seen->aspect, 'subject' => $field, 'seen_at' => $at]);
            }

            if (count($stale) === count($read)) {
                // Read before the latest reading of each of its fields: the history only, like the stale part of a newer reading.
                $history = self::history($document, $seen, $read, $latest);

                return $history === null ? null : self::insert($db, $documentId, $seen, $history, false, $told);
            }

            $late = false;
        } else {
            // A repeated reading of a state or a file moves `confirmed_at` only, and a first one that matched what was issued moves its mark, so each still orders the ones that come after it.
            $mark = self::marks($db, $documentId, $seen)->lockForUpdate()->value('seen_at');
            $watermark = max([$latest === null ? null : self::column((string) self::time($latest->confirmed_at ?? $latest->seen_at)),
                $mark === null ? null : self::column((string) self::time($mark))]);
            $late = $watermark !== null && $at < $watermark;
        }

        [$kind, $data] = match ($seen->aspect) {
            DocumentObservation::CONTENT => self::content($document, $seen, $latest, $stale),
            DocumentObservation::STATE => self::state($document, $seen, $latest, $late),
            DocumentObservation::FILE => self::file($document, $seen, $latest, $late),
            default => [$seen->kind, $seen->data],
        } ?? [null, []];

        $same = static fn (?object $row): bool => $row !== null && $row->kind === $kind && self::equal(self::plain(self::decode($row->data)), self::plain($data));

        // The fields read before their latest reading go to the history only, unless that is what stands for them.
        $history = $stale === [] ? null : self::history($document, $seen, $stale, $latest);
        $history = $history === null ? null : self::insert($db, $documentId, $seen, $history, false, $told);

        if ($kind === null || ($same($latest) && ($late || !self::tellsMore($db, $documentId, $seen, $same, $told)))) {
            if ($seen->aspect === DocumentObservation::CONTENT) {
                return $history;
            } elseif ($kind !== null && !$late && $latest !== null && $at > $watermark) {
                $db->table(self::TABLE)->where('id', $latest->id)->update(['confirmed_at' => $at]);
            } elseif ($kind === null && !$late && $latest === null && self::compared($document, $seen)) {
                $marks = self::marks($db, $documentId, $seen);
                $mark === null ? $marks->insert(['document_id' => $documentId, 'aspect' => $seen->aspect, 'subject' => $seen->subject, 'seen_at' => $at])
                    : $marks->where('seen_at', '<', $at)->update(['seen_at' => $at]);
            }

            return null;
        }

        return self::insert($db, $documentId, $seen, [$kind, $data], !$late, $told);
    }

    /**
     * @param array{0: string, 1: array<string, mixed>} $row kind and data
     * @param array<string, ?string> $told by column
     * @return RecordedObservation|null null for a retry of a late reading that is recorded already
     */
    private static function insert(DbConnection $db, int $documentId, DocumentObservation $seen, array $row, bool $applied, array $told): ?RecordedObservation
    {
        [$kind, $data] = $row;
        $at = self::column($seen->by->seenAt);
        $same = static fn (object $r): bool => $r->kind === $kind && self::equal(self::plain(self::decode($r->data)), self::plain($data));

        if (!$applied && self::of($db, $documentId, $seen)->where('seen_at', $at)->lockForUpdate()->get()->contains($same)) {
            return null;
        }

        $id = $db->table(self::TABLE)->insertGetId([
            'uuid' => (string) Str::uuid(),
            'document_id' => $documentId,
            'aspect' => $seen->aspect,
            'subject' => $seen->subject,
            'kind' => $kind,
            'data' => json_encode((object) $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'source' => $seen->by->source,
            'evidence_kind' => $seen->evidenceKind,
            'seen_at' => $at,
            'applied' => $applied,
            'created_at' => Carbon::now(),
        ] + $told);

        return self::hydrate($db->table(self::TABLE)->where('id', $id)->first(), $applied && !in_array($kind, RecordedObservation::ENDS, true));
    }

    /**
     * @param list<int> $documentIds
     * @return array<int, list<RecordedObservation>> by document id, in the order they were recorded
     */
    public static function forDocuments(DbConnection $db, array $documentIds): array
    {
        if ($documentIds === [] || !self::installed($db)) {
            return [];
        }

        $rows = $db->table(self::TABLE)->whereIn('document_id', $documentIds)->orderBy('id')->get()->all();
        $latest = [];

        foreach ($rows as $row) {
            if ((bool) $row->applied) {
                $latest["{$row->document_id}\n{$row->aspect}\n{$row->subject}"] = $row->id;
            }
        }

        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row->document_id][] = self::hydrate($row, in_array($row->id, $latest, true) && !in_array($row->kind, RecordedObservation::ENDS, true));
        }

        return $out;
    }

    /**
     * Whether a repeated observation brings an actor, a reason, a time or a proof that none of those before it had since
     * the last change, such as an audit log read after a poll.
     *
     * @param \Closure(?object): bool $same
     * @param array<string, ?string> $told by column
     */
    private static function tellsMore(DbConnection $db, int $documentId, DocumentObservation $seen, \Closure $same, array $told): bool
    {
        $before = self::of($db, $documentId, $seen)->where('applied', true)->orderByDesc('id')->get()->takeWhile($same);

        return array_filter(array_keys(array_filter($told, static fn (?string $v) => $v !== null)), static fn (string $column) => $before->every(static fn (object $r) => $r->{$column} === null)) !== [];
    }

    /**
     * The fields that differ from what was issued, as last read: a field this reading left out stays as the one before told it.
     *
     * @param list<string> $skip fields to take as left out
     * @return array{0: string, 1: array<string, mixed>}|null null when nothing differs and nothing did
     */
    private static function content(LegalDocument $document, DocumentObservation $seen, ?object $latest, array $skip = []): ?array
    {
        $fields = $before = $latest === null ? [] : self::decode($latest->data);

        foreach ($seen->data as $name => $value) {
            if (in_array($name, $skip, true)) {
                continue;
            } elseif (is_bool($value)) {
                $differs = $value ? [] : null;
            } else {
                $issued = self::issued($document, $name);

                if ($issued === null) {
                    continue; // aFina does not know what was issued, so nothing says that it changed
                }

                $differs = self::equal($issued, $value) ? null : ['issued' => $issued, 'observed' => $value];
            }

            unset($fields[$name]);

            if ($differs !== null) {
                $old = $before[$name] ?? null;
                $fields[$name] = $differs + ['seen_at' => $old !== null && self::equal(self::plain([$old])[0], $differs) ? $old['seen_at'] : $seen->by->seenAt];
            }
        }

        ksort($fields);

        return $fields !== [] ? [RecordedObservation::EDITED, $fields] : ($latest === null ? null : [RecordedObservation::RESTORED, []]);
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    private static function state(LegalDocument $document, DocumentObservation $seen, ?object $latest, bool $late): ?array
    {
        // In force is worth a record only when something said otherwise, the lifecycle aFina keeps included.
        $known = $latest !== null || $document->status() === DocumentStatus::CANCELLED;

        return $seen->kind === RecordedObservation::REOPENED && ($late || !$known) ? null : [$seen->kind, $seen->data];
    }

    /** @return array{0: string, 1: array<string, mixed>}|null null also when aFina keeps no file in that role to compare with */
    private static function file(LegalDocument $document, DocumentObservation $seen, ?object $latest, bool $late): ?array
    {
        $kept = array_map(static fn (DocumentFile $f) => $f->sha256, $document->filesOf($seen->subject));
        $data = ['role' => $seen->subject] + $seen->data;

        return match (true) {
            $kept === [] => null,
            !in_array($seen->data['sha256'], $kept, true) => [RecordedObservation::FILE_REPLACED, ['issued_sha256' => $kept[0]] + $data],
            !$late && $latest !== null => [RecordedObservation::FILE_RESTORED, $data],
            default => null,
        };
    }

    /**
     * Of the fields read before their latest reading, those that differ from what was issued and from what stands for them.
     *
     * @param list<string> $stale
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private static function history(LegalDocument $document, DocumentObservation $seen, array $stale, ?object $latest): ?array
    {
        $standing = $latest === null ? [] : self::plain(self::decode($latest->data));
        $fields = array_filter(self::content($document, $seen, null, array_values(array_diff(array_keys($seen->data), $stale)))[1] ?? [],
            static fn (array $differs, string $name) => !array_key_exists($name, $standing) || !self::equal(array_diff_key($differs, ['seen_at' => true]), $standing[$name]), ARRAY_FILTER_USE_BOTH);

        return $fields === [] ? null : [RecordedObservation::EDITED, $fields];
    }

    /**
     * The content fields set against what aFina keeps as issued.
     *
     * @return list<string>
     */
    private static function read(LegalDocument $document, DocumentObservation $seen): array
    {
        return array_keys(array_filter($seen->data, static fn (mixed $v, string $name) => is_bool($v) || self::issued($document, $name) !== null, ARRAY_FILTER_USE_BOTH));
    }

    /** Whether the reading was set against something aFina keeps as issued, so that matching it says something. */
    private static function compared(LegalDocument $document, DocumentObservation $seen): bool
    {
        return match ($seen->aspect) {
            DocumentObservation::STATE => true,
            DocumentObservation::FILE => $document->filesOf($seen->subject) !== [],
            default => false,
        };
    }

    /** @return string|array{amount_minor: int, currency: string}|null null when the issued record does not say */
    private static function issued(LegalDocument $document, string $field): string|array|null
    {
        return match ($field) {
            'number' => $document->number,
            'series' => $document->series === '' ? null : $document->series,
            'kind' => $document->kind,
            'payment_reference' => $document->identifiers['payment_reference'] ?? null,
            'issue', 'supply', 'tax_point', 'payment' => $document->dates?->{['tax_point' => 'taxPoint'][$field] ?? $field},
            'total', 'vat' => $document->totals?->{$field}?->toArray(),
            'tax_base' => $document->totals?->taxBase?->toArray(),
            default => null,
        };
    }

    private static function marks(DbConnection $db, int $documentId, DocumentObservation $seen): \Illuminate\Database\Query\Builder
    {
        return $db->table(self::MARKS)->where(['document_id' => $documentId, 'aspect' => $seen->aspect, 'subject' => $seen->subject]);
    }

    private static function of(DbConnection $db, int $documentId, DocumentObservation $seen): \Illuminate\Database\Query\Builder
    {
        return $db->table(self::TABLE)->where(['document_id' => $documentId, 'aspect' => $seen->aspect, 'subject' => $seen->subject]);
    }

    /**
     * Without the times of the readings.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function plain(array $data): array
    {
        return array_map(static fn (mixed $v) => is_array($v) ? array_diff_key($v, ['seen_at' => true]) : $v, $data);
    }

    /** Strict, whatever order a database returns the keys in: the numbers `007` and `7` differ. */
    private static function equal(mixed $a, mixed $b): bool
    {
        return Jcs::hash(['v' => $a]) === Jcs::hash(['v' => $b]);
    }

    private static function hydrate(object $row, bool $standing): RecordedObservation
    {
        return new RecordedObservation((string) $row->uuid, (string) $row->kind, self::decode($row->data), (string) $row->source, (string) self::time($row->seen_at),
            self::time($row->occurred_at), (string) Timestamp::fromLocal($row->created_at), $row->actor, $row->reason, $row->evidence_kind, $row->evidence, $row->reconciliation_id,
            (bool) $row->applied, $standing);
    }

    /** @return array<string, mixed> */
    private static function decode(string $json): array
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function column(string $time): string
    {
        return (string) Timestamp::parse($time)?->format('Y-m-d H:i:s.v');
    }

    /** Stored in UTC without a zone. */
    private static function time(mixed $value): ?string
    {
        return $value === null ? null : Timestamp::format(Carbon::parse((string) $value, 'UTC'));
    }
}
