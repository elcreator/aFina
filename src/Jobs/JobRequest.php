<?php

namespace Elcreator\aFina\Jobs;

use Carbon\Carbon;

/** One immutable request for a registered handler type. */
final readonly class JobRequest
{
    /** Largest JSON payload accepted, in bytes. Large data belongs in its own table, referenced by id. */
    public const MAX_PAYLOAD_BYTES = 65536;

    /**
     * @param array<string, mixed> $payload JSON-encodable data the handler validates; never secrets
     * @param string $deduplicationKey '' disables deduplication: every enqueue is a new job
     * @param string $availableAt earliest start, any date Carbon parses; '' is now
     * @param bool $bringForward this hint carries news, such as a person's decision: a job of its scope that waits to
     *        retry runs at $availableAt instead of after its backoff, though never before a Retry-After or a deferral
     *        ends. The run spends an attempt, so leave it off for routine hints such as repeated webhooks
     */
    public function __construct(
        public string $type,
        public int $schemaVersion,
        public array $payload,
        public ExecutionContext $context,
        public string $deduplicationKey = '',
        public string $availableAt = '',
        public RetryPolicy $retryPolicy = new RetryPolicy(),
        public PrincipalReference $principal = new PrincipalReference('system', 'afina'),
        public bool $bringForward = false,
    ) {
        if (!preg_match('/^[a-z0-9][a-z0-9._:-]{0,127}$/i', $type)) {
            throw new JobException('A job type is 1 to 128 letters, digits, dots, colons, underscores or dashes.');
        }

        if ($schemaVersion < 1) {
            throw new JobException('A job schema version starts at 1.');
        }

        if (strlen($deduplicationKey) > 191) {
            throw new JobException('A deduplication key is at most 191 bytes.');
        }

        self::encodePayload($payload);

        if ($availableAt !== '') {
            try {
                Carbon::parse($availableAt);
            } catch (\Throwable) {
                throw new JobException('availableAt is not a date.');
            }
        }
    }

    /** In the zone of Carbon::now(): the query builder writes dates without converting them. */
    public function availableAt(): Carbon
    {
        $now = Carbon::now();

        return $this->availableAt === '' ? $now : Carbon::parse($this->availableAt)->setTimezone($now->getTimezone());
    }

    /** @param array<string, mixed> $payload */
    public static function encodePayload(array $payload): string
    {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException $e) {
            throw new JobException('A job payload must be JSON-encodable: ' . $e->getMessage());
        }

        if (strlen($json) > self::MAX_PAYLOAD_BYTES) {
            throw new JobException('A job payload is at most ' . self::MAX_PAYLOAD_BYTES . ' bytes of JSON.');
        }

        return $json;
    }
}
