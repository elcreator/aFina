<?php

namespace Elcreator\aFina\BuyerMail;

/** How one attempt to send an e-mail to a buyer ended. */
final readonly class MailOutcome
{
    /** @param string $status BuyerMail::SENT, FAILED, SKIPPED or UNCONFIRMED */
    private function __construct(public string $status, public string $code = '', public bool $retry = false)
    {
    }

    /** The mail server or the service took it. */
    public static function sent(): self
    {
        return new self(BuyerMail::SENT);
    }

    /**
     * Nothing was sent, for certain.
     *
     * @param string $code a stable code without personal data
     * @param bool $retry whether the cause may pass, so that aFina tries again later
     */
    public static function refused(string $code, bool $retry = false): self
    {
        return new self(BuyerMail::FAILED, $code, $retry);
    }

    /**
     * Nothing was sent, for certain, and the e-mail is not wanted any more. Shown as not sent, not as failed.
     *
     * @param string $reason BuyerMail::PAID_ALREADY for a proforma, BuyerMail::SENT_ELSEWHERE, or a stable code of your own without personal data
     */
    public static function notWanted(string $reason): self
    {
        return new self(BuyerMail::SKIPPED, $reason);
    }

    /** It may have been sent: a person is asked, and it is not sent again by itself. */
    public static function unknown(string $code = ''): self
    {
        return new self(BuyerMail::UNCONFIRMED, $code);
    }
}
