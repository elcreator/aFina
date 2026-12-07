<?php

use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;

function afinaEnvelope(array $override = []): array
{
    return array_replace([
        'event_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01',
        'event_type' => 'PaymentCaptured',
        'schema_version' => 1,
        'source' => 'psp.stripe',
        'source_entity_type' => 'payment',
        'source_entity_id' => 'pay_123',
        'occurred_at' => '2026-10-19T10:00:00.000Z',
        'recorded_at' => '2026-10-19T10:00:00.250Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => ['amount_minor' => 50000, 'currency' => 'CZK'],
    ], $override);
}

it('passes every frozen event-record vector with the same error pointers', function () {
    foreach (afinaFixture('event-record')['cases'] as $case) {
        $record = Jcs::decode(Jcs::encode(json_decode(json_encode($case['record']), false)));
        $errors = EventValidator::record($record, true);
        sort($errors);
        $expected = $case['error_pointers'];
        sort($expected);

        expect($errors)->toBe($expected, $case['name']);

        if ($case['valid']) {
            $built = EventRecord::fromArray($record, true);
            expect(Jcs::decode($built->toJson()))->toEqual($record, $case['name']);
        } else {
            expect(fn () => EventRecord::fromArray($record, true))->toThrow(InvalidEventException::class);
        }
    }
});

it('builds a record with derived key and payload hash separate from the envelope', function () {
    $event = IntegrationEvent::fromArray(afinaEnvelope());
    $record = EventRecord::forEvent($event, 7, 'eu', 3);
    $array = $record->toArray();

    expect($record->aggregate_key)->toBe('psp.stripe/payment/pay_123')
        ->and($record->payload_hash)->toBe(Jcs::hash(['amount_minor' => 50000, 'currency' => 'CZK']))
        ->and($array['envelope'])->not->toHaveKeys(['stream_seq', 'aggregate_seq', 'payload_hash', 'aggregate_key'])
        ->and($array['transport'])->toMatchArray(['stream_seq' => 7, 'aggregate_seq' => 3])
        ->and(EventRecord::fromJson($record->toJson())->toArray())->toEqual($array);
});

it('omits optional members that are null and never emits null', function () {
    $event = IntegrationEvent::fromArray(afinaEnvelope());

    expect($event->connection_id)->toBeNull()->and($event->causation_id)->toBeNull()
        ->and($event->toJson())->not->toContain('null');

    $full = IntegrationEvent::fromArray(afinaEnvelope(['connection_id' => '3', 'causation_id' => 'cmd_1']));
    expect($full->toArray())->toMatchArray(['connection_id' => '3', 'causation_id' => 'cmd_1']);
});

it('rejects null for optional members and unknown members', function (array $override, string $pointer) {
    try {
        IntegrationEvent::fromArray(afinaEnvelope($override));
        $this->fail('expected exception');
    } catch (InvalidEventException $e) {
        expect($e->pointers)->toBe([$pointer]);
    }
})->with([
    'null connection' => [['connection_id' => null], '/connection_id'],
    'null causation' => [['causation_id' => null], '/causation_id'],
    'empty connection' => [['connection_id' => ''], '/connection_id'],
    'long causation' => [['causation_id' => str_repeat('c', 65)], '/causation_id'],
    'uppercase uuid' => [['event_id' => '0192A4F0-7C1E-7D3A-9B1E-3F5C2A1D4E01'], '/event_id'],
    'unknown member' => [['trace_id' => 'x'], '/trace_id'],
    'long entity id' => [['source_entity_id' => str_repeat('x', 192)], '/source_entity_id'],
    'version 0' => [['schema_version' => 0], '/schema_version'],
    'version float' => [['schema_version' => 1.0], '/schema_version'],
    'no millis' => [['occurred_at' => '2026-10-19T10:00:00Z'], '/occurred_at'],
    'offset' => [['recorded_at' => '2026-10-19T10:00:00.250+00:00'], '/recorded_at'],
    'impossible date' => [['occurred_at' => '2026-02-30T10:00:00.000Z'], '/occurred_at'],
    'recorded too early' => [['recorded_at' => '2026-10-19T09:54:59.999Z'], '/recorded_at'],
    'payload list' => [['payload' => [1, 2]], '/payload'],
    'payload with object' => [['payload' => ['x' => new stdClass(), 'y' => new DateTimeImmutable()]], '/payload'],
    'payload nan' => [['payload' => ['x' => NAN]], '/payload'],
]);

it('counts source_entity_id length in characters', function () {
    IntegrationEvent::fromArray(afinaEnvelope(['source_entity_id' => str_repeat('é', 191)]));
    expect(fn () => IntegrationEvent::fromArray(afinaEnvelope(['source_entity_id' => str_repeat('é', 192)])))
        ->toThrow(InvalidEventException::class);
});

it('accepts exactly 5 minutes of skew', function () {
    $e = IntegrationEvent::fromArray(afinaEnvelope(['recorded_at' => '2026-10-19T09:55:00.000Z']));
    expect($e->recorded_at)->toBe('2026-10-19T09:55:00.000Z');
});

it('enforces the 256 KiB payload limit on canonical bytes', function () {
    $overhead = strlen(Jcs::encode(['k' => '']));
    $fits = str_repeat('a', EventValidator::MAX_PAYLOAD_BYTES - $overhead);

    expect(IntegrationEvent::fromArray(afinaEnvelope(['payload' => ['k' => $fits]])))->toBeInstanceOf(IntegrationEvent::class)
        ->and(fn () => IntegrationEvent::fromArray(afinaEnvelope(['payload' => ['k' => $fits . 'a']])))
        ->toThrow(InvalidEventException::class);

    // Escaping grows canonical size: 87382 NULs become 6 bytes each.
    expect(fn () => IntegrationEvent::fromArray(afinaEnvelope(['payload' => ['k' => str_repeat("\0", 50000)]])))
        ->toThrow(InvalidEventException::class);
});

it('hashes unicode payloads over canonical UTF-8 and keeps empty objects', function () {
    $event = IntegrationEvent::fromArray(afinaEnvelope(['payload' => ['name' => 'Zoë 😀', 'meta' => new stdClass()]]));

    expect($event->payloadHash())->toBe('sha256:' . hash('sha256', '{"meta":{},"name":"Zoë 😀"}'))
        ->and(IntegrationEvent::fromArray(afinaEnvelope(['payload' => []]))->payloadHash())
        ->toBe('sha256:' . hash('sha256', '{}'));
});

it('rejects an empty JSON array as payload on the wire but accepts it as PHP empty object', function () {
    $wire = '{"event_id":"0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01","event_type":"PaymentCaptured","schema_version":1,'
        . '"source":"psp.stripe","source_entity_type":"payment","source_entity_id":"p","occurred_at":"2026-10-19T10:00:00.000Z",'
        . '"recorded_at":"2026-10-19T10:00:00.000Z","correlation_id":"0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02","payload":PAYLOAD}';

    expect(IntegrationEvent::fromJson(str_replace('PAYLOAD', '{}', $wire))->payload)->toBe([])
        ->and(fn () => IntegrationEvent::fromJson(str_replace('PAYLOAD', '[]', $wire)))->toThrow(InvalidEventException::class)
        ->and(fn () => IntegrationEvent::fromJson('[1]'))->toThrow(InvalidEventException::class)
        ->and(fn () => IntegrationEvent::fromJson('{'))->toThrow(InvalidEventException::class);
});

it('rejects a record whose hash or key does not match', function () {
    $event = IntegrationEvent::fromArray(afinaEnvelope());

    expect(fn () => new EventRecord($event, 1, 'psp.stripe/payment/other', null, $event->payloadHash(), 'eu'))
        ->toThrow(InvalidEventException::class)
        ->and(fn () => new EventRecord($event, 1, $event->aggregateKey(), null, 'sha256:' . str_repeat('0', 64), 'eu'))
        ->toThrow(InvalidEventException::class)
        ->and(fn () => new EventRecord($event, 0, $event->aggregateKey(), null, $event->payloadHash(), 'eu'))
        ->toThrow(InvalidEventException::class)
        ->and(fn () => new EventRecord($event, 1, $event->aggregateKey(), 0, $event->payloadHash(), 'eu'))
        ->toThrow(InvalidEventException::class);
});

it('generates lowercase UUIDv7 ids that validate', function () {
    $id = IntegrationEvent::newId();

    expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and(IntegrationEvent::newId())->not->toBe($id)
        ->and(IntegrationEvent::fromArray(afinaEnvelope(['event_id' => $id]))->event_id)->toBe($id);
});

it('formats and parses millisecond UTC timestamps', function () {
    $t = new DateTimeImmutable('2026-10-19 12:00:00.1239', new DateTimeZone('Europe/Prague'));

    expect(Timestamp::format($t))->toBe('2026-10-19T10:00:00.123Z')
        ->and(Timestamp::now())->toMatch(Timestamp::PATTERN)
        ->and(Timestamp::parse('2026-10-19T10:00:00.123Z')?->format('Uv'))->toBe('1792404000123')
        ->and(Timestamp::parse('2026-10-19T10:00:00.12Z'))->toBeNull()
        ->and(Timestamp::parse('2026-13-19T10:00:00.123Z'))->toBeNull();
});
