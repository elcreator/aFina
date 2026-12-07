<?php

namespace Elcreator\aFina\Events\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;

/**
 * Builds payment events that meet contract v1, for Finance and for connectors such as a donation
 * platform. A payload that breaks the contract throws here, before the caller writes anything, with
 * every offending member named. Publish the result with EventPublisher::publish().
 *
 * Defaults: a new event id and correlation id, entity type `payment`, and the recording time now
 * (never before the occurrence).
 */
final class PaymentEvents
{
    public const ENTITY = 'payment';

    /** @throws \Elcreator\aFina\Events\InvalidEventException */
    public static function event(
        PaymentFact $fact,
        string $source,
        string $entityId,
        string $occurredAt,
        ?string $connectionId = null,
        ?string $eventId = null,
        ?string $recordedAt = null,
        ?string $correlationId = null,
        ?string $causationId = null,
        string $entityType = self::ENTITY,
    ): IntegrationEvent {
        $payload = $fact->toPayload();
        $errors = [];

        foreach (PaymentContract::errors($fact->type, $payload) as $pointer => $reason) {
            $errors['/payload' . $pointer] = $reason;
        }

        if ($errors !== []) {
            throw PaymentContract::exception($fact->type, $errors);
        }

        return new IntegrationEvent(
            $eventId ?? IntegrationEvent::newId(),
            $fact->type,
            PaymentContract::VERSION,
            $source,
            $entityType,
            $entityId,
            $connectionId,
            $occurredAt,
            $recordedAt ?? max($occurredAt, Timestamp::format(Carbon::now())),
            $correlationId ?? IntegrationEvent::newId(),
            $causationId,
            $payload,
        );
    }

    /**
     * Money arrived.
     *
     * @param list<PaymentAllocation> $allocations
     * @param list<PaymentFee> $fees
     * @param array<string, mixed> $extras
     * @param array<string, mixed> $details further contract members, e.g. `captured_at`
     */
    public static function captured(
        string $source,
        string $entityId,
        string $occurredAt,
        Money $money,
        string $ledgerKind,
        string $provider,
        string $providerRef,
        string $environment,
        array $allocations = [],
        array $fees = [],
        ?string $methodCode = null,
        ?string $factId = null,
        array $extras = [],
        bool $backfill = false,
        array $details = [],
        ?string $connectionId = null,
        ?string $eventId = null,
        ?string $recordedAt = null,
        ?string $correlationId = null,
        ?string $causationId = null,
        string $entityType = self::ENTITY,
    ): IntegrationEvent {
        return self::event(
            new PaymentFact(PaymentContract::CAPTURED, $money->amount_minor, $money->currency, $ledgerKind, $provider, $providerRef, $environment,
                $allocations, $fees, $methodCode, null, [], $backfill, $extras, $factId, $details),
            $source, $entityId, $occurredAt, $connectionId, $eventId, $recordedAt, $correlationId, $causationId, $entityType,
        );
    }

    /**
     * Money of a capture went back to the payer. `ledgerKind` is the kind of that capture.
     *
     * @param list<PaymentAllocation> $allocations
     * @param list<PaymentFee> $fees
     * @param list<PaymentLine> $lines
     * @param array<string, mixed> $extras
     * @param array<string, mixed> $details further contract members, e.g. `refunded_at` or `reason`
     */
    public static function refunded(
        string $source,
        string $entityId,
        string $occurredAt,
        Money $money,
        string $ledgerKind,
        string $provider,
        string $providerRef,
        string $environment,
        ?PaymentReference $refundOf = null,
        array $allocations = [],
        array $fees = [],
        array $lines = [],
        ?string $methodCode = null,
        ?string $factId = null,
        array $extras = [],
        bool $backfill = false,
        array $details = [],
        ?string $connectionId = null,
        ?string $eventId = null,
        ?string $recordedAt = null,
        ?string $correlationId = null,
        ?string $causationId = null,
        string $entityType = self::ENTITY,
    ): IntegrationEvent {
        return self::event(
            new PaymentFact(PaymentContract::REFUNDED, $money->amount_minor, $money->currency, $ledgerKind, $provider, $providerRef, $environment,
                $allocations, $fees, $methodCode, $refundOf, $lines, $backfill, $extras, $factId, $details),
            $source, $entityId, $occurredAt, $connectionId, $eventId, $recordedAt, $correlationId, $causationId, $entityType,
        );
    }

    /**
     * An opened payment failed for good and no money moved. `providerRef` is null when the provider
     * refused the create itself.
     *
     * @param list<PaymentAllocation> $allocations
     * @param list<PaymentFee> $fees e.g. a return fee of a failed debit
     * @param array<string, mixed> $extras
     * @param array<string, mixed> $details further contract members: `status` (failed, the default), `outcome`, `reason`, `failed_at`
     */
    public static function failed(
        string $source,
        string $entityId,
        string $occurredAt,
        Money $money,
        string $ledgerKind,
        string $provider,
        ?string $providerRef,
        string $environment,
        array $allocations = [],
        array $fees = [],
        ?string $methodCode = null,
        ?string $factId = null,
        array $extras = [],
        bool $backfill = false,
        array $details = [],
        ?string $connectionId = null,
        ?string $eventId = null,
        ?string $recordedAt = null,
        ?string $correlationId = null,
        ?string $causationId = null,
        string $entityType = self::ENTITY,
    ): IntegrationEvent {
        return self::event(
            new PaymentFact(PaymentContract::FAILED, $money->amount_minor, $money->currency, $ledgerKind, $provider, $providerRef, $environment,
                $allocations, $fees, $methodCode, null, [], $backfill, $extras, $factId, $details + ['status' => 'failed']),
            $source, $entityId, $occurredAt, $connectionId, $eventId, $recordedAt, $correlationId, $causationId, $entityType,
        );
    }
}
