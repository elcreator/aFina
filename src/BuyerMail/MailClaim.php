<?php

namespace Elcreator\aFina\BuyerMail;

/** The right to send one e-mail now, once. Store the id and the token before the call to the service. */
final readonly class MailClaim
{
    /**
     * @param string $token names this claim when its end is reported
     * @param string $recipient the order's own address, to be named to the service; never store or log it
     */
    public function __construct(public string $id, public string $token, #[\SensitiveParameter] public string $recipient, public BuyerMail $mail)
    {
    }
}
