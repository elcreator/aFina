<?php

namespace Elcreator\aFina\Webhooks;

/** What a verifier vouches for. `environment` must equal the connection's; it is checked by the intake. */
final readonly class VerifiedWebhook
{
    /**
     * @param string|null $eventId the provider's delivery or event id, used to drop redeliveries
     * @param \DateTimeImmutable|null $signedAt the signed timestamp, when the scheme has one (replay window)
     * @param bool $naturalKey `eventId` is a natural key and the provider re-signs a changed envelope on retry
     *                         (e.g. an attempt counter): differing bytes under the same key are a redelivery, not a conflict
     * @param string|null $storedBody the body to keep and process instead of the raw one, with secrets (e.g. a
     *                                verification token) removed; it must still hold everything the processor reads.
     *                                Null: the raw body. Dedup and the conflict check always use the raw bytes.
     */
    public function __construct(
        public string $environment,
        public string $eventType = '',
        public ?string $eventId = null,
        public ?\DateTimeImmutable $signedAt = null,
        public bool $naturalKey = false,
        public ?string $storedBody = null,
    ) {
    }
}
