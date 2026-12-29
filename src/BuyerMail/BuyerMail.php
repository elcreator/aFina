<?php

namespace Elcreator\aFina\BuyerMail;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Support\EventTime;

/** What was decided about one e-mail to a buyer and how it ended. */
final readonly class BuyerMail
{
    public const INVOICE = 'invoice';
    public const PROFORMA = 'proforma';
    public const CORRECTION = 'correction';
    public const PAYMENT_THANKS = 'payment_thanks';
    public const PURPOSES = [self::INVOICE, self::PROFORMA, self::CORRECTION, self::PAYMENT_THANKS];

    /** Senders: aFina through the site's mail, or the service of the document or payment. */
    public const AFINA = 'afina';
    public const SERVICE = 'service';

    /** To be sent by its sender once it is due. */
    public const WAITING = 'waiting';
    /** Claimed: the sender may be sending it right now. */
    public const SENDING = 'sending';
    public const SENT = 'sent';
    /** Decided not to be sent. */
    public const SKIPPED = 'skipped';
    /** The sender cannot send it, or was refused for certain. */
    public const FAILED = 'failed';
    /** Nobody knows whether it was sent; it is never sent again by itself. */
    public const UNCONFIRMED = 'unconfirmed';

    /** Reasons for an e-mail that is not sent. */
    public const OFF = 'off';
    public const NO_SENDER = 'no_sender';
    public const MADE_BY_PERSON = 'made_by_person';
    public const HISTORY = 'history';
    public const TOO_LATE = 'too_late';
    public const ISSUER_BARS = 'issuer_bars';
    public const INVOICE_COVERS = 'invoice_covers';
    public const NO_ADDRESS = 'no_address';
    public const ERASED = 'erased';
    /** The document is cancelled or restricted by now. */
    public const DOCUMENT_GONE = 'document_gone';
    /** Somebody e-mailed the document without aFina, such as a person in the service. */
    public const SENT_ELSEWHERE = 'sent_elsewhere';
    /** A proforma that was paid before its e-mail went out. */
    public const PAID_ALREADY = 'paid_already';
    /** The sender found that the e-mail is not wanted any more; its code is in $errorCode. */
    public const NOT_WANTED = 'not_wanted';
    /** Why a waiting e-mail is not sent here, in $errorCode: the shop has no such order, maybe another one with the same database has. */
    public const ORDER_UNKNOWN = 'order_unknown';
    public const SERVICE_CANNOT = 'service_cannot';
    public const REFUSED = 'refused';
    public const NO_ANSWER = 'no_answer';
    /** A person found out that an unconfirmed e-mail was not sent. */
    public const NOT_SENT = 'not_sent';
    /** Without a row, so it can be asked again: a kind that is never e-mailed, not issued yet, or aFina's migrations did not run. */
    public const NOT_MAILED_KIND = 'not_mailed_kind';
    public const NOT_ISSUED = 'not_issued';
    public const NOT_READY = 'not_ready';
    /** Why a waiting e-mail is not due yet. */
    public const AWAITS_PAYMENT = 'awaits_payment';
    public const RETRY = 'retry';
    /** It waits while its order is cancelled or deleted. In $errorCode when the reason is AWAITS_PAYMENT. */
    public const ORDER_CANCELLED = 'order_cancelled';

    /**
     * @param string $id '' when nothing was recorded
     * @param string $purpose '' for a kind of document that is never e-mailed
     * @param string $occasion the aFina document, or the payment for PAYMENT_THANKS
     * @param ?string $sender AFINA, SERVICE or null when nobody sends
     * @param ?string $errorCode the sender's own code
     * @param int $settingVersion version of the settings that decided
     * @param ?\DateTimeImmutable $happenedAt the issue or the capture, UTC
     * @param string $zone the time zone $happenedAt is told in
     * @param ?\DateTimeImmutable $dueAt when to ask again while it waits, UTC
     * @param ?\DateTimeImmutable $settledAt when it was sent, refused, skipped or became unconfirmed, UTC
     * @param bool $paid whether the package told that the invoice or the proforma is paid
     * @param ?string $resendOf the e-mail that a person has sent again with this one; null for the first
     */
    public function __construct(
        public string $id,
        public OrderIdentity $order,
        public string $purpose,
        public string $occasion,
        public string $provider,
        public string $connectionId,
        public ?string $sender,
        public string $status,
        public ?string $reason = null,
        public ?string $errorCode = null,
        public int $settingVersion = 0,
        public ?\DateTimeImmutable $happenedAt = null,
        public string $zone = 'UTC',
        public ?\DateTimeImmutable $dueAt = null,
        public ?\DateTimeImmutable $settledAt = null,
        public ?string $addressMasked = null,
        public int $attempts = 0,
        public bool $paid = false,
        public ?string $resendOf = null,
    ) {
    }

    /** Whether the service of $provider is to send it and nobody has begun: ask BuyerMails::claim() once it is due. */
    public function isFor(string $provider): bool
    {
        return $this->status === self::WAITING && $this->sender === self::SERVICE && $this->provider === $provider;
    }

    /** @internal for the kernel's storage */
    public static function fromRow(object $row): self
    {
        $at = static fn (mixed $seconds) => $seconds === null ? null : (new \DateTimeImmutable('@' . (int) $seconds))->setTimezone(new \DateTimeZone('UTC'));
        $text = static fn (mixed $value) => $value === null ? null : (string) $value;

        return new self((string) $row->uuid, new OrderIdentity((string) $row->environment, (string) $row->source, (string) $row->local_id, (string) $row->local_type),
            (string) $row->purpose, (string) $row->occasion, (string) $row->provider, (string) $row->connection_id, $text($row->sender), (string) $row->status,
            $text($row->reason), $text($row->error_code), (int) $row->setting_version, $at($row->happened_ts), EventTime::zoneOf($row), $at($row->due_ts),
            $at($row->settled_ts), $text($row->address_masked), (int) $row->attempts, ($row->paid_ts ?? null) !== null,
            ($row->resend_of ?? '') === '' ? null : (string) $row->resend_of);
    }
}
