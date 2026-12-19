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
 * and subject does not, so a repeated reading adds nothing, and a change back and forth keeps every step.
 *
 * @internal for the kernel (DocumentRegistry, DocumentQueries, the admin layer and privacy)
 */
final class ObservationStore
{
    public const TABLE = 'afina_document_observations';

    public static function installed(DbConnection $db): bool
    {
        return $db->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /** The caller holds the lock of the document row. @return RecordedObservation|null null when it says nothing new */
    public static function add(DbConnection $db, int $documentId, LegalDocument $document, DocumentObservation $seen): ?RecordedObservation
    {
        // Locked, so a transaction that read before another one committed still sees its row.
        $latest = self::of($db, $documentId, $seen)->where('applied', true)->orderByDesc('id')->lockForUpdate()->first();
        $late = $latest !== null && self::column($seen->by->seenAt) < self::column((string) self::time($latest->seen_at));
        [$kind, $data] = match ($seen->aspect) {
            DocumentObservation::CONTENT => self::content($document, $seen, $late ? null : $latest),
            DocumentObservation::STATE => self::state($document, $seen, $latest, $late),
            DocumentObservation::FILE => self::file($document, $seen, $latest, $late),
            default => [$seen->kind, $seen->data],
        } ?? [null, []];

        $same = static fn (?object $row): bool => $row !== null && $row->kind === $kind && self::equal(self::plain(self::decode($row->data)), self::plain($data));

        if ($kind === null || $same($latest)) {
            return null;
        }

        if ($late && self::of($db, $documentId, $seen)->where('seen_at', self::column($seen->by->seenAt))->lockForUpdate()->get()->contains($same)) {
            return null; // a retry of a reading that is recorded already
        }

        $restricted = $document->restrictedAt !== null;
        $text = static fn (?string $value, int $max): ?string => $value === null || ($value = trim(SecretMask::redact($value, $max))) === '' ? null : $value;
        $id = $db->table(self::TABLE)->insertGetId([
            'uuid' => (string) Str::uuid(),
            'document_id' => $documentId,
            'aspect' => $seen->aspect,
            'subject' => $seen->subject,
            'kind' => $kind,
            'data' => json_encode((object) $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'source' => $seen->by->source,
            'actor' => $restricted ? null : $seen->by->actor,
            'reason' => $restricted ? null : $text($seen->by->reason, 500),
            'evidence_kind' => $seen->evidenceKind,
            'evidence' => $text($seen->evidence ?? $seen->by->evidence, 191),
            'reconciliation_id' => $seen->by->reconciliationId,
            'seen_at' => self::column($seen->by->seenAt),
            'occurred_at' => $seen->by->occurredAt === null ? null : self::column($seen->by->occurredAt),
            'applied' => !$late,
            'created_at' => Carbon::now(),
        ]);

        return self::hydrate($db->table(self::TABLE)->where('id', $id)->first(), !$late && !in_array($kind, RecordedObservation::ENDS, true));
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
     * The fields that differ from what was issued, as last read: a field this reading left out stays as the one before told it.
     *
     * @return array{0: string, 1: array<string, mixed>}|null null when nothing differs and nothing did
     */
    private static function content(LegalDocument $document, DocumentObservation $seen, ?object $latest): ?array
    {
        $fields = $before = $latest === null ? [] : self::decode($latest->data);

        foreach ($seen->data as $name => $value) {
            if (is_bool($value)) {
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

        return $fields !== [] ? [RecordedObservation::EDITED, $fields] : ($before === [] ? null : [RecordedObservation::RESTORED, []]);
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    private static function state(LegalDocument $document, DocumentObservation $seen, ?object $latest, bool $late): ?array
    {
        // In force is worth a record only when something said otherwise, the lifecycle aFina keeps included.
        $ended = $latest === null ? $document->status() === DocumentStatus::CANCELLED : $latest->kind !== RecordedObservation::REOPENED;

        return $seen->kind === RecordedObservation::REOPENED && ($late || !$ended) ? null : [$seen->kind, $seen->data];
    }

    /** @return array{0: string, 1: array<string, mixed>}|null null also when aFina keeps no file in that role to compare with */
    private static function file(LegalDocument $document, DocumentObservation $seen, ?object $latest, bool $late): ?array
    {
        $kept = array_map(static fn (DocumentFile $f) => $f->sha256, $document->filesOf($seen->subject));
        $data = ['role' => $seen->subject] + $seen->data;

        return match (true) {
            $kept === [] => null,
            !in_array($seen->data['sha256'], $kept, true) => [RecordedObservation::FILE_REPLACED, ['issued_sha256' => $kept[0]] + $data],
            !$late && $latest?->kind === RecordedObservation::FILE_REPLACED => [RecordedObservation::FILE_RESTORED, $data],
            default => null,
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
            self::time($row->occurred_at), (string) self::time($row->created_at), $row->actor, $row->reason, $row->evidence_kind, $row->evidence, $row->reconciliation_id,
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
