<?php

namespace Elcreator\aFina\BuyerMail;

use Elcreator\aFina\Commerce\OrderSnapshot;

/**
 * Optional for a {@see BuyerMailSender}: aFina calls it when an e-mail of its service is due, so the package need not
 * come back for it. The e-mail is claimed already, and aFina reports the end; do neither here.
 */
interface SendsBuyerMail extends BuyerMailSender
{
    /**
     * Makes the service send the e-mail to `$claim->recipient`. The document or payment is `$claim->mail->occasion`. An
     * exception counts as a lost answer: answer MailOutcome::refused() when nothing was sent for certain.
     */
    public function send(MailClaim $claim, OrderSnapshot $order): MailOutcome;
}
