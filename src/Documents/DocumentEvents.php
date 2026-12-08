<?php

namespace Elcreator\aFina\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;

/**
 * Builds the events of a legal document in contract v1. DocumentRegistry and DeadlineWatcher publish
 * them; a package never needs to. Their subject is the document (`afina/legal_document/<id>`), one
 * aggregate per document, so a document event never holds back the events of its orders; the registry
 * wakes deliveries parked on the linked orders in the same transaction.
 */
final class DocumentEvents
{
    /** The document's lifecycle reached issued. */
    public static function issued(LegalDocument $document, ?string $eventId = null): IntegrationEvent
    {
        return self::event(DocumentContract::ISSUED, self::payload($document, DocumentStatus::LIFECYCLE), $document, $eventId);
    }

    /** One dimension of the document moved to another status. */
    public static function statusChanged(LegalDocument $document, string $dimension, ?string $previousStatus, ?string $eventId = null): IntegrationEvent
    {
        $payload = self::payload($document, $dimension) + ($previousStatus === null ? [] : ['previous_status' => $previousStatus]);

        return self::event(DocumentContract::STATUS_CHANGED, $payload, $document, $eventId);
    }

    /** A deadline of the document came within its warning time; at the moment the watcher saw it. */
    public static function deadlineApproaching(LegalDocument $document, DocumentDeadline $deadline, string $eventId, string $at): IntegrationEvent
    {
        return self::event(DocumentContract::DEADLINE_APPROACHING, self::deadlinePayload($document, $deadline), $document, $eventId, $at);
    }

    /** The last day of a deadline of the document ended without it being met; at the end of that day. */
    public static function deadlineMissed(LegalDocument $document, DocumentDeadline $deadline, string $eventId): IntegrationEvent
    {
        return self::event(DocumentContract::DEADLINE_MISSED, self::deadlinePayload($document, $deadline), $document, $eventId,
            Timestamp::format($deadline->dueAt()));
    }

    /**
     * The contract payload of a deadline event: the document's identity, orders and statuses, and the deadline.
     *
     * @return array<string, mixed>
     */
    public static function deadlinePayload(LegalDocument $document, DocumentDeadline $deadline): array
    {
        return array_filter([
            'document_id' => $document->id,
            'provider' => $document->provider,
            'environment' => $document->environment,
            'kind' => $document->kind,
            'direction' => $document->direction,
            'format' => $document->format,
            'jurisdiction' => $document->jurisdiction,
            'orders' => self::orders($document),
            'statuses' => array_filter($document->statuses, static fn ($status) => $status !== null),
            'deadline_kind' => $deadline->kind,
            'due' => $deadline->due,
            'time_zone' => $deadline->timeZone,
            'due_at' => Timestamp::format($deadline->dueAt()),
            'basis' => $deadline->basis,
        ], static fn ($value) => $value !== null);
    }

    /**
     * The contract payload of the document's current state, about one dimension.
     *
     * @return array<string, mixed>
     */
    public static function payload(LegalDocument $document, string $dimension): array
    {
        $payload = array_filter([
            'document_id' => $document->id,
            'provider' => $document->provider,
            'environment' => $document->environment,
            'kind' => $document->kind,
            'direction' => $document->direction,
            'format' => $document->format,
            'jurisdiction' => $document->jurisdiction,
            'issue_date' => $document->dates?->issue,
            'time_zone' => $document->dates?->timeZone,
            'amount_minor' => $document->totals?->total->amount_minor,
            'currency' => $document->totals?->total->currency,
        ], static fn ($value) => $value !== null);

        return $payload + [
            'orders' => self::orders($document),
            'payments' => array_map(static fn (DocumentLink $l) => ['payment_id' => $l->id, 'relation' => $l->relation], $document->linksOf(DocumentLink::PAYMENT)),
            'documents' => array_map(static fn (DocumentLink $l) => ['document_id' => $l->id, 'relation' => $l->relation], $document->linksOf(DocumentLink::DOCUMENT)),
            'dimension' => $dimension,
            'status' => (string) $document->status($dimension),
            'status_at' => (string) ($document->statusTimes[$dimension] ?? $document->updatedAt),
            'statuses' => array_filter($document->statuses, static fn ($status) => $status !== null),
            'files' => array_map(static fn (DocumentFile $f) => ['role' => $f->role, 'mime' => $f->mime, 'sha256' => $f->sha256, 'size' => $f->size],
                array_values(array_filter($document->files, static fn (DocumentFile $f) => $f->available()))),
        ];
    }

    /** @return list<array{commerce_source: string, order_local_type: string, order_local_id: string}> */
    private static function orders(LegalDocument $document): array
    {
        return array_map(static fn (DocumentLink $l) => ['commerce_source' => $l->source, 'order_local_type' => $l->localType, 'order_local_id' => $l->id],
            $document->linksOf(DocumentLink::ORDER));
    }

    /**
     * @param array<string, mixed> $payload
     * @param string|null $at when it happened; the status time by default
     */
    private static function event(string $type, array $payload, LegalDocument $document, ?string $eventId, ?string $at = null): IntegrationEvent
    {
        $errors = [];

        foreach (DocumentContract::errors($type, $payload) as $pointer => $reason) {
            $errors[] = "/payload$pointer $reason";
        }

        if ($errors !== []) {
            throw new \LogicException("$type breaks the document event contract: " . implode('; ', $errors) . '.');
        }

        $subject = $document->subject();
        $at ??= $payload['status_at'];

        return new IntegrationEvent(
            $eventId ?? IntegrationEvent::newId(),
            $type,
            DocumentContract::VERSION,
            $subject->source,
            $subject->entityType,
            $subject->entityId,
            $document->connectionId === '' ? null : $document->connectionId,
            $at,
            max($at, Timestamp::format(Carbon::now())),
            IntegrationEvent::newId(),
            null,
            $payload,
        );
    }
}
