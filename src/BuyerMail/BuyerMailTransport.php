<?php

namespace Elcreator\aFina\BuyerMail;

/**
 * Makes the e-mail out of its values and sends it: {@see SiteMailTransport} with aFina's templates and the site's mail.
 * A package for a mail service that keeps the templates itself binds its own class to this interface.
 */
interface BuyerMailTransport
{
    /**
     * Called once per claim. An exception counts as a lost answer: answer MailOutcome::refused() when nothing was sent
     * for certain.
     */
    public function send(BuyerMailMessage $message): MailOutcome;
}
