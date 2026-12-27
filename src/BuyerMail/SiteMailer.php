<?php

namespace Elcreator\aFina\BuyerMail;

use EvolutionCMS\Mail;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * The site's mailer for an e-mail with a buyer's link or document. EVO's own writes the text and the addresses to the
 * Event Log, of accepted e-mails and of failed ones; this one writes nothing. It also tells whether the end of a failed
 * one is known.
 *
 * @internal
 */
final class SiteMailer extends Mail
{
    private bool $answerLost = false;

    /** The whole e-mail went to the mail server, and its answer did not arrive. */
    public function answerLost(): bool
    {
        return $this->answerLost;
    }

    public function SetError($msg)
    {
        $error = $this->smtp?->getError() ?? [];
        $this->answerLost = $this->answerLost || (($error['error'] ?? '') === 'DATA END command failed' && empty($error['smtp_code']));

        return PHPMailer::setError($msg);
    }

    public function MailSend($header, $body)
    {
        // With the debug mode on, EVO writes the e-mail to the Event Log instead of sending it.
        return $this->modx->debug ? false : parent::MailSend($header, $body);
    }

    protected function logSuccessfulSend(): void
    {
    }
}
