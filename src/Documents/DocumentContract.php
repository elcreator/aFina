<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;

/**
 * Document event contract v1: the payload of `DocumentIssued` and `DocumentStatusChanged`, and of the
 * deadline events `DocumentDeadlineApproaching` and `DocumentDeadlineMissed`
 * (resources/schemas/document-events.v1.json). The outbox refuses such an event that breaks it.
 * Members are closed and thin: ids, links, statuses, the total, file metadata and the deadline. No
 * recipient, no legal number, no reason text and no file location: read those with DocumentQueries.
 */
final class DocumentContract
{
    public const VERSION = 1;

    public const ISSUED = 'DocumentIssued';
    public const STATUS_CHANGED = 'DocumentStatusChanged';
    public const TYPES = [self::ISSUED, self::STATUS_CHANGED];

    public const DEADLINE_APPROACHING = 'DocumentDeadlineApproaching';
    public const DEADLINE_MISSED = 'DocumentDeadlineMissed';
    /** Published by DeadlineWatcher; kept apart from TYPES, so a subscriber to the status events does not get them. */
    public const DEADLINE_TYPES = [self::DEADLINE_APPROACHING, self::DEADLINE_MISSED];

    public const REQUIRED = ['document_id', 'provider', 'environment', 'kind', 'direction', 'format', 'dimension', 'status', 'status_at',
        'statuses', 'orders', 'payments', 'documents', 'files'];

    public const COMMON = ['document_id', 'provider', 'environment', 'kind', 'direction', 'format', 'jurisdiction', 'issue_date', 'time_zone',
        'amount_minor', 'currency', 'orders', 'payments', 'documents', 'dimension', 'status', 'status_at', 'statuses', 'files'];

    public const DEADLINE_REQUIRED = ['document_id', 'provider', 'environment', 'kind', 'direction', 'format', 'orders', 'statuses',
        'deadline_kind', 'due', 'time_zone', 'due_at'];

    public const DEADLINE = ['document_id', 'provider', 'environment', 'kind', 'direction', 'format', 'jurisdiction', 'orders', 'statuses',
        'deadline_kind', 'due', 'time_zone', 'due_at', 'basis'];

    /** Members per type, in payload order. */
    public const MEMBERS = [
        self::ISSUED => self::COMMON,
        self::STATUS_CHANGED => [...self::COMMON, 'previous_status'],
        self::DEADLINE_APPROACHING => self::DEADLINE,
        self::DEADLINE_MISSED => self::DEADLINE,
    ];

    /** Members of the items of each list. */
    public const ITEMS = [
        'orders' => ['commerce_source', 'order_local_type', 'order_local_id'],
        'payments' => ['payment_id', 'relation'],
        'documents' => ['document_id', 'relation'],
        'files' => ['role', 'mime', 'sha256', 'size'],
    ];

    public const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public static function applies(string $eventType): bool
    {
        return in_array($eventType, self::TYPES, true) || in_array($eventType, self::DEADLINE_TYPES, true);
    }

    /** @return list<string> */
    public static function required(string $type): array
    {
        return in_array($type, self::DEADLINE_TYPES, true) ? self::DEADLINE_REQUIRED : self::REQUIRED;
    }

    /** @throws InvalidEventException listing every offending member as `/payload/...` */
    public static function assertValid(IntegrationEvent $event): void
    {
        if (!self::applies($event->event_type)) {
            return;
        }

        $errors = $event->schema_version === self::VERSION ? [] : ['/schema_version' => 'must be ' . self::VERSION];

        foreach (self::errors($event->event_type, $event->payload) as $pointer => $reason) {
            $errors['/payload' . $pointer] = $reason;
        }

        if ($errors !== []) {
            $list = implode('; ', array_map(static fn ($p, $r) => "$p $r", array_keys($errors), $errors));

            throw new InvalidEventException(array_keys($errors), "{$event->event_type} breaks the document event contract v" . self::VERSION . ": $list.");
        }
    }

    /**
     * @param mixed $payload as published (arrays) or decoded from JSON (stdClass objects)
     * @return array<string, string> JSON Pointer within the payload => what it must be; empty when valid
     */
    public static function errors(string $type, mixed $payload): array
    {
        if (!self::applies($type)) {
            return ['' => 'is not a document event type'];
        }

        $payload = self::object($payload);

        if ($payload === null) {
            return ['' => 'must be an object'];
        }

        $errors = [];

        foreach (self::required($type) as $member) {
            if (!array_key_exists($member, $payload)) {
                $errors["/$member"] = 'is required';
            }
        }

        foreach ($payload as $member => $value) {
            $member = (string) $member;

            if (!in_array($member, self::MEMBERS[$type], true)) {
                $errors['/' . str_replace(['~', '/'], ['~0', '~1'], $member)] = "is not a member of $type";

                continue;
            }

            $reason = self::member($member, $value);

            if ($reason !== null) {
                $errors["/$member"] = $reason;
            } elseif (isset(self::ITEMS[$member])) {
                $errors += self::items($member, $value);
            }
        }

        if (array_key_exists('amount_minor', $payload) !== array_key_exists('currency', $payload)) {
            $errors['/currency'] ??= 'goes with amount_minor';
        }

        $dimension = $payload['dimension'] ?? null;
        $status = $payload['status'] ?? null;

        if (is_string($dimension) && in_array($dimension, DocumentStatus::DIMENSIONS, true) && !DocumentStatus::valid($dimension, $status)) {
            $errors['/status'] ??= "must be a $dimension status: " . implode(', ', DocumentStatus::VALUES[$dimension]);
        }

        if ($type === self::ISSUED && ($dimension !== DocumentStatus::LIFECYCLE || $status !== DocumentStatus::ISSUED)) {
            $errors['/status'] ??= 'must be issued in the lifecycle dimension';
        }

        $previous = $payload['previous_status'] ?? null;

        if ($type === self::STATUS_CHANGED && is_string($previous) && is_string($dimension) && is_string($status)
            && in_array($dimension, DocumentStatus::DIMENSIONS, true) && !DocumentStatus::allowed($dimension, $previous, $status)) {
            $errors['/status'] ??= "must be a move DocumentStatus allows from $previous";
        }

        return $errors;
    }

    private static function member(string $member, mixed $v): ?string
    {
        return match ($member) {
            'document_id' => is_string($v) && preg_match(self::UUID, $v) ? null : 'must be a lowercase uuid',
            'provider' => is_string($v) && preg_match(DocumentChange::PROVIDER, $v) ? null : 'must be a lowercase id',
            'environment' => in_array($v, ['live', 'test'], true) ? null : 'must be live or test',
            'kind' => in_array($v, LegalDocument::KINDS, true) ? null : 'must be one of ' . implode(', ', LegalDocument::KINDS),
            'direction' => in_array($v, LegalDocument::DIRECTIONS, true) ? null : 'must be outbound or inbound',
            'format' => in_array($v, LegalDocument::FORMATS, true) ? null : 'must be one of ' . implode(', ', LegalDocument::FORMATS),
            'jurisdiction' => is_string($v) && preg_match('/^[A-Z]{2}$/D', $v) ? null : 'must be an ISO 3166-1 alpha-2 code',
            'issue_date', 'due' => DocumentDates::date($v) ? null : 'must be a calendar date Y-m-d',
            'time_zone' => EventValidator::boundedString($v, 1, 64) ? null : 'must be an IANA time zone',
            'amount_minor' => is_int($v) && $v >= 0 && $v <= Jcs::MAX_SAFE_INT ? null : 'must be a non-negative integer of minor units',
            'currency' => is_string($v) && CurrencyTable::exponent($v) !== null ? null : 'must be an ISO 4217 code',
            'dimension' => in_array($v, DocumentStatus::DIMENSIONS, true) ? null : 'must be one of ' . implode(', ', DocumentStatus::DIMENSIONS),
            'status', 'previous_status' => is_string($v) && preg_match('/^[a-z_]{1,16}$/D', $v) ? null : 'must be a status',
            'status_at', 'due_at' => is_string($v) && Timestamp::parse($v) !== null ? null : 'must be an RFC 3339 UTC time with milliseconds',
            'deadline_kind' => is_string($v) && preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $v) ? null : 'must be a lowercase deadline kind',
            'basis' => EventValidator::boundedString($v, 1, 191) ? null : 'must be a string of 1 to 191 characters',
            'statuses' => self::statuses($v),
            'orders', 'payments', 'documents', 'files' => is_array($v) && array_is_list($v) ? null : 'must be a list (empty when there is none)',
            default => null,
        };
    }

    private static function statuses(mixed $v): ?string
    {
        $object = self::object($v);

        if ($object === null) {
            return 'must be an object of dimension => status';
        }

        foreach ($object as $dimension => $status) {
            if (!DocumentStatus::valid((string) $dimension, $status)) {
                return 'must map each dimension to one of its statuses';
            }
        }

        return isset($object[DocumentStatus::LIFECYCLE]) ? null : 'must hold the lifecycle';
    }

    /** @return array<string, string> */
    private static function items(string $list, array $items): array
    {
        $errors = [];
        $members = self::ITEMS[$list];
        $required = $list === 'files' ? ['role', 'mime', 'sha256', 'size'] : $members;

        foreach ($items as $i => $item) {
            $object = self::object($item);
            $at = "/$list/$i";

            if ($object === null) {
                $errors[$at] = 'must be an object';

                continue;
            }

            foreach ($required as $member) {
                if (!array_key_exists($member, $object)) {
                    $errors["$at/$member"] = 'is required';
                }
            }

            foreach ($object as $member => $v) {
                $member = (string) $member;
                $reason = !in_array($member, $members, true) ? 'is not a member; allowed: ' . implode(', ', $members) : match ($member) {
                    'commerce_source' => is_string($v) && preg_match(DocumentChange::PROVIDER, $v) ? null : 'must be a lowercase id',
                    'order_local_type' => is_string($v) && preg_match('/^(x_)?[a-z][a-z0-9_]{1,63}$/D', $v) ? null : 'must be a lowercase type',
                    'order_local_id', 'payment_id' => EventValidator::boundedString($v, 1, 191) ? null : 'must be a string of 1 to 191 characters',
                    'document_id' => is_string($v) && preg_match(self::UUID, $v) ? null : 'must be a lowercase uuid',
                    'relation' => in_array($v, DocumentLink::RELATIONS[$list === 'payments' ? DocumentLink::PAYMENT : DocumentLink::DOCUMENT], true)
                        ? null : 'must be one of ' . implode(', ', DocumentLink::RELATIONS[$list === 'payments' ? DocumentLink::PAYMENT : DocumentLink::DOCUMENT]),
                    'role' => in_array($v, DocumentFile::ROLES, true) ? null : 'must be one of ' . implode(', ', DocumentFile::ROLES),
                    'mime' => is_string($v) && preg_match(DocumentFile::MIME, $v) ? null : 'must be a lowercase media type',
                    'sha256' => is_string($v) && preg_match('/^[0-9a-f]{64}$/D', $v) ? null : 'must be 64 lowercase hex characters',
                    'size' => is_int($v) && $v >= 0 && $v <= Jcs::MAX_SAFE_INT ? null : 'must be a non-negative integer',
                    default => null,
                };

                if ($reason !== null) {
                    $errors["$at/$member"] = $reason;
                }
            }
        }

        return $errors;
    }

    /** @return array<string, mixed>|null */
    private static function object(mixed $v): ?array
    {
        if ($v instanceof \stdClass) {
            return get_object_vars($v);
        }

        return is_array($v) && ($v === [] || !array_is_list($v)) ? $v : null;
    }
}
