<?php

namespace Elcreator\aFina\Events;

/**
 * Validation against the frozen protocol v1 schemas (envelope.json, event-record.json)
 * plus the cross-field rules receivers apply. Returns JSON Pointers of the problems.
 * Optional members are present with a value or omitted; null is never valid.
 */
final class EventValidator
{
    public const MAX_PAYLOAD_BYTES = 262144;
    public const MAX_SKEW_SECONDS = 300;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    private const ENVELOPE_KEYS = ['event_id', 'event_type', 'schema_version', 'source', 'source_entity_type',
        'source_entity_id', 'connection_id', 'occurred_at', 'recorded_at', 'correlation_id', 'causation_id', 'payload'];
    private const REQUIRED = ['event_id', 'event_type', 'schema_version', 'source', 'source_entity_type',
        'source_entity_id', 'occurred_at', 'recorded_at', 'correlation_id', 'payload'];

    /**
     * @param bool $wire true for decoded JSON (see Jcs::decode): an empty PHP array is then a JSON array, not an object
     * @return list<string>
     */
    public static function envelope(mixed $e, string $base = '', bool $wire = false): array
    {
        if (!is_array($e) || ($e !== [] && array_is_list($e))) {
            return [$base === '' ? '/' : $base];
        }

        $err = [];

        foreach (self::REQUIRED as $k) {
            if (!array_key_exists($k, $e)) {
                $err[] = "$base/$k";
            }
        }

        foreach (array_keys($e) as $k) {
            if (!in_array($k, self::ENVELOPE_KEYS, true)) {
                $err[] = "$base/$k";
            }
        }

        $str = static fn (string $k, string $re) => !isset($e[$k]) || !is_string($e[$k]) || !preg_match($re, $e[$k]);

        foreach (['event_id', 'correlation_id'] as $k) {
            if (array_key_exists($k, $e) && $str($k, self::UUID)) {
                $err[] = "$base/$k";
            }
        }

        foreach (['event_type' => '/^[A-Z][A-Za-z0-9]{2,63}$/D', 'source' => '/^[a-z][a-z0-9._-]{1,63}$/D',
            'source_entity_type' => '/^(x_)?[a-z][a-z0-9_]{1,63}$/D'] as $k => $re) {
            if (array_key_exists($k, $e) && $str($k, $re)) {
                $err[] = "$base/$k";
            }
        }

        if (array_key_exists('schema_version', $e) && (!is_int($e['schema_version']) || $e['schema_version'] < 1)) {
            $err[] = "$base/schema_version";
        }

        foreach (['source_entity_id' => 191, 'connection_id' => 191, 'causation_id' => 64] as $k => $max) {
            if (array_key_exists($k, $e) && !self::boundedString($e[$k], $k === 'causation_id' ? 0 : 1, $max)) {
                $err[] = "$base/$k";
            }
        }

        $times = [];

        foreach (['occurred_at', 'recorded_at'] as $k) {
            if (!array_key_exists($k, $e)) {
                continue;
            }

            $times[$k] = is_string($e[$k]) ? Timestamp::parse($e[$k]) : null;

            if ($times[$k] === null) {
                $err[] = "$base/$k";
            }
        }

        if (isset($times['occurred_at'], $times['recorded_at'])
            && $times['recorded_at']->format('Uv') < $times['occurred_at']->format('Uv') - self::MAX_SKEW_SECONDS * 1000) {
            $err[] = "$base/recorded_at";
        }

        if (array_key_exists('payload', $e) && !self::payload($e['payload'], $wire)) {
            $err[] = "$base/payload";
        }

        return $err;
    }

    /**
     * @param mixed $r decoded event record
     * @return list<string>
     */
    public static function record(mixed $r, bool $wire = false): array
    {
        if (!is_array($r) || ($r !== [] && array_is_list($r))) {
            return ['/'];
        }

        $err = [];

        foreach (['envelope', 'transport'] as $k) {
            if (!array_key_exists($k, $r)) {
                $err[] = "/$k";
            }
        }

        $envelopeErrors = array_key_exists('envelope', $r) ? self::envelope($r['envelope'], '/envelope', $wire) : [];
        $err = [...$err, ...$envelopeErrors, ...(array_key_exists('transport', $r) ? self::transport($r['transport']) : [])];

        if (array_key_exists('envelope', $r) && array_key_exists('transport', $r) && is_array($r['transport'])
            && is_array($r['envelope'])) {
            $err = [...$err, ...self::crossFields($r['envelope'], $r['transport'], $envelopeErrors)];
        }

        return array_values(array_unique($err));
    }

    public static function aggregateKey(string $source, string $type, string $id): string
    {
        return "$source/$type/$id";
    }

    /** payload_hash is SHA-256 over the JCS payload, the payload always an object. */
    public static function payloadHash(array|\stdClass $payload): string
    {
        return Jcs::hash($payload === [] ? new \stdClass() : $payload);
    }

    /** @return list<string> */
    private static function transport(mixed $t): array
    {
        if (!is_array($t) || ($t !== [] && array_is_list($t))) {
            return ['/transport'];
        }

        $err = [];
        $b = '/transport';
        $int = static fn ($v) => is_int($v) && $v >= 1;

        foreach (['stream_seq', 'aggregate_key', 'payload_hash', 'residency'] as $k) {
            if (!array_key_exists($k, $t)) {
                $err[] = "$b/$k";
            }
        }

        if (array_key_exists('stream_seq', $t) && !$int($t['stream_seq'])) {
            $err[] = "$b/stream_seq";
        }

        if (array_key_exists('aggregate_seq', $t) && !$int($t['aggregate_seq'])) {
            $err[] = "$b/aggregate_seq";
        }

        foreach (['aggregate_key', 'residency'] as $k) {
            if (array_key_exists($k, $t) && !self::boundedString($t[$k], 1, PHP_INT_MAX)) {
                $err[] = "$b/$k";
            }
        }

        if (array_key_exists('payload_hash', $t)
            && (!is_string($t['payload_hash']) || !preg_match('/^sha256:[0-9a-f]{64}$/D', $t['payload_hash']))) {
            $err[] = "$b/payload_hash";
        }

        if (array_key_exists('redactions', $t)) {
            $ok = is_array($t['redactions']) && array_is_list($t['redactions']);

            foreach ($ok ? $t['redactions'] : [] as $item) {
                $ok = $ok && is_array($item) && is_string($item['path'] ?? null) && str_starts_with($item['path'], '/')
                    && self::boundedString($item['method'] ?? null, 1, PHP_INT_MAX);
            }

            if (!$ok) {
                $err[] = "$b/redactions";
            }
        }

        if (array_key_exists('replay', $t)) {
            $r = $t['replay'];

            if (!is_array($r) || !self::boundedString($r['request_id'] ?? null, 1, PHP_INT_MAX) || !$int($r['original_stream_seq'] ?? null)) {
                $err[] = "$b/replay";
            }
        }

        return $err;
    }

    /**
     * @param list<string> $envelopeErrors
     * @return list<string>
     */
    private static function crossFields(array $e, array $t, array $envelopeErrors): array
    {
        $err = [];
        $bad = static fn (string ...$members) => array_intersect(array_map(static fn ($m) => "/envelope/$m", $members), $envelopeErrors) !== [];

        if (!$bad('source', 'source_entity_type', 'source_entity_id') && isset($t['aggregate_key']) && $t['aggregate_key'] !== self::aggregateKey($e['source'] ?? '', $e['source_entity_type'] ?? '', $e['source_entity_id'] ?? '')) {
            $err[] = '/transport/aggregate_key';
        }

        if (!$bad('payload') && isset($t['payload_hash']) && is_string($t['payload_hash']) && isset($e['payload'])) {
            try {
                if (!hash_equals(self::payloadHash($e['payload']), $t['payload_hash'])) {
                    $err[] = '/transport/payload_hash';
                }
            } catch (JcsException) {
            }
        }

        return $err;
    }

    /** A valid UTF-8 string of $min to $max characters: schema length counts characters, not bytes. */
    public static function boundedString(mixed $v, int $min, int $max): bool
    {
        return is_string($v) && preg_match('//u', $v) && mb_strlen($v, 'UTF-8') >= $min && mb_strlen($v, 'UTF-8') <= $max;
    }

    private static function payload(mixed $p, bool $wire): bool
    {
        if (!$p instanceof \stdClass && (!is_array($p) || ($p !== [] && array_is_list($p)) || ($wire && $p === []))) {
            return false;
        }

        try {
            return strlen(Jcs::encode($p === [] ? new \stdClass() : $p)) <= self::MAX_PAYLOAD_BYTES;
        } catch (JcsException) {
            return false;
        }
    }
}
